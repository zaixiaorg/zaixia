<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌​‌​​​​‌‌​‌‌‌‌​‌‌‌​‌​​​‌‌‌​‌‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​​​‌‌‌​​‌‌​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 搜索框热词（客户端接口）
 * 作者：Holin
 *
 * GET /api/hotwords.php?n=10
 * 返回：{"ok":1,"u":时间戳,"src":{"site":12},"words":["..."]}
 *
 * 口径换过一次，原因写在代码里：
 *  v1 抓的是微博/百度/知乎的公开榜单，再过滤成"像作品名"的词。跑下来发现这批词和
 *  下载这个动作关系很弱——外面在聊"某某回应"，用户点进来照样搜不到种子，白点一次。
 *  真正有参考价值的是自家搜索框里用户打进去的字，那就是"想要什么"的原话。
 *  所以 v2 直接读埋点表 ev 里 t='search' 的记录，按近 7 天出现次数排序。
 *
 * 冷启动（还没攒够词）时用内置兜底词补到 8 个，保证搜索框下面不空。
 * 缓存 10 分钟，与后台数据大屏同一口径。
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

// 手动刷新：/api/hotwords.php?reset=1&k=口令
if (($_GET['reset'] ?? '') === '1' && ($_GET['k'] ?? '') === 'zxpan2026m4') {
    @unlink($cacheFile);
}

// 兜底：一个搜索词都没有时，至少给一排"现在确实有种子"的作品
$FALLBACK = ['流浪地球', '三体', '狂飙', '繁花', '奥本海默', '沙丘', '黑神话悟空', 'Adobe Photoshop'];

// 明显不是作品名/软件名的新闻情绪词，命中就丢
$DROP = ['警方', '通报', '回应', '官方', '声明', '调查', '起诉', '判刑', '拘留', '事故',
         '死亡', '受伤', '疫情', '地震', '台风', '暴雨', '油价', '房价', '股市', '基金',
         '高考', '考研', '招聘', '裁员', '工资', '社保', '公积金', '医保', '养老',
         '点赞', '评论', '转发', '热搜', '第一', '网友', '专家', '辟谣', '道歉', '致歉',
         '政策', '会议', '主席', '总理', '书记', '市长', '县长', '省长', '部长', '人大', '政协'];

// 敏感词清单与后台大屏共用同一份，避免两边各维护一套
$BADW = __DIR__ . '/word_blacklist.php';
if (is_file($BADW)) {
    $more = @include $BADW;
    if (is_array($more)) { $DROP = array_merge($DROP, $more); }
}

function hot_clean(string $w, array $drop): string
{
    $w = str_replace(['#', '【', '】', '[', ']'], '', $w);
    $w = trim((string)preg_replace('/\s+/u', ' ', $w));
    if ($w === '' || mb_strlen($w, 'UTF-8') < 2 || mb_strlen($w, 'UTF-8') > 18) { return ''; }
    // 带冒号的长句多半是新闻标题，不是用户在搜的东西
    if (mb_strpos($w, '：') !== false && mb_strlen($w, 'UTF-8') > 8) { return ''; }
    foreach ($drop as $d) {
        if (mb_strpos($w, $d) !== false) { return ''; }
    }
    // 纯数字、纯标点、纯日期型没有检索价值
    if (preg_match('/^[\d\s\.\-:\/年月日号%]+$/u', $w)) { return ''; }
    // "aaaa""abab" 这类重复敲键盘的输入
    if (preg_match('/^(.{1,4})\1+$/u', $w)) { return ''; }
    // 带尖括号/引号/与或符的词要么是测试上报，要么是注入试探，一律不进榜
    if (preg_match('/[<>{}"\'`&|]/u', $w) || mb_strpos($w, '\\') !== false) { return ''; }
    // emoji 和装饰符号不进榜：不好排版，而且多半是随手敲的
    if (preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $w)) { return ''; }
    // 同一个字符蹦 4 次以上（zzzz、1111）是测试上报或手滑，不是真在搜东西
    if (preg_match('/(.)\\1{2,}/u', $w)) { return ''; }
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
    $words = [];
    $top = [];
    $seen = [];

    $store = __DIR__ . '/app_store.php';
    if (is_file($store)) {
        try {
            require_once $store;
            if (function_exists('appOpen')) {
                $pdo = appOpen();
                if ($pdo) {
                    // ev 表上有 (t, ts) 联合索引，7 天窗口的聚合走索引，不会拖慢接口
                    $st = $pdo->prepare("SELECT a AS w, COUNT(*) AS n FROM ev
                                          WHERE t = 'search' AND ts >= ? AND a <> ''
                                          GROUP BY a ORDER BY n DESC LIMIT 300");
                    $st->execute([time() - 7 * 86400]);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $c = hot_clean((string)($r['w'] ?? ''), $DROP);
                        if ($c === '' || isset($seen[$c])) { continue; }
                        $seen[$c] = 1;
                        $words[] = $c;
                        $top[] = ['w' => $c, 'n' => (int)($r['n'] ?? 0)];
                        if (count($words) >= 24) { break; }
                    }
                }
            }
        } catch (Throwable $e) {
            // 数据库打不开就当冷启动处理，不影响客户端拿到一排可点的词
        }
    }

    foreach ($FALLBACK as $w) {
        if (count($words) >= 8) { break; }
        if (!isset($seen[$w])) { $words[] = $w; $seen[$w] = 1; }
    }
    if (count($words) < 4) { $words = $FALLBACK; }

    $payload = [
        'ok'    => 1,
        'u'     => time(),
        'src'   => ['site' => count($top)],
        'words' => array_slice($words, 0, 20),
        'top'   => array_slice($top, 0, 20),
    ];
    @file_put_contents(
        $cacheFile,
        (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    );
}

// ?raw=1 留档接口：返回带次数的完整词表（后台排查用）
if (($_GET['raw'] ?? '') === '1') {
    echo json_encode([
        'ok'  => 1,
        'u'   => $payload['u'],
        'age' => max(0, time() - (int)$payload['u']),
        'src' => $payload['src'],
        'top' => $payload['top'] ?? [],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$out = $payload;
$out['n'] = min($n, count($payload['words']));
$out['words'] = array_slice($payload['words'], 0, $n);
unset($out['top']);   // 客户端只要词，别让响应体白胖
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
