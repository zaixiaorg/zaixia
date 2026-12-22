<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌‌​​​‌‌​​‌​‌​‌‌​​​‌‌​‌‌‌​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/feed.php';

/**
 * 采集器
 *
 * 定位：抓行业动态 → 进素材池 → 一键成稿（草稿，需人工过一遍）。
 *
 * 为什么默认只出草稿、不直接发布：
 * 机器照搬别家标题和摘要发上线，就是重复内容，搜索引擎会判薄页，
 * 反而把已经排上去的长尾词拖下来。所以采到的只做「素材」，
 * 成稿时由本站补一段「这跟下载器有什么关系」的判断，才算原创增量。
 *
 * 需要全自动的，在设置页把模式切到「自动发布」，风险自负（页面上有写）。
 */

const COLLECT_MAX_ITEMS  = 120;   // 素材池上限
const COLLECT_PER_SOURCE = 5;     // 单源单次最多取几条
const COLLECT_AUTO_MAX   = 3;     // 每次自动成稿最多几篇

/**
 * 相关性闸门
 *
 * 综合资讯站（IT之家、少数派）什么都有，不设闸门的话「三星暂缓 AI 订阅」
 * 这种跟下载器八竿子打不着的稿子也会进池，成稿后整篇跑题。
 * 标题或摘要必须命中至少一个词才准入库，宁可少抓，不要脏池。
 */
const COLLECT_KEYWORDS = '/bt\b|bittorrent|磁力|种子|torrent|dht|ed2k|电驴|eDonkey|eMule|网盘|云盘|离线下载|p2p|webdav|ftp|sftp|aria2|qbit|transmission|motrix|magnet|tracker|peer|做种|下载|上传|带宽|限速|nas|pt站|端口映射|内网穿透|分享链接|客户端|软件|工具|插件|扩展程序|浏览器|播放器|字幕|4K|1080p|蓝光|原盘|解压|压缩包|格式转换|群晖|威联通|docker|开源|命令行|固态硬盘|机械硬盘|路由器|迅雷|夸克网盘|阿里云盘/iu';

/** 素材源配置版本：老库升级时按此补齐新增的默认源，只补一次 */
const COLLECT_SRC_VER = 2;

/**
 * 反向闸门（营销/跑题词）
 *
 * 正向词太宽会放进「支付宝红包又加码送钱」这类活动稿——它命中「下载」只是因为
 * 正文提了一句 App 下载，成稿毫无价值。反向词优先于正向判断。
 */
const COLLECT_DENY = '/红包|抽奖|优惠券|限时活动|免费领|领红包|羊毛|砍一刀|拼团|秒杀|招聘|校招|融资|股价|市值|财报|双11|双十一|618|带货|直播间|网红|明星|绯闻|离婚|辟谣/iu';

/* ---------------- 数据 ---------------- */

function collect_defaults(): array
{
    return [
        'sources' => [
            ['id' => 1, 'name' => 'Gopeed Releases',      'url' => 'https://api.github.com/repos/GopeedLab/gopeed/releases?per_page=5',        'kind' => 'github', 'on' => 1, 'last' => '', 'count' => 0],
            ['id' => 2, 'name' => 'qBittorrent Releases', 'url' => 'https://api.github.com/repos/qbittorrent/qBittorrent/releases?per_page=5', 'kind' => 'github', 'on' => 0, 'last' => '', 'count' => 0],
            ['id' => 3, 'name' => 'aria2 Releases',       'url' => 'https://api.github.com/repos/aria2/aria2/releases?per_page=5',             'kind' => 'github', 'on' => 0, 'last' => '', 'count' => 0],
            ['id' => 4, 'name' => 'Transmission Releases','url' => 'https://api.github.com/repos/transmission/transmission/releases?per_page=5','kind' => 'github', 'on' => 0, 'last' => '', 'count' => 0],
            ['id' => 5, 'name' => 'Motrix Releases',      'url' => 'https://api.github.com/repos/agalwood/Motrix/releases?per_page=5',         'kind' => 'github', 'on' => 0, 'last' => '', 'count' => 0],
            ['id' => 6, 'name' => 'IT之家',                'url' => 'https://www.ithome.com/rss/',                                             'kind' => 'rss',    'on' => 0, 'last' => '', 'count' => 0],
            ['id' => 7, 'name' => '少数派',                'url' => 'https://sspai.com/feed',                                                  'kind' => 'rss',    'on' => 1, 'last' => '', 'count' => 0],
            ['id' => 8, 'name' => '小众软件',              'url' => 'https://www.appinn.com/feed/',                                             'kind' => 'rss',    'on' => 1, 'last' => '', 'count' => 0],
            ['id' => 9, 'name' => '异次元软件世界',        'url' => 'https://www.iplaysoft.com/feed',                                           'kind' => 'rss',    'on' => 1, 'last' => '', 'count' => 0],
        ],
        'items' => [],
        'last'  => '',
        'seq'   => 1,
    ];
}

