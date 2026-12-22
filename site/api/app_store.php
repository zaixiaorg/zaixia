<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​‌​‌‌‌‌‌​‌‌‌​​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · App 端埋点 / 推送数据层
 * 作者：Holin
 *
 * 为什么数据落在 /tmp 而不是站点根：
 *  open_basedir 内站点根的任何文件都可能被公网直接拉到（.db 就是明文下载），
 *  而埋点里有 device_id、机型、IP 前两段，不该存在「猜中路径就能下载」的可能。
 *  /tmp 在 web 根之外，物理不可达。
 *  代价是 /tmp 可能被系统清理，所以每天 0 点后第一次写入会落一份聚合快照到
 *  api/cache/app_snap.php（`<?php exit; ?>` 守卫，直接访问返回空字节）。
 *
 * 表结构（4 张，够用就不加）：
 *  dev       设备台账，一台设备一行
 *  ev        事件流水，心跳不写这里（只更新 dev.last_ts / beats），避免表爆掉
 *  push      推送内容
 *  pushrd    推送已读，push_id + did 主键
 */

const APP_DB_DIR = '/tmp/zaixia-data';
const APP_DB     = APP_DB_DIR . '/app.db';
const APP_SNAP   = __DIR__ . '/cache/app_snap.php';

require_once __DIR__ . '/qqwry.php';
require_once __DIR__ . '/geo_meta.php';

/** 心跳间隔按 30 分钟算，5 分钟内的心跳算「在线」 */
const APP_ONLINE_WINDOW = 300;

