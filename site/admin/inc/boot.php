<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​​​‌​​‌‌​‌‌‌‌​‌‌​‌‌‌‌​‌‌‌​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 内容管理内核
 * 作者：Holin
 *
 * 服务器实测约束：
 *  - open_basedir 锁在站点根 + /tmp，数据只能落在站点根内
 *  - exec / shell_exec / system 全被 disable_functions 禁用，没有 Composer
 *
 * 存储选型说明（重要）：
 *  不用 SQLite，改用「PHP 文件 + gzcompress + base64」。
 *  原因：open_basedir 内无法阻止 .db / .sqlite 被公网直接下载，
 *  而 .php 后缀会被 PHP-FPM 执行，首行 exit 直接切断输出，
 *  即使被猜到路径也拿不到任何字节。几十篇文章的量级，文件存储完全够用。
 */

const CMS_VER   = '1.1.0';
const SITE_URL  = 'https://www.zaixia.org';
const DATA_DIR  = __DIR__ . '/data';
const STORE     = DATA_DIR . '/store.php';
const SITE_ROOT = __DIR__ . '/../../';

date_default_timezone_set('Asia/Shanghai');
mb_internal_encoding('UTF-8');

/* ================= 存储层 ================= */

function store_blank(): array
{
    return [
        'posts'    => [],
        'settings' => [],
        'users'    => [],
        'logins'   => [],
        'seq'      => 1,
        'links'    => [],
        'link_seq' => 1,
    ];
}

function store_load(): array
{
    if (!is_file(STORE)) {
        return store_blank();
    }
    $raw = @file_get_contents(STORE);
    if (!is_string($raw) || $raw === '') {
        return store_blank();
    }
    $p = strpos($raw, '?>');
    if ($p === false) {
        return store_blank();
    }
    $b64 = trim(substr($raw, $p + 2));
    $bin = base64_decode($b64, true);
    if ($bin === false) {
        return store_blank();
    }
    $bin = @gzuncompress($bin);
    if ($bin === false) {
        return store_blank();
    }
    $d = @unserialize($bin, ['allowed_classes' => false]);
    if (!is_array($d)) {
        return store_blank();
    }
    return array_merge(store_blank(), $d);
}

function store_save(array $d): bool
{
    if (!is_dir(DATA_DIR)) {
        @mkdir(DATA_DIR, 0755, true);
    }
    $bin = gzcompress(serialize($d), 6);
    $out = "<?php exit; ?>\n" . base64_encode((string)$bin);
    return @file_put_contents(STORE, $out, LOCK_EX) !== false;
}

/** 首次初始化凭据文件：`<?php exit; ?>` 守卫，直接访问返回空，不可下载 */
const INIT_PASS = DATA_DIR . '/init_pass.php';

/**
 * 首次建号用的随机口令。为什么不写死在源码里：
 * 源码一旦外泄（备份、误传、版本库），硬编码口令就等于把后台钥匙一起送人；
 * 随机生成 + 落地到受保护文件，至少泄露面只剩服务器文件系统。
 * 只允许字母数字，避免口令里的符号在复制粘贴、命令行里被转义搞丢。
 */
function init_pass_make(): string
{
    $abc = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $pw  = 'Zx-';
    for ($i = 0; $i < 14; $i++) {
        $pw .= $abc[random_int(0, strlen($abc) - 1)];
    }
    return $pw;
}

function init_pass_write(string $plain): void
{
    if (!is_dir(DATA_DIR)) {
        @mkdir(DATA_DIR, 0755, true);
    }
    @file_put_contents(INIT_PASS, "<?php exit; ?>\n" . $plain . "\n", LOCK_EX);
    @chmod(INIT_PASS, 0600);
}

/** 读取初始口令（仅用于站长在服务器上找回，或部署时读取） */
function init_pass_read(): string
{
    if (!is_file(INIT_PASS)) {
        return '';
    }
    $raw = (string)@file_get_contents(INIT_PASS);
    $pos = strpos($raw, '?>');
    if ($pos === false) {
        return '';
    }
    return trim((string)substr($raw, $pos + 2));
}

/** 后台改过密码后，初始口令文件没有存在意义，删掉减少泄露面 */
function init_pass_drop(): void
{
    if (is_file(INIT_PASS)) {
        @unlink(INIT_PASS);
    }
}

