<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​​​‌​​‌​‌‌‌‌‌​‌‌‌​​‌‌​‌‌‌​‌​​​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
/**
 * 在下 Zaixia · 站内片库存储层
 * Holin 2026-12
 *
 * 为什么要有这一层：
 *   采集站是「搜一次给一次」，搜完什么都不留。用户搜过的片、源里已经有的片，
 *   下一次搜还要 1.2~1.7 秒重新问一遍 14 个源，而且某个源临时不可达时，
 *   本来能播的片也跟着消失。把命中沉到本地，等于把每次搜索变成一次建库。
 *
 * 存储为什么不直接放一个 .db 在站点目录里（第一版就是那样，实测能被直接下载）：
 *   open_basedir 只放行站点根与 /tmp，库放不到 web 根之外；
 *   .db 又不像 .php 那样会被 FPM 接管，浏览器直连就能拿到整个库。
 * 所以改成两段式：
 *   运行库 —— /tmp/zaixia-lib/lib.db，读写快，不对外可见；
 *   持久副本 —— 站点内 cache/lib_snap.php，开头是 `<?php exit; ?>`，
 *               直接访问只会得到空响应，且能跟着站点一起备份。
 *   /tmp 被系统清理或机器重启后，第一次访问会用快照自愈，数据不丢。
 *
 * 只存「能播的条目」：播放地址解析不出来的行不落库，
 * 否则片库会慢慢被点不动的死行填满。
 */

declare(strict_types=1);

const LIB_TMP_DIR    = '/tmp/zaixia-lib';
const LIB_SNAP_REL   = '/cache/lib_snap.php';
const LIB_SNAP_EVERY = 1800;   // 快照最多每 30 分钟刷一次，避免每次搜索都压一遍库

function libSnapPath(): string
{
    return __DIR__ . LIB_SNAP_REL;
}

function libPath(): string
{
    if (!is_dir(LIB_TMP_DIR)) @mkdir(LIB_TMP_DIR, 0700, true);
    return LIB_TMP_DIR . '/lib.db';
}

/** 片名归一化：中文保留原文，英文小写并去掉空格标点，与 vod.php 的评分口径保持一致 */
function libNN(string $s): string
{
    $s = mb_strtolower(trim($s), 'UTF-8');
    return (string)preg_replace('/[^a-z0-9\x{4e00}-\x{9fa5}]+/u', '', $s);
}

/** 运行库不存在时，用站点内的快照还原一份出来 */
function libRestore(): void
{
    $f = libPath();
    if (is_file($f) && (int)@filesize($f) > 0) return;

    $snap = libSnapPath();
    if (!is_file($snap)) return;

    $raw = @file_get_contents($snap);
    if ($raw === false || $raw === '') return;

    // 去掉守卫头，剩下的是 base64(gzcompress(sqlite 原始字节))
    $raw = (string)preg_replace('/^<\?php[^?]*\?>\s*/', '', $raw);
    $b64 = @base64_decode(trim($raw), true);
    if ($b64 === false || $b64 === '') return;
    $bin = @gzuncompress($b64);
    if ($bin === false || strlen($bin) < 512) return;
    if (substr($bin, 0, 15) !== 'SQLite format 3') return;

    @file_put_contents($f, $bin, LOCK_EX);
}

/**
 * 打开库并确保表结构存在。
 * 任何异常都返回 null，让上层降级成「没有片库」而不是整站 500。
 */
function libOpen(): ?PDO
{
    static $pdo = null;
    static $tried = false;
    if ($pdo instanceof PDO) return $pdo;
    if ($tried) return $pdo;
    $tried = true;

    libRestore();

    try {
        $pdo = new PDO('sqlite:' . libPath());
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_TIMEOUT, 3);
        // WAL 让「写库」和「读库」不互相锁死：搜索在写的时候，另一端仍能查
        @$pdo->exec('PRAGMA journal_mode=WAL');
        @$pdo->exec('PRAGMA synchronous=NORMAL');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS item(' .
            ' id INTEGER PRIMARY KEY,' .
            ' src TEXT NOT NULL,' .
            ' vid TEXT NOT NULL,' .
            ' name TEXT NOT NULL,' .
            ' nname TEXT NOT NULL,' .
            ' year TEXT, area TEXT, type TEXT, remarks TEXT,' .
            ' cover TEXT, play TEXT, actor TEXT, updated TEXT,' .
            ' first_seen INTEGER, last_seen INTEGER, hits INTEGER DEFAULT 1)'
        );
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_item ON item(src, vid)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS ix_name ON item(nname)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS ix_seen ON item(last_seen)');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS qlog(' .
            ' q TEXT PRIMARY KEY, n INTEGER, total INTEGER, lib_hit INTEGER,' .
            ' first INTEGER, last INTEGER)'
        );
    } catch (Throwable $e) {
        $pdo = null;
    }
    return $pdo;
}