function appOpen(): ?PDO
{
    if (!is_dir(APP_DB_DIR)) {
        @mkdir(APP_DB_DIR, 0755, true);
    }
    if (!is_dir(__DIR__ . '/cache')) {
        @mkdir(__DIR__ . '/cache', 0755, true);
    }
    try {
        $pdo = new PDO('sqlite:' . APP_DB, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec('PRAGMA synchronous=NORMAL');
        $pdo->exec('PRAGMA busy_timeout=4000');
        appInit($pdo);
        return $pdo;
    } catch (Throwable $e) {
        return null;
    }
}

function appInit(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS dev(
        did TEXT PRIMARY KEY,
        pf TEXT NOT NULL DEFAULT "",
        model TEXT NOT NULL DEFAULT "",
        os TEXT NOT NULL DEFAULT "",
        ver TEXT NOT NULL DEFAULT "",
        code INTEGER NOT NULL DEFAULT 0,
        first_ts INTEGER NOT NULL DEFAULT 0,
        last_ts INTEGER NOT NULL DEFAULT 0,
        beats INTEGER NOT NULL DEFAULT 0,
        ip2 TEXT NOT NULL DEFAULT "",
        banned INTEGER NOT NULL DEFAULT 0
    )');
    // 老库补列：完整 IP + 地理。SQLite 没有 IF NOT EXISTS 的列语法，只能先问再改。
    $cols = [];
    foreach ($pdo->query('PRAGMA table_info(dev)')->fetchAll() as $c) {
        $cols[$c['name']] = true;
    }
    $add = [
        'ip'      => 'TEXT NOT NULL DEFAULT ""',
        'country' => 'TEXT NOT NULL DEFAULT ""',
        'region'  => 'TEXT NOT NULL DEFAULT ""',
        'city'    => 'TEXT NOT NULL DEFAULT ""',
        'lat'     => 'REAL NOT NULL DEFAULT 0',
        'lon'     => 'REAL NOT NULL DEFAULT 0',
        'geo_ts'  => 'INTEGER NOT NULL DEFAULT 0',
        'isp'     => 'TEXT NOT NULL DEFAULT ""',
    ];
    foreach ($add as $name => $def) {
        if (!isset($cols[$name])) {
            try { $pdo->exec('ALTER TABLE dev ADD COLUMN ' . $name . ' ' . $def); } catch (Throwable $e) { /* 并发下忽略 */ }
        }
    }
    // IP 段 → 地理位置缓存：同一段只解析一次，之后全走本地库
    $pdo->exec('CREATE TABLE IF NOT EXISTS ipgeo(
        k TEXT PRIMARY KEY,
        country TEXT NOT NULL DEFAULT "",
        region TEXT NOT NULL DEFAULT "",
        city TEXT NOT NULL DEFAULT "",
        lat REAL NOT NULL DEFAULT 0,
        lon REAL NOT NULL DEFAULT 0,
        isp TEXT NOT NULL DEFAULT "",
        ts INTEGER NOT NULL DEFAULT 0
    )');
    $gcols = [];
    foreach ($pdo->query('PRAGMA table_info(ipgeo)')->fetchAll() as $c) {
        $gcols[$c['name']] = true;
    }
    if (!isset($gcols['isp'])) {
        try { $pdo->exec('ALTER TABLE ipgeo ADD COLUMN isp TEXT NOT NULL DEFAULT ""'); } catch (Throwable $e) {}
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS ev(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        did TEXT NOT NULL,
        ts INTEGER NOT NULL,
        t TEXT NOT NULL,
        a TEXT NOT NULL DEFAULT "",
        b TEXT NOT NULL DEFAULT ""
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS ev_ts ON ev(ts)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS ev_did ON ev(did)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS ev_t ON ev(t, ts)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS push(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ts INTEGER NOT NULL DEFAULT 0,
        title TEXT NOT NULL DEFAULT "",
        body TEXT NOT NULL DEFAULT "",
        url TEXT NOT NULL DEFAULT "",
        pf TEXT NOT NULL DEFAULT "",
        vmin INTEGER NOT NULL DEFAULT 0,
        vmax INTEGER NOT NULL DEFAULT 0,
        start_ts INTEGER NOT NULL DEFAULT 0,
        end_ts INTEGER NOT NULL DEFAULT 0,
        country TEXT NOT NULL DEFAULT "",
        active INTEGER NOT NULL DEFAULT 1
    )');
    // 老库补列：country 用于按国家/地区定向推送
    try {
        $cols = $pdo->query('PRAGMA table_info(push)')->fetchAll() ?: [];
        $has = false;
        foreach ($cols as $c) { if ((string)$c['name'] === 'country') { $has = true; break; } }
        if (!$has) $pdo->exec('ALTER TABLE push ADD COLUMN country TEXT NOT NULL DEFAULT ""');
    } catch (Throwable $e) {
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS pushrd(
        push_id INTEGER NOT NULL,
        did TEXT NOT NULL,
        ts INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY(push_id, did)
    )');
    // 后台操作日志：谁在什么时候动了哪台设备 / 哪条推送
    $pdo->exec('CREATE TABLE IF NOT EXISTS oplog(
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ts INTEGER NOT NULL DEFAULT 0,
        who TEXT NOT NULL DEFAULT "",
        act TEXT NOT NULL DEFAULT "",
        note TEXT NOT NULL DEFAULT ""
    )');
}

/** IP 只留前两段，够做风控又不足以定位到人 */
function appIpMask(string $ip): string
{
    if (strpos($ip, ':') !== false) {
        $p = explode(':', $ip);
        return $p[0] . ':' . ($p[1] ?? '') . '::';
    }
    $p = explode('.', $ip);
    return count($p) >= 4 ? $p[0] . '.' . $p[1] . '.x.x' : $ip;
}

/** IPv4 段键（前两段）。同城同运营商基本同段，缓存命中率高 */
function appIpKey(string $ip): string
{
    if (strpos($ip, ':') !== false) {
        return substr($ip, 0, 12);
    }
    $p = explode('.', $ip);
    return count($p) >= 2 ? $p[0] . '.' . $p[1] : $ip;
}

/** 内网 / 本机不做定位 */
function appIpPrivate(string $ip): bool
{
    if ($ip === '' || $ip === '0.0.0.0' || strpos($ip, '127.') === 0 || strpos($ip, '::1') === 0) return true;
    if (strpos($ip, '10.') === 0 || strpos($ip, '192.168.') === 0) return true;
    if (preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $ip)) return true;
    return false;
}

/**
 * IP → 国家/省/市/运营商。
 * 顺序：本地缓存 → 纯真库（主）→ 外网接口（只在库里查不到时才用一次）。
 * 纯真库是纯文件二分，547,698 条网段，查一次不到 1 毫秒，埋点路径不会被拖慢。
 */
function appGeoResolve(PDO $pdo, string $ip): array
{
    $empty = ['country' => '', 'region' => '', 'city' => '', 'lat' => 0.0, 'lon' => 0.0, 'isp' => ''];
    if (appIpPrivate($ip)) {
        return ['country' => '内网', 'region' => '', 'city' => '', 'lat' => 0.0, 'lon' => 0.0, 'isp' => ''];
    }

    $k = appIpKey($ip);
    $st = $pdo->prepare('SELECT country,region,city,lat,lon,isp FROM ipgeo WHERE k = ?');
    $st->execute([$k]);
    $row = $st->fetch();
    if ($row && (string)$row['country'] !== '') {
        return ['country' => (string)$row['country'], 'region' => (string)$row['region'],
                'city' => (string)$row['city'], 'lat' => (float)$row['lat'], 'lon' => (float)$row['lon'],
                'isp' => (string)($row['isp'] ?? '')];
    }

    // 主路径：纯真库
    $g = null;
    $qq = QQWry::get();
    if ($qq && $qq->ok()) {
        $r = $qq->lookup($ip);
        if ($r && $r['country'] !== '') {
            [$lat, $lon] = geoPoint($r['country'], $r['province']);
            $g = ['country' => $r['country'], 'region' => $r['province'], 'city' => $r['city'],
                  'lat' => $lat, 'lon' => $lon, 'isp' => $r['isp']];
        }
    }

    // 兜底：纯真停更于 2021，新分配的公网段会查不到，这时才打一次外网
    if ($g === null) {
        $g = appGeoFetch($ip);
        if ($g === null) return $empty;
        if ((float)$g['lat'] === 0.0) {
            [$lat, $lon] = geoPoint((string)$g['country'], (string)$g['region']);
            $g['lat'] = $lat;
            $g['lon'] = $lon;
        }
        $g['isp'] = '';
    }

    $ins = $pdo->prepare('INSERT OR REPLACE INTO ipgeo(k,country,region,city,lat,lon,isp,ts) VALUES(?,?,?,?,?,?,?,?)');
    $ins->execute([$k, $g['country'], $g['region'], $g['city'], $g['lat'], $g['lon'], $g['isp'], time()]);
    return $g;
}

/** 地理库自检：后台与诊断用，说明当前到底在用哪份数据、多少段 */
function appGeoInfo(): array
{
    $qq = QQWry::get();
    if (!$qq || !$qq->ok()) {
        return ['ok' => false, 'engine' => 'none', 'file' => '', 'segments' => 0];
    }
    $m = $qq->meta();
    $ver = '';
    // 纯真库尾部固定有一条「纯真网络 YYYY年MM月DD日」记录，用来读版本
    $r = $qq->lookup('255.255.255.254');
    if ($r && $r['area'] !== '') $ver = $r['area'];
    return ['ok' => true, 'engine' => 'qqwry', 'file' => $m['file'],
            'segments' => $m['segments'], 'bytes' => $m['bytes'], 'version' => $ver];
}

/** 一次外网查询（1.5 秒封顶），失败返回 null */
function appGeoFetch(string $ip): ?array
{
    $url = 'http://ip-api.com/json/' . rawurlencode($ip) . '?lang=zh-CN&fields=status,country,regionName,city,lat,lon';
    $body = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_USERAGENT => 'zaixia-track/1.0',
        ]);
        $body = (string)curl_exec($ch);
        curl_close($ch);
    }
    if ($body === '' && (bool)ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['timeout' => 2, 'user_agent' => 'zaixia-track/1.0']]);
        $body = (string)@file_get_contents($url, false, $ctx);
    }
    if ($body === '') return null;
    $j = json_decode($body, true);
    if (!is_array($j) || ($j['status'] ?? '') !== 'success') return null;
    return [
        'country' => mb_substr((string)($j['country'] ?? ''), 0, 40),
        'region'  => mb_substr((string)($j['regionName'] ?? ''), 0, 40),
        'city'    => mb_substr((string)($j['city'] ?? ''), 0, 40),
        'lat'     => (float)($j['lat'] ?? 0),
        'lon'     => (float)($j['lon'] ?? 0),
    ];
}

