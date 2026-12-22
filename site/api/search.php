<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌​​‌​‌​‌‌​​​​‌​‌‌‌​​‌​​‌‌​​​‌‌​‌‌​‌​​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
/**
 * 在下 Zaixia · 资源聚合搜索 API
 * Holin 2026-12
 *
 * GET /api/search.php?q=关键词&src=all&limit=40
 * 返回 {code,q,translated,total,elapsed,items[]}
 *
 * 架构要点：
 *  1. 国内手机网络无法直连任何磁力索引站，必须由本站（香港）代理出口
 *  2. 索引站对中文关键词普遍无效（apibay 会忽略中文回吐热门列表），故中文先映射为外文片名
 *  3. 映射三级兜底：内置高频别名表(0 网络) → 维基百科 langlinks → Wikidata 实体标签
 *  4. 源查询走 curl_multi 并行，整体预算控制在 8 秒内，避免 php-fpm 超时
 *  5. 10 分钟文件缓存 + 单文件滑动窗口限流
 *
 * 相关性模型（v2，2026-12 重写）：
 *  索引站只做「子串匹配」，搜 The Knockout 会把泰森那档同名拳击节目一并吐出来。
 *  所以命中之后必须再过一道本地评分：
 *    · 硬门槛：标题里必须连续出现目标片名，否则直接丢
 *    · 领衔位：片名出现在标题最前面 +60；被别的名字顶在前面则逐个 token 扣分
 *      （Mike.Tyson.The.Knockout... = 前面压了 2 个 token，扣到负分）
 *    · 年份：与作品首播年一致 +30，出现别的年份 -15（软信号，不作为硬过滤，防误杀）
 *    · 集数标记、分辨率、片源质量、做种数按对数小幅加权
 *  分数过低整条剔除；若剔除后为空则自动放宽一轮，宁可退回旧行为也不给「搜不到」。
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const CACHE_DIR = __DIR__ . '/cache';
/**
 * 缓存版本参与 key。绑到本文件的 mtime 上：
 * 每次部署覆盖文件，mtime 变化 → key 变化 → 旧缓存自动失效。
 * 手工维护版本号太容易忘，忘了就会出现「改了评分逻辑但返回旧结果」。
 */
define('CACHE_VER', 'v' . (string)@filemtime(__FILE__));
const CACHE_TTL = 600;
const RATE_MAX  = 30;   // 每 IP 每分钟
const UA        = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

/** 低于此分视为不相关，整条丢弃 */
const SCORE_FLOOR = 25;

/**
 * 成人内容黑名单：solid / bt4g 这类全量索引会把露骨内容一并吐出来。
 * 只收高置信词，避免误伤 Sex Education、Adult Swim 这类正经作品。
 */
const BLOCK_WORDS = [
    '杏吧', '母狗', '约炮', '无码', '里番', '肉番', '成人影片', '成人视频', '情色',
    'porn', 'xxx', 'hentai', 'brazzers', 'milf', 'creampie', 'x-art', 'uncensored jav',
];

/**
 * 导流垃圾条目：不是作品，是把片名塞进标题骗点击的"地址发布页"。
 * 这类种子做种特别高（几百），又因为是常见片名而拿到满分相关度，
 * 永远霸占第一屏——用户点下去下的是一张网址图，等于白下。
 * 与 BLOCK_WORDS（内容违规）分开维护，避免为了清广告把正常片名也误伤。
 */
const JUNK_WORDS = [
    '地址发布页', '收藏不迷路', '永久域名', '防走失', '最新网址', '最新地址',
    '获取最新地址', '关注公众号', '加微信', 'qq群', '域名发布', '永不迷路',
];

/**
 * 高频中文作品别名表：[外文名, 首播年, 类型]
 * 年份只作加权信号，填错也不会把正确结果过滤掉，但填对能显著压住同名异物。
 */