/** 引用全局 store 里的 collect 段，键不存在时自动补 */
function &C(): array
{
    $d = &S();
    if (!isset($d['collect']) || !is_array($d['collect'])) {
        $d['collect'] = collect_defaults();
    }
    foreach (['sources', 'items'] as $k) {
        if (!isset($d['collect'][$k]) || !is_array($d['collect'][$k])) {
            $d['collect'][$k] = [];
        }
    }
    if (empty($d['collect']['sources'])) {
        $d['collect']['sources'] = collect_defaults()['sources'];
    }
    // 素材源配置升级：新版内置源按 URL 补齐（只补一次），名字跟着更新，开关尊重已有设置
    if ((int)($d['collect']['srcVer'] ?? 0) < COLLECT_SRC_VER) {
        $have  = [];
        $maxId = 0;
        foreach ($d['collect']['sources'] as $k => $s) {
            $have[(string)($s['url'] ?? '')] = $k;
            $maxId = max($maxId, (int)($s['id'] ?? 0));
        }
        foreach (collect_defaults()['sources'] as $def) {
            $u = (string)$def['url'];
            if (isset($have[$u])) {
                $d['collect']['sources'][$have[$u]]['name'] = $def['name'];
                continue;
            }
            $maxId++;
            $def['id'] = $maxId;
            $d['collect']['sources'][] = $def;
        }
        $d['collect']['srcVer'] = COLLECT_SRC_VER;
    }
    return $d['collect'];
}

function collect_save(): void
{
    S_save();
}

function collect_seen(string $hash): bool
{
    $c = &C();
    foreach ($c['items'] as $it) {
        if (($it['h'] ?? '') === $hash) {
            return true;
        }
    }
    return false;
}

/** 素材池超出上限时，从最旧的「未成稿」开始砍 */
function collect_trim(): void
{
    $c = &C();
    $n = count($c['items']);
    if ($n <= COLLECT_MAX_ITEMS) {
        return;
    }
    $keep = [];
    $drop = $n - COLLECT_MAX_ITEMS;
    foreach ($c['items'] as $it) {
        if ($drop > 0 && empty($it['used'])) {
            $drop--;
            continue;
        }
        $keep[] = $it;
    }
    $c['items'] = $keep;
}

/* ---------------- 抓取 ---------------- */

/**
 * @return array{ok:int,new:int,skip:int,fail:array<int,string>,drafts:int,published:int}
 */
