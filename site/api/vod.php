<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌‌​‌‌​​‌‌​‌‌‌‌​‌‌​​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
/**
 * 在下 Zaixia · 在线影视聚合搜索 API
 * Holin 2026-12
 *
 * GET /api/vod.php?q=关键词&limit=30&src=all
 * 返回 {code,q,total,elapsed,sources[],items[]}
 *
 * 说明：
 *  1. 这里对接的是苹果CMS（MacCMS v10）点播采集接口，产出 m3u8 播放地址，
 *     与 search.php 的 BT 磁力是两条独立线路：磁力用于下载，m3u8 用于即点即看。
 *  2. 采集站对国内宽带大量超时、对香港机房正常，所以只在服务端并发拉取，
 *     客户端永远只访问本接口。
 *  3. 采集站返回的是「模糊命中」，搜「复仇者联盟」会带出同名无关条目，
 *     因此命中后仍要过一道本地相关性评分，分数为 0 的直接丢掉。
 *  4. 文件缓存 10 分钟，单 IP 滑动窗口限流，避免被上游当采集器封禁。
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const CACHE_DIR = __DIR__ . '/cache';
define('CACHE_VER', 'v' . (string)@filemtime(__FILE__));
const CACHE_TTL = 600;
const RATE_MAX  = 40;   // 每 IP 每分钟
const UA        = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

require_once __DIR__ . '/lib_store.php';

/**
 * 采集源：[名称, 接口地址, 权重]
 * 权重只用于同分排序，反映片库新旧与更新频率，不代表接口质量承诺。
 * 2026-12 香港机房实测定稿，45 个候选中 16 个可用，其余为域名失效、
 * Cloudflare 人机验证或提示「IP 未授权」。
 */
const SOURCES = [
    ['量子',   'https://cj.lziapi.com/api.php/provide/vod',        10],
    ['非凡',   'http://cj.ffzyapi.com/api.php/provide/vod',        10],
    ['暴风',   'https://bfzyapi.com/api.php/provide/vod',           9],
    ['豪华',   'https://hhzyapi.com/api.php/provide/vod',           9],
    ['金鹰',   'https://jyzyapi.com/api.php/provide/vod',           9],
    ['魔都',   'https://www.mdzyapi.com/api.php/provide/vod',       8],
    ['光速',   'https://api.guangsuapi.com/api.php/provide/vod',    8],
    ['红牛',   'https://www.hongniuzy2.com/api.php/provide/vod',    8],
    ['虎牙',   'https://www.huyaapi.com/api.php/provide/vod',       7],
    ['速播',   'https://subocaiji.com/api.php/provide/vod',         7],
    ['极速',   'https://jszyapi.com/api.php/provide/vod',           7],
    ['优酷',   'https://api.ukuapi.com/api.php/provide/vod',        6],
    ['如意',   'https://cj.rycjapi.com/api.php/provide/vod',        6],
    ['百度云', 'https://api.apibdzy.com/api.php/provide/vod',       5],
];
/*
 * 已剔除的两个源：
 *  · 最大（zuidapi）—— 搜索一律回体育赛程，影视片库基本为空，只占并发预算
 *  · 鲁班（lbapi9）—— 片库里混成人内容，实测「诺兰」首条即为色情片，直接拉黑不再接入
 */

/**
 * 内容兜底黑名单。删源解决不了全部问题，任何片库都可能夹带，命中即整条丢弃。
 * 分成两块：片名/简介里的成人词，以及采集站给这类内容打的分类标签。
 */
const BLOCK_PATTERN = '/下海捞金|约炮|裸聊|淫|嫖娼|自慰|做爱|口交|内射|中出|调教|无码|三级片|成人视频|呻吟|娇喘|情色/u';
const BLOCK_CLASS   = '/伦理|福利|写真|成人|三级|深夜/u';

function ensureDir(string $d): void {
    if (!is_dir($d)) @mkdir($d, 0755, true);
}

function cacheGet(string $key) {
    $f = CACHE_DIR . '/' . $key . '.json';
    if (!is_file($f) || (time() - (int)@filemtime($f)) > CACHE_TTL) return null;
    $s = @file_get_contents($f);
    if ($s === false || $s === '') return null;
    $d = json_decode($s, true);
    return is_array($d) ? $d : null;
}

