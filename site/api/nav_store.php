<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌​‌‌‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌​‌‌‌‌‌​‌‌‌​​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 检索资源库数据层
 * 作者：Holin
 *
 * 数据从公开导航站（btmayi.cc）整理而来：名称、真实地址、描述、分类。
 * 只做「目录」，不代理内容、不缓存页面，点开是用户自己的浏览器去访问。
 *
 * 表 nav：一台站点一行，alive 表示上次探活结果（1 活 / 0 死 / -1 未测）。
 */

const NAV_DB_DIR = '/tmp/zaixia-data';
const NAV_DB     = NAV_DB_DIR . '/app.db';
const NAV_SRC    = 'https://btmayi.cc/';

function navOpen(): ?PDO
{
    if (!is_dir(NAV_DB_DIR)) @mkdir(NAV_DB_DIR, 0o755, true);
    try {
        $pdo = new PDO('sqlite:' . NAV_DB, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA busy_timeout=4000');
        $pdo->exec('CREATE TABLE IF NOT EXISTS nav(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            cat TEXT NOT NULL DEFAULT "",
            name TEXT NOT NULL DEFAULT "",
            url TEXT NOT NULL DEFAULT "",
            des TEXT NOT NULL DEFAULT "",
            icon TEXT NOT NULL DEFAULT "",
            tag TEXT NOT NULL DEFAULT "other",
            alive INTEGER NOT NULL DEFAULT -1,
            code INTEGER NOT NULL DEFAULT 0,
            ms INTEGER NOT NULL DEFAULT 0,
            check_ts INTEGER NOT NULL DEFAULT 0,
            hits INTEGER NOT NULL DEFAULT 0,
            sort INTEGER NOT NULL DEFAULT 0,
            fail INTEGER NOT NULL DEFAULT 0,
            qurl TEXT NOT NULL DEFAULT ""
        )');
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS nav_url ON nav(url)');
        // 老库补列：一次失败不判死，连续两次才隐藏（导航站偶尔抽风太常见）
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(nav)") as $c) $cols[] = (string)$c['name'];
        if (!in_array('fail', $cols, true)) {
            try { $pdo->exec('ALTER TABLE nav ADD COLUMN fail INTEGER NOT NULL DEFAULT 0'); } catch (Throwable $e) {}
        }
        // 老库补列：qurl 是这个站自己的站内搜地址模板（含 {q} 占位），
        // 有它客户端才能"带词直达结果页"，没有就只能开首页让用户自己粘。
        if (!in_array('qurl', $cols, true)) {
            try { $pdo->exec('ALTER TABLE nav ADD COLUMN qurl TEXT NOT NULL DEFAULT ""'); } catch (Throwable $e) {}
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS nav_meta(k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT "")');
        return $pdo;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * 成人向站点识别。资源库是从公开导航站抓的，里面混着工口/里番/AV 这类站，
 * 客户端一个都不能给——这是老板划的红线，宁少不错。
 * 判定只看名称+描述，够用且不会误伤正常影视站（"成人"两字不进词表，
 * 因为"成人高考""成人教育"这类正常站很多）。
 */
const NAV_ADULT_RE = '/工口|里番|无码|有码|无修正|无修|成人影片|成人视频|色情|黄色网站|裸|脱衣|女优|AV女|素人|流出|车震|约炮|一夜情|18禁|十八禁|エロ|エッチ|porn|hentai|xxx|javbus|javdb|javlibrary|brazzers|onlyfans|sukebei|番号/i';

function navAdult(string $name, string $des): bool
{
    return (bool)preg_match(NAV_ADULT_RE, $name . ' ' . $des);
}

/** 按名称与描述猜类型，决定客户端里放哪个分组 */function navTag(string $name, string $des): string
{
    $s = $name . ' ' . $des;
    $rules = [
        'magnet' => '/磁力|磁链|BT|bt种子|种子|torrent|DHT/i',
        'pan'    => '/网盘|云盘|百度盘|阿里云盘|夸克|蓝奏|天翼云|115/i',
        'video'  => '/影视|电影|美剧|日剧|韩剧|动漫|番剧|剧集|综艺|在线观看|片源/i',
        'read'   => '/小说|阅读|书库|电子书|漫画|轻小说/i',
        'tool'   => '/工具|转换|解析|短链|图床|二维码|压缩|加密|测速|IP查询|WHOIS/i',
        'music'  => '/音乐|无损|专辑|歌曲|MV/i',
    ];
    foreach ($rules as $tag => $re) {
        if (preg_match($re, $s)) return $tag;
    }
    return 'other';
}

/** 解析 btmayi 首页 → 结构化站点数组 */
function navParse(string $html): array
{
    $out = [];
    // 分类锚：<i class="... site-tag ..." id="term-38"></i> 娱乐专区
    $cut = strpos($html, '<div id="content"');
    if ($cut !== false) $html = substr($html, $cut);

    // 先切分类段落，再把段落里的卡片抽出来
    $parts = preg_split('/<h4[^>]*>.*?id="term-\d+"[^>]*><\/i>\s*([^<]+)<\/h4>/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    // $parts: [段0, 分类1, 段1, 分类2, 段2 ...]
    $chunks = [];
    if (count($parts) >= 3) {
        for ($i = 1; $i < count($parts); $i += 2) {
            $cat = trim((string)$parts[$i]);
            $seg = (string)($parts[$i + 1] ?? '');
            $chunks[] = [$cat, $seg];
        }
    } else {
        $chunks[] = ['未分类', $html];
    }

    foreach ($chunks as [$cat, $seg]) {
        // 卡片必须以 data-url 为准（真实地址），href 是导航站自己的跳转页
        if (!preg_match_all('/<a href="[^"]*"[^>]*data-url="([^"]+)"[^>]*title="([^"]*)"[^>]*>(.*?)<\/a>/s', $seg, $ms, PREG_SET_ORDER)) {
            continue;
        }
        foreach ($ms as $m) {
            $url  = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
            $des  = trim(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
            $body = $m[3];
            $name = '';
            if (preg_match('/<strong>(.*?)<\/strong>/s', $body, $nm)) {
                $name = trim(html_entity_decode(strip_tags($nm[1]), ENT_QUOTES, 'UTF-8'));
            }
            $icon = '';
            if (preg_match('/data-src="([^"]+)"/', $body, $ic)) {
                $icon = trim($ic[1]);
            }
            if ($name === '' || !preg_match('#^https?://#i', $url)) continue;
            if (strpos($url, 'btmayi.cc') !== false) continue;
            $out[] = [
                'cat'  => $cat,
                'name' => mb_substr($name, 0, 40),
                'url'  => mb_substr($url, 0, 200),
                'des'  => mb_substr($des, 0, 240),
                'icon' => mb_substr($icon, 0, 240),
                'tag'  => navTag($name, $des),
            ];
        }
    }
    return $out;
}

/** 抓取远端并入库；返回 [新增, 更新, 总数] */
function navSync(PDO $pdo): array
{
    $html = '';
    if (function_exists('curl_init')) {
        $ch = curl_init(NAV_SRC);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $html = (string)curl_exec($ch);
        curl_close($ch);
    }
    if (strlen($html) < 5000) {
        return [-1, -1, 0];
    }
    return navImport($pdo, navParse($html));
}

/** 结构化数组入库（也用于本地抓好后上传 JSON） */
function navImport(PDO $pdo, array $items): array
{
    $add = 0;
    $upd = 0;
    $st = $pdo->prepare('SELECT id FROM nav WHERE url = ?');
    $ins = $pdo->prepare('INSERT INTO nav(cat,name,url,des,icon,tag,alive,code,ms,check_ts,hits,sort)
        VALUES(?,?,?,?,?,?,-1,0,0,0,0,?)');
    $up = $pdo->prepare('UPDATE nav SET cat=?,name=?,des=?,icon=?,tag=? WHERE id=?');
    $i = 0;
    foreach ($items as $it) {
        $url = trim((string)($it['url'] ?? ''));
        $name = trim((string)($it['name'] ?? ''));
        if ($url === '' || $name === '' || !preg_match('#^https?://#i', $url)) continue;
        $st->execute([$url]);
        $id = $st->fetchColumn();
        $tag = navAdult($name, (string)($it['des'] ?? '')) ? 'adult' : (string)($it['tag'] ?? 'other');
        if ($id === false) {
            $ins->execute([
                mb_substr((string)($it['cat'] ?? ''), 0, 20),
                mb_substr($name, 0, 40), mb_substr($url, 0, 200),
                mb_substr((string)($it['des'] ?? ''), 0, 240),
                mb_substr((string)($it['icon'] ?? ''), 0, 240),
                $tag,
                $i++,
            ]);
            $add++;
        } else {
            $up->execute([
                mb_substr((string)($it['cat'] ?? ''), 0, 20),
                mb_substr($name, 0, 40),
                mb_substr((string)($it['des'] ?? ''), 0, 240),
                mb_substr((string)($it['icon'] ?? ''), 0, 240),
                $tag,
                (int)$id,
            ]);
            $upd++;
        }
    }
    $total = (int)$pdo->query('SELECT COUNT(*) FROM nav')->fetchColumn();
    return [$add, $upd, $total];
}

/** 并发探活：拉首 64KB 正文做指纹，3~6 秒封顶；4xx/5xx 记死 */
function navCheck(PDO $pdo, int $limit = 60): array
{
    $rows = $pdo->query('SELECT id, url, tag FROM nav WHERE lock = 0 ORDER BY check_ts ASC LIMIT ' . max(1, $limit))->fetchAll() ?: [];
    if (!$rows) return [0, 0];
    $mh = curl_multi_init();
    $handles = [];
    $bodies = [];
    foreach ($rows as $r) {
        $ch = curl_init((string)$r['url']);
        $bodies[(int)$ch] = '';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120 Safari/537.36',
            CURLOPT_HEADER => false,
            // 只收前 64KB：判断"是不是磁力站/是不是被停放页顶了"，再多没意义还费流量
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$bodies) {
                $k = (int)$ch;
                $bodies[$k] = ($bodies[$k] ?? '') . $chunk;
                if (strlen($bodies[$k]) > 65536) return 0; // 返回非长度值＝中断传输
                return strlen($chunk);
            },
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[(int)$ch] = ['ch' => $ch, 'id' => (int)$r['id'], 'url' => (string)$r['url'],
                              'tag' => (string)($r['tag'] ?? 'other')];
    }
    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.3);
    } while ($running > 0);

    $ok = 0;
    $bad = 0;
    $updOk = $pdo->prepare('UPDATE nav SET alive=1, fail=0, code=?, ms=?, check_ts=? WHERE id=?');
    // 单次失败只降级不判死：alive=-1（继续在客户端展示），连续 2 次失败才置 0 隐藏
    $updBad = $pdo->prepare('UPDATE nav SET fail=fail+1,
        alive=CASE WHEN fail+1 >= 2 THEN 0 ELSE -1 END,
        code=?, ms=?, check_ts=? WHERE id=?');
    $updPark = $pdo->prepare('UPDATE nav SET alive=0, fail=fail+2, code=?, ms=?, check_ts=? WHERE id=?');
    $now = time();
    foreach ($handles as $h) {
        $ch = $h['ch'];
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ms = (int)(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
        $body = (string)($bodies[(int)$ch] ?? '');
        // 403/405 也可能是活的（只是不让 GET 全量），按活处理
        $alive = ($code >= 200 && $code < 500) ? 1 : 0;
        if ($code === 0) $alive = 0;
        // 被域名停放页顶掉的老站：URL 还是那个 URL，页面已经变成卖域名/新闻聚合，
        // 用户点进去只会一脸问号。这类直接判死，一次就够——停放页不会自己变回磁力站。
        if ($alive && navParked($body)) {
            $updPark->execute([$code, $ms, $now, $h['id']]);
            $bad++;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            continue;
        }
        // 磁力站专属：正经 BT 索引首页不会薄成几百字节的占位页。
        // 首页既没有磁力链接、也没有搜索框、正文还不到 3KB → 就是"站点已迁移/占位中"，
        // 用户点进去只会看到一片空白，直接判死，不浪费下一次点击。
        if ($alive && $h['tag'] === 'magnet' && navThin($body)) {
            $updPark->execute([$code, $ms, $now, $h['id']]);
            $bad++;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            continue;
        }
        // 首页只是 "Redirecting..." 跳到别人的站：跟着看一眼，落到外域就算被顶掉
        if ($alive) {
            $jump = navMetaJump($body);
            if ($jump !== '' && !navSameHost($jump, (string)$h['url'])) {
                $probe = navFetchOnce($jump);
                if ($probe === '' || navParked($probe)) {
                    $updPark->execute([$code, $ms, $now, $h['id']]);
                    $bad++;
                    curl_multi_remove_handle($mh, $ch);
                    curl_close($ch);
                    continue;
                }
            }
        }
        if ($alive) { $updOk->execute([$code, $ms, $now, $h['id']]); $ok++; }
        else { $updBad->execute([$code, $ms, $now, $h['id']]); $bad++; }
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return [$ok, $bad];
}

/**
 * 占位页识别：磁力站首页薄到 3KB 以下、又没有磁力也没有搜索框，基本就是
 * "本站已迁移/维护中/域名空了"的壳页。真站首页动辄几十 KB（列表、封面、广告都在里头）。
 */
function navThin(string $body): bool
{
    if ($body === '') return true;
    if (strlen($body) >= 3072) return false;
    if (preg_match('/magnet:\?xt=urn:btih:/i', $body)) return false;
    if (preg_match('/<input[^>]+name=["\']?(q|wd|kw|keyword|search)/i', $body)) return false;
    if (preg_match('/<form[^>]*action=["\'][^"\']*search/i', $body)) return false;
    return true;
}

/**
 * 停放页/劫持页识别。资源库是从公开导航站抄来的，域名过期后被域名商接管很常见，
 * 这类页面 HTTP 200、正文却是英文新闻或"该域名出售"，只看状态码会误判成活。
 * 判据故意保守：必须同时缺磁力/搜索特征，才按停放页处理。
 */
function navParked(string $body): bool
{
    if ($body === '') return false;
    // 有磁力链接或站内搜索框 → 是正经站，别动
    if (preg_match('/magnet:\?xt=urn:btih:/i', $body)) return false;
    if (preg_match('/<input[^>]+name=["\']?(q|wd|kw|keyword|search)/i', $body)) return false;
    if (preg_match('/<form[^>]*action=["\'][^"\']*search/i', $body)) return false;

    if (preg_match('/Top Stories|Breaking News|domain (?:name )?(?:is )?for sale|buy this domain'
        . '|This domain (?:is|may be) for sale|parked (?:domain|free)|hugedomains|sedo\.com|dan\.com'
        . '|afternic|GoDaddy|domain parking|域名(?:正在)?(?:出售|转让|停放)|该域名|此域名(?:可|正在)'
        . '|网站建设中|站点已到期|阿里云|万网|Hostinger|Namecheap|is parked/i', $body)) {
        return true;
    }
    return false;
}

/**
 * 域名被顶掉的另一种形态：首页只有一句 "Redirecting..." 的 meta refresh，跳到别人的站。
 * 服务端 curl 不执行 meta refresh，直接看正文会以为它还活着，客户端一打开就是新闻站。
 * 返回跳转目标；同域跳转（http→https、www 互跳）不算，交给浏览器正常处理。
 */
function navMetaJump(string $body): string
{
    if ($body === '' || strlen($body) > 20480) return '';
    if (!preg_match('/<meta[^>]+http-equiv=["\']?refresh["\']?[^>]*content=["\'][^>]*url=([^"\'>\s]+)/i', $body, $m)) {
        return '';
    }
    $u = html_entity_decode(trim($m[1]), ENT_QUOTES);
    if ($u === '' || stripos($u, 'http') !== 0) return '';
    return $u;
}

/** 单发一次 GET，只取首 32KB 正文（给 meta refresh 二次确认用） */
function navFetchOnce(string $url, int $timeout = 6): string
{
    $ch = curl_init($url);
    $buf = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120 Safari/537.36',
        CURLOPT_WRITEFUNCTION  => function ($c, $chunk) use (&$buf) {
            $buf .= $chunk;
            if (strlen($buf) > 32768) return 0;
            return strlen($chunk);
        },
    ]);
    curl_exec($ch);
    curl_close($ch);
    return $buf;
}

/** 两个地址是不是同一个站（忽略协议、www、端口） */function navSameHost(string $a, string $b): bool
{
    $ha = parse_url($a, PHP_URL_HOST);
    $hb = parse_url($b, PHP_URL_HOST);
    if (!$ha || !$hb) return false;
    $ha = strtolower(preg_replace('/^www\./', '', $ha));
    $hb = strtolower(preg_replace('/^www\./', '', $hb));
    return $ha === $hb;
}

/**
 * 无人值守探活：后台从不主动登录也不该成为"资源库死链一直挂着"的理由。
 * 每次客户端拉资源库（缓存过期那一瞬）顺带把一小批站点探掉，
 * 一轮跑完全部站点后冷却 $gapHours 小时再开下一轮。
 * 调用方负责先用 fastcgi_finish_request() 把响应吐给用户，别让人等探活。
 */
function navAutoCheck(int $gapHours = 4, int $batch = 120): array
{
    $pdo = navOpen();
    if (!$pdo) return ['skip' => 'nodb'];
    $gap = max(1, $gapHours) * 3600;
    $now = time();
    $last = (int)(($pdo->query('SELECT v FROM nav_meta WHERE k = "round_at"')->fetchColumn()) ?: 0);
    $done = (int)(($pdo->query('SELECT v FROM nav_meta WHERE k = "round_done"')->fetchColumn()) ?: 0);
    $total = (int)$pdo->query('SELECT COUNT(*) FROM nav')->fetchColumn();
    if ($total <= 0) return ['skip' => 'empty'];

    // 上一轮没跑完就接着跑；跑完了要看冷却期
    if ($done >= $total) {
        if ($now - $last < $gap) return ['skip' => 'cooling', 'next_in' => $gap - ($now - $last)];
        $done = 0;
    }
    [$ok, $bad] = navCheck($pdo, $batch);
    $done += ($ok + $bad);
    $pdo->prepare('REPLACE INTO nav_meta(k, v) VALUES("round_done", ?)')->execute([(string)$done]);
    $pdo->prepare('REPLACE INTO nav_meta(k, v) VALUES("round_at", ?)')->execute([(string)$now]);
    return ['ok' => $ok, 'bad' => $bad, 'done' => $done, 'total' => $total];
}

/** 资源库健康度：给后台和大屏看的一行摘要 */
function navHealth(): array
{
    $pdo = navOpen();
    if (!$pdo) return ['total' => 0, 'alive' => 0, 'dead' => 0, 'untested' => 0, 'round_at' => 0];
    $total = (int)$pdo->query('SELECT COUNT(*) FROM nav')->fetchColumn();
    $alive = (int)$pdo->query('SELECT COUNT(*) FROM nav WHERE alive = 1')->fetchColumn();
    $dead = (int)$pdo->query('SELECT COUNT(*) FROM nav WHERE alive = 0')->fetchColumn();
    $at = (int)(($pdo->query('SELECT v FROM nav_meta WHERE k = "round_at"')->fetchColumn()) ?: 0);
    return ['total' => $total, 'alive' => $alive, 'dead' => $dead,
            'untested' => max(0, $total - $alive - $dead), 'round_at' => $at];
}

/** 客户端只拿活的、按标签归组 */function navForClient(?string $tag = null, int $limit = 300): array
{
    $pdo = navOpen();
    if (!$pdo) return [];
    $sql = 'SELECT cat,name,url,des,icon,tag,qurl FROM nav WHERE alive <> 0 AND tag <> "adult"';
    $args = [];
    if ($tag !== null && $tag !== '') {
        $sql .= ' AND tag = ?';
        $args[] = $tag;
    }
    // 排序即产品逻辑：客户端第一屏必须是"能下东西的"。
    // 磁力 → 网盘 → 影视 → 阅读 → 工具 → 音乐 → 综合，
    // 站长工具/素材站这类 other 沉到后面，不做隐藏（有人专门找素材站，藏了就是丢内容）。
    $sql .= ' ORDER BY alive DESC,'
        . " CASE tag WHEN 'magnet' THEN 0 WHEN 'pan' THEN 1 WHEN 'video' THEN 2"
        . " WHEN 'read' THEN 3 WHEN 'tool' THEN 4 WHEN 'music' THEN 5 ELSE 6 END ASC,"
        // 带站内搜模板的排前面：点了直接出这个词的结果，不用让用户自己在站里再敲一遍
        . " (qurl = '') ASC,"
        . ' hits DESC, sort ASC, id ASC LIMIT ' . max(1, min(1000, $limit));
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll() ?: [];
}