function collect_fetch(bool $autoDraft = false, bool $autoPublish = false): array
{
    $c = &C();
    $stat = ['ok' => 0, 'new' => 0, 'skip' => 0, 'offtopic' => 0, 'stale' => 0, 'fail' => [], 'drafts' => 0, 'published' => 0];
    $staleLine = date('Y-m-d', strtotime('-180 days'));
    $fresh = [];

    foreach ($c['sources'] as $i => $s) {
        if (empty($s['on']) || ($s['url'] ?? '') === '') {
            continue;
        }
        $raw = feed_get((string)$s['url']);
        if ($raw === null) {
            $stat['fail'][] = $s['name'] . '（连不上）';
            continue;
        }
        $list = feed_items($raw, (string)($s['kind'] ?? 'rss'));
        if (!$list) {
            $stat['fail'][] = $s['name'] . '（解析为空）';
            continue;
        }
        $n = 0;
        foreach ($list as $it) {
            if ($n >= COLLECT_PER_SOURCE) {
                break;
            }
            $n++;
            $h = md5((string)$it['link']);
            if (collect_seen($h)) {
                $stat['skip']++;
                continue;
            }
            // 反向闸门：营销活动、娱乐八卦、资本新闻，命中即丢
            if (preg_match(COLLECT_DENY, (string)$it['title'] . ' ' . (string)$it['summary'])) {
                $stat['offtopic']++;
                continue;
            }
            // 相关性闸门：跟下载、传输、网盘无关的内容一律不进池
            if (!preg_match(COLLECT_KEYWORDS, (string)$it['title'] . ' ' . (string)$it['summary'])) {
                $stat['offtopic']++;
                continue;
            }
            // 太久以前的版本动态没有时效价值，当「新闻」发反而是噪音
            $ts = strtotime((string)$it['date']);
            if ($ts !== false && $ts < strtotime($staleLine)) {
                $stat['stale']++;
                continue;
            }
            // GitHub 的 tag 名只有「v2.0.0」，单看不知道是哪个项目，补上源名里的项目名
            $ttl = (string)$it['title'];
            if (($s['kind'] ?? '') === 'github') {
                $proj = trim((string)preg_replace('/\s*Releases?$/i', '', (string)$s['name']));
                if ($proj !== '' && mb_stripos($ttl, $proj) === false) {
                    $ttl = $proj . ' ' . $ttl;
                }
            }
            $row = [
                'id'      => (int)$c['seq']++,
                'h'       => $h,
                'title'   => $ttl,
                'link'    => (string)$it['link'],
                'summary' => (string)$it['summary'],
                'date'    => (string)$it['date'],
                'src'     => (string)$s['name'],
                'fetch'   => date('Y-m-d H:i'),
                'used'    => 0,
                'post'    => 0,
            ];
            $c['items'][] = $row;
            $fresh[] = $row['id'];
            $stat['new']++;
        }
        $c['sources'][$i]['last']  = date('Y-m-d H:i');
        $c['sources'][$i]['count'] = $n;
        $stat['ok']++;
    }

    $c['last'] = date('Y-m-d H:i');
    collect_trim();
    collect_save();

    if ($autoDraft) {
        $made = 0;
        foreach ($fresh as $id) {
            if ($made >= COLLECT_AUTO_MAX) {
                break;
            }
            $r = collect_make_draft($id, $autoPublish);
            if ($r['ok']) {
                $stat['drafts']++;
                if ($autoPublish) {
                    $stat['published']++;
                }
                $made++;
            }
        }
    }

    return $stat;
}

/* ---------------- 成稿 ---------------- */

