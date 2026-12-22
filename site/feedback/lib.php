<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​‌‌​​‌‌​​‌​‌​‌‌​​‌​‌​‌‌​​‌​​​‌‌​​​‌​​‌‌​​​​‌​‌‌​​​‌‌​‌‌​‌​‌‌​​‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​​​‌​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 留言板存储层
 * 作者：Holin
 *
 * 前台 /feedback/ 与后台 /admin/ 共用这一份实现，避免两边各写一套编解码、
 * 字段对不上。文件格式与后台 CMS 一致：首行 <?php exit; ?> 切断直接访问，
 * 之后是 base64(gzcompress(serialize()))，公网即使猜到路径也读不到一个字节。
 */

const FB_DIR      = __DIR__ . '/data';
const FB_FILE     = FB_DIR . '/msgs.php';
const FB_MAX_LEN  = 1000;
const FB_MAX_NAME = 20;
const FB_KINDS    = ['bug' => '问题反馈', 'idea' => '功能建议', 'other' => '其他'];

/* 被浏览器直接打开时（而不是被 include）什么都不输出 */
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

function fb_blank(): array
{
    return ['seq' => 1, 'items' => [], 'ips' => [], 'conf' => ['hook' => '']];
}

/** 通知配置。放在同一个文件里，省得再维护一个 conf.php 的读写和权限 */
function fb_conf(string $k, string $d = ''): string
{
    $c = fb_load()['conf'] ?? [];
    return isset($c[$k]) ? (string)$c[$k] : $d;
}

function fb_conf_set(string $k, string $v): bool
{
    $d = fb_load();
    $d['conf'][$k] = $v;
    return fb_save($d);
}

function fb_load(): array
{
    if (!is_file(FB_FILE)) {
        return fb_blank();
    }
    $raw = @file_get_contents(FB_FILE);
    if (!is_string($raw) || $raw === '') {
        return fb_blank();
    }
    $p = strpos($raw, '?>');
    if ($p === false) {
        return fb_blank();
    }
    $bin = base64_decode(trim(substr($raw, $p + 2)), true);
    if ($bin === false) {
        return fb_blank();
    }
    $bin = @gzuncompress($bin);
    if ($bin === false) {
        return fb_blank();
    }
    $d = @unserialize($bin, ['allowed_classes' => false]);
    return is_array($d) ? array_merge(fb_blank(), $d) : fb_blank();
}

function fb_save(array $d): bool
{
    if (!is_dir(FB_DIR)) {
        @mkdir(FB_DIR, 0755, true);
    }
    $out = "<?php exit; ?>\n" . base64_encode((string)gzcompress(serialize($d), 6));
    return @file_put_contents(FB_FILE, $out, LOCK_EX) !== false;
}

/** 全部留言，新的在前 */
function fb_all(): array
{
    $d = fb_load();
    $items = array_values($d['items']);
    usort($items, static fn($a, $b) => strcmp((string)($b['t'] ?? ''), (string)($a['t'] ?? '')));
    return $items;
}

/** 前台可见的：没被隐藏的 */
function fb_public(int $limit = 0): array
{
    $out = [];
    foreach (fb_all() as $m) {
        if (!empty($m['hidden'])) {
            continue;
        }
        $out[] = $m;
    }
    return $limit > 0 ? array_slice($out, 0, $limit) : $out;
}

function fb_unread(): int
{
    $n = 0;
    foreach (fb_load()['items'] as $m) {
        if (empty($m['read'])) {
            $n++;
        }
    }
    return $n;
}

function fb_get(int $id): ?array
{
    $d = fb_load();
    return $d['items'][$id] ?? null;
}

/**
 * 投递一条留言。
 * 限流检查和写入必须在同一次 load/save 里完成：分成两步读两次文件，
 * 后面那次 save 会把限流记录覆盖回旧值，等于没限流。
 *
 * @return array{ok:bool,id:int,msg:string}
 */
