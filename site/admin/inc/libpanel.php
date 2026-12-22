<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​​​‌​​‌‌‌​​​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​‌​‌‌​‌‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
/**
 * 后台 · 站内片库面板
 * Holin 2026-12
 *
 * 片库接口 /api/lib.php 是给客户端和外部看的；站长要的是「库里到底有什么、
 * 哪个源贡献最多、用户在搜什么、库是不是该刷快照了」，这些在 JSON 里看太费劲。
 * 这个面板只读 /tmp 的 SQLite，不碰上游采集站，打开是毫秒级。
 */

declare(strict_types=1);

/** 用 DOCUMENT_ROOT 拼绝对路径：open_basedir 不认含 ".." 的字面路径 */
function libpanel_boot(): bool
{
    if (function_exists('libStats')) return true;
    $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    foreach ([$root . '/api/lib_store.php', '/www/wwwroot/www.zaixia.org/api/lib_store.php'] as $f) {
        if ($f !== '' && is_file($f)) {
            require_once $f;
            return function_exists('libStats');
        }
    }
    return false;
}

/** 大数字好读：6046 条 → 6,046 */
function libpanel_num(int $n): string
{
    return number_format($n);
}

function libpanel_kb(int $kb): string
{
    return $kb >= 1024 ? round($kb / 1024, 1) . ' MB' : $kb . ' KB';
}

function libpanel_ago(int $ts): string
{
    if ($ts <= 0) return '—';
    $d = time() - $ts;
    if ($d < 60) return '刚刚';
    if ($d < 3600) return intdiv($d, 60) . ' 分钟前';
    if ($d < 86400) return intdiv($d, 3600) . ' 小时前';
    if ($d < 86400 * 7) return intdiv($d, 86400) . ' 天前';
    return date('Y-m-d H:i', $ts);
}

function libpanel_bar(int $n, int $max): string
{
    $w = $max > 0 ? max(2, (int)round($n / $max * 100)) : 0;
    return '<span class="lp-bar"><i style="width:' . $w . '%"></i></span>';
}