/** 按关键词判断这条素材该往哪个方向写 */
function collect_angle(string $text): array
{
    $t = mb_strtolower($text, 'UTF-8');

    $rules = [
        [
            'test' => '/bt|bittorrent|磁力|种子|torrent|dht|µtp|magnet|tracker|qbit|transmission|utorrent/iu',
            'tag'  => 'bt',
            'h2'   => '对 BT 任务的实际影响',
            'body' => '在下的 BT 内核走 DHT + PEX + 多 tracker 并行发现，单任务最多 100 条连接（其中 50 条半开），全局 32 路并发。上游协议有改动时这些数字不用你手动调，换内核包就跟着走。真正容易被误判的是「下不动」——十次里有九次是源本身没种，不是软件限速，因为在下不设速度上限。',
            'tips' => [
                '先看任务详情里的「连到 N / M 源」，M 只有个位数说明缺源，换磁力或换个时间点再试。',
                '再确认 6881 端口通不通。路由器 UPnP 没映射成功，外部 peer 连不进来，速度会卡在上限的三成上下。',
                '两项都正常还是慢，那就是对方上传带宽就这么点，换源比调参数管用。',
            ],
        ],
        [
            'test' => '/ed2k|电驴|edonkey|emule|骡子|kad|high ?id|low ?id/iu',
            'tag'  => 'ed2k',
            'h2'   => '对电驴任务的实际影响',
            'body' => 'ED2K 占两个端口：4662 走 TCP、4672 走 UDP，同时挂服务器列表和 Kad 网络。判断健康只看一个地方——任务详情里的 High ID / Low ID。Low ID 意味着外部节点连不进来，只能主动往外连，可拿到的源天然少一截。',
            'tips' => [
                '端口映射里 4662 和 4672 要一起放出去，只开 TCP 会掉一半来源。',
                '服务器列表要能正常更新，列表太久没刷，连上的节点会大面积失效。',
                'Low ID 不等于废了：热点资源照样跑得动，受影响的是冷门资源。',
            ],
        ],
        [
            'test' => '/网盘|云盘|onedrive|百度网盘|夸克|蓝奏|阿里云盘|webdav|分享链接|pan\b/iu',
            'tag'  => 'pan',
            'h2'   => '对网盘分享的实际影响',
            'body' => '网盘链接不靠猜，靠插件。在下的插件市场里每个网盘是独立插件，装哪个认哪个，没装就识别不出来。带提取码的分享要整条粘贴，程序自己抽码；需要登录态的资源，在插件配置里填一次 Cookie 就长期有效。',
            'tips' => [
                '识别不出来先看插件装没装，大概率不是链接的问题。',
                '网盘改版会让解析失效，插件更新比内核更新频繁，解析失败先更新插件。',
                '能列出完整文件树的分享，勾选后只下你要的那几个文件，不用整包拖。',
            ],
        ],
        [
            'test' => '/速度|带宽|限速|跑满|qos|mbps|gbps|千兆|百兆|吞吐/iu',
            'tag'  => 'speed',
            'h2'   => '关于速度，本站的一贯立场',
            'body' => '在下不设全局限速，也不设单任务限速。跑不满只有一个原因：链路上某一环到头了——对方上传带宽、你的下行带宽、磁盘写入速度，三者取最小的那个。所谓「峰值 5 点几兆」是特定环境的实测值，不是软件天花板；千兆宽带跑满百兆每秒是常态。',
            'tips' => [
                '先看实时速率曲线，再看磁盘占用。机械盘随机写往往会先到瓶颈。',
                '并发默认 32 路。机械盘建议压到 8 路以下，SSD 可以拉满。',
                '速度上不去别急着换软件，先确认源和端口，这两项占了九成原因。',
            ],
        ],
        [
            'test' => '/win7|windows 7|go 1\.|webview2|\.net|运行时|内核|release|版本|更新|升级/iu',
            'tag'  => 'runtime',
            'h2'   => '版本与运行环境',
            'body' => '完整版内核是 gopeed v1.5.2，界面外壳走 WebView2。Windows 7 走独立分支：内核降到 Go 1.20.14 编译，外壳换 .NET Framework 4.8 + WebView2 109，代价是没有 ED2K、没有限速、没有上传速率统计——这三项在 Win7 版界面里直接标「本版不支持」，不留无效开关。',
            'tips' => [
                'Win10 1607 及以上用完整包，Win7 SP1 64 位用分支包，两个包不能互换。',
                'WebView2 缺失时程序会回落到系统默认浏览器承载界面，功能不受影响。',
                '换包只换程序本体，配置和任务记录不动。',
            ],
        ],
    ];

    foreach ($rules as $r) {
        if (preg_match($r['test'], $t)) {
            return $r;
        }
    }

    return [
        'tag'  => 'news',
        'h2'   => '这条消息和下载器的关系',
        'body' => '行业里每一次协议、运行时或生态的变动，最后都落到两件事上：你还下不下得动，下得快不快。在下的做法是跟着上游内核走，不自己另造协议，所以你看到的具体参数和端口，基本都能在上游文档里对上。',
        'tips' => [
            '版本说明值得看，内核更新通常意味着协议兼容性修复，不是单纯改版本号。',
            '遇到具体问题先翻帮助中心，多数情况有现成答案，不用等回复。',
            '拿不准就把链接粘进程序试一次，能不能识别比看说明直观。',
        ],
    ];
}

/** 把一段长文本拆成 Markdown 列表项，用于展示原文条目 */
function collect_bullets(string $s, int $max = 5): string
{
    $parts = preg_split('/[；;]\s*/u', $s) ?: [];
    $out   = '';
    $n     = 0;
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p === '' || mb_strlen($p, 'UTF-8') < 6) {
            continue;
        }
        $out .= '- ' . $p . "\n";
        if (++$n >= $max) {
            break;
        }
    }
    return $out !== '' ? $out : '- ' . $s . "\n";
}