function cachePut(string $key, array $val): void {
    ensureDir(CACHE_DIR);
    @file_put_contents(CACHE_DIR . '/' . $key . '.json', json_encode($val, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/** 单 IP 滑动窗口限流：窗口内请求数超过阈值直接返回 429 */
function rateLimited(): bool {
    ensureDir(CACHE_DIR);
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0';
    $ip = trim(explode(',', (string)$ip)[0]);
    $f  = CACHE_DIR . '/rl_vod_' . md5($ip);
    $now = time();
    $arr = [];
    if (is_file($f)) {
        $raw = @file_get_contents($f);
        if ($raw !== false) $arr = array_filter(array_map('intval', explode(',', $raw)));
    }
    $arr = array_values(array_filter($arr, function ($t) use ($now) { return $now - $t < 60; }));
    if (count($arr) >= RATE_MAX) return true;
    $arr[] = $now;
    @file_put_contents($f, implode(',', $arr), LOCK_EX);
    return false;
}

/**
 * 从苹果CMS 的播放串里挑一条真正能播的地址。
 *
 * 实测的真实结构（不是文档写的那种）：
 *   正片$https://play.hhuus.com/play/xboxAnYd$$$正片$https://play.hhuus.com/play/xboxAnYd/index.m3u8
 *   第01集$https://x/1.m3u8#第02集$https://x/2.m3u8
 * 也就是说：
 *   - $$$ 分隔的是「线路」，每条线路自带一串剧集；
 *   - 单个条目是「备注$地址」，备注在前面；
 *   - 每条线路的第一组经常是播放页（/play/xxx、/share/xxx），真正能播的地址在后面几组。
 *
 * 所以既不能按 $ 切（会把后面的线路连同备注一起粘上），也不能只取第一个地址。
 * 唯一稳的做法是直接扫裸地址：命中 $ 或 # 就断，只要带 .m3u8 后缀的那条。
 */
function m3u8Of(string $play): string {
    if ($play === '') return '';
    // 裸地址里不该出现 $ # 空格 引号 尖括号，也不该出现中文——用它们当终止符最稳
    $stop = '[^\s$#\'"<>' . "\x{4e00}-\x{9fa5}" . ']';
    if (preg_match_all('~https?://' . $stop . '+\.m3u8(?:\?' . $stop . '*)?~iu', $play, $m)) {
        return $m[0][0];
    }
    // 退而求其次：直链 mp4
    if (preg_match_all('~https?://' . $stop . '+\.mp4(?:\?' . $stop . '*)?~iu', $play, $m)) {
        return $m[0][0];
    }
    return '';
}

/**
 * 相关性评分：0 分视为不相关，整条丢弃。
 * 返回 [分数, 命中方式] 命中方式取值 title | credit（演员/导演）。
 *
 * 采集站的模糊匹配比 BT 索引站更脏，同一部片会被「狂飙之浴血玫瑰」这类蹭名短剧、
 * 「[电影解说]」这类二创、以及 TC 枪版一起吐出来。所以评分不能只看有没有命中，
 * 必须把「名字恰好就是这个词」的结果顶到最前，把蹭名和枪版压下去。
 *
 * 另一条路径：源站本身支持按人名检索 —— 搜「周星驰」它给的是周星驰参演的片，
 * 但片名里当然没有这三个字。所以片名不命中时再查演员表与导演，命中记 credit。
 */
function scoreVod(array $it, string $q): array {
    $title = trim(strip_tags((string)($it['vod_name'] ?? '')));
    $t = mb_strtolower(trim($q), 'UTF-8');
    if ($t === '') return [0, ''];

    // 中文按原文子串，英文忽略空格与标点后再比，避免 "Avengers Endgame" 与 "Avengers.Endgame" 漏配
    $nn = preg_replace('/[^a-z0-9\x{4e00}-\x{9fa5}]+/u', '', mb_strtolower($title, 'UTF-8'));
    $tt = preg_replace('/[^a-z0-9\x{4e00}-\x{9fa5}]+/u', '', $t);
    if ($tt === '') return [0, ''];

    $pos = mb_strpos($nn, $tt, 0, 'UTF-8');
    $via = 'title';

    if ($pos === false) {
        $credit = (string)($it['vod_actor'] ?? '') . '|' . (string)($it['vod_director'] ?? '');
        if ($credit === '|') return [0, ''];
        if (mb_stripos($credit, $t, 0, 'UTF-8') === false) return [0, ''];
        $s   = 45;
        $via = 'credit';
    } else {
        $s = 50;
        if ($nn === $tt) {
            $s += 70;                       // 名字就是这个片名本身，最高优先级
        } elseif ($pos === 0) {
            $s += 30;                       // 领衔
            $rest = mb_substr($nn, mb_strlen($tt, 'UTF-8'), null, 'UTF-8');
            // 「狂飙之浴血玫瑰」这种加个"之"再接一串的，多数是蹭名短剧，轻微压下去，
            // 但不能压太狠 —— 「哪吒之魔童闹海」是官方正片，压过头会误杀
            if (mb_strpos($rest, '之', 0, 'UTF-8') === 0) $s -= 12;
        } elseif ($pos <= 4) {
            $s += 10;
        }
        if (mb_strlen($tt, 'UTF-8') >= 4) $s += 5;   // 长词命中更可信
    }

    $remarks = (string)($it['vod_remarks'] ?? '');
    $class   = (string)($it['vod_class'] ?? $it['type_name'] ?? '');
    $blob    = $title . ' ' . $remarks . ' ' . $class;

    if (preg_match('/解说|解说版|深度解析/u', $blob))     $s -= 45;   // 二创不是正片
    if (preg_match('/预告|花絮|特辑/u', $blob))           $s -= 30;   // 预告片不是正片
    if (preg_match('/(^|[^a-z])(TC|TS|CAM|HDTS)([^a-z]|$)/iu', $remarks)) $s -= 18;  // 枪版
    if (preg_match('/枪版|抢先|盗摄/u', $blob))            $s -= 18;
    if (preg_match('/短剧/u', $class))                     $s -= 20;

    return [max(0, $s), $via];
}

$q     = trim((string)($_GET['q'] ?? ''));
$limit = (int)($_GET['limit'] ?? 30);
if ($limit < 1 || $limit > 60) $limit = 30;
$src   = trim((string)($_GET['src'] ?? 'all'));

if ($q === '') {
    http_response_code(400);
    echo json_encode(['code' => 400, 'msg' => '缺少 q 参数'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (mb_strlen($q, 'UTF-8') > 40) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'msg' => '关键词过长'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (rateLimited()) {
    http_response_code(429);
    echo json_encode(['code' => 429, 'msg' => '请求过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
    exit;
}

$ck = 'vod_' . md5(CACHE_VER . '|' . $src . '|' . $limit . '|' . $q);
$hit = cacheGet($ck);
if ($hit !== null) {
    $hit['cached'] = true;
    echo json_encode($hit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/*
 * 单飞：同一个词在同一时刻只允许一个请求真的去问上游，其余请求等它的结果。
 * 之前没有这一步，同一秒来 6 个相同请求就是 6 × 14 = 84 次上游请求，
 * PHP 进程池被占满后直接 502（这已经在线上打到过两次）。
 * 只等 3 秒：真等不到就自己去问，宁可多打一次上游，也不让用户干等。
 */
ensureDir(CACHE_DIR);
$lockFile = CACHE_DIR . '/' . $ck . '.lock';
$lock     = @fopen($lockFile, 'c');
$leader   = $lock ? @flock($lock, LOCK_EX | LOCK_NB) : false;

// 锁文件本身不能删（删了会和新来的请求抢同一个词），改为低频清扫：
// 超过 10 分钟的锁 + 早就过期的结果缓存一起清，避免缓存目录越堆越大（已堆到 297 个文件）
if ($leader && random_int(1, 50) === 1) {
    $cut = time() - 600;
    foreach ((array)@glob(CACHE_DIR . '/vod_*.lock') as $old) {
        if (@filemtime($old) < $cut) @unlink($old);
    }
    foreach ((array)@glob(CACHE_DIR . '/vod_*.json') as $old) {
        if (@filemtime($old) < $cut) @unlink($old);
    }
}
if ($lock && !$leader) {
    for ($i = 0; $i < 30; $i++) {
        usleep(100000);
        $hit = cacheGet($ck);
        if ($hit !== null) {
            $hit['cached'] = true;
            echo json_encode($hit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }
    // 等不到就抢锁自己算
    $leader = @flock($lock, LOCK_EX);
}

$t0 = microtime(true);
/** 整轮预算：翻页与首页共用，超了就不再发下一轮。宁可少拿几条，也不让用户等到超时 */
$deadline = $t0 + 9.0;

$meta    = [];
$targets = [];
foreach (SOURCES as $s) {
    [$name, $base, $weight] = $s;
    if ($src !== 'all' && $src !== $name) continue;
    $targets[$name] = $base;
    $meta[$name]    = $weight;
}

/**
 * 并发拉一批（源名 => 接口根），返回 源名 => [body, code, ms]。
 * 拆成"一轮一个请求"，是为了让第二轮能只挑真正需要的源，而不是一开始就双倍砸请求。
 */
function batch(array $targets, string $q, int $pg, float $deadline): array {
    if (!$targets) return [];
    $mh = curl_multi_init();
    $hs = [];
    foreach ($targets as $name => $base) {
        $sep = strpos($base, '?') !== false ? '&' : '?';
        $url = $base . $sep . 'ac=videolist&wd=' . rawurlencode($q) . '&pg=' . $pg;
        $ch  = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => 7,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => UA,
            CURLOPT_REFERER        => 'https://www.zaixia.org/',
            CURLOPT_HTTPHEADER     => ['Accept: application/json,*/*'],
        ]);
        curl_multi_add_handle($mh, $ch);
        $hs[$name] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 0.2);
    } while ($running && microtime(true) < $deadline);

    $out = [];
    foreach ($hs as $name => $ch) {
        $out[$name] = [
            'body' => (string)curl_multi_getcontent($ch),
            'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'ms'   => (int)(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000),
        ];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}

$items  = [];
$report = [];
$seen   = [];
$more   = [];

/**
 * 把一页响应吃进结果集。
 * 返回 [可用条数, 原始条数]：可用条数用于对外报告，原始条数用于判断这页是否抓满——
 * 抓满（>=20）说明后面还有，值得再发一次翻页请求；只回三五条就没必要。
 */
function absorb(string $name, int $weight, string $body, string $q, array &$items, array &$seen): array {
    if ($body === '') return [0, 0, false];
    $j = json_decode($body, true);
    if (!is_array($j) || !isset($j['list']) || !is_array($j['list'])) return [0, 0, false];

    $raw = count($j['list']);
    $n   = 0;
    foreach ($j['list'] as $it) {
        $rawName = (string)($it['vod_name'] ?? '');
        $title   = trim(strip_tags($rawName));
        if ($title === '') continue;
        // 内容兜底：片名、简介、演员表、分类标签任一命中黑名单就整条丢掉
        $blob0 = $title . ' ' . (string)($it['vod_blurb'] ?? '') . ' ' . (string)($it['vod_actor'] ?? '')
            . ' ' . (string)($it['vod_class'] ?? $it['type_name'] ?? '');
        if (preg_match(BLOCK_PATTERN, $blob0)) continue;
        if (preg_match(BLOCK_CLASS, (string)($it['vod_class'] ?? $it['type_name'] ?? ''))) continue;
        [$score, $via] = scoreVod($it, $q);
        if ($score <= 0) continue;

        $play = m3u8Of((string)($it['vod_play_url'] ?? ''));
        // 拿不到可播地址的条目直接丢：卡片能看见却点不动，比不给结果更伤
        if ($play === '') continue;
        $n++;

        // 同源同名只留一条（采集站经常重复推送同一部片的不同清晰度）
        $k = $name . '|' . mb_substr($title, 0, 20, 'UTF-8');
        if (isset($seen[$k])) continue;
        $seen[$k] = 1;

        $items[] = [
            'source'  => $name,
            'name'    => $title,
            'via'     => $via,
            'year'    => (string)($it['vod_year'] ?? ''),
            'area'    => (string)($it['vod_area'] ?? ''),
            'type'    => trim(strip_tags((string)($it['vod_class'] ?? $it['type_name'] ?? ''))),
            'remarks' => trim(strip_tags((string)($it['vod_remarks'] ?? ''))),
            'cover'   => (string)($it['vod_pic'] ?? ''),
            'play'    => $play,
            'actor'   => mb_substr(trim(strip_tags((string)($it['vod_actor'] ?? ''))), 0, 40, 'UTF-8'),
            'updated' => (string)($it['vod_time'] ?? ''),
            // 源内唯一键，仅用于片库去重，返回给客户端前会删掉
            '_vid'    => (string)($it['vod_id'] ?? ''),
            '_score'  => $score,
            '_weight' => $weight,
        ];
    }
    return [$n, $raw, true];
}

// 第一轮：每源第 1 页
$raws = [];
foreach (batch($targets, $q, 1, $deadline) as $name => $r) {
    [$n, $raw, $ok] = absorb($name, $meta[$name] ?? 0, $r['body'], $q, $items, $seen);
    // ok 表示「这个源可达且返回了正常片单」，不等于「命中了这部片」。
    // 两者混用会出现"搜演员时 12 个源被判成挂了"，用户会以为系统坏了。
    $report[$name] = ['name' => $name, 'ok' => $ok, 'ms' => $r['ms'], 'n' => $n, 'code' => $r['code']];
    $raws[$name]   = $raw;
}

// 第二轮：只在「总结果偏少」且「某些源首页抓满」时才翻页。
// 广词（搜「繁花」）首页就有两百多条，再翻页只是把同一部剧的不同清晰度堆上来，
// 用户并不会因此多看到一部片，却要白付一次延迟、还多占一份 PHP 进程。
if (count($items) < 40) {
    $more = [];
    foreach ($raws as $name => $raw) {
        if ($raw >= 20) $more[$name] = 1;
    }
    if ($more) {
        foreach (batch(array_intersect_key($targets, $more), $q, 2, $deadline) as $name => $r) {
            [$n2, , $ok2] = absorb($name, $meta[$name] ?? 0, $r['body'], $q, $items, $seen);
            if ($ok2) $report[$name]['ok'] = true;
            if ($n2 > 0) $report[$name]['n'] += $n2;
        }
    }
}

$report = array_values($report);

// ---------------------------------------------------------------- 站内片库
// 1) 沉淀：这一轮凡是「能解析出可播地址」的条目全部落库，不只是返回给用户的这 30 条。
//    搜索本身就是建库动作，用户搜得越多，库越厚。
$libSaved = 0;
try {
    $libSaved = libUpsert($items);
} catch (Throwable $e) {
    // 片库坏了不能让搜索跟着挂，静默降级
}

// 2) 兜底：在线结果偏少时，用库里的历史命中补齐。
//    价值场景是「某个源此刻不可达，但它以前抓到过的片还在库里」——
//    没有这一步，源一抖动，用户看到的就是「这部片不存在」。
$libAdded = 0;
$before   = count($items);
if ($before < 40) {
    $need = 40 - $before;
    try {
        foreach (libSearch($q, min(60, $need + 20)) as $li) {
            $k = $li['source'] . '|' . mb_substr($li['name'], 0, 20, 'UTF-8');
            if (isset($seen[$k])) continue;
            $pk = 'play|' . $li['play'];
            if (isset($seen[$pk])) continue;
            $seen[$k]    = 1;
            $seen[$pk]   = 1;
            // 库里的地址可能已经过期，排序压在在线结果之后，但不至于完全不给人看
            $li['_score']  = 20;
            $li['_weight'] = 0;
            $items[]       = $li;
            $libAdded++;
            if ($libAdded >= $need) break;
        }
    } catch (Throwable $e) {
    }
}

try {
    libLogQuery($q, $libSaved, count($items), $libAdded);
} catch (Throwable $e) {
}

// 排序：有播放地址的优先 → 相关性高优先 → 片库权重高优先 → 年份新优先
usort($items, function ($a, $b) {
    $pa = $a['play'] !== '' ? 1 : 0;
    $pb = $b['play'] !== '' ? 1 : 0;
    if ($pa !== $pb) return $pb <=> $pa;
    if ($a['_score'] !== $b['_score']) return $b['_score'] <=> $a['_score'];
    if ($a['_weight'] !== $b['_weight']) return $b['_weight'] <=> $a['_weight'];
    return (int)($b['year'] ?: 0) <=> (int)($a['year'] ?: 0);
});

$total = count($items);
$items = array_slice($items, 0, $limit);
foreach ($items as &$it) { unset($it['_score'], $it['_weight'], $it['_vid']); }
unset($it);

$out = [
    'code'    => 0,
    'q'       => $q,
    'total'   => $total,
    'shown'   => count($items),
    'elapsed' => round(microtime(true) - $t0, 2),
    'sources' => $report,
    // saved=本次沉进片库的条数，added=本次由片库兜底补进来的条数
    'lib'     => ['saved' => $libSaved, 'added' => $libAdded],
    'items'   => $items,
];
cachePut($ck, $out);
if ($lock) {
    if ($leader) @flock($lock, LOCK_UN);
    @fclose($lock);
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