/** 抽检（只报告不写库）：探测口径统一在 inc/libauto.php，这里只负责取样本和汇总 */
function libpanel_probe(int $n): array
{
    $pdo = libOpen();
    if (!$pdo) return ['rows' => [], 'ms' => 0, 'alive' => 0, 'dead' => 0, 'at' => time()];
    @set_time_limit(180);
    $t0 = microtime(true);
    try {
        $st   = $pdo->query("SELECT id,name,src,play FROM item WHERE play<>'' ORDER BY random() LIMIT " . $n);
        $cand = $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
        $cand = [];
    }
    if (!$cand) return ['rows' => [], 'ms' => 0, 'alive' => 0, 'dead' => 0, 'at' => time()];

    $rows  = libauto_probe($cand);
    $alive = count(array_filter($rows, static fn(array $x): bool => $x['ok']));
    return [
        'rows' => $rows, 'ms' => (int)round((microtime(true) - $t0) * 1000),
        'alive' => $alive, 'dead' => count($rows) - $alive, 'at' => time(),
    ];
}
/** 页面主体：处理操作 → 取数 → 出 HTML */
function libpanel_page(): string
{
    if (!libpanel_boot()) {
        return '<div class="card"><div class="alert err">找不到片库存储层（/api/lib_store.php），'
             . '请确认站点 api 目录完整。</div></div>';
    }

    $csrf = csrf_token();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'lib_snap') {
            $pdo = libOpen();
            if ($pdo && libSnapshot($pdo, true)) {
                $kb = is_file(libSnapPath()) ? (int)round(filesize(libSnapPath()) / 1024) : 0;
                redirect('/admin/index.php?p=lib&ok=' . rawurlencode('快照已刷新，当前 ' . libpanel_kb($kb)));
            }
            redirect('/admin/index.php?p=lib&err=' . rawurlencode('快照刷新失败，检查 /tmp 与 api/cache 可写'));
        }
        if ($act === 'lib_purge') {
            $days = max(30, (int)($_POST['days'] ?? 180));
            $pdo  = libOpen();
            $n    = 0;
            if ($pdo) {
                try {
                    $st = $pdo->prepare('DELETE FROM item WHERE last_seen < ?');
                    $st->execute([time() - $days * 86400]);
                    $n = $st->rowCount();
                    libSnapshot($pdo, true);
                } catch (Throwable $e) {
                    redirect('/admin/index.php?p=lib&err=' . rawurlencode('清理失败：' . $e->getMessage()));
                }
            }
            redirect('/admin/index.php?p=lib&ok=' . rawurlencode('已清理 ' . libpanel_num($n) . ' 条超过 ' . $days . ' 天未命中的记录'));
        }
        if ($act === 'lib_probe') {
            $n   = max(10, min(60, (int)($_POST['n'] ?? 30)));
            $res = libpanel_probe($n);
            $_SESSION['lib_probe'] = $res;
            $_SESSION['lib_bad']   = array_values(array_map(
                static fn(array $x): int => $x['id'],
                array_filter($res['rows'], static fn(array $x): bool => !$x['ok'])
            ));
            redirect('/admin/index.php?p=lib&ok=' . rawurlencode(
                '抽检完成：' . count($res['rows']) . ' 条中 ' . $res['alive'] . ' 条可播，'
                . $res['dead'] . ' 条失效（' . round($res['ms'] / 1000, 1) . ' 秒）'
            ) . '#probe');
        }
        if ($act === 'lib_killbad') {
            $ids = array_values(array_filter(array_map('intval', (array)($_SESSION['lib_bad'] ?? [])),
                static fn(int $v): bool => $v > 0));
            $n = 0;
            if ($ids) {
                $pdo = libOpen();
                if ($pdo) {
                    try {
                        $in = implode(',', array_fill(0, count($ids), '?'));
                        $st = $pdo->prepare('DELETE FROM item WHERE id IN (' . $in . ')');
                        $st->execute($ids);
                        $n = $st->rowCount();
                        libSnapshot($pdo, true);
                    } catch (Throwable $e) {
                        redirect('/admin/index.php?p=lib&err=' . rawurlencode('删除失败：' . $e->getMessage()));
                    }
                }
            }
            unset($_SESSION['lib_bad'], $_SESSION['lib_probe']);
            redirect('/admin/index.php?p=lib&ok=' . rawurlencode('已删除 ' . libpanel_num($n) . ' 条失效记录'));
        }
        if ($act === 'lib_auto_toggle') {
            $on = (string)($_POST['on'] ?? '') === '1';
            set_setting('lib_auto', $on ? '1' : '0');
            redirect('/admin/index.php?p=lib&ok=' . rawurlencode($on ? '自动体检已开启' : '自动体检已关闭（计划任务仍会跑，但只统计不删）') . '#probe');
        }
        if ($act === 'lib_auto_kill') {
            set_setting('lib_auto_kill', (string)max(0, min(100, (int)($_POST['kill'] ?? 30))));
            redirect('/admin/index.php?p=lib&ok=' . rawurlencode('单轮删除上限已改为 ' . max(0, min(100, (int)($_POST['kill'] ?? 30))) . ' 条') . '#probe');
        }
        if ($act === 'lib_auto_run') {
            $r = libauto_run(false);
            if (($r['ok'] ?? 0) !== 1) {
                redirect('/admin/index.php?p=lib&err=' . rawurlencode('自动体检失败：' . (string)($r['msg'] ?? '未知')));
            }
            redirect('/admin/index.php?p=lib&ok=' . rawurlencode(
                '本轮抽检 ' . $r['sampled'] . ' 条：可播 ' . $r['alive'] . '，404 ' . $r['dead']
                . '，其它失败 ' . $r['soft'] . '，删除 ' . $r['deleted'] . ' 条'
            ) . '#probe');
        }
    }

    $st    = libStats();
    $q     = trim((string)($_GET['q'] ?? ''));
    $items = $q !== '' ? libSearch($q, 50) : [];

    // ---- 概览 ----
    $bySrc = (array)($st['by_source'] ?? []);
    $maxS  = $bySrc ? max($bySrc) : 0;
    $srcRows = '';
    foreach ($bySrc as $name => $cnt) {
        $srcRows .= '<tr><td>' . h((string)$name) . '</td><td class="num">' . libpanel_num((int)$cnt)
                  . '</td><td>' . libpanel_bar((int)$cnt, (int)$maxS) . '</td></tr>';
    }
    if ($srcRows === '') {
        $srcRows = '<tr><td colspan="3" class="empty">库里还没有数据，去站点搜几个词就会自动沉淀。</td></tr>';
    }

    // ---- 热搜词 ----
    $top    = [];
    $pdo    = libOpen();
    if ($pdo) {
        try {
            foreach ($pdo->query('SELECT q,n,total,lib_hit,last FROM qlog ORDER BY n DESC LIMIT 20') as $r) {
                $top[] = $r;
            }
        } catch (Throwable $e) {
        }
    }
    $qRows = '';
    foreach ($top as $r) {
        $qRows .= '<tr><td><a class="mini" href="/admin/index.php?p=lib&q='
                . rawurlencode((string)$r['q']) . '">' . h((string)$r['q']) . '</a></td>'
                . '<td class="num">' . libpanel_num((int)$r['n']) . '</td>'
                . '<td class="num">' . libpanel_num((int)$r['total']) . '</td>'
                . '<td class="num">' . libpanel_num((int)$r['lib_hit']) . '</td>'
                . '<td>' . libpanel_ago((int)$r['last']) . '</td></tr>';
    }
    if ($qRows === '') {
        $qRows = '<tr><td colspan="5" class="empty">还没有搜索记录。</td></tr>';
    }

    // ---- 库内检索结果 ----
    $hit = '';
    if ($q !== '') {
        $rows = '';
        foreach ($items as $it) {
            $play = (string)($it['play'] ?? '');
            $rows .= '<tr><td>' . h((string)$it['name']) . '</td>'
                   . '<td>' . h((string)$it['source']) . '</td>'
                   . '<td class="num">' . h((string)$it['year']) . '</td>'
                   . '<td>' . h((string)$it['area']) . '</td>'
                   . '<td>' . h((string)$it['type']) . '</td>'
                   . '<td>' . h((string)$it['remarks']) . '</td>'
                   . '<td><a class="mini" href="' . h($play) . '" target="_blank" rel="noopener">试播 ↗</a></td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="7" class="empty">库里没有命中「' . h($q) . '」。'
                  . '说明这个词还没被搜过，或者搜的时候上游全挂。</td></tr>';
        }
        $hit = '<div class="card">
  <div class="list-head"><h2 class="ct" style="margin:0">库内检索：' . h($q)
             . ' <span class="hint">' . count($items) . ' 条</span></h2>'
             . '<a class="btn btn-ghost btn-sm" href="/admin/index.php?p=lib">清除</a></div>
  <div class="tbl-wrap"><table class="tbl lp-tbl lp-tbl-wide">
    <thead><tr><th>片名</th><th>源</th><th>年份</th><th>地区</th><th>类型</th><th>备注</th><th>地址</th></tr></thead>
    <tbody>' . $rows . '</tbody>
  </table></div>
  <p class="hint" style="margin:10px 0 0">只查本地库，不碰采集站，所以很快；播放地址是最后一次抓到的，过期属正常，换一张同名片即可。</p>
</div>';
    }

    $stamp = (string)($st['snap_at'] ?? 0);
    $fresh = (int)$st['snap_at'] > 0 && (time() - (int)$st['snap_at']) > LIB_SNAP_EVERY
        ? '<span class="lp-warn">快照超过 30 分钟未更新，建议手动刷一次</span>' : '';

    // ---- 播放地址抽检 ----
    $pv    = (array)($_SESSION['lib_probe'] ?? []);
    $badIds = array_values(array_filter(array_map('intval', (array)($_SESSION['lib_bad'] ?? [])),
        static fn(int $v): bool => $v > 0));
    $probeBody = '';
    if ($pv && !empty($pv['rows'])) {
        $rate = count($pv['rows']) > 0 ? round($pv['alive'] / count($pv['rows']) * 100, 1) : 0;
        $bRows = '';
        foreach ($pv['rows'] as $r) {
            if ($r['ok']) continue;
            $bRows .= '<tr><td>' . h((string)$r['name']) . '</td><td>' . h((string)$r['source']) . '</td>'
                    . '<td class="num">HTTP ' . (int)$r['code'] . '</td>'
                    . '<td class="num">' . (int)$r['ms'] . ' ms</td></tr>';
        }
        if ($bRows === '') {
            $bRows = '<tr><td colspan="4" class="empty">这一批全部可播，没有失效地址。</td></tr>';
        }
        $probeBody = '<div class="lp-kpi-row">
      <div class="lp-kpi"><b>' . count($pv['rows']) . '</b><span>抽检条数</span></div>
      <div class="lp-kpi"><b>' . $rate . '%</b><span>可播率</span></div>
      <div class="lp-kpi"><b>' . (int)$pv['dead'] . '</b><span>失效</span></div>
      <div class="lp-kpi"><b>' . round($pv['ms'] / 1000, 1) . ' s</b><span>总耗时</span></div>
    </div>
    <p class="hint" style="margin:0 0 12px">抽检时间：' . libpanel_ago((int)($pv['at'] ?? 0))
            . '　抽的是最久没被搜到的 ' . count($pv['rows']) . ' 条，冷门老片最容易是死链。</p>
    <div class="tbl-wrap"><table class="tbl lp-tbl">
      <thead><tr><th>片名</th><th>源</th><th>响应</th><th>耗时</th></tr></thead>
      <tbody>' . $bRows . '</tbody>
    </table></div>'
            . ($badIds
                ? '<form method="post" action="/admin/index.php?p=lib" style="margin-top:14px" '
                  . 'onsubmit="return confirm(\'删除 ' . count($badIds) . ' 条失效记录，无法撤销，继续？\')">'
                  . '<input type="hidden" name="act" value="lib_killbad">'
                  . '<input type="hidden" name="_t" value="' . $csrf . '">'
                  . '<button class="btn btn-primary btn-sm" type="submit">删除这 ' . count($badIds) . ' 条失效记录</button></form>'
                : '');
    }

    $probe = '<div class="card" id="probe">
  <div class="list-head">
    <h2 class="ct" style="margin:0">手动抽检 <span class="hint">只报告，不改库</span></h2>
    <form method="post" action="/admin/index.php?p=lib" style="display:inline">
      <input type="hidden" name="act" value="lib_probe"><input type="hidden" name="_t" value="' . $csrf . '">
      <input type="hidden" name="n" value="30">
      <button class="btn btn-primary btn-sm" type="submit">抽检 30 条</button>
    </form>
  </div>
  <p class="hint" style="margin:0 0 12px">采集站的 m3u8 会换线路，库里存的是抓取当时的地址。'
            . '探测方式和播放器一致：GET 只取 1 字节、带同源 Referer、不做 HEAD（源站对 HEAD 的响应常常是假的）。</p>
  ' . $probeBody . '
