<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​​​‌​​‌‌​​​​‌​‌‌‌​‌​‌​‌‌‌​‌​​​‌‌​‌‌‌‌​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
/**
 * 片库自动体检（走宝塔计划任务）
 * 作者：Holin 2026-12
 *
 * 为什么敢自动删：库里的播放地址会随采集站换线路而失效，人工点开才知道，用户点了播不出去就是流失。
 * 但「自动删」是破坏性操作，所以规则收得很紧，宁可漏删不可错杀：
 *   1) 只用 404 / 410 计一次「死」；超时、403、5xx 一律不计——这些更可能是源站临时抽风或防盗链波动。
 *   2) 同一条地址要连续 2 轮都判 404 才进删除名单；期间任何一轮能播就把计数清零。
 *   3) 每轮最多删 lib_auto_kill 条（默认 30）。真出现大面积异常时，只停在上限，不会把库刷空。
 *   4) 后台一键可关；关掉后计划任务照样跑，但只统计不删。
 * 删掉不影响搜索：下次有人搜同样的词，在线重查会把新地址补回来。
 */

declare(strict_types=1);

const LIBAUTO_LOG   = DATA_DIR . '/libauto.php';
const LIBAUTO_KEEP  = 20;

/** 计划任务进来时只 require 了 collect.php，片库存储层要自己找一遍。
 *  open_basedir 不认含 ".." 的字面路径，必须用 DOCUMENT_ROOT 拼绝对路径。 */
function libauto_boot(): bool
{
    if (function_exists('libOpen')) {
        return true;
    }
    $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    foreach ([$root . '/api/lib_store.php', '/www/wwwroot/www.zaixia.org/api/lib_store.php'] as $f) {
        if ($f !== '' && is_file($f)) {
            require_once $f;
            return function_exists('libOpen');
        }
    }
    return false;
}

/** 配置：开关 / 每轮条数 / 单轮删除上限 */
function libauto_cfg(): array
{
    return [
        'on'       => setting('lib_auto', '1') === '1',
        'n'        => max(20, min(120, (int)setting('lib_auto_n', '60'))),
        'kill'     => max(0, min(100, (int)setting('lib_auto_kill', '30'))),
        'min_fail' => 2,
    ];
}

/** 老库没有 fail_n 字段，补一次；已存在时 PRAGMA 会先拦住，不会重复 ALTER */
function libauto_ensure_col(PDO $pdo): void
{
    try {
        $has = false;
        foreach ($pdo->query('PRAGMA table_info(item)') as $c) {
            if (($c['name'] ?? '') === 'fail_n') {
                $has = true;
                break;
            }
        }
        if (!$has) {
            $pdo->exec('ALTER TABLE item ADD COLUMN fail_n INTEGER DEFAULT 0');
        }
    } catch (Throwable $e) {
    }
}

/**
 * 探测一批播放地址。口径与面板一致：GET + Range 0-0 + 同源 Referer，收 8 KB 主动断。
 * 不用 HEAD —— 实测采集站 CDN 对 HEAD 的响应不可信（404 但 GET 200、502 但 GET 206）。
 */
function libauto_probe(array $cand): array
{
    if (!$cand) return [];
    $mh = curl_multi_init();
    $hs = [];
    $sink = [];
    foreach ($cand as $i => $r) {
        $url  = (string)$r['play'];
        $host = (string)preg_replace('~^(https?://[^/]+).*$~', '$1', $url);
        $sink[$i] = 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_RANGE          => '0-0',
            CURLOPT_REFERER        => $host . '/',
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0',
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$sink, $i): int {
                $sink[$i] += strlen($chunk);
                return $sink[$i] > 8192 ? 0 : strlen($chunk);
            },
        ]);
        curl_multi_add_handle($mh, $ch);
        $hs[$i] = $ch;
    }
    $run = null;
    do {
        curl_multi_exec($mh, $run);
        if ($run > 0) curl_multi_select($mh, 0.2);
    } while ($run > 0);

    $out = [];
    foreach ($cand as $i => $r) {
        $ch   = $hs[$i];
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ms   = (int)round((float)curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
        $ok   = ($code === 200 || $code === 206) && $sink[$i] > 0;
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $out[] = [
            'id' => (int)$r['id'], 'name' => (string)$r['name'], 'source' => (string)$r['src'],
            'play' => (string)$r['play'], 'code' => $code, 'ms' => $ms, 'ok' => $ok,
        ];
    }
    curl_multi_close($mh);
    return $out;
}

/** 读最近若干轮记录（面板展示用） */
function libauto_log(int $limit = 8): array
{
    if (!is_file(LIBAUTO_LOG)) return [];
    $raw = (string)@file_get_contents(LIBAUTO_LOG);
    $p   = strpos($raw, '?>');
    if ($p === false) return [];
    $arr = json_decode(trim(substr($raw, $p + 2)), true);
    if (!is_array($arr)) return [];
    return array_slice($arr, 0, $limit);
}