/** 全局数据；首次访问自动建管理员与默认设置 */
function &S(): array
{
    static $d = null;
    if ($d === null) {
        $d = store_load();
        $dirty = false;
        if (empty($d['users'])) {
            $pw = init_pass_make();
            init_pass_write($pw);
            $d['users'] = [1 => [
                'id'   => 1,
                'user' => 'admin',
                'pass' => password_hash($pw, PASSWORD_DEFAULT),
                'last' => '',
            ]];
            $dirty = true;
        }
        $defaults = [
            'site_name'  => '在下 Zaixia',
            'site_desc'  => 'Windows 多协议下载器',
            'blog_title' => '帮助中心',
            'blog_desc'  => '在下 Zaixia 的使用方法、故障排查与版本说明。按问题查，不按目录翻。',
            'author'     => 'Holin',
            'per_page'   => '20',
        ];
        foreach ($defaults as $k => $v) {
            if (!isset($d['settings'][$k])) {
                $d['settings'][$k] = $v;
                $dirty = true;
            }
        }
        if ($dirty) {
            store_save($d);
        }
    }
    return $d;
}

function S_save(): bool
{
    return store_save(S());
}

/* ================= 工具 ================= */

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function slug_ok(string $s): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9\-]{1,60}$/', $s);
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 302);
    exit;
}

/* ================= 设置 ================= */

function setting(string $k, string $d = ''): string
{
    $s = S();
    return isset($s['settings'][$k]) ? (string)$s['settings'][$k] : $d;
}

function set_setting(string $k, string $v): void
{
    $s = &S();
    $s['settings'][$k] = $v;
    S_save();
}

/* ================= 会话与鉴权 ================= */

function boot_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/admin/',
        'httponly' => true,
        'secure'   => true,
        'samesite' => 'Lax',
    ]);
    session_name('ZXCMS');
    session_start();
}

function csrf_token(): string
{
    boot_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_check(): void
{
    boot_session();
    $t = $_POST['_t'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!$t || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], (string)$t)) {
        http_response_code(400);
        exit('CSRF 校验失败，请刷新页面重试');
    }
}

function logged_in(): bool
{
    boot_session();
    return !empty($_SESSION['uid']);
}

function require_login(): void
{
    if (!logged_in()) {
        redirect('/admin/index.php?p=login');
    }
}

