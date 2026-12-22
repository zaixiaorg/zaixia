<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌​‌​​‌​​‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​​​‌​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
/**
 * 在下 Zaixia · 站内片库接口
 * Holin 2026-12
 *
 * GET /api/lib.php                  → 库体量与覆盖统计
 * GET /api/lib.php?q=关键词&limit=30 → 只查站内片库，不碰上游采集站
 *
 * 与 vod.php 的分工：
 *   vod.php 负责「问 14 个源，并把结果沉进库」，要 1~2 秒；
 *   lib.php 只读本地库，毫秒级，源全挂了、机房断外网时照样能给历史命中。
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require __DIR__ . '/lib_store.php';

function libRateLimited(int $max = 120): bool
{
    $dir = __DIR__ . '/cache';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $ip = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0');
    $ip = trim(explode(',', $ip)[0]);
    $f  = $dir . '/rl_lib_' . md5($ip);
    $now = time();
    $arr = [];
    if (is_file($f)) {
        $raw = @file_get_contents($f);
        if ($raw !== false) $arr = array_filter(array_map('intval', explode(',', $raw)));
    }
    $arr = array_values(array_filter($arr, function ($t) use ($now) { return $now - $t < 60; }));
    if (count($arr) >= $max) return true;
    $arr[] = $now;
    @file_put_contents($f, implode(',', $arr), LOCK_EX);
    return false;
}

if (libRateLimited()) {
    http_response_code(429);
    echo json_encode(['code' => 429, 'msg' => '请求过于频繁，请稍后再试'], JSON_UNESCAPED_UNICODE);
    exit;
}

$q     = trim((string)($_GET['q'] ?? ''));
$limit = (int)($_GET['limit'] ?? 30);
if ($limit < 1 || $limit > 60) $limit = 30;

/** 统计要跑 5 个聚合查询，60 秒内没必要重算一遍 */
function libStatsCached(int $ttl = 60): array
{
    $f = __DIR__ . '/cache/libstats.json';
    if (is_file($f) && time() - (int)@filemtime($f) < $ttl) {
        $d = json_decode((string)@file_get_contents($f), true);
        if (is_array($d) && isset($d['ok'])) return $d;
    }
    $s = libStats();
    @file_put_contents($f, json_encode($s, JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $s;
}

$t0 = microtime(true);
// 统计模式是运维视角，要跟 top 榜一次算齐（否则会出现"1 个查询词却列出 2 个热词"）；
// 检索模式只用来点缀，60 秒内的旧值够用，别每次都跑 5 个聚合查询。
$stats = ($q === '') ? libStats() : libStatsCached();

if ($q === '') {
    // 统计模式：顺带给出被搜得最多的词，方便判断片库该往哪个方向补
    $top = [];
    $pdo = libOpen();
    if ($pdo) {
        try {
            foreach ($pdo->query('SELECT q,n,total,lib_hit,last FROM qlog ORDER BY n DESC LIMIT 20') as $r) {
                $top[] = [
                    'q'      => (string)$r['q'],
                    'n'      => (int)$r['n'],
                    'total'  => (int)$r['total'],
                    'lib_hit' => (int)$r['lib_hit'],
                    'last'   => (int)$r['last'],
                ];
            }
        } catch (Throwable $e) {
        }
    }
    echo json_encode([
        'code'    => 0,
        'elapsed' => round(microtime(true) - $t0, 3),
        'lib'     => $stats,
        'top'     => $top,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (mb_strlen($q, 'UTF-8') > 40) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'msg' => '关键词过长'], JSON_UNESCAPED_UNICODE);
    exit;
}

$items = libSearch($q, $limit);

echo json_encode([
    'code'    => 0,
    'q'       => $q,
    'total'   => count($items),
    'shown'   => count($items),
    'elapsed' => round(microtime(true) - $t0, 3),
    // 检索时只回体量摘要，完整分源统计走无参模式，避免每次检索都带一大坨
    'lib'     => ['ok' => $stats['ok'], 'items' => $stats['items'], 'titles' => $stats['titles']],
    'items'   => $items,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