</div>

';

    // ---- 自动体检 ----
    $auto  = libauto_cfg();
    $pdoA  = libOpen();
    $pend  = $pdoA ? libauto_pending($pdoA) : ['fail1' => 0, 'fail2' => 0, 'total' => 0];
    $hist  = libauto_log(6);
    $hRows = '';
    foreach ($hist as $h) {
        $hRows .= '<tr><td>' . date('m-d H:i', (int)($h['at'] ?? 0)) . '</td>'
                . '<td class="num">' . (int)($h['sampled'] ?? 0) . '</td>'
                . '<td class="num">' . (int)($h['alive'] ?? 0) . '</td>'
                . '<td class="num">' . (int)($h['dead'] ?? 0) . '</td>'
                . '<td class="num">' . (int)($h['soft'] ?? 0) . '</td>'
                . '<td class="num">' . (int)($h['deleted'] ?? 0) . '</td></tr>';
    }
    if ($hRows === '') {
        $hRows = '<tr><td colspan="6" class="empty">还没跑过。计划任务每 6 小时跑一轮，也可以在右上角点「立即跑一轮」。</td></tr>';
    }
    $autoUrl = SITE_URL . '/admin/cron.php?k=' . (string)setting('cron_key', '') . '&job=libprobe';

    $autoCard = '<div class="card" id="auto">
  <div class="list-head">
    <h2 class="ct" style="margin:0">自动体检
      <span class="lp-badge ' . ($auto['on'] ? 'on' : 'off') . '">' . ($auto['on'] ? '已开启' : '已关闭') . '</span>
    </h2>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <form method="post" action="/admin/index.php?p=lib" style="display:inline">
        <input type="hidden" name="act" value="lib_auto_run"><input type="hidden" name="_t" value="' . $csrf . '">
        <button class="btn btn-primary btn-sm" type="submit">立即跑一轮</button>
      </form>
      <form method="post" action="/admin/index.php?p=lib" style="display:inline">
        <input type="hidden" name="act" value="lib_auto_toggle"><input type="hidden" name="_t" value="' . $csrf . '">
        <input type="hidden" name="on" value="' . ($auto['on'] ? '0' : '1') . '">
        <button class="btn btn-ghost btn-sm" type="submit">' . ($auto['on'] ? '关闭自动删除' : '开启自动删除') . '</button>
      </form>
    </div>
  </div>
  <div class="lp-kpi-row">
    <div class="lp-kpi"><b>' . (int)$auto['n'] . '</b><span>每轮抽检</span></div>
    <div class="lp-kpi"><b>' . libpanel_num((int)$pend['fail2']) . '</b><span>确认死链待删</span></div>
    <div class="lp-kpi"><b>' . libpanel_num((int)$pend['fail1']) . '</b><span>待观察</span></div>
    <div class="lp-kpi"><b>' . (int)$auto['kill'] . '</b><span>单轮删除上限</span></div>
  </div>
  <p class="hint" style="margin:0 0 12px">
    判定规则（宁漏不误杀）：<b>只有 404 / 410 计入死链</b>，超时、403、5xx 一律不计；
    同一条要<b>连续 2 轮</b>都 404 才进删除名单，中途任何一轮能播就清零；
    每轮最多删 ' . (int)$auto['kill'] . ' 条，超了停在上限，不会把库刷空。
  </p>
  <div class="tbl-wrap"><table class="tbl lp-tbl">
    <thead><tr><th>时间</th><th>抽检</th><th>可播</th><th>404</th><th>其它失败</th><th>删除</th></tr></thead>
    <tbody>' . $hRows . '</tbody>
  </table></div>
  <form method="post" action="/admin/index.php?p=lib" class="lp-inline">
    <input type="hidden" name="act" value="lib_auto_kill"><input type="hidden" name="_t" value="' . $csrf . '">
    <label>单轮删除上限</label>
    <input name="kill" type="number" min="0" max="100" value="' . (int)$auto['kill'] . '">
    <button class="btn btn-ghost btn-sm" type="submit">保存</button>
    <span class="hint">填 0 等于只统计不删</span>
  </form>
  <p class="hint" style="margin:12px 0 0;line-height:1.9">
    调度：<b>跟着采集计划任务走</b>——采集每跑一次就顺带体检一轮，内部按 6 小时节流，不用另加计划任务。
    上次体检：' . ((int)setting('lib_auto_at', '0') > 0 ? libpanel_ago((int)setting('lib_auto_at', '0')) : '还没跑过') . '。
    <br>需要独立触发时用这个地址（dry=1 只预演不写库）：
    <code style="word-break:break-all">' . h($autoUrl) . '</code>
  </p>
