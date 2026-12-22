<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌‌​‌​​​‌‌‌​‌‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​​​‌‌‌​​‌‌​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 搜索热词（客户端接口）
 * 作者：Holin
 *
 * GET /api/hotwords.php?n=10
 * 返回：{"ok":1,"u":时间戳,"src":{"weibo":12,"baidu":8,"douban":6},"words":["..."]}
 *
 * 为什么要有：搜索框下面那排推荐词原来是写死的（流浪地球、三体…），
 * 上线两周就变成"过气片单"，用户看不出这个产品还活着。这里抓公开热搜榜，
 * 只留像"作品名"的词（影视/剧/综艺/游戏/软件），把社会新闻过滤掉——
 * BT 检索用"警方通报"这种词一条种子都没有，纯属浪费点击。
 *
 * 数据源全部是公开榜单接口，任一失败不影响其它源；全挂就用内置兜底词表，
 * 保证客户端永远有词可点。缓存 30 分钟，热搜不需要秒级。
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=600');
header('X-Robots-Tag: noindex');

$n = (int)($_GET['n'] ?? 10);
if ($n < 4) { $n = 4; }
if ($n > 20) { $n = 20; }

$cacheDir = __DIR__ . '/cache';
if (!is_dir($cacheDir)) { @mkdir($cacheDir, 0o755, true); }
$cacheFile = $cacheDir . '/hotwords.json';
$TTL = 600;

// 手动刷新：/api/hotwords.php?reset=1&k=口令 —— 热搜榜换榜了想立刻生效，不必等 TTL
if (($_GET['reset'] ?? '') === '1' && ($_GET['k'] ?? '') === 'zxpan2026m4') {
    @unlink($cacheFile);
}

// 兜底：热搜全抓不到时，至少给一排"现在确实有种子"的作品
$FALLBACK = ['流浪地球', '三体', '狂飙', '繁花', '奥本海默', '沙丘', '黑神话悟空', 'Adobe Photoshop'];

// 明显不是作品名的新闻/情绪词，命中就丢
$DROP = ['警方', '通报', '回应', '官方', '声明', '调查', '起诉', '判刑', '拘留', '事故',
         '死亡', '受伤', '疫情', '地震', '台风', '暴雨', '油价', '房价', '股市', '基金',
         '高考', '考研', '招聘', '裁员', '工资', '社保', '公积金', '医保', '养老',
         '点赞', '评论', '转发', '热搜', '第一', '网友', '专家', '辟谣', '道歉', '致歉',
         '政策', '会议', '主席', '总理', '书记', '市长', '县长', '省长', '部长', '人大', '政协'];

function hot_http(string $url, int $timeout = 8, string $referer = 'https://weibo.com/'): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_ENCODING       => '',
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER     => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0 Safari/537.36',
            'Accept: application/json,text/plain,*/*',
            'Referer: ' . $referer,
        ],
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    return is_string($body) ? $body : '';
}

/** 微博热搜：JSON 接口，字段 realtime[].word */
function hot_weibo(): array
{
    $raw = hot_http('https://weibo.com/ajax/side/hotSearch');
    $j = json_decode($raw, true);
    $out = [];
    foreach (($j['data']['realtime'] ?? []) as $r) {
        $w = trim((string)($r['word'] ?? ''));
        if ($w !== '') { $out[] = $w; }
    }
    return $out;
}

/** 百度热搜：board 接口，结构是 cards[].content[].content[].word，层级会变，直接递归捞 word */
function hot_baidu(): array
{
    $raw = hot_http('https://top.baidu.com/api/board?platform=wise&tab=realtime');
    $j = json_decode($raw, true);
    $out = [];
    $walk = function ($node) use (&$walk, &$out) {
        if (!is_array($node)) { return; }
        if (isset($node['word']) && is_string($node['word'])) { $out[] = $node['word']; }
        elseif (isset($node['query']) && is_string($node['query'])) { $out[] = $node['query']; }
        foreach ($node as $v) {
            if (is_array($v)) { $walk($v); }
        }
    };
    $walk($j['data']['cards'] ?? []);
    return array_values(array_unique($out));
}

