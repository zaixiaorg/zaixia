<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌​‌‌‌​​‌‌​​​​‌​‌‌‌​‌‌​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 检索资源库（客户端接口）
 * 作者：Holin
 *
 * GET /api/nav.php?tag=magnet&limit=300
 * 返回：{"ok":1,"n":123,"total":123,"tags":{...},"list":[{cat,name,url,des,icon,tag}]}
 * 只给目录，不代理内容；页面级缓存 10 分钟，客户端一天最多拉几次。
 */

require_once __DIR__ . '/nav_store.php';

header('Content-Type: application/json; charset=utf-8');
// 客户端是本地 WebView2 页面（127.0.0.1），跨域必须放行
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=600');
header('X-Robots-Tag: noindex');

$tag = isset($_GET['tag']) ? preg_replace('/[^a-z]/', '', (string)$_GET['tag']) : '';
$limit = (int)($_GET['limit'] ?? 300);
if ($limit < 1) { $limit = 300; }
if ($limit > 1000) { $limit = 1000; }

$cacheDir = __DIR__ . '/cache';
if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0o755, true); }
$cacheFile = $cacheDir . '/nav_' . ($tag === '' ? 'all' : $tag) . '.json';

// 缓存里始终存全量（上限 1000），limit 只在输出时截断。
// 曾经把 limit 揉进缓存键之外的写法害过一次：先来一个 limit=10 的探针把缓存写小，
// 后面所有客户端就只能拿到 10 条，看起来像"资源库只有 10 个站"。
$payload = null;
if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 600) {
    $raw = (string)@file_get_contents($cacheFile);
    if ($raw !== '') {
        $tmp = json_decode($raw, true);
        if (is_array($tmp) && isset($tmp['list']) && is_array($tmp['list'])) { $payload = $tmp; }
    }
}

if ($payload === null) {
    $list = navForClient($tag ?: null, 1000);
    $tags = [];
    foreach ($list as $r) {
        $tags[$r['tag']] = ($tags[$r['tag']] ?? 0) + 1;
    }
    $payload = [
        'ok'    => 1,
        'n'     => count($list),
        'total' => count($list),
        'tags'  => $tags,
        'list'  => $list,
    ];
    @file_put_contents(
        $cacheFile,
        (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
}

$out = $payload;
$all = count($payload['list']);
$out['total'] = $all;
if ($all > $limit) {
    $out['list'] = array_slice($payload['list'], 0, $limit);
}
$out['n'] = count($out['list']);

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// 响应已经发给客户端，后面这段在用户看不见的地方跑：每次缓存过期顺带探一批站点的死活。
// 不依赖后台有人登录，也不需要服务器 crontab（宝塔面板不一定给权限）。
if (function_exists('fastcgi_finish_request')) {
    @ignore_user_abort(true);
    @fastcgi_finish_request();
    // 探活会改库，缓存里的活着状态可能已经变了，直接删缓存让下次重建
    $r = navAutoCheck(4, 120);
    if (!isset($r['skip']) || $r['skip'] !== 'cooling') { @unlink($cacheFile); }
}