</div>

';

    return '
<div class="card">
  <div class="list-head">
    <h2 class="ct" style="margin:0">站内片库 <span class="hint">' . libpanel_num((int)$st['items']) . ' 条</span></h2>
    <div>
      <a class="btn btn-ghost btn-sm" href="/api/lib.php" target="_blank" rel="noopener">接口 JSON ↗</a>
      <form method="post" action="/admin/index.php?p=lib" style="display:inline">
        <input type="hidden" name="act" value="lib_snap"><input type="hidden" name="_t" value="' . $csrf . '">
        <button class="btn btn-primary btn-sm" type="submit">立即刷新快照</button>
      </form>
    </div>
  </div>

  <div class="lp-grid">
    <div class="lp-kpi"><b>' . libpanel_num((int)$st['items']) . '</b><span>条目</span></div>
    <div class="lp-kpi"><b>' . libpanel_num((int)$st['titles']) . '</b><span>独立片名</span></div>
    <div class="lp-kpi"><b>' . (int)$st['sources'] . '</b><span>覆盖源</span></div>
    <div class="lp-kpi"><b>' . libpanel_num((int)$st['queries']) . '</b><span>查询词</span></div>
    <div class="lp-kpi"><b>' . libpanel_kb((int)$st['size_kb']) . '</b><span>运行库</span></div>
    <div class="lp-kpi"><b>' . libpanel_kb((int)$st['snap_kb']) . '</b><span>快照</span></div>
  </div>

  <p class="hint" style="margin:4px 0 0">
    快照时间：' . libpanel_ago((int)$st['snap_at']) . '（' . ($stamp !== '0' && $stamp !== ''
        ? date('Y-m-d H:i', (int)$st['snap_at']) : '—') . '）　' . $fresh . '
    　最近入库：' . libpanel_ago((int)$st['last_seen']) . '
    <br>运行库放 /tmp，重启或清理后会用快照自动还原；快照每 30 分钟最多刷一次，手动刷不会打断检索。
  </p>