/**
 * 批量补全/重算：后台「补地理」按钮。
 * $force = true 时连已有地理的一起重算（换成纯真库后必须跑一次，
 * 否则老设备的省市区还是 ip-api 的粗结果）。
 */
function appGeoBackfill(PDO $pdo, int $limit = 30, bool $force = false): int
{
    $where = $force ? 'ip <> ""' : 'ip <> "" AND geo_ts = 0';
    $rows = appRows($pdo, 'SELECT did, ip FROM dev WHERE ' . $where . ' LIMIT ' . max(1, $limit));
    $n = 0;
    foreach ($rows as $r) {
        $g = appGeoResolve($pdo, (string)$r['ip']);
        if ($g['country'] === '') continue;
        $u = $pdo->prepare('UPDATE dev SET country=?,region=?,city=?,isp=?,lat=?,lon=?,geo_ts=? WHERE did=?');
        $u->execute([$g['country'], $g['region'], $g['city'], (string)($g['isp'] ?? ''),
                     $g['lat'], $g['lon'], time(), $r['did']]);
        $n++;
    }
    return $n;
}

function appDidOk(string $did): bool
{
    return (bool)preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $did);
}

/** 设备台账 upsert；首次出现时 first_ts = 现在 */
function appDev(PDO $pdo, string $did, array $meta, bool $heartbeat): void
{
    $now = time();
    $ip  = (string)($meta['ip'] ?? '');
    $geo = $ip !== '' ? appGeoResolve($pdo, $ip) : ['country' => '', 'region' => '', 'city' => '', 'lat' => 0.0, 'lon' => 0.0];
    $geoOk = $geo['country'] !== '' ? 1 : 0;

    $st = $pdo->prepare('SELECT did FROM dev WHERE did = ?');
    $st->execute([$did]);
    if ($st->fetchColumn() === false) {
        $ins = $pdo->prepare('INSERT INTO dev(did,pf,model,os,ver,code,first_ts,last_ts,beats,ip2,ip,
            country,region,city,lat,lon,geo_ts,banned)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0)');
        $ins->execute([
            $did,
            (string)($meta['pf'] ?? ''), (string)($meta['model'] ?? ''),
            (string)($meta['os'] ?? ''), (string)($meta['ver'] ?? ''),
            (int)($meta['code'] ?? 0), $now, $now,
            $heartbeat ? 1 : 0, (string)($meta['ip2'] ?? ''), $ip,
            $geo['country'], $geo['region'], $geo['city'], $geo['lat'], $geo['lon'],
            $geoOk ? $now : 0,
        ]);
        return;
    }
    $upd = $pdo->prepare('UPDATE dev SET pf=?,model=?,os=?,ver=?,code=?,last_ts=?,beats=beats+?,
        ip2=COALESCE(NULLIF(?,""),ip2), ip=COALESCE(NULLIF(?,""),ip),
        country=CASE WHEN ? > 0 THEN ? ELSE country END,
        region=CASE WHEN ? > 0 THEN ? ELSE region END,
        city=CASE WHEN ? > 0 THEN ? ELSE city END,
        isp=COALESCE(NULLIF(?,""), isp),
        lat=CASE WHEN ? > 0 THEN ? ELSE lat END,
        lon=CASE WHEN ? > 0 THEN ? ELSE lon END,
        geo_ts=CASE WHEN ? > 0 THEN ? ELSE geo_ts END
        WHERE did=?');
    $upd->execute([
        (string)($meta['pf'] ?? ''), (string)($meta['model'] ?? ''),
        (string)($meta['os'] ?? ''), (string)($meta['ver'] ?? ''),
        (int)($meta['code'] ?? 0), $now, $heartbeat ? 1 : 0,
        (string)($meta['ip2'] ?? ''), $ip,
        $geoOk, $geo['country'],
        $geoOk, $geo['region'],
        $geoOk, $geo['city'],
        (string)($geo['isp'] ?? ''),
        $geoOk, $geo['lat'],
        $geoOk, $geo['lon'],
        $geoOk, $now,
        $did,
    ]);
}

