<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌‌​​​​​‌‌‌​‌​‌​‌‌‌​​‌‌​‌‌​‌​​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 客户端拉取推送 / 公告
 * 作者：Holin
 *
 * 客户端在启动和每次心跳时调用，只回「还没读过、没过期、平台与版本都对得上」的条目，
 * 读过即记账（pushrd），不会反复弹同一条。
 *
 * GET /api/push.php?did=<uuid>&pf=android&code=9
 * 响应：{"ok":1,"push":[{"id":1,"title":"","body":"","url":"","ts":0}]}
 */

require_once __DIR__ . '/app_store.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
if (!appRateOk('push:' . $ip, 90)) {
    http_response_code(429);
    echo json_encode(['ok' => 0, 'err' => 'rate']);
    exit;
}

$did  = (string)($_GET['did'] ?? '');
$pf   = substr(preg_replace('/[^a-z0-9_]/', '', (string)($_GET['pf'] ?? '')), 0, 12);
$code = (int)($_GET['code'] ?? 0);

if (!appDidOk($did)) {
    http_response_code(400);
    echo json_encode(['ok' => 0, 'err' => 'did']);
    exit;
}

$pdo = appOpen();
if (!$pdo) {
    http_response_code(503);
    echo json_encode(['ok' => 0, 'err' => 'db']);
    exit;
}

echo json_encode(['ok' => 1, 'push' => appPushFor($pdo, $did, $pf, $code, true)],
    JSON_UNESCAPED_UNICODE);