/**
 * B 站热搜：全网"现在在聊什么"的代表，字段 data.trending.list[].keyword。
 * 抖音热榜要签名、头条要 cookie，B 站这个接口最稳，且影视剧/游戏占比高，
 * 天然比社会新闻更适合做检索词。
 */
function hot_bili(): array
{
    $raw = hot_http('https://api.bilibili.com/x/web-interface/search/square?limit=30', 8, 'https://www.bilibili.com/');
    $j = json_decode($raw, true);
    $out = [];
    foreach (($j['data']['trending']['list'] ?? []) as $r) {
        $w = trim((string)($r['keyword'] ?? ($r['show_name'] ?? '')));
        if ($w !== '') { $out[] = $w; }
    }
    return $out;
}

/**
 * 知乎热榜。
 * 踩过的坑：www.zhihu.com/api/v3/feed/topstory/hot-lists 返回 401「身份未经过验证」，
 * /billboard 页面返回 403 反爬壳。真正不带登录态还能拿到全量榜单的是
 * api.zhihu.com/topstory/hot-list，结构 data[].target.title，一次 50 条。
 */
function hot_zhihu(): array{
    $out = [];
    $raw = hot_http('https://api.zhihu.com/topstory/hot-list?limit=50', 10, 'https://www.zhihu.com/');
    $j = json_decode($raw, true);
    foreach (($j['data'] ?? []) as $r) {
        $w = trim((string)($r['target']['title'] ?? ''));
        if ($w !== '') { $out[] = $w; }
    }
    return array_values(array_unique($out));
}

/** 豆瓣热映/热剧：类型化榜单，天然都是作品名 */
function hot_douban(): array{
    $out = [];
    $raw = hot_http('https://movie.douban.com/j/search_subjects?type=movie&tag=%E7%83%AD%E9%97%A8&page_limit=20&page_start=0');
    $j = json_decode($raw, true);
    foreach (($j['subjects'] ?? []) as $r) {
        $w = trim((string)($r['title'] ?? ''));
        if ($w !== '') { $out[] = $w; }
    }
    if (count($out) < 5) {
        $raw = hot_http('https://movie.douban.com/j/search_subjects?type=tv&tag=%E7%83%AD%E9%97%A8&page_limit=20&page_start=0');
        $j = json_decode($raw, true);
        foreach (($j['subjects'] ?? []) as $r) {
            $w = trim((string)($r['title'] ?? ''));
            if ($w !== '') { $out[] = $w; }
        }
    }
    return $out;
}

function hot_clean(string $w, array $drop): string{
    // 热搜常带 #话题# 和 【】 包裹，去掉再判断
    $w = str_replace(['#', '【', '】', '[', ']'], '', $w);
    $w = trim(preg_replace('/\s+/u', ' ', $w));
    if ($w === '' || mb_strlen($w, 'UTF-8') < 2 || mb_strlen($w, 'UTF-8') > 14) { return ''; }
    // 微博热搜的长句话题（"情深深雨濛濛本世纪最伟大的改编"）不是作品名，
    // 带冒号又超过 10 字的多半是新闻标题，也一并丢掉
    if (mb_strpos($w, '：') !== false && mb_strlen($w, 'UTF-8') > 8) { return ''; }
    foreach ($drop as $d) {
        if (mb_strpos($w, $d) !== false) { return ''; }
    }
    // 纯数字、纯标点、纯日期型的词没有检索价值
    if (preg_match('/^[\d\s\.\-:\/年月日号%]+$/u', $w)) { return ''; }
    return $w;
}

$payload = null;
if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < $TTL) {
    $raw = (string)@file_get_contents($cacheFile);
    if ($raw !== '') {
        $tmp = json_decode($raw, true);
        if (is_array($tmp) && !empty($tmp['words'])) { $payload = $tmp; }
    }
}