function collect_item(int $id): ?array
{
    $c = &C();
    foreach ($c['items'] as $it) {
        if ((int)$it['id'] === $id) {
            return $it;
        }
    }
    return null;
}

/**
 * 把一条素材写成草稿文章。$publish=true 时顺便发上线。
 * @return array{ok:bool,post:int,msg:string}
 */
function collect_make_draft(int $id, bool $publish = false): array
{
    $it = collect_item($id);
    if (!$it) {
        return ['ok' => false, 'post' => 0, 'msg' => '素材不存在'];
    }
    if (!empty($it['used'])) {
        return ['ok' => false, 'post' => (int)($it['post'] ?? 0), 'msg' => '这条已经成过稿了'];
    }

    $title = trim((string)$it['title']);
    if ($title === '') {
        return ['ok' => false, 'post' => 0, 'msg' => '素材没有标题'];
    }
    if (mb_strlen($title, 'UTF-8') > 60) {
        $title = mb_substr($title, 0, 57, 'UTF-8') . '…';
    }

    $summary = trim((string)$it['summary']);
    // 上游 release 常常只有一张下载表，清洗完什么都不剩。
    // 这时候硬凑「发生了什么」反而是编，不如退一步只陈述可核对的事实。
    if (mb_strlen($summary, 'UTF-8') < 30) {
        $ver = '';
        if (preg_match('/v?\d+\.\d+(?:\.\d+)?(?:-[A-Za-z0-9.]+)?/', $title, $m)) {
            $ver = $m[0];
        }
        $summary = $ver !== ''
            ? '上游放出了 ' . $ver . '，属于版本更新。完整的改动清单在原文里，这里只挑跟下载能力相关的那部分讲。'
            : '上游发了新版本，正文里没有写具体改动，完整内容看原文。这里只讲跟下载能力相关的影响。';
    }

    // 英文原文直接塞进中文正文很别扭。这类统一改成「编辑整理」口吻：
    // 只陈述版本号和条目，条目保留原样、不假翻译，要看细节点原文。
    $len = max(1, mb_strlen($summary, 'UTF-8'));
    $cjk = (int)preg_match_all('/[\x{4e00}-\x{9fa5}]/u', $summary);
    $isEn = ($cjk / $len) < 0.25;
    $ver  = '';
    if (preg_match('/v?\d+\.\d+(?:\.\d+)?(?:-[A-Za-z0-9.]+)?/', $title, $vm)) {
        $ver = $vm[0];
    }
    if ($isEn) {
        $what = '上游放出' . ($ver !== '' ? ' ' . $ver : '新版本')
              . '。下面按原文条目整理，没做改写：' . "\n\n"
              . collect_bullets($summary);
    } else {
        $what = $summary;
    }

    $a = collect_angle($title . ' ' . $summary);

    $slug = 'news-' . date('Ymd') . '-' . $a['tag'] . '-' . str_pad((string)((int)$it['id'] % 1000), 3, '0', STR_PAD_LEFT);
    $base = $slug;
    $i = 2;
    while (!slug_unique($slug, 0)) {
        $slug = $base . '-' . $i;
        $i++;
        if ($i > 50) {
            break;
        }
    }

    $link = (string)$it['link'];
    $src  = (string)$it['src'];
    $date = (string)$it['date'];
    $tips = $a['tips'];

    $content = "## 发生了什么\n\n"
        . $what . "\n\n"
        . "## " . $a['h2'] . "\n\n"
        . $a['body'] . "\n\n"
        . "## 可以做的三件事\n\n"
        . "1. " . $tips[0] . "\n"
        . "2. " . $tips[1] . "\n"
        . "3. " . $tips[2] . "\n\n"
        . "---\n\n"
        . "原文：[" . $title . "](" . $link . ")，" . $date . "，来源 " . $src . "。"
        . "本文由本站编辑整理，只保留与下载器相关的那部分判断。\n";

    if ($isEn) {
        $excerpt = '上游放出' . ($ver !== '' ? ' ' . $ver : '新版本') . '，本次改动条目已按原文整理，附与下载器相关的影响判断。';
    } else {
        $excerpt = mb_substr($summary, 0, 74, 'UTF-8');
        if (mb_strlen($summary, 'UTF-8') > 74) {
            $excerpt .= '…';
        }
    }

    $status = $publish ? 'published' : 'draft';
    $newId = post_save([
        'id'        => 0,
        'slug'      => $slug,
        'title'     => $title,
        'category'  => '资讯',
        'excerpt'   => $excerpt,
        'content'   => $content,
        'tags'      => $a['tag'] . ', 资讯',
        'seo_title' => '',
        'seo_desc'  => '',
        'seo_kw'    => '',
        'status'    => $status,
        'updated'   => now(),
    ]);

    if ($publish) {
        publish_one($newId);
    }

    $c = &C();
    foreach ($c['items'] as $k => $row) {
        if ((int)$row['id'] === $id) {
            $c['items'][$k]['used'] = 1;
            $c['items'][$k]['post'] = $newId;
            break;
        }
    }
    collect_save();

    return ['ok' => true, 'post' => $newId, 'msg' => $publish ? '已成稿并发布' : '已生成草稿'];
}

