<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌‌​​‌​​‌‌​‌‌‌‌​‌‌​‌‌‌​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 定时采集入口
 * 作者：Holin
 *
 * 用法：宝塔「计划任务 → 访问URL」填
 *   https://www.zaixia.org/admin/cron.php?k=<在后台素材库页里拿到的那串密钥>
 *
 * 为什么用 URL 触发而不是 shell 脚本：
 * 服务器上 exec / shell_exec / proc_open 全被 disable_functions 禁掉，
 * PHP 里跑不了任何命令行。cron 只负责发一个 HTTP 请求，剩下的都在 PHP 里完成。
 */

require_once __DIR__ . '/inc/collect.php';
require_once __DIR__ . '/inc/libauto.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');

$k = (string)($_GET['k'] ?? '');
if (!collect_cron_ok($k)) {
    http_response_code(403);
    echo '{"ok":0,"msg":"forbidden"}';
    exit;
}

/* 片库自动体检：job=libprobe
   与采集共用同一把密钥，宝塔里再加一条计划任务指向 ?job=libprobe 即可。
   dry=1 只统计不写库，用来上线前预演。 */
if ((string)($_GET['job'] ?? '') === 'libprobe') {
    $dry = (string)($_GET['dry'] ?? '') === '1';
    $r   = libauto_run($dry, isset($_GET['n']) ? (int)$_GET['n'] : null);
    echo json_encode(['ok' => ($r['ok'] ?? 0) === 1, 'time' => date('Y-m-d H:i:s'),
        'libprobe' => $r], JSON_UNESCAPED_UNICODE);
    exit;
}

$st = collect_run();
// 首页是静态文件，友链是靠后台写进 index.html 标记区的。任何一次首页重新上传都会
// 把这段冲掉，所以顺手做一次自愈：没有差异时只是一次读+比对，几乎零成本。
$linkSync = links_apply_index();
$out = ['ok' => 1, 'time' => date('Y-m-d H:i:s'), 'linksSynced' => $linkSync ? 1 : 0] + $st;

/* 片库自动体检搭采集任务的便车：老板已经配好了采集的访问URL，不必再加一条计划任务。
   内部按 6 小时节流，所以采集跑得再勤也只是一天 4 轮体检。
   想单独控制频率，改设置 lib_auto_gap（秒）即可；关掉用 lib_auto=0。 */
if (setting('lib_auto', '1') === '1') {
    $gap  = max(3600, (int)setting('lib_auto_gap', '21600'));
    $last = (int)setting('lib_auto_at', '0');
    if (time() - $last >= $gap) {
        set_setting('lib_auto_at', (string)time());
        $out['libprobe'] = libauto_run(false);
    } else {
        $out['libprobe'] = ['skip' => 1, 'next_in' => $gap - (time() - $last)];
    }
}

echo json_encode($out, JSON_UNESCAPED_UNICODE);