if ($payload === null) {
    $src = ['weibo' => [], 'baidu' => [], 'douban' => [], 'bili' => [], 'zhihu' => []];
    try { $src['weibo'] = hot_weibo(); } catch (Throwable $e) { }
    try { $src['douban'] = hot_douban(); } catch (Throwable $e) { }
    try { $src['bili'] = hot_bili(); } catch (Throwable $e) { }
    try { $src['baidu'] = hot_baidu(); } catch (Throwable $e) { }
    try { $src['zhihu'] = hot_zhihu(); } catch (Throwable $e) { }

    // 配额分配而不是简单拼接。取舍依据是"点了能不能搜到东西"：
    // 豆瓣热映/热剧 7 个（都是作品名，命中率最高），B 站热搜 2 个（全网当下在聊什么），
    // 微博热搜 2 个（社会新闻多，只取带内容词的），百度热搜实测政策/民生标题最多，
    // 不参与选词，只留计数观察。合计 11 个，剩下的空位由兜底词补。
    $quota = ['douban' => 7, 'bili' => 2, 'weibo' => 2, 'baidu' => 0];
    $MEDIA = '/(剧|电影|综艺|纪录片|动画|动漫|游戏|番|大结局|开播|首播|定档|预告|上映|主演|导演|DLC|第二季|第三季)/u';
    // B 站热搜多是"复联6泄露的剧情可信吗"这种讨论句，标题党一多推荐区就没法点。
    // 只收像作品/节目的短词，问句、爆料、八卦一律丢。
    $BILI_BAD = '/(吗|呢|？|\?|泄露|曝光|流出|塌房|回应|实锤|辟谣|盘点|解说|测评|对比)/u';
    $words = [];
    foreach ($quota as $k => $limit) {
        if ($limit <= 0) { continue; }
        $took = 0;
        foreach ($src[$k] as $w) {
            if ($took >= $limit) { break; }
            $c = hot_clean((string)$w, $DROP);
            if ($c === '' || in_array($c, $words, true)) { continue; }
            if ($k !== 'douban' && !preg_match($MEDIA, $c)) { continue; }
            if ($k === 'bili' && (preg_match($BILI_BAD, $c) || mb_strlen($c, 'UTF-8') > 12)) { continue; }
            $words[] = $c;
            $took++;
        }
    }
    foreach ($FALLBACK as $w) {
        if (count($words) >= 12) { break; }
        if (!in_array($w, $words, true)) { $words[] = $w; }
    }
    if (count($words) < 4) { $words = $FALLBACK; }

    $payload = [
        'ok'    => 1,
        'u'     => time(),
        'src'   => ['weibo' => count($src['weibo']), 'baidu' => count($src['baidu']), 'douban' => count($src['douban']), 'bili' => count($src['bili']), 'zhihu' => count($src['zhihu'])],
        'words' => array_slice($words, 0, 20),
        // 原始榜单留档：后台数据大屏的「实时热词榜」直接读这里，
        // 和客户端推荐词共用同一次抓取、同一份缓存，避免两边各抓一遍把源站打烦
        'lists' => [
            'weibo' => array_slice($src['weibo'], 0, 20),
            'baidu' => array_slice($src['baidu'], 0, 20),
            'zhihu' => array_slice($src['zhihu'], 0, 20),
            'douban' => array_slice($src['douban'], 0, 20),
            'bili'  => array_slice($src['bili'], 0, 20),
        ],
    ];
    @file_put_contents(
        $cacheFile,
        (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
}

// ?raw=1 给后台大屏用：返回各源原始榜单，不做作品词过滤，也不裁剪条数
if (($_GET['raw'] ?? '') === '1') {
    echo json_encode([
        'ok'    => 1,
        'u'     => $payload['u'],
        'age'   => max(0, time() - (int)$payload['u']),
        'src'   => $payload['src'],
        'lists' => $payload['lists'] ?? [],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$out = $payload;
$out['n'] = min($n, count($payload['words']));
$out['words'] = array_slice($payload['words'], 0, $n);
unset($out['lists']);  // 客户端只要词，别让响应体白胖三倍
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