function fb_add(array $f, string $ip, string $ua, int $max = 5, int $win = 3600): array
{
    $d = fb_load();

    if ($ip !== '' && $ip !== '0.0.0.0') {
        $r = $d['ips'][$ip] ?? null;
        $t = (int)($r['t'] ?? 0);
        $n = (time() - $t) > $win ? 0 : (int)($r['n'] ?? 0);
        if ($n >= $max) {
            return ['ok' => false, 'id' => 0, 'msg' => '留言太频繁了，' . (int)ceil(((int)$t + $win - time()) / 60) . ' 分钟后再试'];
        }
        $d['ips'][$ip] = ['n' => $n + 1, 't' => $n === 0 ? time() : $t];
    }

    $id = (int)($d['seq'] ?? 1);
    if ($id < 1) {
        $id = 1;
    }
    $d['seq'] = $id + 1;

    $d['items'][$id] = [
        'id'      => $id,
        't'       => date('Y-m-d H:i:s'),
        'name'    => trim((string)($f['name'] ?? '')) ?: '匿名用户',
        'contact' => trim((string)($f['contact'] ?? '')),
        'kind'    => isset(FB_KINDS[$f['kind'] ?? '']) ? (string)$f['kind'] : 'other',
        'body'    => trim((string)($f['body'] ?? '')),
        'ip'      => $ip,
        'ua'      => mb_substr($ua, 0, 120, 'UTF-8'),
        'read'    => 0,
        'hidden'  => 0,
        'reply'   => '',
        'rep_t'   => '',
    ];

    if (!fb_save($d)) {
        return ['ok' => false, 'id' => 0, 'msg' => '写入失败，稍后再试'];
    }
    return ['ok' => true, 'id' => $id, 'msg' => '已收到'];
}

function fb_patch(int $id, array $patch): bool
{
    $d = fb_load();
    if (!isset($d['items'][$id])) {
        return false;
    }
    $d['items'][$id] = array_merge($d['items'][$id], $patch);
    return fb_save($d);
}

function fb_delete(int $id): bool
{
    $d = fb_load();
    if (!isset($d['items'][$id])) {
        return false;
    }
    unset($d['items'][$id]);
    return fb_save($d);
}

function fb_read_all(): void
{
    $d = fb_load();
    foreach ($d['items'] as $k => $m) {
        if (empty($m['read'])) {
            $d['items'][$k]['read'] = 1;
        }
    }
    fb_save($d);
}

function fb_clear_all(): void
{
    $d = fb_blank();
    fb_save($d);
}

/** 含链接的内容先扣下来待审，垃圾留言绝大多数带外链 */
function fb_has_link(string $s): bool
{
    return (bool)preg_match('/(https?:\/\/|www\.|\.(com|cn|net|org|top|xyz|cc|io)\b)/iu', $s);
}

function fb_ip(): string
{
    $f = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    $ip = $f !== '' ? trim(explode(',', $f)[0]) : (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/** 推送通知：支持飞书 / 钉钉 / 企业微信 / 通用 JSON，按域名自动选格式 */
function fb_notify(string $hook, string $text): bool
{
    $hook = trim($hook);
    if ($hook === '' || !preg_match('#^https://#i', $hook)) {
        return false;
    }
    if (str_contains($hook, 'feishu.cn') || str_contains($hook, 'larksuite.com')) {
        $payload = ['msg_type' => 'text', 'content' => ['text' => $text]];
    } elseif (str_contains($hook, 'dingtalk.com')) {
        $payload = ['msgtype' => 'text', 'text' => ['content' => $text]];
    } elseif (str_contains($hook, 'weixin.qq.com')) {
        $payload = ['msgtype' => 'text', 'text' => ['content' => $text]];
    } else {
        $payload = ['text' => $text, 'title' => '在下 · 新留言'];
    }
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'header'        => "Content-Type: application/json\r\n",
        'content'       => json_encode($payload, JSON_UNESCAPED_UNICODE),
        'timeout'       => 3,
        'ignore_errors' => true,
    ]]);
    $r = @file_get_contents($hook, false, $ctx);
    return $r !== false;
}