function appEvent(PDO $pdo, string $did, string $t, string $a, string $b): void
{
    $st = $pdo->prepare('INSERT INTO ev(did,ts,t,a,b) VALUES(?,?,?,?,?)');
    $st->execute([$did, time(), mb_substr($t, 0, 24), mb_substr($a, 0, 120), mb_substr($b, 0, 120)]);
}

/** 该设备当前可见的推送（未读 + 未过期 + 平台/版本匹配） */
function appPushFor(PDO $pdo, string $did, string $pf, int $code, bool $markRead): array
{
    $now = time();
    // 定向维度里的「地区」取设备当前归属国家，没解析出国家的设备只能收到无地区限制的推送
    $dc = '';
    try {
        $ds = $pdo->prepare('SELECT country FROM dev WHERE did = ?');
        $ds->execute([$did]);
        $dc = (string)($ds->fetchColumn() ?: '');
    } catch (Throwable $e) {
    }
    $sql = 'SELECT * FROM push WHERE active = 1
              AND (start_ts = 0 OR start_ts <= ?) AND (end_ts = 0 OR end_ts >= ?)
              AND (pf = "" OR pf = ?)
              AND (vmin = 0 OR ? >= vmin) AND (vmax = 0 OR ? <= vmax)
              AND (country = "" OR country = ?)
              AND id NOT IN (SELECT push_id FROM pushrd WHERE did = ?)
            ORDER BY id DESC LIMIT 5';
    $st = $pdo->prepare($sql);
    $st->execute([$now, $now, $pf, $code, $code, $dc, $did]);
    $rows = $st->fetchAll() ?: [];
    if ($markRead && $rows) {
        $mk = $pdo->prepare('INSERT OR IGNORE INTO pushrd(push_id,did,ts) VALUES(?,?,?)');
        foreach ($rows as $r) {
            $mk->execute([(int)$r['id'], $did, $now]);
        }
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int)$r['id'], 'title' => $r['title'], 'body' => $r['body'],
            'url' => $r['url'], 'ts' => (int)$r['ts'],
        ];
    }
    return $out;
}

/* ================= 统计 ================= */