const ALIAS = [
    // —— 剧集 ——
    '狂飙'             => ['The Knockout', 2023, 'tv'],
    '三体'             => ['Three-Body', 2023, 'tv'],
    '繁花'             => ['Blossoms Shanghai', 2023, 'tv'],
    '漫长的季节'       => ['The Long Season', 2023, 'tv'],
    '隐秘的角落'       => ['The Bad Kids', 2020, 'tv'],
    '甄嬛传'           => ['Empresses in the Palace', 2011, 'tv'],
    '庆余年'           => ['Joy of Life', 2019, 'tv'],
    '琅琊榜'           => ['Nirvana in Fire', 2015, 'tv'],
    '白夜追凶'         => ['Day and Night', 2017, 'tv'],
    '沉默的真相'       => ['The Long Night', 2020, 'tv'],
    '长安十二时辰'     => ['The Longest Day in Chang\'an', 2019, 'tv'],
    '知否知否'         => ['The Story of Ming Lan', 2018, 'tv'],
    '都挺好'           => ['All Is Well', 2019, 'tv'],
    '开端'             => ['Reset', 2022, 'tv'],
    '梦华录'           => ['A Dream of Splendor', 2022, 'tv'],
    '苍兰诀'           => ['Love Between Fairy and Devil', 2022, 'tv'],
    '星汉灿烂'         => ['Love Like the Galaxy', 2022, 'tv'],
    '人世间'           => ['A Lifelong Journey', 2022, 'tv'],
    '去有风的地方'     => ['Meet Yourself', 2023, 'tv'],
    '莲花楼'           => ['Mysterious Lotus Casebook', 2023, 'tv'],
    '长相思'           => ['Lost You Forever', 2023, 'tv'],
    '偷偷藏不住'       => ['Hidden Love', 2023, 'tv'],
    '大江大河'         => ['Like a Flowing River', 2018, 'tv'],
    '人民的名义'       => ['In the Name of the People', 2017, 'tv'],
    '山海情'           => ['Minning Town', 2021, 'tv'],
    '觉醒年代'         => ['The Age of Awakening', 2021, 'tv'],
    '我的阿勒泰'       => ['To the Wonder', 2024, 'tv'],
    '墨雨云间'         => ['The Double', 2024, 'tv'],
    '苍穹浩瀚'         => ['The Expanse', 2015, 'tv'],

    // —— 电影 ——
    '流浪地球'         => ['The Wandering Earth', 2019, 'movie'],
    '让子弹飞'         => ['Let the Bullets Fly', 2010, 'movie'],
    '无间道'           => ['Infernal Affairs', 2002, 'movie'],
    '霸王别姬'         => ['Farewell My Concubine', 1993, 'movie'],
    '卧虎藏龙'         => ['Crouching Tiger Hidden Dragon', 2000, 'movie'],
    '我不是药神'       => ['Dying to Survive', 2018, 'movie'],
    '唐人街探案'       => ['Detective Chinatown', 2015, 'movie'],
    '哪吒'             => ['Ne Zha', 2019, 'movie'],
    '战狼'             => ['Wolf Warrior', 2015, 'movie'],
    '你好李焕英'       => ['Hi Mom', 2021, 'movie'],
    '长津湖'           => ['The Battle at Lake Changjin', 2021, 'movie'],
    '满江红'           => ['Full River Red', 2023, 'movie'],
    '热辣滚烫'         => ['YOLO', 2024, 'movie'],
    '功夫'             => ['Kung Fu Hustle', 2004, 'movie'],
    '美人鱼'           => ['The Mermaid', 2016, 'movie'],
    '芳华'             => ['Youth', 2017, 'movie'],
    '活着'             => ['To Live', 1994, 'movie'],
    '花样年华'         => ['In the Mood for Love', 2000, 'movie'],
    '英雄'             => ['Hero', 2002, 'movie'],
    '影'               => ['Shadow', 2018, 'movie'],
    '封神'             => ['Creation of the Gods', 2023, 'movie'],
    '消失的她'         => ['Lost in the Stars', 2023, 'movie'],
    '孤注一掷'         => ['No More Bets', 2023, 'movie'],
    '坚如磐石'         => ['Under the Light', 2023, 'movie'],
    '八角笼中'         => ['Never Say Never', 2023, 'movie'],
    '三大队'           => ['Endless Journey', 2023, 'movie'],
    '年会不能停'       => ['Johnny Keep Walking', 2023, 'movie'],
    '抓娃娃'           => ['Successor', 2024, 'movie'],
    '第二十条'         => ['Article 20', 2024, 'movie'],
    '飞驰人生'         => ['Pegasus', 2019, 'movie'],
    '罗小黑战记'       => ['The Legend of Hei', 2019, 'movie'],
    '白蛇'             => ['White Snake', 2019, 'movie'],
    '大鱼海棠'         => ['Big Fish and Begonia', 2016, 'movie'],
    '大圣归来'         => ['Monkey King Hero Is Back', 2015, 'movie'],
    '姜子牙'           => ['Jiang Ziya', 2020, 'movie'],
    '熊出没'           => ['Boonie Bears', 2014, 'movie'],

    // —— 海外热门：漫威 ——
    '复仇者联盟'       => ['Avengers', 2012, 'movie'],
    '复仇者联盟2'      => ['Avengers Age of Ultron', 2015, 'movie'],
    '复仇者联盟3'      => ['Avengers Infinity War', 2018, 'movie'],
    '复仇者联盟4'      => ['Avengers Endgame', 2019, 'movie'],
    '复仇者联盟5'      => ['Avengers Doomsday', 2026, 'movie'],
    '终局之战'         => ['Avengers Endgame', 2019, 'movie'],
    '无限战争'         => ['Avengers Infinity War', 2018, 'movie'],
    '奥创纪元'         => ['Avengers Age of Ultron', 2015, 'movie'],
    '钢铁侠'           => ['Iron Man', 2008, 'movie'],
    '美国队长'         => ['Captain America', 2011, 'movie'],
    '雷神'             => ['Thor', 2011, 'movie'],
    '蜘蛛侠'           => ['Spider-Man', 2002, 'movie'],
    '黑豹'             => ['Black Panther', 2018, 'movie'],
    '奇异博士'         => ['Doctor Strange', 2016, 'movie'],
    '银河护卫队'       => ['Guardians of the Galaxy', 2014, 'movie'],
    '蚁人'             => ['Ant-Man', 2015, 'movie'],
    '死侍'             => ['Deadpool', 2016, 'movie'],
    '金刚狼'           => ['The Wolverine', 2013, 'movie'],
    'X战警'            => ['X-Men', 2000, 'movie'],
    '毒液'             => ['Venom', 2018, 'movie'],
    '惊奇队长'         => ['Captain Marvel', 2019, 'movie'],
    '尚气'             => ['Shang-Chi', 2021, 'movie'],
    '永恒族'           => ['Eternals', 2021, 'movie'],

    // —— 经典华语片（港台老片，源站多是外文名） ——
    '张三丰'           => ['The Tai Chi Master', 1993, 'movie'],
    '叶问'             => ['Ip Man', 2008, 'movie'],
    '卧虎藏龙'         => ['Crouching Tiger Hidden Dragon', 2000, 'movie'],
    '英雄本色'         => ['A Better Tomorrow', 1986, 'movie'],
    '无间道'           => ['Infernal Affairs', 2002, 'movie'],
    '霸王别姬'         => ['Farewell My Concubine', 1993, 'movie'],
    '大话西游'         => ['A Chinese Odyssey', 1995, 'movie'],
    '少林足球'         => ['Shaolin Soccer', 2001, 'movie'],
    '唐伯虎点秋香'     => ['Flirting Scholar', 1993, 'movie'],
    '金陵十三钗'       => ['The Flowers of War', 2011, 'movie'],
    '一代宗师'         => ['The Grandmaster', 2013, 'movie'],

    // —— 海外热门：DC ——
    '蝙蝠侠'           => ['Batman', 2022, 'movie'],
    '超人'             => ['Superman', 1978, 'movie'],
    '神奇女侠'         => ['Wonder Woman', 2017, 'movie'],
    '海王'             => ['Aquaman', 2018, 'movie'],
    '正义联盟'         => ['Justice League', 2017, 'movie'],
    '小丑'             => ['Joker', 2019, 'movie'],
    '自杀小队'         => ['Suicide Squad', 2016, 'movie'],
    '闪电侠'           => ['The Flash', 2023, 'movie'],

    // —— 海外热门：科幻与经典 ——
    '沙丘'             => ['Dune', 2021, 'movie'],
    '阿凡达'           => ['Avatar', 2009, 'movie'],
    '泰坦尼克号'       => ['Titanic', 1997, 'movie'],
    '盗梦空间'         => ['Inception', 2010, 'movie'],
    '星际穿越'         => ['Interstellar', 2014, 'movie'],
    '黑客帝国'         => ['The Matrix', 1999, 'movie'],
    '指环王'           => ['The Lord of the Rings', 2001, 'movie'],
    '霍比特人'         => ['The Hobbit', 2012, 'movie'],
    '哈利波特'         => ['Harry Potter', 2001, 'movie'],
    '变形金刚'         => ['Transformers', 2007, 'movie'],
    '速度与激情'       => ['Fast & Furious', 2001, 'movie'],
    '碟中谍'           => ['Mission: Impossible', 1996, 'movie'],
    '加勒比海盗'       => ['Pirates of the Caribbean', 2003, 'movie'],
    '侏罗纪世界'       => ['Jurassic World', 2015, 'movie'],
    '侏罗纪公园'       => ['Jurassic Park', 1993, 'movie'],
    '终结者'           => ['The Terminator', 1984, 'movie'],
    '异形'             => ['Alien', 1979, 'movie'],
    '星球大战'         => ['Star Wars', 1977, 'movie'],
    '教父'             => ['The Godfather', 1972, 'movie'],
    '肖申克的救赎'     => ['The Shawshank Redemption', 1994, 'movie'],
    '阿甘正传'         => ['Forrest Gump', 1994, 'movie'],
    '楚门的世界'       => ['The Truman Show', 1998, 'movie'],
    '搏击俱乐部'       => ['Fight Club', 1999, 'movie'],
    '当幸福来敲门'     => ['The Pursuit of Happyness', 2006, 'movie'],

    // —— 动画电影 ——
    '疯狂动物城'       => ['Zootopia', 2016, 'movie'],
    '冰雪奇缘'         => ['Frozen', 2013, 'movie'],
    '玩具总动员'       => ['Toy Story', 1995, 'movie'],
    '狮子王'           => ['The Lion King', 1994, 'movie'],
    '海底总动员'       => ['Finding Nemo', 2003, 'movie'],
    '寻梦环游记'       => ['Coco', 2017, 'movie'],
    '千与千寻'         => ['Spirited Away', 2001, 'movie'],
    '你的名字'         => ['Your Name', 2016, 'movie'],
    '天气之子'         => ['Weathering with You', 2019, 'movie'],
    '铃芽之旅'         => ['Suzume', 2022, 'movie'],
    '灌篮高手'         => ['The First Slam Dunk', 2022, 'movie'],

    // —— 日漫 ——
    '鬼灭之刃'         => ['Demon Slayer', 2019, 'tv'],
    '进击的巨人'       => ['Attack on Titan', 2013, 'tv'],
    '火影忍者'         => ['Naruto', 2002, 'tv'],
    '海贼王'           => ['One Piece', 1999, 'tv'],
    '名侦探柯南'       => ['Detective Conan', 1996, 'tv'],
    '咒术回战'         => ['Jujutsu Kaisen', 2020, 'tv'],
    '电锯人'           => ['Chainsaw Man', 2022, 'tv'],
    '间谍过家家'       => ['Spy x Family', 2022, 'tv'],
    '孤独摇滚'         => ['Bocchi the Rock', 2022, 'tv'],
    '排球少年'         => ['Haikyuu', 2014, 'tv'],
    '我的英雄学院'     => ['My Hero Academia', 2016, 'tv'],
    '龙珠'             => ['Dragon Ball', 1986, 'tv'],
];