function libauto_log_write(array $row): void
{
    $rows = libauto_log(LIBAUTO_KEEP);
    array_unshift($rows, $row);
    $rows = array_slice($rows, 0, LIBAUTO_KEEP);
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
    @file_put_contents(LIBAUTO_LOG, "<?php exit; ?>\n" . json_encode($rows, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/** 待删 / 待观察的实时计数（面板展示用） */
function libauto_pending(PDO $pdo): array
{
    libauto_boot();
    $out = ['fail1' => 0, 'fail2' => 0, 'total' => 0];
    try {
        libauto_ensure_col($pdo);
        $out['fail1'] = (int)$pdo->query('SELECT COUNT(*) FROM item WHERE fail_n>=1')->fetchColumn();
        $out['fail2'] = (int)$pdo->query('SELECT COUNT(*) FROM item WHERE fail_n>=2')->fetchColumn();
        $out['total'] = (int)$pdo->query('SELECT COUNT(*) FROM item')->fetchColumn();
    } catch (Throwable $e) {
    }
    return $out;
}

/**
 * 跑一轮：抽样 → 探测 → 记计数 → 按规则删 → 刷快照 → 落日志
 * $dry = true 时只统计不写库（面板「预演」用）
 */
function libauto_run(bool $dry = false, ?int $nOverride = null): array
{
    if (!libauto_boot()) {
        return ['ok' => 0, 'msg' => '找不到片库存储层 /api/lib_store.php'];
    }
    $cfg = libauto_cfg();
    $n   = $nOverride !== null ? max(10, min(120, $nOverride)) : $cfg['n'];
    $pdo = libOpen();
    if (!$pdo) {
        return ['ok' => 0, 'msg' => '片库打不开（/tmp 不可写？）'];
    }
    libauto_ensure_col($pdo);
    @set_time_limit(180);
    $t0 = microtime(true);

    /* 抽样分两段，这是「连续两轮」能生效的关键：
       纯随机抽的话，6046 条里抽 60，同一条两次被抽中的概率不到 1%，
       上一轮标记的死链永远等不到复查。所以一半配额先复查 fail_n>=1 的，
       另一半随机铺新样本，两头都顾。 */
    $half = max(5, (int)ceil($n / 2));
    try {
        $retry = $pdo->query("SELECT id,name,src,play FROM item WHERE play<>'' AND COALESCE(fail_n,0)>=1"
            . ' ORDER BY fail_n DESC, random() LIMIT ' . $half)->fetchAll(PDO::FETCH_ASSOC);
        $skip = array_map(static fn(array $x): int => (int)$x['id'], $retry);
        $not  = $skip ? ' AND id NOT IN (' . implode(',', $skip) . ')' : '';
        $fresh = $pdo->query("SELECT id,name,src,play FROM item WHERE play<>''" . $not
            . ' ORDER BY random() LIMIT ' . max(1, $n - count($retry)))->fetchAll(PDO::FETCH_ASSOC);
        $cand = array_merge($retry, $fresh);
    } catch (Throwable $e) {
        return ['ok' => 0, 'msg' => '抽样失败：' . $e->getMessage()];
    }
    $retryN = count($retry ?? []);
    if (!$cand) {
        return ['ok' => 1, 'sampled' => 0, 'retry' => 0, 'alive' => 0, 'dead' => 0, 'deleted' => 0,
                'ms' => 0, 'at' => time(), 'msg' => '库是空的'];
    }

    $rows  = libauto_probe($cand);
    $alive = 0;
    $dead  = 0;          // 本轮 404/410
    $soft  = 0;          // 超时/403/5xx，不计死
    $deadIds = [];
    if (!$dry) {
        try {
            $pdo->beginTransaction();
            $upOk = $pdo->prepare('UPDATE item SET fail_n=0 WHERE id=?');
            $upBad = $pdo->prepare('UPDATE item SET fail_n=COALESCE(fail_n,0)+1 WHERE id=?');
            foreach ($rows as $r) {
                if ($r['ok']) {
                    $alive++;
                    $upOk->execute([$r['id']]);
                } elseif ($r['code'] === 404 || $r['code'] === 410) {
                    $dead++;
                    $upBad->execute([$r['id']]);
                    $deadIds[] = $r['id'];
                } else {
                    // 超时 / 403 / 5xx：不动计数，源站抽风不该算在条目头上
                    $soft++;
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => 0, 'msg' => '写计数失败：' . $e->getMessage()];
        }
    } else {
        foreach ($rows as $r) {
            if ($r['ok']) $alive++;
            elseif ($r['code'] === 404 || $r['code'] === 410) $dead++;
            else $soft++;
        }
    }

    // 只删「连续两轮都 404」的，且本轮有上限
    $deleted = 0;
    if (!$dry && $cfg['kill'] > 0) {
        try {
            $lim = (int)$cfg['kill'];
            $ids = $pdo->query('SELECT id FROM item WHERE COALESCE(fail_n,0) >= ' . (int)$cfg['min_fail']
                . ' LIMIT ' . $lim)->fetchAll(PDO::FETCH_COLUMN);
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $ds = $pdo->prepare('DELETE FROM item WHERE id IN (' . $in . ')');
                $ds->execute($ids);
                $deleted = $ds->rowCount();
                libSnapshot($pdo, true);
            }
        } catch (Throwable $e) {
        }
    }

    $row = [
        'at' => time(), 'sampled' => count($rows), 'retry' => $retryN, 'alive' => $alive,
        'dead' => $dead, 'soft' => $soft, 'deleted' => $deleted,
        'ms' => (int)round((microtime(true) - $t0) * 1000), 'dry' => $dry,
    ];
    if (!$dry) {
        libauto_log_write($row);
    }
    return ['ok' => 1] + $row;
}
