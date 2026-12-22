<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​‌‌​​‌‌​​‌​‌​‌‌​​‌​‌​‌‌​​‌​​​‌‌​​​‌​​‌‌​​​​‌​‌‌​​​‌‌​‌‌​‌​‌‌​​‌​‌‌‌‌​‌‌‌​​​​​‌‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 留言提交端点
 * 作者：Holin
 *
 * 走「提交 → 302 回列表页」的标准流程，不用 AJAX：
 * 没有 JS 依赖，不会被拼 DOM 时的转义漏洞咬到，刷新页面也不会重复提交。
 */

require __DIR__ . '/lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('只接受 POST');
}

function fb_back(string $q): never
{
    header('Location: /feedback/' . $q, true, 302);
    exit;
}

/* 蜜罐：真人是看不见这个框的，填了就是脚本。假装成功，别给对方试错信号。 */
if (trim((string)($_POST['_hp'] ?? '')) !== '') {
    fb_back('?ok=1');
}

/* 表单填写耗时。JS 会把页面打开的时刻写进 ts，2 秒内就提交的几乎不可能是人。 */
$ts = (int)($_POST['ts'] ?? 0);
if ($ts > 0 && (int)round(microtime(true) * 1000) - $ts < 2000) {
    fb_back('?ok=1');
}

$name    = trim((string)($_POST['name'] ?? ''));
$contact = trim((string)($_POST['contact'] ?? ''));
$kind    = (string)($_POST['kind'] ?? 'other');
$body    = trim((string)($_POST['body'] ?? ''));

$len = mb_strlen($body, 'UTF-8');
if ($len < 5) {
    fb_back('?err=' . rawurlencode('内容太短，至少写 5 个字，把情况说清楚我才好判断'));
}
if ($len > FB_MAX_LEN) {
    fb_back('?err=' . rawurlencode('内容超过 ' . FB_MAX_LEN . ' 字，长问题请拆成两条'));
}
if (mb_strlen($name, 'UTF-8') > FB_MAX_NAME) {
    fb_back('?err=' . rawurlencode('昵称不要超过 ' . FB_MAX_NAME . ' 个字'));
}
if (mb_strlen($contact, 'UTF-8') > 60) {
    fb_back('?err=' . rawurlencode('联系方式太长，写一个能联系上的就行'));
}

$ip = fb_ip();
$r  = fb_add(
    ['name' => $name, 'contact' => $contact, 'kind' => $kind, 'body' => $body],
    $ip,
    (string)($_SERVER['HTTP_USER_AGENT'] ?? '')
);

if (!$r['ok']) {
    fb_back('?err=' . rawurlencode($r['msg']));
}

/* 带链接的先扣下来：留言区的垃圾 99% 是外链推广，人工过一眼再放出来 */
$pending = fb_has_link($body);
if ($pending) {
    fb_patch($r['id'], ['hidden' => 1]);
}

/* 有配通知地址就推一条到手机，推失败也不影响留言本身已经落库 */
$hook = fb_conf('hook');
if ($hook !== '') {
    $text = "在下 · 新留言（#" . $r['id'] . "）\n"
          . ($name !== '' ? $name : '匿名用户')
          . ' · ' . (FB_KINDS[$kind] ?? '其他') . "\n"
          . mb_substr($body, 0, 120, 'UTF-8')
          . ($pending ? "\n（含链接，已暂扣待审）" : '')
          . "\nhttps://www.zaixia.org/admin/index.php?p=msgs";
    fb_notify($hook, $text);
}

fb_back($pending ? '?ok=2' : '?ok=1');