function collect_drop(int $id): void
{
    $c = &C();
    $out = [];
    foreach ($c['items'] as $it) {
        if ((int)$it['id'] !== $id) {
            $out[] = $it;
        }
    }
    $c['items'] = $out;
    collect_save();
}

/** 源增删改；$id=0 表示新增 */
function collect_source_save(int $id, string $name, string $url, string $kind, bool $on): void
{
    $c = &C();
    $name = trim($name);
    $url  = trim($url);
    if ($name === '' || $url === '' || !preg_match('#^https?://#i', $url)) {
        return;
    }
    $kind = $kind === 'github' ? 'github' : 'rss';
    if ($id > 0) {
        foreach ($c['sources'] as $k => $s) {
            if ((int)$s['id'] === $id) {
                $c['sources'][$k]['name'] = $name;
                $c['sources'][$k]['url']  = $url;
                $c['sources'][$k]['kind'] = $kind;
                $c['sources'][$k]['on']   = $on ? 1 : 0;
                collect_save();
                return;
            }
        }
        return;
    }
    $max = 0;
    foreach ($c['sources'] as $s) {
        $max = max($max, (int)$s['id']);
    }
    $c['sources'][] = [
        'id' => $max + 1, 'name' => $name, 'url' => $url, 'kind' => $kind,
        'on' => $on ? 1 : 0, 'last' => '', 'count' => 0,
    ];
    collect_save();
}

function collect_source_toggle(int $id): void
{
    $c = &C();
    foreach ($c['sources'] as $k => $s) {
        if ((int)$s['id'] === $id) {
            $c['sources'][$k]['on'] = empty($s['on']) ? 1 : 0;
            collect_save();
            return;
        }
    }
}

function collect_source_drop(int $id): void
{
    $c = &C();
    $out = [];
    foreach ($c['sources'] as $s) {
        if ((int)$s['id'] !== $id) {
            $out[] = $s;
        }
    }
    $c['sources'] = $out;
    collect_save();
}

/* ---------------- 定时入口 ---------------- */

function collect_cron_key(): string
{
    $k = (string)setting('cron_key', '');
    if ($k === '' || strlen($k) < 24) {
        $k = bin2hex(random_bytes(16));
        set_setting('cron_key', $k);
        S_save();
    }
    return $k;
}

function collect_cron_ok(string $k): bool
{
    $real = (string)setting('cron_key', '');
    if ($real === '' || strlen($real) < 24 || $k === '') {
        return false;
    }
    return hash_equals($real, $k);
}

/** 定时任务跑一次：按设置决定只抓、还是抓完直接成稿/发布 */
function collect_run(): array
{
    $mode = (string)setting('collect_mode', 'draft');
    $autoDraft   = $mode === 'draft' || $mode === 'publish';
    $autoPublish = $mode === 'publish';
    return collect_fetch($autoDraft, $autoPublish);
}