function client_ip(): string
{
    $f = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    $ip = $f !== '' ? trim(explode(',', $f)[0]) : (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function user_by_name(string $name): ?array
{
    $s = S();
    foreach ($s['users'] as $u) {
        if (($u['user'] ?? '') === $name) {
            return $u;
        }
    }
    return null;
}

function user_by_id(int $id): ?array
{
    $s = S();
    return $s['users'][$id] ?? null;
}

function user_touch(int $id): void
{
    $s = &S();
    if (isset($s['users'][$id])) {
        $s['users'][$id]['last'] = now();
        S_save();
    }
}

function user_set_pass(int $id, string $plain): void
{
    $s = &S();
    if (isset($s['users'][$id])) {
        $s['users'][$id]['pass'] = password_hash($plain, PASSWORD_DEFAULT);
        S_save();
    }
}

/** 登录节流：同 IP 连续 5 次失败锁 10 分钟 */
function login_locked(): int
{
    $s = S();
    $r = $s['logins'][client_ip()] ?? null;
    if (!$r || (int)($r['fails'] ?? 0) < 5) {
        return 0;
    }
    $until = strtotime((string)($r['until'] ?? '')) ?: 0;
    return max(0, $until - time());
}

function login_fail(): void
{
    $s = &S();
    $ip = client_ip();
    $f = (int)($s['logins'][$ip]['fails'] ?? 0) + 1;
    $s['logins'][$ip] = [
        'fails' => $f,
        'until' => $f >= 5 ? date('Y-m-d H:i:s', time() + 600) : '',
    ];
    S_save();
}

function login_clear(): void
{
    $s = &S();
    unset($s['logins'][client_ip()]);
    S_save();
}

/* ================= 文章 ================= */

function post_get(int $id): ?array
{
    $s = S();
    return $s['posts'][$id] ?? null;
}

function post_by_slug(string $slug): ?array
{
    $s = S();
    foreach ($s['posts'] as $p) {
        if (($p['slug'] ?? '') === $slug) {
            return $p;
        }
    }
    return null;
}

/** 按发布时间倒序；$status 为空则全部 */
function posts_all(string $status = ''): array
{
    $s = S();
    $out = [];
    foreach ($s['posts'] as $p) {
        if ($status !== '' && ($p['status'] ?? '') !== $status) {
            continue;
        }
        $out[] = $p;
    }
    usort($out, function ($a, $b) {
        $ka = $a['published'] ?: ($a['created'] ?: '');
        $kb = $b['published'] ?: ($b['created'] ?: '');
        return strcmp((string)$kb, (string)$ka);
    });
    return $out;
}

function slug_unique(string $slug, int $except = 0): bool
{
    $p = post_by_slug($slug);
    return !$p || (int)$p['id'] === $except;
}

/** 写入：id>0 更新，否则新建，返回 id */
function post_save(array $f): int
{
    $s = &S();
    $id = (int)($f['id'] ?? 0);
    if ($id > 0 && isset($s['posts'][$id])) {
        $old = $s['posts'][$id];
        $f['id'] = $id;
        $f['created'] = $old['created'] ?? now();
        // 从草稿首次转为发布时记录发布时间
        if (($f['status'] ?? '') === 'published' && ($old['status'] ?? '') !== 'published') {
            $f['published'] = now();
        } else {
            $f['published'] = $old['published'] ?? '';
        }
        $s['posts'][$id] = $f;
        S_save();
        return $id;
    }
    $id = (int)($s['seq'] ?? 1);
    if ($id < 1) {
        $id = 1;
    }
    $s['seq'] = $id + 1;
    $f['id'] = $id;
    $f['created'] = now();
    $f['published'] = ($f['status'] ?? '') === 'published' ? now() : '';
    $s['posts'][$id] = $f;
    S_save();
    return $id;
}

function post_delete(int $id): void
{
    $s = &S();
    unset($s['posts'][$id]);
    S_save();
}

function excerpt_of(array $p, int $len = 110): string
{
    $t = trim((string)($p['excerpt'] ?? ''));
    if ($t === '') {
        $t = strip_tags((string)($p['content'] ?? ''));
        $t = preg_replace('/^#{1,6}\s*/mu', '', $t) ?? $t;
        $t = preg_replace('/[>*`\[\]\(\)\|]/u', '', $t) ?? $t;
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
        $t = trim($t);
    }
    return mb_strlen($t) > $len ? mb_substr($t, 0, $len) . '…' : $t;
}

function post_url(array $p): string
{
    return SITE_URL . '/blog/' . $p['slug'] . '/';
}

/* ================= 友情链接 ================= */
/**
 * 友链只在首页页脚输出，且为服务端静态渲染：
 *  - 内页不放，避免每页重复模板稀释站内链接权重
 *  - 不用 JS 注入，蜘蛛能直接读到 <a>，交换才有意义
 */

function links_all(): array
{
    $s = S();
    $out = [];
    foreach ((array)($s['links'] ?? []) as $l) {
        $out[] = $l;
    }
    usort($out, static function (array $a, array $b): int {
        $d = (int)($a['sort'] ?? 100) <=> (int)($b['sort'] ?? 100);
        return $d !== 0 ? $d : ((int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0));
    });
    return $out;
}

/** 只返回开启中的，前台用 */
function links_on(): array
{
    return array_values(array_filter(links_all(), static fn(array $l): bool => (int)($l['on'] ?? 1) === 1));
}

function link_get(int $id): ?array
{
    $s = S();
    return $s['links'][$id] ?? null;
}

/** id>0 更新，否则新建，返回 id */
function link_save(array $f): int
{
    $s = &S();
    $id = (int)($f['id'] ?? 0);
    $url = trim((string)($f['url'] ?? ''));
    // 只接受 http/https，挡掉 javascript: 之类的注入
    if ($url !== '' && !preg_match('#^https?://#i', $url)) {
        $url = 'https://' . ltrim($url, '/');
    }
    $clean = [
        'name' => trim((string)($f['name'] ?? '')),
        'url'  => $url,
        'desc' => trim((string)($f['desc'] ?? '')),
        'sort' => (int)($f['sort'] ?? 100),
        'on'   => !empty($f['on']) ? 1 : 0,
    ];
    if ($id > 0 && isset($s['links'][$id])) {
        $clean['id'] = $id;
        $clean['created'] = $s['links'][$id]['created'] ?? now();
        $s['links'][$id] = $clean;
    } else {
        $id = (int)($s['link_seq'] ?? 1);
        if ($id < 1) {
            $id = 1;
        }
        $s['link_seq'] = $id + 1;
        $clean['id'] = $id;
        $clean['created'] = now();
        $s['links'][$id] = $clean;
    }
    S_save();
    return $id;
}

function link_delete(int $id): void
{
    $s = &S();
    unset($s['links'][$id]);
    S_save();
}

function link_toggle(int $id): void
{
    $s = &S();
    if (isset($s['links'][$id])) {
        $s['links'][$id]['on'] = (int)($s['links'][$id]['on'] ?? 1) === 1 ? 0 : 1;
        S_save();
    }
}

/** 首页页脚片段 */
function links_block_html(): string
{
    $ls = links_on();
    if (!$ls) {
        return '';
    }
    $h = '<div class="wrap friends">' . "\n";
    $h .= '  <span class="friends-t">友情链接</span>' . "\n";
    foreach ($ls as $l) {
        $url = (string)($l['url'] ?? '');
        $name = trim((string)($l['name'] ?? ''));
        if ($url === '' || $name === '') {
            continue;
        }
        $desc = trim((string)($l['desc'] ?? ''));
        $title = $desc !== '' ? ' title="' . h($desc) . '"' : '';
        $h .= '  <a href="' . h($url) . '" target="_blank" rel="external noopener"' . $title . '>' . h($name) . '</a>' . "\n";
    }
    $h .= '</div>' . "\n";
    return $h;
}

/** 把片段写回首页静态文件，标记区之外一个字节都不动 */
function links_apply_index(): bool
{
    $file = SITE_ROOT . 'index.html';
    if (!is_file($file)) {
        return false;
    }
    $html = @file_get_contents($file);
    if (!is_string($html) || $html === '') {
        return false;
    }
    $begin = '<!--LINKS:BEGIN-->';
    $end = '<!--LINKS:END-->';
    $b = strpos($html, $begin);
    $e = strpos($html, $end);
    if ($b === false || $e === false || $e < $b) {
        return false;
    }
    $block = links_block_html();
    $mid = $block === '' ? "\n  " : "\n" . $block . '  ';
    $new = substr($html, 0, $b + strlen($begin)) . $mid . substr($html, $e);
    return @file_put_contents($file, $new, LOCK_EX) !== false;
}

/* ================= 蜜罐日志 ================= */
/**
 * 假后台 /admin/ 把每次登录尝试写进 data/hits.php（首行 exit，公网拿不到内容）。
 * 这里读回来给后台看，判断是自动扫描还是有人在手试。
 */
const HITS_FILE = DATA_DIR . '/hits.php';

/** @return array<int,array> 最新的在前 */
function hits_read(int $limit = 20): array
{
    if (!is_file(HITS_FILE)) {
        return [];
    }
    $raw = @file_get_contents(HITS_FILE);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $p = strpos($raw, '?>');
    $body = $p === false ? '' : trim(substr($raw, $p + 2));
    if ($body === '') {
        return [];
    }
    $out = [];
    foreach (explode("\n", $body) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $j = json_decode($line, true);
        if (is_array($j)) {
            $out[] = $j;
        }
    }
    return array_slice(array_reverse($out), 0, $limit);
}

function hits_count(): int
{
    if (!is_file(HITS_FILE)) {
        return 0;
    }
    $raw = @file_get_contents(HITS_FILE);
    if (!is_string($raw)) {
        return 0;
    }
    $p = strpos($raw, '?>');
    $body = $p === false ? '' : trim(substr($raw, $p + 2));
    if ($body === '') {
        return 0;
    }
    return count(array_filter(explode("\n", $body), static fn($l) => trim($l) !== ''));
}

function hits_clear(): void
{
    @file_put_contents(HITS_FILE, "<?php exit; ?>\n");
}