function appCount(PDO $pdo, string $sql, array $args = []): int
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function appRows(PDO $pdo, string $sql, array $args = []): array
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll() ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** 看板一次取全，页面只负责排版 */
function appOverview(PDO $pdo): array
{
    $now   = time();
    $d0    = strtotime('today');
    $d1    = $d0 - 86400;
    $d7    = $d0 - 86400 * 6;
    $d30   = $d0 - 86400 * 29;
    $onWin = $now - APP_ONLINE_WINDOW;

    $o = [];
    $o['total']    = appCount($pdo, 'SELECT COUNT(*) FROM dev');
    $o['banned']   = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE banned = 1');
    $o['online']   = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE last_ts >= ?', [$onWin]);
    $o['dau']      = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE last_ts >= ?', [$d0]);
    $o['dau_y']    = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE last_ts >= ? AND last_ts < ?', [$d1, $d0]);
    $o['wau']      = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE last_ts >= ?', [$d7]);
    $o['mau']      = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE last_ts >= ?', [$d30]);
    $o['new_today'] = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE first_ts >= ?', [$d0]);
    $o['new_7d']   = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE first_ts >= ?', [$d7]);
    $o['launch_today'] = appCount($pdo, 'SELECT COUNT(*) FROM ev WHERE t = "launch" AND ts >= ?', [$d0]);
    $o['search_today'] = appCount($pdo, 'SELECT COUNT(*) FROM ev WHERE t = "search" AND ts >= ?', [$d0]);
    $o['down_today']   = appCount($pdo, 'SELECT COUNT(*) FROM ev WHERE t = "down" AND ts >= ?', [$d0]);
    $o['play_today']   = appCount($pdo, 'SELECT COUNT(*) FROM ev WHERE t = "play" AND ts >= ?', [$d0]);
    $o['ev_total'] = appCount($pdo, 'SELECT COUNT(*) FROM ev');

    // 次日留存：昨天新装的那批设备里，今天还活着多少
    $o['ret_d1_base'] = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE first_ts >= ? AND first_ts < ?', [$d1, $d0]);
    $o['ret_d1'] = $o['ret_d1_base'] > 0
        ? appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE first_ts >= ? AND first_ts < ? AND last_ts >= ?',
            [$d1, $d0, $d0])
        : 0;

    $o['by_ver'] = appRows($pdo, 'SELECT ver, pf, COUNT(*) n FROM dev WHERE ver <> "" GROUP BY ver, pf ORDER BY n DESC LIMIT 8');
    $o['by_pf']  = appRows($pdo, 'SELECT pf, COUNT(*) n FROM dev GROUP BY pf ORDER BY n DESC');
    $o['hot_word'] = appRows($pdo, 'SELECT a AS w, COUNT(*) n FROM ev WHERE t = "search" AND a <> "" AND ts >= ?
        GROUP BY a ORDER BY n DESC LIMIT 15', [$d30]);
    $o['hot_crash'] = appRows($pdo, 'SELECT a AS w, COUNT(*) n FROM ev WHERE t = "crash" AND a <> "" AND ts >= ?
        GROUP BY a ORDER BY n DESC LIMIT 10', [$d30]);
    $o['recent'] = appRows($pdo, 'SELECT did, pf, model, ver, last_ts, beats, banned FROM dev
        ORDER BY last_ts DESC LIMIT 12');
    $o['push_cnt'] = appCount($pdo, 'SELECT COUNT(*) FROM push');
    $o['push_on']  = appCount($pdo, 'SELECT COUNT(*) FROM push WHERE active = 1');
    return $o;
}

/** 近 N 天逐日趋势（活跃 + 新增），给看板折线用 */
function appTrend(PDO $pdo, int $days = 14): array
{
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $from = strtotime('today') - 86400 * $i;
        $to   = $from + 86400;
        $out[] = [
            'day'  => date('m-d', $from),
            'act'  => appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE last_ts >= ? AND last_ts < ?', [$from, $to]),
            'new'  => appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE first_ts >= ? AND first_ts < ?', [$from, $to]),
        ];
    }
    return $out;
}

/* ================= 大屏：地理 + 画像 ================= */

/**
 * 地理分布：按国家聚合，带在线/离线拆分与坐标。
 * 只统计有坐标的设备（内网、未解析的不进地图，但计入 total 差额）。
 */
function appGeoStats(PDO $pdo): array
{
    $onWin = time() - APP_ONLINE_WINDOW;
    // 按国家聚合；坐标优先用设备自带的（同城还会带上省/市坐标的更准），
    // 缺失或为 0 时用 geo_meta 里该国中心点补位，避免一堆设备挤在海上 (0,0)
    $rows = appRows($pdo, 'SELECT country, region, city, lat, lon,
            COUNT(*) n,
            SUM(CASE WHEN last_ts >= ? THEN 1 ELSE 0 END) online
        FROM dev
        WHERE country <> ""
        GROUP BY country ORDER BY n DESC', [$onWin]);

    $points = [];
    $badGeo = 0;
    foreach ($rows as $r) {
        $lat = (float)$r['lat'];
        $lon = (float)$r['lon'];
        if ($lat == 0.0 && $lon == 0.0) {
            $g = function_exists('geoPoint') ? geoPoint((string)$r['country'], (string)$r['region'], (string)$r['city']) : null;
            if ($g) { $lat = $g[0]; $lon = $g[1]; } else { $badGeo++; continue; }
        }
        $points[] = [
            'c' => (string)$r['country'],
            'lat' => $lat,
            'lon' => $lon,
            'n' => (int)$r['n'],
            'on' => (int)$r['online'],
            'off' => (int)$r['n'] - (int)$r['online'],
        ];
    }
    $cities = appRows($pdo, 'SELECT country, region, city, COUNT(*) n,
            SUM(CASE WHEN last_ts >= ? THEN 1 ELSE 0 END) online
        FROM dev WHERE city <> "" GROUP BY country, city ORDER BY n DESC LIMIT 12', [$onWin]);
    $isp = appRows($pdo, 'SELECT isp, COUNT(*) n,
            SUM(CASE WHEN last_ts >= ? THEN 1 ELSE 0 END) online
        FROM dev WHERE isp <> "" GROUP BY isp ORDER BY n DESC LIMIT 10', [$onWin]);
    $unlocated = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE country = ""') + $badGeo;

    // 中国省级下钻：大屏点中国那一块，要能直接换成一屏省域分布。
    // 只统计国内，region 是纯真库给的一级行政区（浙/粤/京…），前端按简称匹配 GeoJSON 全称。
    $prov = appRows($pdo, 'SELECT region AS name, COUNT(*) n,
            SUM(CASE WHEN last_ts >= ? THEN 1 ELSE 0 END) online
        FROM dev
        WHERE (country = "中国" OR country = "中华人民共和国") AND region <> ""
        GROUP BY region ORDER BY n DESC', [$onWin]);
    $cnTotal = 0;
    foreach ($prov as $r) $cnTotal += (int)$r['n'];

    // 地理精度：纯真库有些段只到国家（甚至判错），这类不该和"精确到市"混在一个数字里报
    $prec = ['city' => 0, 'region' => 0, 'country' => 0, 'none' => 0];
    foreach (appRows($pdo, 'SELECT country, region, city FROM dev') as $r) {
        if ((string)$r['city'] !== '') $prec['city']++;
        elseif ((string)$r['region'] !== '') $prec['region']++;
        elseif ((string)$r['country'] !== '') $prec['country']++;
        else $prec['none']++;
    }

    return ['points' => $points, 'cities' => $cities, 'isp' => $isp,
            'unlocated' => $unlocated, 'provinces' => $prov, 'cnTotal' => $cnTotal,
            'precision' => $prec];
}

/** 粉丝画像：机型、系统、分辨率、语言、平台 × 版本 */
function appProfile(PDO $pdo): array
{
    $p = [];
    // 机型：安卓取 model，PC 取 CPU 名，都截断到 28 字符，避免长串撑破卡片
    $p['model'] = appRows($pdo, 'SELECT model AS k, pf, COUNT(*) n FROM dev
        WHERE model <> "" GROUP BY model, pf ORDER BY n DESC LIMIT 10');
    $p['os'] = appRows($pdo, 'SELECT os AS k, COUNT(*) n FROM dev WHERE os <> ""
        GROUP BY os ORDER BY n DESC LIMIT 8');
    $p['pf_ver'] = appRows($pdo, 'SELECT pf, ver, COUNT(*) n FROM dev WHERE ver <> ""
        GROUP BY pf, ver ORDER BY n DESC LIMIT 10');
    $p['by_pf'] = appRows($pdo, 'SELECT pf, COUNT(*) n FROM dev GROUP BY pf ORDER BY n DESC');
    $p['online_pf'] = appRows($pdo, 'SELECT pf, COUNT(*) n FROM dev WHERE last_ts >= ?
        GROUP BY pf ORDER BY n DESC', [time() - APP_ONLINE_WINDOW]);

    // 分辨率 / 语言藏在 launch 事件 a 字段（"1920x1080 zh-CN wifi"），取近 3000 条在 PHP 里拆
    $evs = appRows($pdo, 'SELECT a FROM ev WHERE t = "launch" AND a <> "" ORDER BY id DESC LIMIT 3000');
    $res = [];
    $lang = [];
    foreach ($evs as $e) {
        $parts = preg_split('/\s+/', trim((string)$e['a'])) ?: [];
        if (isset($parts[0]) && preg_match('/^\d{3,5}x\d{3,5}$/', $parts[0])) {
            $res[$parts[0]] = ($res[$parts[0]] ?? 0) + 1;
        }
        if (isset($parts[1]) && preg_match('/^[a-zA-Z]{2}(-[a-zA-Z]{2,4})?$/', $parts[1])) {
            $lang[$parts[1]] = ($lang[$parts[1]] ?? 0) + 1;
        }
    }
    arsort($res);
    arsort($lang);
    $p['res'] = [];
    foreach (array_slice($res, 0, 8, true) as $k => $n) $p['res'][] = ['k' => $k, 'n' => $n];
    $p['lang'] = [];
    foreach (array_slice($lang, 0, 8, true) as $k => $n) $p['lang'][] = ['k' => $k, 'n' => $n];
    return $p;
}

/** 大屏一次取全：KPI + 趋势 + 画像 + 地理 + 热词 + 崩溃 */
function appScreen(PDO $pdo): array
{
    $o = appOverview($pdo);
    $o['trend'] = appTrend($pdo, 14);
    $o['geo'] = appGeoStats($pdo);
    $o['profile'] = appProfile($pdo);
    // 近 24 小时逐小时活跃，给大屏做柱状
    $h = [];
    $now = time();
    for ($i = 23; $i >= 0; $i--) {
        $from = $now - 3600 * ($i + 1);
        $to = $now - 3600 * $i;
        $h[] = [
            'h' => date('H', $to),
            'n' => appCount($pdo, 'SELECT COUNT(*) FROM ev WHERE ts >= ? AND ts < ?', [$from, $to]),
        ];
    }
    $o['hourly'] = $h;
    return $o;
}

/**
 * 设备列表：关键词 + 平台 / 在线状态 / 国家 / 版本 四个筛选，三种排序。
 * $f 里认的键：pf, on(1在线 0离线), country, ver, sort(last|first|beats|ev)
 */
function appDevWhere(string $q, array $f, array &$args): string
{
    $where = '1=1';
    if ($q !== '') {
        $where .= ' AND (did LIKE ? OR model LIKE ? OR ver LIKE ? OR os LIKE ? OR ip LIKE ? OR city LIKE ?)';
        $like = '%' . $q . '%';
        array_push($args, $like, $like, $like, $like, $like, $like);
    }
    $pf = (string)($f['pf'] ?? '');
    if ($pf !== '') { $where .= ' AND pf = ?'; $args[] = $pf; }
    $on = (string)($f['on'] ?? '');
    if ($on === '1') { $where .= ' AND last_ts >= ?'; $args[] = time() - APP_ONLINE_WINDOW; }
    elseif ($on === '0') { $where .= ' AND last_ts < ?'; $args[] = time() - APP_ONLINE_WINDOW; }
    $co = (string)($f['country'] ?? '');
    if ($co !== '') { $where .= ' AND country = ?'; $args[] = $co; }
    $ver = (string)($f['ver'] ?? '');
    if ($ver !== '') { $where .= ' AND ver = ?'; $args[] = $ver; }
    return $where;
}

function appDevOrder(array $f): string
{
    $m = [
        'last'  => 'last_ts DESC',
        'first' => 'first_ts DESC',
        'beats' => 'beats DESC',
        'ev'    => 'beats DESC',
    ];
    return $m[(string)($f['sort'] ?? 'last')] ?? 'last_ts DESC';
}

function appDevList(PDO $pdo, string $q, int $page, int $per = 30, array $f = []): array
{
    $args  = [];
    $where = appDevWhere($q, $f, $args);
    $total = appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE ' . $where, $args);
    $off   = max(0, ($page - 1) * $per);
    $rows  = appRows($pdo, 'SELECT * FROM dev WHERE ' . $where
        . ' ORDER BY ' . appDevOrder($f) . ' LIMIT ' . $per . ' OFFSET ' . $off, $args);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per];
}

/** 导出用：同一个筛选条件，最多 5000 行 */
function appDevExport(PDO $pdo, string $q, array $f = [], int $cap = 5000): array
{
    $args  = [];
    $where = appDevWhere($q, $f, $args);
    return appRows($pdo, 'SELECT * FROM dev WHERE ' . $where
        . ' ORDER BY ' . appDevOrder($f) . ' LIMIT ' . $cap, $args);
}

/** 筛选下拉要用的候选值：平台、国家、版本 */
function appDevFacets(PDO $pdo): array
{
    return [
        'pf'      => array_column(appRows($pdo, 'SELECT DISTINCT pf FROM dev WHERE pf <> "" ORDER BY pf'), 'pf'),
        'country' => array_column(appRows($pdo, 'SELECT country, COUNT(*) n FROM dev WHERE country <> ""'
            . ' GROUP BY country ORDER BY n DESC LIMIT 40'), 'country'),
        'ver'     => array_column(appRows($pdo, 'SELECT DISTINCT ver FROM dev WHERE ver <> ""'
            . ' ORDER BY ver DESC LIMIT 30'), 'ver'),
    ];
}

function appOpLog(PDO $pdo, string $act, string $note): void
{
    try {
        $pdo->prepare('INSERT INTO oplog(ts,who,act,note) VALUES(?,?,?,?)')
            ->execute([time(), 'admin', mb_substr($act, 0, 40), mb_substr($note, 0, 300)]);
    } catch (Throwable $e) {
    }
}

function appOpLogList(PDO $pdo, int $limit = 30): array
{
    return appRows($pdo, 'SELECT * FROM oplog ORDER BY id DESC LIMIT ' . max(1, $limit));
}

function appDevDetail(PDO $pdo, string $did): array
{
    $dev = appRows($pdo, 'SELECT * FROM dev WHERE did = ?', [$did]);
    $ev  = appRows($pdo, 'SELECT * FROM ev WHERE did = ? ORDER BY id DESC LIMIT 80', [$did]);
    $d = $dev[0] ?? null;
    if (!$d) return ['dev' => null, 'ev' => $ev, 'push' => []];

    // 这台设备命中过的推送 + 它是否真的读过（pushrd 是客户端回报的已读，不是估算）
    // 定向规则必须和 appPushFor() 完全一致，否则后台看到的"该收到"和客户端实际收到会对不上
    $rows = appRows($pdo, 'SELECT p.id, p.ts, p.title, p.body, p.pf, p.vmin, p.vmax,
            p.country, p.start_ts, p.end_ts, p.active,
            (SELECT r.ts FROM pushrd r WHERE r.push_id = p.id AND r.did = ?) read_ts
        FROM push p
        WHERE (p.pf = "" OR p.pf = ?)
          AND (p.vmin = 0 OR ? >= p.vmin)
          AND (p.vmax = 0 OR ? <= p.vmax)
          AND (p.country = "" OR p.country = ?)
        ORDER BY p.id DESC LIMIT 20',
        [$did, (string)$d['pf'], (int)$d['code'], (int)$d['code'], (string)$d['country']]);

    return ['dev' => $d, 'ev' => $ev, 'push' => $rows];
}

/** 推送列表：带上「已读台数」和「按当前在线设备估算的覆盖台数」 */
function appPushList(PDO $pdo): array
{
    $onWin = time() - APP_ONLINE_WINDOW;
    return appRows($pdo, 'SELECT p.*,
        (SELECT COUNT(*) FROM pushrd r WHERE r.push_id = p.id) reads,
        (SELECT COUNT(*) FROM dev d WHERE d.last_ts >= ' . (int)$onWin . '
            AND (p.pf = "" OR d.pf = p.pf)
            AND (p.vmin = 0 OR d.code >= p.vmin)
            AND (p.vmax = 0 OR d.code <= p.vmax)
            AND (p.country = "" OR d.country = p.country)) reach
        FROM push p ORDER BY p.id DESC LIMIT 60');
}

/* ================= 每日快照（/tmp 被清也有底） ================= */

function appSnapMaybe(PDO $pdo): void
{
    $today = date('Ymd');
    $mark  = __DIR__ . '/cache/app_snap_day.txt';
    $last  = is_file($mark) ? trim((string)@file_get_contents($mark)) : '';
    if ($last === $today) return;
    $o = appOverview($pdo);
    $o['trend'] = appTrend($pdo, 30);
    $o['snap_at'] = time();
    $bin = gzcompress(json_encode($o, JSON_UNESCAPED_UNICODE), 6);
    @file_put_contents(APP_SNAP, "<?php exit; ?>\n" . base64_encode((string)$bin), LOCK_EX);
    @file_put_contents($mark, $today, LOCK_EX);
}

/** 读快照：只在 db 完全空白时给页面兜底用 */
function appSnapLoad(): array
{
    if (!is_file(APP_SNAP)) return [];
    $raw = (string)@file_get_contents(APP_SNAP);
    $p = strpos($raw, '?>');
    if ($p === false) return [];
    $bin = @gzuncompress((string)base64_decode(trim(substr($raw, $p + 2)), true));
    if ($bin === false) return [];
    $d = json_decode($bin, true);
    return is_array($d) ? $d : [];
}

/** 简单的按 IP 限流（文件计数，跨进程够用） */
function appRateOk(string $key, int $perMin): bool
{
    $f = '/tmp/zaixia-data/rl_' . md5($key) . '.txt';
    $now = time();
    $buf = is_file($f) ? (string)@file_get_contents($f) : '';
    $hits = [];
    foreach (explode(',', $buf) as $t) {
        $t = (int)$t;
        if ($t > $now - 60) $hits[] = $t;
    }
    if (count($hits) >= $perMin) return false;
    $hits[] = $now;
    if (!is_dir(APP_DB_DIR)) @mkdir(APP_DB_DIR, 0755, true);
    @file_put_contents($f, implode(',', $hits), LOCK_EX);
    return true;
}