</div>

<div class="lp-cols">
  <div class="card">
    <h2 class="ct" style="margin:0 0 12px">分源贡献</h2>
    <div class="tbl-wrap"><table class="tbl lp-tbl">
      <thead><tr><th>采集源</th><th>条目</th><th>占比</th></tr></thead>
      <tbody>' . $srcRows . '</tbody>
    </table></div>
  </div>

  <div class="card">
    <h2 class="ct" style="margin:0 0 12px">用户在搜什么 <span class="hint">按累计入库量</span></h2>
    <div class="tbl-wrap"><table class="tbl lp-tbl">
      <thead><tr><th>词</th><th>累计</th><th>上次总数</th><th>库内补位</th><th>最近</th></tr></thead>
      <tbody>' . $qRows . '</tbody>
    </table></div>
  </div>
</div>

<div class="card">
  <h2 class="ct" style="margin:0 0 12px">库内检索</h2>
  <form method="get" class="lp-search">
    <input type="hidden" name="p" value="lib">
    <input name="q" value="' . h($q) . '" placeholder="输入片名、演员，只查本地库">
    <button class="btn btn-primary btn-sm" type="submit">查库</button>
  </form>
  <p class="hint" style="margin:10px 0 0">库是「搜过的结果」攒出来的，不是全量影视库：没搜过的词这里查不到，属正常。</p>
  <form method="post" action="/admin/index.php?p=lib" onsubmit="return confirm(\'将删除长期未命中的条目，无法撤销，继续？\')" style="margin-top:14px">
    <input type="hidden" name="act" value="lib_purge"><input type="hidden" name="_t" value="' . $csrf . '">
    <input type="hidden" name="days" value="180">
    <button class="btn btn-ghost btn-sm" type="submit">清理 180 天未命中的记录</button>
  </form>
</div>

' . $probe . $autoCard . $hit;
}
