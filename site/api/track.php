<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌‌​‌​​​‌‌‌​​‌​​‌‌​​​​‌​‌‌​​​‌‌​‌‌​‌​‌‌​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 客户端埋点接收
 * 作者：Holin
 *
 * 设计原则（写死在代码里，不靠自觉）：
 *  1. 字段白名单。只收设备指纹级别的公开信息（机型、系统、版本、分辨率、语言、
 *     时区、网络类型）和使用行为（启动/搜索词/建任务/播放/崩溃）。
 *     任何多余字段一律丢弃，客户端就算想传通讯录、相册路径、精确坐标也存不进来。
 *  2. 不碰客户端隐私。IP 由服务端从 REMOTE_ADDR 取，客户端不传地址，也传不进来；
 *     完整 IP 只用于落地理分布（国家/省/市），后台不外露。
 *  3. 心跳不进事件表，只更新设备台账的 last_ts / beats，避免流水表无限膨胀。
 *  4. 响应顺带把待推送带回去，客户端省一次往返。
 *
 * 契约：POST JSON
 *  {"did":"uuid","pf":"android","model":"...","os":"Android 13","ver":"1.2.6","code":9,
 *   "scr":"1080x2358","lang":"zh-CN","tz":"+8","net":"wifi",
 *   "ev":[{"t":"launch"},{"t":"search","a":"繁花"}]}
 * 响应：{"ok":1,"push":[...]}
 */

require_once __DIR__ . '/app_store.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => 0, 'err' => 'method']);
    exit;
}

// 同一个 IP 每分钟 120 次封顶（正常客户端 30 分钟一次心跳，远达不到）
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
if (!appRateOk('track:' . $ip, 120)) {
    http_response_code(429);
    echo json_encode(['ok' => 0, 'err' => 'rate']);
    exit;
}

$raw = (string)file_get_contents('php://input');
if ($raw === '' || strlen($raw) > 20000) {
    http_response_code(400);
    echo json_encode(['ok' => 0, 'err' => 'body']);
    exit;
}
$in = json_decode($raw, true);
if (!is_array($in)) {
    http_response_code(400);
    echo json_encode(['ok' => 0, 'err' => 'json']);
    exit;
}

$did = (string)($in['did'] ?? '');
if (!appDidOk($did)) {
    http_response_code(400);
    echo json_encode(['ok' => 0, 'err' => 'did']);
    exit;
}

/* ---- 字段白名单：这是唯一的入口，多余字段进不了库 ---- */
$meta = [
    'pf'    => substr(preg_replace('/[^a-z0-9_]/', '', (string)($in['pf'] ?? '')), 0, 12),
    'model' => mb_substr((string)($in['model'] ?? ''), 0, 48),
    'os'    => mb_substr((string)($in['os'] ?? ''), 0, 40),
    'ver'   => mb_substr((string)($in['ver'] ?? ''), 0, 16),
    'code'  => (int)($in['code'] ?? 0),
    'ip2'   => appIpMask($ip),
    // 完整 IP：只用于地理分布（国家/省/市/经纬度），不对外展示
    'ip'    => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '',
];
$scr  = mb_substr((string)($in['scr'] ?? ''), 0, 16);
$lang = mb_substr((string)($in['lang'] ?? ''), 0, 12);
$net  = mb_substr((string)($in['net'] ?? ''), 0, 12);

$ALLOWED_T = ['launch', 'search', 'down', 'play', 'crash', 'push_open'];

$pdo = appOpen();
if (!$pdo) {
    http_response_code(503);
    echo json_encode(['ok' => 0, 'err' => 'db']);
    exit;
}

$evs = isset($in['ev']) && is_array($in['ev']) ? array_slice($in['ev'], 0, 40) : [];
$hasLaunch = false;
foreach ($evs as $e) {
    if (is_array($e) && ($e['t'] ?? '') === 'launch') { $hasLaunch = true; break; }
}

try {
    $pdo->beginTransaction();

    // 台账：带 ev 的请求至少要记 last_ts；launch 事件同时算一次心跳
    appDev($pdo, $did, $meta, $hasLaunch || !$evs);

    // 屏幕/语言/网络这类低频属性塞进 ev 太浪费，直接拼成一条 dev 补充事件（每天最多一条由客户端控制）
    foreach ($evs as $e) {
        if (!is_array($e)) continue;
        $t = (string)($e['t'] ?? '');
        if (!in_array($t, $ALLOWED_T, true)) continue;   // 白名单外的事件直接丢
        $a = (string)($e['a'] ?? '');
        $b = (string)($e['b'] ?? '');
        if ($t === 'launch' && ($scr !== '' || $lang !== '' || $net !== '')) {
            $a = trim($scr . ' ' . $lang . ' ' . $net);
        }
        appEvent($pdo, $did, $t, $a, $b);
    }

    $pdo->commit();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['ok' => 0, 'err' => 'write']);
    exit;
}

// 每天第一次写入落一份聚合快照
try { appSnapMaybe($pdo); } catch (Throwable $e) { /* 快照失败不影响主流程 */ }

$push = [];
// 客户端没有通知权限时会带 nopush=1：此时不要去取推送。
// 因为 appPushFor 一取就写 pushrd 记为已投递，白取一次这条推送就永久丢了。
if (empty($in['nopush'])) {
    try {
        $push = appPushFor($pdo, $did, $meta['pf'], $meta['code'], true);
    } catch (Throwable $e) { /* 推送失败不影响埋点 */ }
}

echo json_encode(['ok' => 1, 'push' => $push], JSON_UNESCAPED_UNICODE);