/* ---------- 基础设施 ---------- */

function out(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $msg, int $code = 1, int $status = 200): void {
    out(['code' => $code, 'msg' => $msg, 'items' => [], 'translated' => [], 'total' => 0], $status);
}

function ensureDir(string $dir): bool {
    if (is_dir($dir)) return is_writable($dir);
    return @mkdir($dir, 0755, true);
}

function clientIp(): string {
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) return trim(explode(',', (string)$_SERVER[$k])[0]);
    }
    return '0.0.0.0';
}

/** 单文件滑动窗口限流：{ip: [ts...]} */
function rateLimit(): bool {
    if (!ensureDir(CACHE_DIR)) return true;
    $f   = CACHE_DIR . '/_rate.json';
    $now = time();
    $db  = [];
    if (is_file($f)) {
        $raw = @file_get_contents($f);
        $db  = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        if (!is_array($db)) $db = [];
    }
    $ip = clientIp();
    $hits = array_values(array_filter((array)($db[$ip] ?? []), fn($t) => $now - (int)$t < 60));
    if (count($hits) >= RATE_MAX) return false;
    $hits[] = $now;
    $db[$ip] = $hits;

    // 顺手回收冷 IP，避免文件无限膨胀
    if (count($db) > 400) {
        foreach ($db as $k => $v) {
            $v = array_filter((array)$v, fn($t) => $now - (int)$t < 60);
            if (!$v) unset($db[$k]); else $db[$k] = array_values($v);
        }
    }
    @file_put_contents($f, json_encode($db), LOCK_EX);
    return true;
}

function curlOpts(string $url, int $timeout): array {
    return [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => UA,
        CURLOPT_HTTPHEADER     => ['Accept-Language: zh-CN,zh;q=0.9,en;q=0.8'],
    ];
}

function grab(string $url, int $timeout = 5): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, curlOpts($url, $timeout));
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($body) || $body === '' || $code >= 400) return null;
    return $body;
}