/** 把运行库压成站点内的 .php 快照。先 checkpoint，否则 WAL 里的事务会漏 */
function libSnapshot(?PDO $pdo = null, bool $force = false): bool
{
    $pdo = $pdo ?: libOpen();
    if (!$pdo) return false;

    $snap = libSnapPath();
    if (!$force && is_file($snap) && time() - (int)@filemtime($snap) < LIB_SNAP_EVERY) return false;

    try {
        @$pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    } catch (Throwable $e) {
    }

    $bin = @file_get_contents(libPath());
    if ($bin === false || strlen($bin) < 512) return false;

    $payload = '<?php exit; ?>' . base64_encode((string)gzcompress($bin, 6));
    $tmp     = $snap . '.new';
    if (@file_put_contents($tmp, $payload, LOCK_EX) === false) return false;
    return @rename($tmp, $snap);
}

/**
 * 把一次搜索命中的条目沉进库。返回写入（含更新）条数。
 *
 * 同一条目（src+vid）再次命中时更新播放地址与封面：
 * 采集站会换线路，库里存最新一次抓到的地址才有意义。
 */
function libUpsert(array $items): int
{
    $pdo = libOpen();
    if (!$pdo || !$items) return 0;

    $now = time();
    $ins = $pdo->prepare(
        'INSERT OR IGNORE INTO item(src,vid,name,nname,year,area,type,remarks,cover,play,actor,updated,first_seen,last_seen,hits)' .
        ' VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)'
    );
    $upd = $pdo->prepare(
        'UPDATE item SET name=?,nname=?,year=?,area=?,type=?,remarks=?,cover=?,play=?,actor=?,updated=?,' .
        ' last_seen=?,hits=hits+1 WHERE src=? AND vid=?'
    );

    $n = 0;
    try {
        $pdo->beginTransaction();
        foreach ($items as $it) {
            $play = (string)($it['play'] ?? '');
            $name = (string)($it['name'] ?? '');
            if ($play === '' || $name === '') continue;

            $src = (string)($it['source'] ?? '');
            $vid = (string)($it['_vid'] ?? '');
            if ($vid === '') $vid = md5($play);

            $nn = libNN($name);
            $ins->execute([
                $src, $vid, $name, $nn,
                (string)($it['year'] ?? ''), (string)($it['area'] ?? ''),
                (string)($it['type'] ?? ''), (string)($it['remarks'] ?? ''),
                (string)($it['cover'] ?? ''), $play, (string)($it['actor'] ?? ''),
                (string)($it['updated'] ?? ''), $now, $now,
            ]);
            if ($ins->rowCount() === 0) {
                $upd->execute([
                    $name, $nn,
                    (string)($it['year'] ?? ''), (string)($it['area'] ?? ''),
                    (string)($it['type'] ?? ''), (string)($it['remarks'] ?? ''),
                    (string)($it['cover'] ?? ''), $play, (string)($it['actor'] ?? ''),
                    (string)($it['updated'] ?? ''), $now, $src, $vid,
                ]);
            }
            $n++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return 0;
    }

    // 低频清理：半年没再被任何一次搜索命中的行才会被清，正常热门片的 last_seen 一直在更新
    if ($n > 0 && random_int(1, 300) === 1) {
        try {
            $pdo->prepare('DELETE FROM item WHERE last_seen < ?')->execute([$now - 180 * 86400]);
        } catch (Throwable $e) {
        }
    }

    // 写完了顺手刷一次持久副本（内部有 30 分钟节流）
    libSnapshot($pdo);
    return $n;
}

/**
 * 库内检索。只按片名与演员匹配——这两项才是用户真正输入的意图。
 * 排序：片名完全等于关键词的最前，其次按最近一次被抓到的时间。
 */
function libSearch(string $q, int $limit = 30): array
{
    $pdo = libOpen();
    if (!$pdo || $q === '') return [];

    $nn = libNN($q);
    if ($nn === '') return [];
    $limit = max(1, min(60, $limit));

    try {
        $st = $pdo->prepare(
            'SELECT src,name,year,area,type,remarks,cover,play,actor,updated,last_seen,hits' .
            ' FROM item WHERE (nname LIKE ? OR actor LIKE ?) AND play <> ""' .
            ' ORDER BY (nname = ?) DESC, last_seen DESC LIMIT ' . $limit
        );
        $st->execute(['%' . $nn . '%', '%' . $q . '%', $nn]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'source'  => (string)$r['src'],
            'name'    => (string)$r['name'],
            'via'     => 'lib',
            'year'    => (string)$r['year'],
            'area'    => (string)$r['area'],
            'type'    => (string)$r['type'],
            'remarks' => (string)$r['remarks'],
            'cover'   => (string)$r['cover'],
            'play'    => (string)$r['play'],
            'actor'   => (string)$r['actor'],
            'updated' => (string)$r['updated'],
        ];
    }
    return $out;
}

/** 记录一次查询，用于统计「用户到底在找什么」以及库的命中率 */
function libLogQuery(string $q, int $n, int $total, int $libHit): void
{
    $pdo = libOpen();
    if (!$pdo) return;
    $now = time();
    try {
        $st = $pdo->prepare('SELECT q FROM qlog WHERE q = ?');
        $st->execute([$q]);
        if ($st->fetchColumn() !== false) {
            $pdo->prepare('UPDATE qlog SET n = n + ?, total = ?, lib_hit = ?, last = ? WHERE q = ?')
                ->execute([$n, $total, $libHit, $now, $q]);
        } else {
            $pdo->prepare('INSERT INTO qlog(q,n,total,lib_hit,first,last) VALUES(?,?,?,?,?,?)')
                ->execute([$q, $n, $total, $libHit, $now, $now]);
        }
    } catch (Throwable $e) {
    }
}

/** 汇总：库有多大、覆盖多少部片、多少个源、最近更新在什么时候 */
function libStats(): array
{
    $pdo = libOpen();
    $empty = [
        'ok' => false, 'items' => 0, 'titles' => 0, 'sources' => 0, 'queries' => 0,
        'size_kb' => 0, 'snap_kb' => 0, 'snap_at' => 0, 'last_seen' => 0, 'by_source' => [],
    ];
    if (!$pdo) return $empty;

    try {
        $items  = (int)$pdo->query('SELECT COUNT(*) FROM item')->fetchColumn();
        $titles = (int)$pdo->query('SELECT COUNT(DISTINCT nname) FROM item')->fetchColumn();
        $srcs   = (int)$pdo->query('SELECT COUNT(DISTINCT src) FROM item')->fetchColumn();
        $qs     = (int)$pdo->query('SELECT COUNT(*) FROM qlog')->fetchColumn();
        $last   = (int)$pdo->query('SELECT COALESCE(MAX(last_seen),0) FROM item')->fetchColumn();
        $by = [];
        foreach ($pdo->query('SELECT src, COUNT(*) c FROM item GROUP BY src ORDER BY c DESC') as $r) {
            $by[(string)$r['src']] = (int)$r['c'];
        }
    } catch (Throwable $e) {
        return $empty;
    }

    $snap = libSnapPath();
    return [
        'ok'        => true,
        'items'     => $items,
        'titles'    => $titles,
        'sources'   => $srcs,
        'queries'   => $qs,
        'size_kb'   => is_file(libPath()) ? (int)round(filesize(libPath()) / 1024) : 0,
        'snap_kb'   => is_file($snap) ? (int)round(filesize($snap) / 1024) : 0,
        'snap_at'   => is_file($snap) ? (int)@filemtime($snap) : 0,
        'last_seen' => $last,
        'by_source' => $by,
    ];
}