/** 并行抓取一批 URL，返回 [key => body|null]，整体受 $timeout 约束 */
function multiGrab(array $urls, int $timeout = 6): array {
    if (!$urls) return [];
    $mh = curl_multi_init();
    $hs = [];
    foreach ($urls as $key => $u) {
        $ch = curl_init();
        $opts = curlOpts($u, $timeout);
        unset($opts[CURLOPT_URL]);
        curl_setopt_array($ch, $opts);
        curl_setopt($ch, CURLOPT_URL, $u);
        curl_multi_add_handle($mh, $ch);
        $hs[$key] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 0.2);
    } while ($running > 0 && $status === CURLM_OK);

    $result = [];
    foreach ($hs as $key => $ch) {
        $body = curl_multi_getcontent($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $result[$key] = (is_string($body) && $body !== '' && $code < 400) ? $body : null;
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $result;
}

/* ---------- 中文片名 -> 外文片名 ---------- */

function cleanTitle(string $q): string {
    $s = $q;
    $s = preg_replace('/\s*(第[一二三四五六七八九十\d]+季|Season\s*\d+|S\d{1,2})\b/iu', '', $s) ?? $s;
    $s = preg_replace('/\s*[\(（\[【]?\s*(19|20)\d{2}\s*[\)）\]】]?\s*/u', ' ', $s) ?? $s;
    $s = preg_replace('/\s*(高清|蓝光|超清|中字|国语|粤语|完整版|未删减|4K|1080p?|720p?|2160p?)\s*/iu', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
}

/** 用户自己写了年份就用它 */
function yearHint(string $q): int {
    if (preg_match('/(19|20)\d{2}/', $q, $m)) {
        $y = (int)$m[0];
        if ($y >= 1900 && $y <= 2100) return $y;
    }
    return 0;
}

function wikiEnTitle(string $title, int $timeout = 4): ?string {
    $base = 'https://zh.wikipedia.org/w/api.php?action=query&format=json&prop=langlinks&lllang=en&redirects=1&titles=';
    $body = grab($base . rawurlencode($title), $timeout);
    if ($body === null) return null;
    $j = json_decode($body, true);
    if (!is_array($j)) return null;

    foreach (($j['query']['pages'] ?? []) as $p) {
        if (!empty($p['langlinks'][0]['*'])) return (string)$p['langlinks'][0]['*'];
    }
    // 被重定向（如 三体 -> 三體）时，对目标再查一次
    $target = $j['query']['redirects'][0]['to'] ?? null;
    if ($target && $target !== $title) {
        $body2 = grab($base . rawurlencode($target), $timeout);
        if ($body2 !== null) {
            $j2 = json_decode($body2, true);
            if (is_array($j2)) {
                foreach (($j2['query']['pages'] ?? []) as $p) {
                    if (!empty($p['langlinks'][0]['*'])) return (string)$p['langlinks'][0]['*'];
                }
            }
        }
    }
    return null;
}

function wikidataEnLabel(string $title, int $timeout = 4): ?string {
    $u = 'https://www.wikidata.org/w/api.php?action=wbsearchentities&format=json&language=zh&uselang=zh&limit=2&search='
       . rawurlencode($title);
    $body = grab($u, $timeout);
    if ($body === null) return null;
    $j = json_decode($body, true);
    $ids = [];
    foreach (($j['search'] ?? []) as $s) {
        if (!empty($s['id'])) $ids[] = (string)$s['id'];
    }
    if (!$ids) return null;

    $u2 = 'https://www.wikidata.org/w/api.php?action=wbgetentities&format=json&props=labels&languages=en&ids='
        . implode('|', $ids);
    $body2 = grab($u2, $timeout);
    if ($body2 === null) return null;
    $j2 = json_decode($body2, true);
    foreach (($j2['entities'] ?? []) as $e) {
        if (!empty($e['labels']['en']['value'])) return (string)$e['labels']['en']['value'];
    }
    return null;
}

/**
 * 综合映射：内置表 → 维基 → Wikidata
 * 返回目标列表，每项 ['title'=>外文名, 'year'=>首播年(0 未知), 'cjk'=>是否中文]
 */
function translateTitle(string $q): array {
    $clean = cleanTitle($q);
    $hint  = yearHint($q);

    // 1) 内置别名表，零网络延迟。用长度倒序找最长匹配，避免「三体」吃掉「三体前传」
    $keys = array_keys(ALIAS);
    usort($keys, fn($a, $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
    foreach ($keys as $cn) {
        if ($clean === $cn || mb_strpos($clean, $cn) !== false) {
            [$en, $year, ] = ALIAS[$cn];
            return [['title' => $en, 'year' => $hint ?: (int)$year, 'cjk' => false]];
        }
    }

    $out = [];
    $en = wikiEnTitle($clean);
    if (!$en) $en = wikidataEnLabel($clean);
    if (!$en && $clean !== $q) $en = wikiEnTitle($q);
    if ($en) $out[] = ['title' => $en, 'year' => $hint, 'cjk' => false];
    return $out;
}

/* ---------- 相关性评分 ---------- */

/** 归一化：小写、方括号/分隔符统一成空格 */
function normName(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    $s = preg_replace('/[\[\]\(\)\{\}【】（）《》]/u', ' ', $s) ?? $s;
    $s = preg_replace('/[._\-+,:;!?\/\\\\|]+/u', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
}

function episodeOf(string $name): int {
    if (preg_match('/\bS\d{1,2}\s?E(\d{1,4})\b/i', $name, $m)) return (int)$m[1];
    if (preg_match('/第\s?(\d{1,4})\s?[集话話]/u', $name, $m)) return (int)$m[1];
    if (preg_match('/\bEP?\s?(\d{1,4})\b/i', $name, $m)) return (int)$m[1];
    // 「- 01 [1080p]」这类裸集号：必须紧跟方括号，否则会把 DTS-HD MA 5 1 的声道号当成第 5 集
    if (preg_match('/[\s\-](\d{1,3})\s*[\[\]]/', $name, $m)) return (int)$m[1];
    return 0;
}

/**
 * 给一条种子名打分。
 * @return array{0:int,1:int,2:string} 分数、集号、匹配到的目标片名（归一化）
 */
function scoreName(string $name, array $targets): array {
    $nt   = ' ' . normName($name) . ' ';
    $best = -999;
    $bestEp = 0;
    $bestTitle = '';

    foreach ($targets as $t) {
        $title = $t['title'];
        $cjk   = !empty($t['cjk']);
        $year  = (int)($t['year'] ?? 0);
        $needle = ' ' . normName($title) . ' ';

        $pos = mb_strpos($nt, $needle);
        if ($pos === false) {
            /*
             * 连续匹配不到，退一步看实词是否都出现——但必须挨得足够近。
             * 只放宽「顺序与噪声」不放宽「距离」：
             *   Three-Body            vs Three Housewives and a Body   → 词距 4 > 2，拒绝
             *   Joy of Life           vs Life of Pi ... Joy            → 词距 13 > 2，拒绝
             *   The Long Season       vs The Long Song Season 1        → 词距 3 > 2，拒绝
             */
            $toks = [];
            foreach (preg_split('/\s+/', trim(normName($title))) ?: [] as $w) {
                if ($w === '' || mb_strlen($w, 'UTF-8') < 3) continue;
                if (in_array($w, ['the', 'and', 'for', 'with'], true)) continue;
                $toks[] = $w;
            }
            if (!$toks) continue;

            $nameToks = preg_split('/\s+/', trim($nt)) ?: [];
            $idx = [];
            foreach ($toks as $w) {
                $p = array_search($w, $nameToks, true);
                if ($p === false || $p === null) { $idx = []; break; }
                $idx[] = (int)$p;
            }
            if (!$idx) continue;
            // 完全连续时词距恰好等于 n-1，所以上限就是 n-1；再多一个词插进来就不算同一句片名
            if ((max($idx) - min($idx)) > count($toks) - 1) continue;

            $score = 16;          // 拆词命中基础分，靠后续信号抬过阈值
            $beforeTok = 0;
        } else {
            $beforeRaw = trim(mb_substr($nt, 0, (int)$pos));
            $beforeTok = $beforeRaw === '' ? 0 : count(preg_split('/\s+/', $beforeRaw) ?: []);

            if ($cjk) {
                // 中文标题前面常挂字幕组，惩罚要轻
                $score = 50 - min(10, $beforeTok * 2);
            } elseif ($beforeTok === 0) {
                $score = 60;
            } elseif ($beforeTok <= 2) {
                $score = 10 - 12 * $beforeTok;   // 被 1~2 个词顶在前面，基本是别人的作品
            } else {
                $score = -20 - 10 * $beforeTok;
            }
        }

        // 年份：同一部剧可能跨年（S01 2019 / S02 2024），只惩罚差得太远的同名异物
        if ($year > 0) {
            if (preg_match('/\b((?:19|20)\d{2})\b/', $nt, $ym)) {
                $diff = abs((int)$ym[1] - $year);
                if ($diff <= 6)       $score += 28;
                elseif ($diff <= 12)  $score += 6;
                else                  $score -= 45;   // 差了十几年，基本不是这部
            } else {
                $score += 8;    // 没写年份，中性偏正
            }
        }

        // 剧集标记
        $ep = episodeOf($name);
        if ($ep > 0 || stripos($nt, 'complete') !== false || mb_strpos($nt, '全集') !== false) {
            $score += 15;
        }

        /*
         * 单词查询（avatar / interstellar）时，片名后面直接跟年份的才更像作品本体。
         * 借名的衍生剧会写成 "Avatar Seven Havens"，第二段不是年份，靠这条压下去。
         */
        if (!$cjk) {
            $tTok = preg_split('/\s+/', trim(normName($title))) ?: [];
            if (count(array_filter($tTok)) === 1) {
                if (preg_match('/' . preg_quote(trim(normName($title)), '/') . '\s+(?:19|20)\d{2}\b/', $nt)) {
                    $score += 40;
                }
            }
        }

        // 画质 / 片源
        if (preg_match('/\b(1080p|2160p|4k)\b/', $nt)) $score += 8;
        elseif (preg_match('/\b720p\b/', $nt)) $score += 4;
        if (preg_match('/\b(web dl|webdl|webrip|bluray|bdrip|hdrip|hdtv|remux)\b/', $nt)) $score += 5;

        if ($score > $best) {
            $best = $score;
            $bestEp = $ep;
            $bestTitle = normName($title);
        }
    }

    return [$best, $bestEp, $bestTitle];
}

/* ---------- 源解析 ---------- */

function parseApibay(?string $body, int $limit): array {
    if ($body === null) return [];
    $j = json_decode($body, true);
    if (!is_array($j)) return [];

    $rows = [];
    foreach ($j as $r) {
        if (!is_array($r) || empty($r['info_hash']) || empty($r['name'])) continue;
        $id = (string)($r['id'] ?? '');
        // 无结果时官方 API 会回吐热门默认列表(85143823)或 id=0 的空占位，必须剔除
        if ($id === '0' || $id === '85143823') continue;
        $hash = strtoupper((string)$r['info_hash']);
        if (!preg_match('/^[A-F0-9]{40}$/', $hash)) continue;

        $rows[] = [
            'name'     => html_entity_decode((string)$r['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'hash'     => $hash,
            'size'     => (int)($r['size'] ?? 0),
            'seeders'  => (int)($r['seeders'] ?? 0),
            'leechers' => (int)($r['leechers'] ?? 0),
            'source'   => 'apibay',
            'files'    => (int)($r['num_files'] ?? 0),
        ];
        if (count($rows) >= $limit) break;
    }
    return $rows;
}

function parseNyaa(?string $body, int $limit): array {
    if ($body === null) return [];
    if (!preg_match_all('/<item>(.*?)<\/item>/s', $body, $m)) return [];

    $mult = ['B' => 1, 'KIB' => 1024, 'MIB' => 1048576, 'GIB' => 1073741824, 'TIB' => 1099511627776];
    $rows = [];
    foreach ($m[1] as $item) {
        $title = null; $hash = null; $size = 0; $seed = 0; $leech = 0;
        if (preg_match('/<title>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/title>/s', $item, $t)) {
            $title = html_entity_decode(trim($t[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (preg_match('/<nyaa:infoHash>([A-Fa-f0-9]{40})<\/nyaa:infoHash>/', $item, $h)) {
            $hash = strtoupper($h[1]);
        }
        if (preg_match('/<nyaa:size>([\d.]+)\s*(B|KiB|MiB|GiB|TiB)<\/nyaa:size>/i', $item, $s)) {
            $size = (int)round(((float)$s[1]) * ($mult[strtoupper($s[2])] ?? 1));
        }
        if (preg_match('/<nyaa:seeders>(\d+)<\/nyaa:seeders>/', $item, $sd)) $seed = (int)$sd[1];
        if (preg_match('/<nyaa:leechers>(\d+)<\/nyaa:leechers>/', $item, $lc)) $leech = (int)$lc[1];

        if (!$title || !$hash) continue;
        $rows[] = [
            'name' => $title, 'hash' => $hash, 'size' => $size,
            'seeders' => $seed, 'leechers' => $leech, 'source' => 'nyaa', 'files' => 0,
        ];
        if (count($rows) >= $limit) break;
    }
    return $rows;
}

/* ---------- 结果成型 ---------- */

/**
 * YTS（movies-api.accel.li）：欧美电影库，自带多清晰度，做种数真实。
 * 返回结构 data.movies[].torrents[]，一个清晰度算一条结果。
 */
function parseYts(?string $body, int $limit): array {
    if (!$body) return [];
    $j = json_decode($body, true);
    $movies = $j['data']['movies'] ?? [];
    $out = [];
    foreach ($movies as $m) {
        $long = (string)($m['title_long'] ?? $m['title'] ?? '');
        foreach (($m['torrents'] ?? []) as $t) {
            $h = strtolower((string)($t['hash'] ?? ''));
            if (strlen($h) !== 40) continue;
            $q = (string)($t['quality'] ?? '');
            $out[] = [
                'hash'     => $h,
                'name'     => trim($long . ($q !== '' ? ' [' . $q . ']' : '')),
                'size'     => (int)($t['size_bytes'] ?? 0),
                'seeders'  => (int)($t['seeds'] ?? 0),
                'leechers' => (int)($t['peers'] ?? 0),
                'source'   => 'yts',
                'files'    => 0,
            ];
            if (count($out) >= $limit) return $out;
        }
    }
    return $out;
}

/**
 * torrents-csv：DHT 抓取的全量索引，冷门老片命中率高。
 * 注意：只支持拉丁字母，中文关键词会返回空数组（实测）。
 */
function parseCsv(?string $body, int $limit): array {
    if (!$body) return [];
    $j = json_decode($body, true);
    $out = [];
    foreach (($j['torrents'] ?? []) as $t) {
        $h = strtolower((string)($t['infohash'] ?? ''));
        if (strlen($h) !== 40) continue;
        $out[] = [
            'hash'     => $h,
            'name'     => (string)($t['name'] ?? ''),
            'size'     => (int)($t['size_bytes'] ?? 0),
            'seeders'  => (int)($t['seeders'] ?? 0),
            'leechers' => (int)($t['leechers'] ?? 0),
            'source'   => 'csv',
            'files'    => 0,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * SolidTorrents：通用聚合，实测支持中文关键词。
 * category 只留视频类，挡掉「LEGO 复仇者联盟」这种同名游戏包。
 */
function parseSolid(?string $body, int $limit): array {
    if (!$body) return [];
    $j = json_decode($body, true);
    $out = [];
    foreach (($j['results'] ?? []) as $t) {
        $h = strtolower((string)($t['infohash'] ?? ''));
        if (strlen($h) !== 40) continue;
        $cat = (int)($t['category'] ?? 0);
        if ($cat !== 0 && $cat !== 1) continue;   // 1 = Video
        $out[] = [
            'hash'     => $h,
            'name'     => (string)($t['title'] ?? ''),
            'size'     => (int)($t['size'] ?? 0),
            'seeders'  => (int)($t['seeders'] ?? 0),
            'leechers' => (int)($t['leechers'] ?? 0),
            'source'   => 'solid',
            'files'    => 0,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * BT4G：DHT 索引站，RSS 里的 link 直接就是 magnet，实测支持中文。
 * 不带做种数，排序时靠后，作为覆盖面补充。
 */
function parseBt4g(?string $body, int $limit): array {
    if (!$body) return [];
    if (!preg_match_all('/<item>(.*?)<\/item>/s', $body, $mm)) return [];
    $out = [];
    foreach ($mm[1] as $item) {
        if (!preg_match('/<title>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/title>/s', $item, $tm)) continue;
        $name = html_entity_decode(trim($tm[1]), ENT_QUOTES, 'UTF-8');
        if (!preg_match('/btih:([A-Fa-f0-9]{40})/', $item, $hm)) continue;
        $size = 0;
        if (preg_match('/<size>(\d+)<\/size>/', $item, $sm)) $size = (int)$sm[1];
        $out[] = [
            'hash'     => strtolower($hm[1]),
            'name'     => $name,
            'size'     => $size,
            'seeders'  => 0,
            'leechers' => 0,
            'source'   => 'bt4g',
            'files'    => 0,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/** base32 的 20 字节 infoHash 转标准 40 位 hex */
function b32ToHex(string $s): string {
    $map = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s   = strtoupper($s);
    $bits = '';
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $p = strpos($map, $s[$i]);
        if ($p === false) continue;
        $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
    }
    $hex = '';
    for ($i = 0, $n = strlen($bits) - 7; $i < $n; $i += 8) {
        $hex .= str_pad(dechex(bindec(substr($bits, $i, 8))), 2, '0', STR_PAD_LEFT);
    }
    return $hex;
}

/**
 * 动漫花园（dmhy）：华语动漫与日漫字幕组的大本营，中文关键词直接命中。
 * 磁力是 base32 编码的 infoHash，需要转 hex 才能拼标准 magnet。
 */
function parseDmhy(?string $body, int $limit): array {
    if (!$body) return [];
    if (!preg_match_all('/<item>(.*?)<\/item>/s', $body, $mm)) return [];
    $out = [];
    foreach ($mm[1] as $item) {
        if (!preg_match('/<title>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/title>/s', $item, $tm)) continue;
        $name = html_entity_decode(trim($tm[1]), ENT_QUOTES, 'UTF-8');
        if (!preg_match('/btih:([A-Za-z2-7]{32})/', $item, $bm)) continue;
        $h = b32ToHex($bm[1]);
        if (strlen($h) !== 40) continue;
        $size = 0;
        if (preg_match('/<enclosure[^>]*length="(\d+)"/', $item, $sm)) $size = (int)$sm[1];
        $out[] = [
            'hash'     => $h,
            'name'     => $name,
            'size'     => $size,
            'seeders'  => 0,
            'leechers' => 0,
            'source'   => 'dmhy',
            'files'    => 0,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * BitSearch（bitsearch.eu）：DHT 索引，实测中英文都能直接命中。
 * 列表行给的是 /download/torrent/<HASH>?title=<名称>，同一行还带官方 magnet。
 * 体积靠行内体积文本反查（窗口 1600 字，跨行概率低），抓不到就记 0，排序层自然压后。
 */
function parseBitsearch(?string $body, int $limit): array {
    if (!$body) return [];
    if (!preg_match_all('#/download/torrent/([A-Fa-f0-9]{40})\?title=([^"&]{1,400})#', $body, $mm, PREG_SET_ORDER)) return [];

    $mult = ['B' => 1, 'KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824, 'TB' => 1099511627776];
    $out = [];
    $seen = [];
    foreach ($mm as $m) {
        $h = strtolower($m[1]);
        if (isset($seen[$h])) continue;
        $seen[$h] = 1;

        $name = trim(preg_replace('/\s+/', ' ',
            rawurldecode(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        if ($name === '') continue;

        // 以本条链接位置为锚，往后取一段找体积
        $pos  = (int)strpos($body, $m[0]);
        $win  = substr($body, $pos, 1600);
        $size = 0;
        if (preg_match('/>\s*(\d+(?:\.\d+)?)\s*(TB|GB|MB|KB|B)\s*</i', $win, $s)) {
            $size = (int)round(((float)$s[1]) * ($mult[strtoupper($s[2])] ?? 1));
        }

        $out[] = [
            'hash' => $h, 'name' => $name, 'size' => $size,
            'seeders' => 0, 'leechers' => 0, 'source' => 'bitsearch', 'files' => 0,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * Knaben（knaben.org）：多 tracker 聚合索引，中英文都能命中，URL 里直接带做种排序。
 * 行结构：<tr data-id="<40hex>"> ... <a title="名称" href="magnet:?...">
 * 体积取行内的「1.9 GB」文本；做种数在独立数字列里，取行内纯数字 td：
 * 正好 2 个当 seeders/leechers，1 个当 seeders，其它情况记 0（宁可空着也不编数）。
 */
function parseKnaben(?string $body, int $limit): array {
    if (!$body) return [];
    if (!preg_match_all('#<tr[^>]*data-id="([a-f0-9]{40})"[^>]*>(.*?)</tr>#is', $body, $mm, PREG_SET_ORDER)) return [];

    $mult = ['B' => 1, 'KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824, 'TB' => 1099511627776];
    $out = [];
    foreach ($mm as $m) {
        $h   = strtolower($m[1]);
        $row = $m[2];

        $name = '';
        if (preg_match('/<a[^>]+title="([^"]{3,300})"/', $row, $t)) {
            $name = html_entity_decode($t[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } elseif (preg_match('/btih:[a-f0-9]{40}[^"]*?[&?](?:amp;)?dn=([^"&]+)/i', $row, $d)) {
            $name = rawurldecode(str_replace('+', ' ', $d[1]));
        }
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '') continue;

        $size = 0;
        if (preg_match('/>\s*(\d+(?:\.\d+)?)\s*(TB|GB|MB|KB)\s*</i', $row, $s)) {
            $size = (int)round(((float)$s[1]) * ($mult[strtoupper($s[2])] ?? 1));
        }

        $seed = 0; $leech = 0;
        if (preg_match_all('/<td[^>]*>\s*(\d{1,6})\s*<\/td>/', $row, $tds)) {
            $nums = $tds[1];
            if (count($nums) === 2) { $seed = (int)$nums[0]; $leech = (int)$nums[1]; }
            elseif (count($nums) === 1) { $seed = (int)$nums[0]; }
        }

        $out[] = [
            'hash' => $h, 'name' => $name, 'size' => $size,
            'seeders' => $seed, 'leechers' => $leech, 'source' => 'knaben', 'files' => 0,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * TPB（thepiratebay10.org）：资源库里「海盗湾」这类站的镜像，搜索结果页直接吐 magnet。
 * 行结构：<tr><td class="vertTh">分类</td><td><a href="/torrent/ID/名称">名称</a></td>
 * <td>日期</td><td><a href="magnet:...">…</td><td align="right">1.36 GiB</td>
 * <td align="right">49</td><td align="right">5</td><td>发布者</td></tr>
 * 中文词实测也能命中，做种数是真的，所以能直接参与排序。
 */
function parseTpb(?string $body, int $limit): array {
    if (!$body) return [];
    if (!preg_match_all('#<tr>\s*<td class="vertTh">.*?</tr>#is', $body, $mm)) return [];

    $mult = ['B' => 1, 'KIB' => 1024, 'MIB' => 1048576, 'GIB' => 1073741824,
             'TIB' => 1099511627776, 'KB' => 1024, 'MB' => 1048576,
             'GB' => 1073741824, 'TB' => 1099511627776];
    $out = [];
    $seen = [];
    foreach ($mm[0] as $row) {
        if (!preg_match('/btih:([A-Fa-f0-9]{40})/', $row, $hm)) continue;
        $h = strtolower($hm[1]);
        if (isset($seen[$h])) continue;
        $seen[$h] = 1;

        $name = '';
        if (preg_match('/<a href="[^"]*\/torrent\/[^"]*"[^>]*>([^<]{2,300})<\/a>/', $row, $nm)) {
            $name = html_entity_decode(trim($nm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } elseif (preg_match('/btih:[A-Fa-f0-9]{40}&dn=([^&"]+)/', $row, $dn)) {
            $name = rawurldecode(str_replace('+', ' ', $dn[1]));
        }
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '') continue;

        $size = 0;
        if (preg_match('#<td align="right">\s*(\d+(?:\.\d+)?)&nbsp;(TIB|GIB|MIB|KIB|B)\s*</td>#i', $row, $sm)) {
            $size = (int)round(((float)$sm[1]) * ($mult[strtoupper($sm[2])] ?? 1));
        } elseif (preg_match('#<td align="right">\s*(\d+(?:\.\d+)?)\s+(TiB|GiB|MiB|KiB|B)\s*</td>#i', $row, $sm)) {
            $size = (int)round(((float)$sm[1]) * ($mult[strtoupper($sm[2])] ?? 1));
        }

        $seed = 0; $leech = 0;
        if (preg_match_all('#<td align="right">\s*(\d{1,7})\s*</td>#', $row, $tm)) {
            if (count($tm[1]) >= 2) { $seed = (int)$tm[1][0]; $leech = (int)$tm[1][1]; }
            elseif (count($tm[1]) === 1) { $seed = (int)$tm[1][0]; }
        }

        $out[] = [
            'hash' => $h, 'name' => $name, 'size' => $size,
            'seeders' => $seed, 'leechers' => $leech, 'source' => 'tpb', 'files' => 0,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

/**
 * TorrentKitty（torrentkitty.tv）：老的 DHT 索引，结果页每行都带 magnet，中文名完整。
 * 行结构：<tr><td class="name">名称</td><td class="size">8.39 mb</td>
 * <td class="date">2026-05-18</td><td class="action"><a href="/information/HASH">Detail</a>
 * <a href="magnet:?xt=urn:btih:HASH&dn=...">
 * 注意它不给做种数（行里没有），这里记 0，交给排序层自然压后。
 */
function parseKitty(?string $body, int $limit): array {
    if (!$body) return [];
    if (!preg_match_all('#<tr><td class="name">.*?</tr>#is', $body, $mm)) return [];

    $mult = ['B' => 1, 'KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824, 'TB' => 1099511627776];
    $out = [];
    $seen = [];
    foreach ($mm[0] as $row) {
        if (!preg_match('/btih:([A-Fa-f0-9]{40})/i', $row, $hm)) continue;
        $h = strtolower($hm[1]);
        if (isset($seen[$h])) continue;
        $seen[$h] = 1;

        $name = '';
        if (preg_match('#<td class="name">(.*?)</td>#is', $row, $nm)) {
            $name = html_entity_decode(trim(strip_tags($nm[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '') continue;

        $size = 0;
        if (preg_match('#<td class="size">\s*(\d+(?:\.\d+)?)\s*(TB|GB|MB|KB|B)\s*</td>#i', $row, $sm)) {
            $size = (int)round(((float)$sm[1]) * ($mult[strtoupper($sm[2])] ?? 1));
        }

        $out[] = [
            'hash' => $h, 'name' => $name, 'size' => $size,
            'seeders' => 0, 'leechers' => 0, 'source' => 'kitty', 'files' => 0,
        ];
        if (count($out) >= $limit) break;
    }
    return $out;
}

function isVideoName(string $name): bool {    return (bool)preg_match('/\.(mp4|mkv|mov|webm|m4v|ts|avi|flv|wmv|mpg|mpeg|3gp|m2ts|rmvb|rm)\b/i', $name)
        || (bool)preg_match('/\b(1080p|720p|2160p|4K|BluRay|WEB-?DL|WEBRip|HDTV|HDRip|x264|x265|HEVC|H\.264|H\.265)\b/i', $name);
}

function magnetOf(string $hash, string $name): string {
    static $tr = [
        'udp://tracker.opentrackr.org:1337/announce',
        'udp://open.tracker.cl:1337/announce',
        'udp://tracker.openbittorrent.com:6969/announce',
        'udp://opentracker.i2p.rocks:6969/announce',
        'udp://tracker.torrent.eu.org:451/announce',
    ];
    $m = 'magnet:?xt=urn:btih:' . $hash . '&dn=' . rawurlencode($name);
    foreach ($tr as $t) $m .= '&tr=' . rawurlencode($t);
    return $m;
}

/* ---------- 主流程 ---------- */

$q     = trim((string)($_GET['q'] ?? ''));
$src   = (string)($_GET['src'] ?? 'all');
$limit = (int)($_GET['limit'] ?? 40);

if ($q === '') fail('请输入关键词');
if (mb_strlen($q, 'UTF-8') > 60) fail('关键词过长');
$limit = max(10, min(60, $limit ?: 40));

if (!rateLimit()) fail('请求过于频繁，请稍后再试', 429, 429);

$t0 = microtime(true);

/* 缓存命中直接返回，二次请求 0 耗时 */
$cacheFile = CACHE_DIR . '/' . md5(CACHE_VER . '|' . $q . '|' . $src . '|' . $limit) . '.json';
if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < CACHE_TTL) {
    $cached = @file_get_contents($cacheFile);
    if (is_string($cached) && $cached !== '') {
        $data = json_decode($cached, true);
        if (is_array($data)) {
            $data['cached'] = true;
            out($data);
        }
    }
}

/* 决定检索词 */
$isCJK  = (bool)preg_match('/[\x{4e00}-\x{9fa5}]/u', $q);
$targets = [];
$terms   = [];

if ($isCJK) {
    $targets = translateTitle($q);
    if ($targets) {
        // 外文名投全部源（欧美片库 + DHT 索引）
        $terms[] = ['text' => $targets[0]['title'], 'target' => $targets[0],
                    'apibay' => true, 'nyaa' => true, 'yts' => true, 'csv' => true,
                    'solid' => true, 'bt4g' => true, 'dmhy' => false,
                    'bitsearch' => true, 'knaben' => true, 'tpb' => true, 'kitty' => true];
    }
    // 中文原名：apibay 对中文回吐热门（噪声）、csv 不支持中文（实测空）
    // solid / bt4g 实测能直搜中文，dmhy 是华语动漫字幕组大本营
    // bitsearch / knaben 实测中文原名直接有效（「流浪地球」「周杰伦」都能出真结果）
    $clean = cleanTitle($q);
    $terms[] = ['text' => $clean, 'target' => ['title' => $clean, 'year' => yearHint($q), 'cjk' => true],
                'apibay' => false, 'nyaa' => true, 'yts' => false, 'csv' => false,
                'solid' => true, 'bt4g' => true, 'dmhy' => true,
                'bitsearch' => true, 'knaben' => true, 'tpb' => true, 'kitty' => true];
} else {
    $targets = [['title' => $q, 'year' => yearHint($q), 'cjk' => false]];
    $terms[] = ['text' => $q, 'target' => $targets[0],
                'apibay' => true, 'nyaa' => true, 'yts' => true, 'csv' => true,
                'solid' => true, 'bt4g' => true, 'dmhy' => false,
                'bitsearch' => true, 'knaben' => true, 'tpb' => true, 'kitty' => true];
}

/* 并行发起所有源请求 */
$urls = [];
foreach ($terms as $i => $t) {
    $text = trim((string)$t['text']);
    if ($text === '') continue;
    if (!empty($t['apibay']) && ($src === 'all' || $src === 'apibay')) {
        $urls['apibay|' . $i] = 'https://apibay.org/q.php?q=' . rawurlencode($text) . '&cat=0';
    }
    if (!empty($t['nyaa']) && ($src === 'all' || $src === 'nyaa')) {
        $urls['nyaa|' . $i] = 'https://nyaa.si/?page=rss&q=' . rawurlencode($text) . '&c=0_0&f=0';
    }
    if (!empty($t['yts']) && ($src === 'all' || $src === 'yts')) {
        $urls['yts|' . $i] = 'https://movies-api.accel.li/api/v2/list_movies.json?query_term='
            . rawurlencode($text) . '&limit=30';
    }
    if (!empty($t['csv']) && ($src === 'all' || $src === 'csv')) {
        $urls['csv|' . $i] = 'https://torrents-csv.com/service/search?q=' . rawurlencode($text) . '&size=40';
    }
    if (!empty($t['solid']) && ($src === 'all' || $src === 'solid')) {
        $urls['solid|' . $i] = 'https://solidtorrents.to/api/v1/search?q=' . rawurlencode($text)
            . '&category=all&sort=seeders';
    }
    if (!empty($t['bt4g']) && ($src === 'all' || $src === 'bt4g')) {
        $urls['bt4g|' . $i] = 'https://bt4gprx.com/search?q=' . rawurlencode($text) . '&page=rss';
    }
    if (!empty($t['dmhy']) && ($src === 'all' || $src === 'dmhy')) {
        $urls['dmhy|' . $i] = 'https://share.dmhy.org/topics/rss/rss.xml?keyword=' . rawurlencode($text);
    }
    if (!empty($t['bitsearch']) && ($src === 'all' || $src === 'bitsearch')) {
        $urls['bitsearch|' . $i] = 'https://bitsearch.eu/search?q=' . rawurlencode($text);
    }
    if (!empty($t['knaben']) && ($src === 'all' || $src === 'knaben')) {
        // 路径里带关键词，末尾 0/1/seeders = 第 1 页、按做种降序
        $urls['knaben|' . $i] = 'https://knaben.org/search/' . rawurlencode($text) . '/0/1/seeders';
    }
    // 资源库里的站点：能直抓结果的，就在这里当检索源用（磁力链接直接进原生列表）
    // TPB 末段 200 = 只搜 Video 分类：成人分区在 500，客户端一根都不能出（红线）
    if (!empty($t['tpb']) && ($src === 'all' || $src === 'tpb')) {
        $urls['tpb|' . $i] = 'https://thepiratebay10.org/search/' . rawurlencode($text) . '/1/99/200';
    }
    if (!empty($t['kitty']) && ($src === 'all' || $src === 'kitty')) {
        $urls['kitty|' . $i] = 'https://www.torrentkitty.tv/search/' . rawurlencode($text) . '/';
    }
}

$responses = multiGrab($urls, 7);

/* 解析 + 按 infoHash 去重
 * 源站在前面按做种数排好了，只截 limit 条会漏掉冷门但更对的结果（比如搜 avatar 只拿到新剧），
 * 所以先按 3 倍量解析，交给评分层去筛。
 */
$bucket = [];
foreach ($responses as $key => $body) {
    [$source] = explode('|', $key);
    $take = $limit * 3;
    static $parsers = [
        'apibay' => 'parseApibay',
        'nyaa'   => 'parseNyaa',
        'yts'    => 'parseYts',
        'csv'    => 'parseCsv',
        'solid'  => 'parseSolid',
        'bt4g'   => 'parseBt4g',
        'dmhy'   => 'parseDmhy',
        'bitsearch' => 'parseBitsearch',
        'knaben'    => 'parseKnaben',
        'tpb'       => 'parseTpb',
        'kitty'     => 'parseKitty',
    ];
    $fn   = $parsers[$source] ?? null;
    $rows = $fn ? $fn($body, $take) : [];
    foreach ($rows as $r) {
        $h = $r['hash'];
        if (!isset($bucket[$h])) {
            $bucket[$h] = $r;
        } elseif ((int)$r['seeders'] > (int)$bucket[$h]['seeders']) {
            $bucket[$h]['seeders'] = (int)$r['seeders'];
        }
    }
}

$items = [];
foreach ($bucket as $r) {
    $lower = mb_strtolower((string)$r['name'], 'UTF-8');
    $blocked = false;
    foreach (BLOCK_WORDS as $bw) {
        if (mb_strpos($lower, $bw) !== false) { $blocked = true; break; }
    }
    if ($blocked) continue;
    // 导流条目（"XX.6v电影 地址发布页 收藏不迷路"）：名字里带片名，但内容是一张网址图
    $junk = false;
    foreach (JUNK_WORDS as $jw) {
        if (mb_strpos($lower, $jw) !== false) { $junk = true; break; }
    }
    if ($junk) continue;
    // 标题里塞网址/公众号的（"【更多高清影视请访问 www.9BT0.com】片名…"）：
    // 这类条目普遍 0 做种却按片名拿到满分，一屏能挤掉所有真资源
    if (preg_match('/【[^】]{0,40}(访问|www\.|关注|收藏|公众号)[^】]{0,40}】/iu', (string)$r['name'])) { continue; }

    $r['video']  = isVideoName($r['name']);
    $r['magnet'] = magnetOf($r['hash'], $r['name']);
    [$score, $ep, $group] = scoreName($r['name'], $targets);
    $r['_score'] = $score;
    $r['_ep']    = $ep;
    $r['_group'] = $group;
    $items[]     = $r;
}

/*
 * 排序：相关性分档（25 分一档）→ 同剧聚拢 → 集数升序 → 做种降序
 * 分档而不是纯分数排序，是为了让「同一部剧的 40 集」不被不同分辨率的轻微分差打散。
 */
usort($items, function ($a, $b) {
    // 三档沉底：①视频且有体积/做种 ②非视频但有数据（音乐、文档、合集包）③全无数据
    // bt4g / dmhy 的 RSS 不带体积与做种，客户端只会显示 0 B、0 做种，放第一屏没人敢点；
    // 非视频名（如音乐专辑同名）也压下去，避免「搜剧搜出歌」
    $fa = ((int)$a['size'] > 0 || (int)$a['seeders'] > 0);
    $fb = ((int)$b['size'] > 0 || (int)$b['seeders'] > 0);
    $ka = empty($a['video']) ? ($fa ? 1 : 0) : ($fa ? 2 : 0);
    $kb = empty($b['video']) ? ($fb ? 1 : 0) : ($fb ? 2 : 0);
    if ($ka !== $kb) return $kb <=> $ka;
    $ba = intdiv((int)$a['_score'], 25);
    $bb = intdiv((int)$b['_score'], 25);
    if ($ba !== $bb) return $bb <=> $ba;
    if ($a['_group'] !== $b['_group']) return strcmp((string)$a['_group'], (string)$b['_group']);
    if ($a['_ep'] !== $b['_ep']) return $a['_ep'] <=> $b['_ep'];
    if ($a['seeders'] !== $b['seeders']) return $b['seeders'] <=> $a['seeders'];
    return $b['size'] <=> $a['size'];
});

/* 两道筛选：先按相关度闸门过滤；若过滤完为空，退回「只要标题含目标片名」 */
$kept = array_values(array_filter($items, fn($x) => $x['_score'] >= SCORE_FLOOR));
if (!$kept) {
    $kept = array_values(array_filter($items, fn($x) => $x['_score'] > -900));
}

/*
 * 第三道：搜人名、搜专辑、搜生肉番号这类「不是作品名」的词，评分层拿不到目标片名，
 * 全部给 -999，于是前两道都清空。这时只退一步要求「名字里真的含关键词」，
 * 既能把结果捞回来，也不会引入任何不相关的东西。
 */
if (!$kept) {
    $needle = normName($q);
    if ($needle !== '') {
        $kept = array_values(array_filter(
            $items,
            fn($x) => mb_strpos(normName((string)$x['name']), $needle) !== false
        ));
    }
}

$totalBefore = count($items);
$items = array_slice($kept, 0, $limit);

foreach ($items as &$it) {
    unset($it['_score'], $it['_ep'], $it['_group']);
}
unset($it);

$translated = $isCJK ? array_map(fn($t) => $t['title'], $targets) : [];

$result = [
    'code'       => 0,
    'q'          => $q,
    'translated' => $translated,
    'total'      => count($items),
    'matched'    => $totalBefore,
    'elapsed'    => round(microtime(true) - $t0, 2),
    'items'      => $items,
];

if (ensureDir(CACHE_DIR)) {
    @file_put_contents($cacheFile, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

out($result);
