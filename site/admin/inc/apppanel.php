<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​​​​‌‌‌​​​​​‌‌‌​​​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​‌​‌‌​‌‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 后台 · App 运营面板（统计 / 设备 / 推送）
 * 作者：Holin
 *
 * 数据来自客户端主动上报的公开设备信息与使用行为，字段白名单在 api/track.php 里
 * 写死：机型、系统、版本、分辨率、语言、网络类型 + 启动/搜索词/建任务/播放/崩溃。
 * 不收通讯录、相册、精确坐标这类东西——不是为了合规而合规，是这类数据一旦落在
 * 服务器上，泄露一次就是刑事风险，而这个面板要回答的问题（谁在用、用什么机器、
 * 在干什么、哪版崩了）根本不需要它们。
 */

/** open_basedir 不认含 ".." 的字面路径，用 DOCUMENT_ROOT 拼绝对路径 */
function apppanel_boot(): bool
{
    if (function_exists('appOpen')) return true;
    $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    foreach ([$root . '/api/app_store.php', '/www/wwwroot/www.zaixia.org/api/app_store.php'] as $f) {
        if ($f !== '' && is_file($f)) {
            require_once $f;
            return function_exists('appOpen');
        }
    }
    return false;
}

function apppanel_ago(int $ts): string
{
    if ($ts <= 0) return '—';
    $d = time() - $ts;
    if ($d < 60) return '刚刚';
    if ($d < 3600) return intdiv($d, 60) . ' 分钟前';
    if ($d < 86400) return intdiv($d, 3600) . ' 小时前';
    if ($d < 86400 * 30) return intdiv($d, 86400) . ' 天前';
    return date('Y-m-d', $ts);
}

function apppanel_bar(int $n, int $max, string $color = '#2563EB'): string
{
    $w = $max > 0 ? max(2, (int)round($n / $max * 100)) : 0;
    return '<span class="apd-bar"><i style="width:' . $w . '%;background:' . $color . '"></i></span>';
}

function apppanel_pf_name(string $pf): string
{
    $m = ['android' => 'Android', 'windows' => 'Windows', 'windows7' => 'Win7', 'ext' => '浏览器扩展'];
    return $m[$pf] ?? ($pf !== '' ? $pf : '未知');
}

/** 设备归属地一行：国家 省 市，缺哪段就不占位 */
function apppanel_geo(array $v): string
{
    $bits = [];
    foreach (['country', 'region', 'city'] as $k) {
        $s = trim((string)($v[$k] ?? ''));
        if ($s !== '' && !in_array($s, $bits, true)) $bits[] = $s;
    }
    return $bits ? implode(' · ', $bits) : '未解析';
}

/**
 * 地理精度标记。纯真库有些 IP 段只到国家，甚至把 1.1.1.1 判成澳大利亚。
 * 这类必须打上「仅国家」或「低精度」标，否则老板看图会以为条条都精确到市。
 */
function apppanel_geo_tag(array $v): string
{
    $c = trim((string)($v['country'] ?? ''));
    $r = trim((string)($v['region'] ?? ''));
    $t = trim((string)($v['city'] ?? ''));
    if ($c === '') return '<span class="tag err">未解析</span>';
    if ($t !== '') return '';
    if ($r !== '') return '<span class="tag warn">仅到省</span>';
    return '<span class="tag warn">仅国家</span>';
}

/** 详情页 IP：新版客户端上报完整 IP；老数据只有前两段（形如 1.2.x.x），照原样显示 */
function apppanel_ip(array $v): string
{
    $ip = trim((string)($v['ip'] ?? ''));
    if ($ip !== '') return $ip;
    $ip2 = trim((string)($v['ip2'] ?? ''));
    return $ip2 !== '' ? $ip2 : '未记录';
}

/** 处理面板内的写操作；返回提示文案 */
function apppanel_actions(PDO $pdo): string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return '';
    $act = (string)($_POST['act'] ?? '');
    if (!in_array($act, ['push_new', 'push_toggle', 'push_del', 'dev_ban', 'geo_new', 'geo_all'], true)) return '';
    csrf_check();

    if ($act === 'geo_new' || $act === 'geo_all') {
        $force = $act === 'geo_all';
        $n = 0;
        $left = 0;
        // 分批跑，避免一次请求太久；每次 200 台，页面提示还能点几次
        for ($i = 0; $i < 8; $i++) {
            $got = appGeoBackfill($pdo, 200, $force);
            $n += $got;
            if ($got < 200) break;
        }
        $left = appCount($pdo, $force ? 'SELECT COUNT(*) FROM dev WHERE ip <> ""' : 'SELECT COUNT(*) FROM dev WHERE ip <> "" AND geo_ts = 0');
        appOpLog($pdo, $force ? 'geo_recalc' : 'geo_fill', '处理 ' . $n . ' 台，剩余 ' . $left . ' 台');
        return '<div class="alert ok">地理' . ($force ? '全量重算' : '补全') . '完成：本次处理 ' . $n . ' 台，'
            . ($force ? '库里共 ' . $left . ' 台有 IP' : '还剩 ' . $left . ' 台待解析')
            . '。引擎：纯真库（本地解析，不外发）。</div>';
    }

    if ($act === 'push_new') {
        $title = trim((string)($_POST['title'] ?? ''));
        $body  = trim((string)($_POST['body'] ?? ''));
        if ($title === '' && $body === '') return '<div class="alert err">标题和正文至少写一个</div>';
        $st = $pdo->prepare('INSERT INTO push(ts,title,body,url,pf,vmin,vmax,start_ts,end_ts,country,active)
            VALUES(?,?,?,?,?,?,?,?,?,?,1)');
        $st->execute([
            time(), mb_substr($title, 0, 80), mb_substr($body, 0, 600),
            mb_substr(trim((string)($_POST['url'] ?? '')), 0, 300),
            preg_replace('/[^a-z0-9_]/', '', (string)($_POST['pf'] ?? '')),
            max(0, (int)($_POST['vmin'] ?? 0)), max(0, (int)($_POST['vmax'] ?? 0)),
            (int)strtotime((string)($_POST['start'] ?? '')) ?: 0,
            (int)strtotime((string)($_POST['end'] ?? '')) ?: 0,
            mb_substr(trim((string)($_POST['country'] ?? '')), 0, 40),
        ]);
        $id = (int)$pdo->lastInsertId();
        appOpLog($pdo, 'push_new', '#' . $id . ' ' . mb_substr($title !== '' ? $title : $body, 0, 40));
        return '<div class="alert ok">推送已创建 #' . $id . '，客户端下次心跳（30 分钟内）就会收到</div>';
    }

    if ($act === 'push_toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE push SET active = 1 - active WHERE id = ?')->execute([$id]);
        appOpLog($pdo, 'push_toggle', '#' . $id);
        return '<div class="alert ok">已切换 #' . $id . ' 的启用状态</div>';
    }

    if ($act === 'push_del') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM push WHERE id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM pushrd WHERE push_id = ?')->execute([$id]);
        appOpLog($pdo, 'push_del', '#' . $id);
        return '<div class="alert ok">已删除推送 #' . $id . '</div>';
    }

    if ($act === 'dev_ban') {
        $did = (string)($_POST['did'] ?? '');
        if (!appDidOk($did)) return '<div class="alert err">设备号不合法</div>';
        $pdo->prepare('UPDATE dev SET banned = 1 - banned WHERE did = ?')->execute([$did]);
        appOpLog($pdo, 'dev_ban', $did);
        return '<div class="alert ok">已切换该设备的标记状态</div>';
    }
    return '';
}

function apppanel_css(): string
{
    return '<style>
.apd-kpi{display:grid;grid-template-columns:repeat(6,1fr);gap:14px;margin:0 0 18px}
.apd-kpi .k{position:relative;overflow:hidden;background:#fff;border:1px solid #E6EAF0;border-radius:14px;padding:16px 18px 15px;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.apd-kpi .k:after{content:"";position:absolute;left:0;top:0;bottom:0;width:3px;background:linear-gradient(180deg,#2563EB,#38BDF8)}
.apd-kpi .k b{display:block;font-size:26px;line-height:1.15;color:#0F172A;font-variant-numeric:tabular-nums}
.apd-kpi .k span{font-size:12.5px;color:#64748B}
.apd-kpi .k i{font-style:normal;font-size:11.5px;color:#94A3B8;display:block;margin-top:5px}
.apd-act{display:grid;grid-template-columns:repeat(6,1fr);gap:14px}
.apd-act .a b{display:block;font-size:26px;line-height:1.2;color:#0F172A;font-variant-numeric:tabular-nums;letter-spacing:.2px}
.apd-act .a span{font-size:12.5px;color:#64748B}
.apd-bar{display:inline-block;height:8px;width:100%;background:#F1F5F9;border-radius:6px;overflow:hidden;vertical-align:middle}
.apd-bar i{display:block;height:100%;border-radius:6px}
.apd-trend{display:flex;align-items:flex-end;gap:8px;height:150px;margin-top:10px}
.apd-trend .c{flex:1;display:flex;flex-direction:column;justify-content:flex-end;align-items:center;gap:2px;height:100%}
.apd-trend .c em{display:block;width:min(62%,24px);background:linear-gradient(180deg,#60A5FA,#2563EB);border-radius:4px 4px 0 0;min-height:2px}
.apd-trend .c s{display:block;width:min(62%,24px);background:linear-gradient(180deg,#FBBF24,#F59E0B);border-radius:0 0 4px 4px;min-height:2px;text-decoration:none}
.apd-trend .c u{display:block;text-align:center;font-size:10.5px;color:#94A3B8;text-decoration:none;margin-top:6px;white-space:nowrap}
.apd-legend{font-size:12px;color:#64748B;display:flex;gap:18px;margin-top:10px}
.apd-legend b{display:inline-block;width:9px;height:9px;border-radius:2px;margin-right:5px}
@media(max-width:1240px){.apd-kpi{grid-template-columns:repeat(3,1fr)}.apd-act{grid-template-columns:repeat(3,1fr)}}
</style>';
}

/* ------------------------------ 看板 ------------------------------ */
function apppanel_dash(PDO $pdo, string $msg): string
{
    $o = appOverview($pdo);
    $empty = $o['total'] === 0;

    $ret = $o['ret_d1_base'] > 0 ? round($o['ret_d1'] / $o['ret_d1_base'] * 100, 1) . '%' : '—';
    $delta = (int)$o['dau'] - (int)$o['dau_y'];
    $deltaTxt = ($delta >= 0 ? '+' : '') . $delta;

    $h = apppanel_css() . $msg;

    if ($empty) {
        $snap = appSnapLoad();
        $h .= '<div class="card"><h2 class="ct">还没有客户端上报</h2>'
            . '<p class="sub">埋点接口已就绪：<code>POST /api/track.php</code>。客户端加上心跳与事件上报后，'
            . '这里会开始出数。当前数据库为空' . ($snap ? '，下方为最近一次快照' : '') . '。</p>'
            . '<p class="sub" style="margin:0">采集范围：机型、系统、版本、分辨率、语言、网络类型，'
            . '以及启动 / 搜索词 / 建任务 / 播放 / 崩溃五类事件。不收通讯录、相册、精确定位。</p></div>';
        return $h;
    }

    $h .= '<div class="apd-kpi">'
        . '<div class="k"><b>' . (int)$o['online'] . '</b><span>近 5 分钟在线</span><i>心跳窗口 300 秒</i></div>'
        . '<div class="k"><b>' . (int)$o['dau'] . '</b><span>今日活跃</span><i>昨日 ' . (int)$o['dau_y'] . '（' . $deltaTxt . '）</i></div>'
        . '<div class="k"><b>' . (int)$o['new_today'] . '</b><span>今日新增设备</span><i>近 7 天 ' . (int)$o['new_7d'] . '</i></div>'
        . '<div class="k"><b>' . (int)$o['wau'] . '</b><span>7 日活跃</span><i>30 日 ' . (int)$o['mau'] . '</i></div>'
        . '<div class="k"><b>' . (int)$o['total'] . '</b><span>累计设备</span><i>事件 ' . number_format((int)$o['ev_total']) . ' 条</i></div>'
        . '<div class="k"><b>' . $ret . '</b><span>次日留存</span><i>基准 ' . (int)$o['ret_d1_base'] . ' 台</i></div>'
        . '</div>';

    $h .= '<div class="card"><h2 class="ct">今日行为</h2><p class="sub">启动、搜索、建任务、播放的当日次数。</p>'
        . '<div class="apd-act">'
        . '<div class="a"><b>' . (int)$o['launch_today'] . '</b><span>启动</span></div>'
        . '<div class="a"><b>' . (int)$o['search_today'] . '</b><span>搜索</span></div>'
        . '<div class="a"><b>' . (int)$o['down_today'] . '</b><span>建任务</span></div>'
        . '<div class="a"><b>' . (int)$o['play_today'] . '</b><span>播放</span></div>'
        . '<div class="a"><b>' . (int)$o['push_on'] . '</b><span>在线推送</span></div>'
        . '<div class="a"><b>' . (int)$o['banned'] . '</b><span>已标记设备</span></div>'
        . '</div></div>';

    $trend = appTrend($pdo, 14);
    $maxV = 1;
    foreach ($trend as $t) { $maxV = max($maxV, (int)$t['act'], (int)$t['new']); }
    $bars = '';
    foreach ($trend as $t) {
        $ha = (int)round((int)$t['act'] / $maxV * 118);
        $hn = (int)round((int)$t['new'] / $maxV * 118);
        $bars .= '<div class="c"><em style="height:' . $ha . 'px"></em><s style="height:' . max(2, $hn) . 'px"></s>'
            . '<u>' . h($t['day']) . '</u></div>';
    }
    $h .= '<div class="card"><h2 class="ct">近 14 天</h2>'
        . '<p class="sub">蓝＝当日活跃设备，橙＝当日新增设备。</p>'
        . '<div class="apd-trend">' . $bars . '</div>'
        . '<div class="apd-legend"><span><b style="background:#2563EB"></b>活跃</span>'
        . '<span><b style="background:#F59E0B"></b>新增</span></div></div>';

    // 版本 / 平台
    $maxVer = 1;
    foreach ($o['by_ver'] as $r) { $maxVer = max($maxVer, (int)$r['n']); }
    $verRows = '';
    foreach ($o['by_ver'] as $r) {
        $verRows .= '<tr><td>' . h((string)$r['ver']) . '</td><td class="d">' . h(apppanel_pf_name((string)$r['pf']))
            . '</td><td style="width:46%">' . apppanel_bar((int)$r['n'], $maxVer) . '</td><td class="d">'
            . (int)$r['n'] . '</td></tr>';
    }
    $maxPf = 1;
    foreach ($o['by_pf'] as $r) { $maxPf = max($maxPf, (int)$r['n']); }
    $pfRows = '';
    foreach ($o['by_pf'] as $r) {
        $pfRows .= '<tr><td>' . h(apppanel_pf_name((string)$r['pf'])) . '</td>'
            . '<td style="width:56%">' . apppanel_bar((int)$r['n'], $maxPf, '#0EA5E9') . '</td>'
            . '<td class="d">' . (int)$r['n'] . '</td></tr>';
    }
    $h .= '<div class="row2">'
        . '<div class="card"><h2 class="ct">版本分布</h2><p class="sub">在哪个版本上的人最多，决定下次把修复投给谁。</p>'
        . '<div class="tbl-wrap"><table class="tbl"><tbody>' . ($verRows ?: '<tr><td class="d">暂无</td></tr>')
        . '</tbody></table></div></div>'
        . '<div class="card"><h2 class="ct">平台分布</h2><p class="sub">三端各占多少。</p>'
        . '<div class="tbl-wrap"><table class="tbl"><tbody>' . ($pfRows ?: '<tr><td class="d">暂无</td></tr>')
        . '</tbody></table></div></div></div>';

    // 热词 / 崩溃
    $maxW = 1;
    foreach ($o['hot_word'] as $r) { $maxW = max($maxW, (int)$r['n']); }
    $wRows = '';
    foreach ($o['hot_word'] as $r) {
        $wRows .= '<tr><td>' . h((string)$r['w']) . '</td><td style="width:44%">'
            . apppanel_bar((int)$r['n'], $maxW, '#10B981') . '</td><td class="d">' . (int)$r['n'] . '</td></tr>';
    }
    $cRows = '';
    foreach ($o['hot_crash'] as $r) {
        $cRows .= '<tr><td>' . h((string)$r['w']) . '</td><td class="d">' . (int)$r['n'] . ' 次</td></tr>';
    }
    $h .= '<div class="row2">'
        . '<div class="card"><h2 class="ct">搜索热词 Top 15</h2><p class="sub">近 30 天，用户到底在找什么。</p>'
        . '<div class="tbl-wrap"><table class="tbl"><tbody>' . ($wRows ?: '<tr><td class="d">暂无</td></tr>')
        . '</tbody></table></div></div>'
        . '<div class="card"><h2 class="ct">崩溃 Top 10</h2><p class="sub">近 30 天异常摘要，按次数排。</p>'
        . '<div class="tbl-wrap"><table class="tbl"><tbody>' . ($cRows ?: '<tr><td class="d">暂无</td></tr>')
        . '</tbody></table></div></div></div>';

    $recent = '';
    foreach ($o['recent'] as $r) {
        $recent .= '<tr><td><a class="mini" href="/admin/index.php?p=devices&did='
            . urlencode((string)$r['did']) . '">' . h(substr((string)$r['did'], 0, 10)) . '</a></td>'
            . '<td class="d">' . h(apppanel_pf_name((string)$r['pf'])) . '</td>'
            . '<td>' . h((string)$r['model']) . '</td>'
            . '<td class="d">v' . h((string)$r['ver']) . '</td>'
            . '<td class="d">' . apppanel_ago((int)$r['last_ts']) . '</td>'
            . '<td class="d">' . (int)$r['beats'] . '</td></tr>';
    }
    $h .= '<div class="card"><h2 class="ct">最近活跃设备</h2>'
        . '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>设备</th><th>平台</th><th>机型</th>'
        . '<th>版本</th><th>最后活跃</th><th>心跳</th></tr></thead><tbody>'
        . ($recent ?: '<tr><td class="d">暂无</td></tr>') . '</tbody></table></div>'
        . '<div class="actions"><a class="btn btn-ghost btn-sm" href="/admin/index.php?p=devices">全部设备</a></div></div>';

    return $h;
}

/* ------------------------------ 设备 ------------------------------ */
function apppanel_devices(PDO $pdo, string $msg): string
{
    $did = (string)($_GET['did'] ?? '');
    $h = apppanel_css() . $msg;

    if ($did !== '' && appDidOk($did)) {
        $d = appDevDetail($pdo, $did);
        if (!$d['dev']) {
            return $h . '<div class="card"><div class="alert err">没有这台设备的记录</div>'
                . '<a class="btn btn-ghost btn-sm" href="/admin/index.php?p=devices">返回列表</a></div>';
        }
        $v = $d['dev'];
        $rows = '';
        foreach ($d['ev'] as $e) {
            $rows .= '<tr><td class="d">' . date('m-d H:i', (int)$e['ts']) . '</td><td><b>'
                . h((string)$e['t']) . '</b></td><td>' . h((string)$e['a']) . '</td>'
                . '<td class="d">' . h((string)$e['b']) . '</td></tr>';
        }
        // 推送命中表：能收到哪些、读了没有。已读是客户端 pushrd 回报，不是我们猜的
        $prow = '';
        foreach (($d['push'] ?? []) as $pr) {
            $now = time();
            $live = (int)$pr['active'] === 1
                && ((int)$pr['start_ts'] === 0 || (int)$pr['start_ts'] <= $now)
                && ((int)$pr['end_ts'] === 0 || (int)$pr['end_ts'] >= $now);
            $read = (int)($pr['read_ts'] ?? 0);
            $prow .= '<tr><td class="d">#' . (int)$pr['id'] . '</td>'
                . '<td><b>' . h((string)$pr['title']) . '</b>'
                . ((string)$pr['body'] !== '' ? '<div class="sub" style="margin:2px 0 0">'
                    . h(mb_substr((string)$pr['body'], 0, 46)) . '</div>' : '') . '</td>'
                . '<td class="d">' . ((string)$pr['pf'] === '' ? '全平台' : h(apppanel_pf_name((string)$pr['pf']))) . '</td>'
                . '<td class="d">' . ((string)$pr['country'] === '' ? '不限地区' : h((string)$pr['country'])) . '</td>'
                . '<td class="d">v' . ((int)$pr['vmin'] ?: '不限') . ' – v' . ((int)$pr['vmax'] ?: '不限') . '</td>'
                . '<td>' . ($live ? '<span class="tag ok">投放中</span>'
                    : ((int)$pr['active'] ? '<span class="tag">未到时段</span>' : '<span class="tag err">已停</span>')) . '</td>'
                . '<td class="d">' . ($read > 0 ? '<span class="tag ok">已读 ' . date('m-d H:i', $read) . '</span>'
                    : '<span class="tag warn">未读</span>') . '</td></tr>';
        }
        $pushBlock = '<div class="card"><h2 class="ct">推送命中记录</h2>'
            . '<p class="sub">按这台设备的平台、版本、地区反算它该收到哪些推送；'
            . '「已读」来自客户端回报，没有回报的统一显示未读，不做估算。</p>'
            . '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>#</th><th>标题</th><th>定向平台</th>'
            . '<th>定向地区</th><th>版本区间</th><th>状态</th><th>接收</th></tr></thead><tbody>'
            . ($prow !== '' ? $prow : '<tr><td class="d" colspan="7">这台设备没有命中任何推送</td></tr>')
            . '</tbody></table></div></div>';
        return $h
            . '<div class="card"><h2 class="ct">设备 ' . h(substr($did, 0, 16)) . '…</h2>'
            . '<p class="sub">设备号是客户端首次启动随机生成的，不含任何账号或硬件序列号。</p>'
            . '<div class="row3">'
            . '<div><div class="sub" style="margin:0">平台</div><b>' . h(apppanel_pf_name((string)$v['pf'])) . '</b></div>'
            . '<div><div class="sub" style="margin:0">机型</div><b>' . h((string)$v['model']) . '</b></div>'
            . '<div><div class="sub" style="margin:0">系统</div><b>' . h((string)$v['os']) . '</b></div>'
            . '</div><div class="row3" style="margin-top:14px">'
            . '<div><div class="sub" style="margin:0">客户端</div><b>v' . h((string)$v['ver']) . ' (code ' . (int)$v['code'] . ')</b></div>'
            . '<div><div class="sub" style="margin:0">首次出现</div><b>' . date('Y-m-d H:i', (int)$v['first_ts']) . '</b></div>'
            . '<div><div class="sub" style="margin:0">最后活跃</div><b>' . apppanel_ago((int)$v['last_ts']) . '</b></div>'
            . '</div><div class="row3" style="margin-top:14px">'
            . '<div><div class="sub" style="margin:0">心跳次数</div><b>' . (int)$v['beats'] . '</b></div>'
            . '<div><div class="sub" style="margin:0">IP</div><b style="word-break:break-all;font-family:ui-monospace,monospace">'
            . h(apppanel_ip($v)) . '</b></div>'
            . '<div><div class="sub" style="margin:0">标记</div><b>' . ((int)$v['banned'] ? '已标记' : '正常') . '</b></div>'
            . '</div><div class="row3" style="margin-top:14px">'
            . '<div><div class="sub" style="margin:0">归属地</div><b>' . h(apppanel_geo($v))
            . ' ' . apppanel_geo_tag($v) . '</b></div>'
            . '<div><div class="sub" style="margin:0">运营商</div><b>'
            . h((string)($v['isp'] ?? '') !== '' ? (string)$v['isp'] : '—') . '</b></div>'
            . '<div><div class="sub" style="margin:0">经纬度</div><b>'
            . (((float)$v['lat'] != 0.0 || (float)$v['lon'] != 0.0)
                ? h(number_format((float)$v['lat'], 4) . ', ' . number_format((float)$v['lon'], 4)) : '—') . '</b></div>'
            . '</div><div class="row3" style="margin-top:14px">'
            . '<div><div class="sub" style="margin:0">地理引擎</div><b>纯真库 · '
            . ((int)$v['geo_ts'] > 0 ? date('Y-m-d H:i', (int)$v['geo_ts']) . ' 更新' : '未解析') . '</b></div>'
            . '<div><div class="sub" style="margin:0">首次出现</div><b>' . date('Y-m-d H:i', (int)$v['first_ts']) . '</b></div>'
            . '<div><div class="sub" style="margin:0">窗口</div><b>'
            . ((int)$v['last_ts'] >= time() - APP_ONLINE_WINDOW ? '在线' : '离线') . '</b></div>'
            . '</div>'
            . '<form method="post" class="actions">'
            . '<input type="hidden" name="act" value="dev_ban"><input type="hidden" name="_t" value="' . h(csrf_token()) . '">'
            . '<input type="hidden" name="did" value="' . h($did) . '">'
            . '<button class="btn btn-ghost btn-sm" type="submit">'
            . ((int)$v['banned'] ? '取消标记' : '标记为可疑设备') . '</button>'
            . '<a class="btn btn-ghost btn-sm" href="/admin/index.php?p=devices">返回列表</a></form></div>'
            . $pushBlock
            . '<div class="card"><h2 class="ct">行为时间线</h2><p class="sub">最近 80 条事件，倒序。</p>'
            . '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>时间</th><th>事件</th><th>内容</th>'
            . '<th>附注</th></tr></thead><tbody>' . ($rows ?: '<tr><td class="d">还没有事件</td></tr>')
            . '</tbody></table></div></div>';
    }

    $q    = trim((string)($_GET['q'] ?? ''));
    $page = max(1, (int)($_GET['pg'] ?? 1));
    $per  = (int)($_GET['per'] ?? 50);
    if (!in_array($per, [20, 50, 100, 200], true)) $per = 50;
    $f = [
        'pf'      => (string)($_GET['pf'] ?? ''),
        'on'      => (string)($_GET['on'] ?? ''),
        'country' => (string)($_GET['country'] ?? ''),
        'ver'     => (string)($_GET['ver'] ?? ''),
        'sort'    => (string)($_GET['sort'] ?? 'last'),
    ];
    $facets = appDevFacets($pdo);
    $r      = appDevList($pdo, $q, $page, $per, $f);
    $pages  = max(1, (int)ceil($r['total'] / $r['per']));

    $tr = '';
    foreach ($r['rows'] as $v) {
        $online = (int)$v['last_ts'] >= time() - APP_ONLINE_WINDOW;
        $tr .= '<tr><td><a class="mini" href="/admin/index.php?p=devices&did=' . urlencode((string)$v['did'])
            . '">' . h(substr((string)$v['did'], 0, 10)) . '</a></td>'
            . '<td class="d">' . h(apppanel_pf_name((string)$v['pf'])) . '</td>'
            . '<td>' . h((string)$v['model']) . '</td>'
            . '<td class="d">v' . h((string)$v['ver']) . ' <span style="color:#94a3b8">/' . (int)$v['code'] . '</span></td>'
            . '<td class="d">' . h(apppanel_geo($v)) . apppanel_geo_tag($v)
            . ((string)($v['isp'] ?? '') !== '' ? '<div class="sub" style="margin:0;font-size:11px">' . h((string)$v['isp']) . '</div>' : '')
            . '</td>'
            . '<td class="d" style="font-family:ui-monospace,monospace;font-size:11.5px">' . h(apppanel_ip($v)) . '</td>'
            . '<td class="d">' . apppanel_ago((int)$v['last_ts']) . '</td>'
            . '<td class="d">' . (int)$v['beats'] . '</td>'
            . '<td class="d">' . ($online ? '<span style="color:#16a34a">在线</span>' : '<span style="color:#94a3b8">离线</span>')
            . ((int)$v['banned'] ? ' <span style="color:#dc2626">· 已标记</span>' : '') . '</td></tr>';
    }

    $qs = static function (array $over) use ($q, $f, $per): string {
        $p = array_merge(['p' => 'devices', 'q' => $q, 'per' => (string)$per], $f, $over);
        return '/admin/index.php?' . http_build_query(array_filter($p, static fn($v) => $v !== '' && $v !== null));
    };

    $pager = '';
    if ($pages > 1) {
        $from = max(1, $page - 4);
        $to   = min($pages, $from + 8);
        if ($page > 1) $pager .= '<a class="btn btn-ghost btn-sm" href="' . h($qs(['pg' => $page - 1])) . '">上一页</a> ';
        for ($i = $from; $i <= $to; $i++) {
            $pager .= '<a class="btn btn-ghost btn-sm" style="' . ($i === $page ? 'background:#eff6ff;font-weight:600' : '')
                . '" href="' . h($qs(['pg' => $i])) . '">' . $i . '</a> ';
        }
        if ($page < $pages) $pager .= '<a class="btn btn-ghost btn-sm" href="' . h($qs(['pg' => $page + 1])) . '">下一页</a>';
    }

    $opt = static function (array $vals, string $cur, string $allLabel, callable $label): string {
        $o = '<option value="">' . h($allLabel) . '</option>';
        foreach ($vals as $v) {
            $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === $cur ? ' selected' : '') . '>' . h($label((string)$v)) . '</option>';
        }
        return $o;
    };

    return $h . '<div class="card"><h2 class="ct">设备台账</h2>'
        . '<p class="sub">共 <b>' . (int)$r['total'] . '</b> 台，当前筛选 ' . count($r['rows']) . ' 台。'
        . '点设备号看完整行为时间线；归属地由服务器本地纯真库解析，不外发第三方。</p>'
        . '<form method="get" style="display:grid;grid-template-columns:2fr 1fr 1fr 1fr 1fr 1fr auto;gap:8px;align-items:end;margin-bottom:10px">'
        . '<input type="hidden" name="p" value="devices"><input type="hidden" name="per" value="' . $per . '">'
        . '<div><label>关键词</label><input type="text" name="q" value="' . h($q) . '" placeholder="设备号 / 机型 / 系统 / 版本 / IP / 城市"></div>'
        . '<div><label>平台</label><select name="pf">'
        . $opt($facets['pf'], $f['pf'], '全部', static fn($v) => apppanel_pf_name($v)) . '</select></div>'
        . '<div><label>在线</label><select name="on">'
        . '<option value="">全部</option><option value="1"' . ($f['on'] === '1' ? ' selected' : '') . '>在线</option>'
        . '<option value="0"' . ($f['on'] === '0' ? ' selected' : '') . '>离线</option></select></div>'
        . '<div><label>国家/地区</label><select name="country">' . $opt($facets['country'], $f['country'], '全部', static fn($v) => $v) . '</select></div>'
        . '<div><label>版本</label><select name="ver">' . $opt($facets['ver'], $f['ver'], '全部', static fn($v) => 'v' . $v) . '</select></div>'
        . '<div><label>排序</label><select name="sort">'
        . '<option value="last"' . ($f['sort'] === 'last' ? ' selected' : '') . '>最后活跃</option>'
        . '<option value="first"' . ($f['sort'] === 'first' ? ' selected' : '') . '>最新入网</option>'
        . '<option value="beats"' . ($f['sort'] === 'beats' ? ' selected' : '') . '>心跳最多</option></select></div>'
        . '<div style="display:flex;gap:6px"><button class="btn btn-sm" type="submit">筛选</button>'
        . '<a class="btn btn-ghost btn-sm" href="/admin/index.php?p=devices">重置</a></div>'
        . '</form>'
        . '<div class="actions" style="margin:0 0 12px">'
        . '<a class="btn btn-ghost btn-sm" href="' . h($qs(['export' => 'csv'])) . '">导出 CSV（当前筛选）</a>'
        . '<form method="post" style="display:inline"><input type="hidden" name="act" value="geo_new">'
        . '<input type="hidden" name="_t" value="' . h(csrf_token()) . '">'
        . '<button class="btn btn-ghost btn-sm" type="submit">补全未解析地理</button></form>'
        . '<form method="post" style="display:inline"><input type="hidden" name="act" value="geo_all">'
        . '<input type="hidden" name="_t" value="' . h(csrf_token()) . '">'
        . '<button class="btn btn-ghost btn-sm" type="submit">全量重算（切库后跑一次）</button></form>'
        . '<span class="sub" style="margin:7px 0 0">每页</span>'
        . implode(' ', array_map(static fn($n) => '<a class="btn btn-ghost btn-sm" href="' . h($qs(['per' => $n, 'pg' => 1])) . '">' . $n . '</a>', [20, 50, 100, 200]))
        . '</div>'
        . '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>设备</th><th>平台</th><th>机型</th>'
        . '<th>版本</th><th>归属地 / 运营商</th><th>IP</th><th>最后活跃</th><th>心跳</th><th>状态</th></tr></thead><tbody>'
        . ($tr ?: '<tr><td class="d" colspan="9">没有符合条件的设备</td></tr>') . '</tbody></table></div>'
        . '<div class="actions">' . $pager . '<span class="sub" style="margin:7px 0 0">第 ' . $page . ' / ' . $pages . ' 页</span></div></div>';
}

/* ------------------------------ 推送 ------------------------------ */
function apppanel_push(PDO $pdo, string $msg): string
{
    $list = appPushList($pdo);
    $rows = '';
    foreach ($list as $r) {
        $target = $r['pf'] === '' ? '全平台' : apppanel_pf_name((string)$r['pf']);
        if ((int)$r['vmin'] > 0 || (int)$r['vmax'] > 0) {
            $target .= ' · code ' . ((int)$r['vmin'] > 0 ? (int)$r['vmin'] : '*')
                . '~' . ((int)$r['vmax'] > 0 ? (int)$r['vmax'] : '*');
        }
        if ((string)($r['country'] ?? '') !== '') {
            $target .= ' · ' . (string)$r['country'];
        }
        $win = '立即';
        if ((int)$r['start_ts'] > 0 || (int)$r['end_ts'] > 0) {
            $win = ((int)$r['start_ts'] > 0 ? date('m-d H:i', (int)$r['start_ts']) : '现在')
                . ' → ' . ((int)$r['end_ts'] > 0 ? date('m-d H:i', (int)$r['end_ts']) : '长期');
        }
        $reach = (int)($r['reach'] ?? 0);
        $rows .= '<tr><td class="d">#' . (int)$r['id'] . '</td>'
            . '<td><b>' . h((string)$r['title']) . '</b>'
            . ((string)$r['body'] !== '' ? '<div class="sub" style="margin:2px 0 0">' . h(mb_substr((string)$r['body'], 0, 60)) . '</div>' : '')
            . '</td><td class="d">' . h($target) . '</td><td class="d">' . h($win) . '</td>'
            . '<td class="d">' . $reach . ' 台在线可收</td>'
            . '<td class="d">' . (int)$r['reads'] . ' 台已读</td>'
            . '<td class="d">' . ((int)$r['active'] ? '<span style="color:#16a34a">投放中</span>' : '已停') . '</td>'
            . '<td class="op"><form method="post" style="display:inline">'
            . '<input type="hidden" name="act" value="push_toggle"><input type="hidden" name="_t" value="' . h(csrf_token()) . '">'
            . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<button class="mini" type="submit">' . ((int)$r['active'] ? '停用' : '启用') . '</button></form>'
            . '<form method="post" style="display:inline">'
            . '<input type="hidden" name="act" value="push_del"><input type="hidden" name="_t" value="' . h(csrf_token()) . '">'
            . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<button class="mini danger" type="submit">删除</button></form></td></tr>';
    }

    // 地区下拉的候选来自现有设备的归属国家，没设备时只有「全球」
    $coOpt = '';
    foreach (appDevFacets($pdo)['country'] as $co) {
        $coOpt .= '<option value="' . h((string)$co) . '">' . h((string)$co) . '</option>';
    }
    $ops = '';
    foreach (appOpLogList($pdo, 20) as $lg) {
        $ops .= '<tr><td class="d">' . date('m-d H:i', (int)$lg['ts']) . '</td><td class="d">'
            . h((string)$lg['act']) . '</td><td class="d">' . h((string)$lg['note']) . '</td></tr>';
    }

    return apppanel_css() . $msg
        . '<div class="card"><h2 class="ct">新建推送</h2>'
        . '<p class="sub">客户端在启动或心跳（30 分钟）时拉取，同一条只弹一次。'
        . '正文里放公告、活动、新版本说明都行，不需要写 Markdown。</p>'
        . '<form method="post">'
        . '<input type="hidden" name="act" value="push_new"><input type="hidden" name="_t" value="' . h(csrf_token()) . '">'
        . '<label>标题<span class="hint">最多 80 字</span></label>'
        . '<input type="text" name="title" placeholder="例如：片库新增 1,200 部高清资源">'
        . '<label>正文<span class="hint">最多 600 字，客户端原样展示</span></label>'
        . '<textarea name="body" rows="3" placeholder="例如：本次同步了 12 个源，搜索「繁花」能直接看 4K 版。"></textarea>'
        . '<label>跳转链接<span class="hint">可空。填了就弹一个「去看看」按钮</span></label>'
        . '<input type="text" name="url" placeholder="https://www.zaixia.org/help/">'
        . '<div class="row3">'
        . '<div><label>投放平台</label><select name="pf"><option value="">全平台</option>'
        . '<option value="android">Android</option><option value="windows">Windows</option>'
        . '<option value="windows7">Win7</option><option value="ext">浏览器扩展</option></select></div>'
        . '<div><label>投放地区<span class="hint">按纯真库国家名，空=全球</span></label>'
        . '<select name="country"><option value="">全球</option>' . $coOpt . '</select></div>'
        . '<div><label>最低 code</label><input type="number" name="vmin" min="0" placeholder="0=不限"></div>'
        . '</div><div class="row3">'
        . '<div><label>最高 code</label><input type="number" name="vmax" min="0" placeholder="0=不限"></div>'
        . '<div><label>开始时间</label><input type="text" name="start" placeholder="2026-12-22 20:00，空=立即"></div>'
        . '<div><label>结束时间</label><input type="text" name="end" placeholder="空=长期有效"></div>'
        . '</div><div class="actions"><button class="btn" type="submit">创建并投放</button></div></form></div>'
        . '<div class="card"><h2 class="ct">已建推送</h2><p class="sub">共 ' . count($list) . ' 条，最近 60 条。'
        . '「在线可收」是按当前心跳在线设备实时算的覆盖量。</p>'
        . '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>#</th><th>内容</th><th>目标</th>'
        . '<th>时段</th><th>覆盖</th><th>已读</th><th>状态</th><th>操作</th></tr></thead><tbody>'
        . ($rows ?: '<tr><td class="d" colspan="8">还没有推送</td></tr>') . '</tbody></table></div></div>'
        . '<div class="card"><h2 class="ct">操作日志</h2><p class="sub">最近 20 条后台写操作，用于回溯。</p>'
        . '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>时间</th><th>动作</th><th>对象</th></tr></thead><tbody>'
        . ($ops ?: '<tr><td class="d" colspan="3">暂无</td></tr>') . '</tbody></table></div></div>';
}

/** 入口：index.php 传当前页签 */
function apppanel_page(string $which): string
{
    if (!apppanel_boot()) {
        return '<div class="card"><div class="alert err">找不到 App 数据层（/api/app_store.php），'
            . '请确认站点 api 目录完整。</div></div>';
    }
    $pdo = appOpen();
    if (!$pdo) {
        return '<div class="card"><div class="alert err">App 数据层打不开：/tmp/zaixia-data 不可写，'
            . '或 pdo_sqlite 未启用。先在服务器上确认这两点。</div></div>';
    }
    $msg = '';
    try { $msg = apppanel_actions($pdo); } catch (Throwable $e) {
        $msg = '<div class="alert err">操作失败：' . h($e->getMessage()) . '</div>';
    }
    if ($which === 'devices' && ($_GET['export'] ?? '') === 'csv') {
        $q  = trim((string)($_GET['q'] ?? ''));
        $f  = [
            'pf'      => (string)($_GET['pf'] ?? ''),
            'on'      => (string)($_GET['on'] ?? ''),
            'country' => (string)($_GET['country'] ?? ''),
            'ver'     => (string)($_GET['ver'] ?? ''),
            'sort'    => (string)($_GET['sort'] ?? 'last'),
        ];
        $rows = appDevExport($pdo, $q, $f);
        appOpLog($pdo, 'export_csv', '导出 ' . count($rows) . ' 台设备');
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="zaixia-devices-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        if ($out) {
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['设备号', '平台', '机型', '系统', '版本', 'code', '国家', '省/州', '城市', '运营商',
                'IP', '首次出现', '最后活跃', '心跳次数', '状态'], ',', '"', '');
            foreach ($rows as $v) {
                fputcsv($out, [
                    (string)$v['did'], (string)$v['pf'], (string)$v['model'], (string)$v['os'],
                    (string)$v['ver'], (string)$v['code'],
                    (string)$v['country'], (string)$v['region'], (string)$v['city'], (string)($v['isp'] ?? ''),
                    apppanel_ip($v),
                    (int)$v['first_ts'] > 0 ? date('Y-m-d H:i', (int)$v['first_ts']) : '',
                    (int)$v['last_ts'] > 0 ? date('Y-m-d H:i', (int)$v['last_ts']) : '',
                    (string)(int)$v['beats'],
                    (int)$v['last_ts'] >= time() - APP_ONLINE_WINDOW ? '在线' : '离线',
                ], ',', '"', '');
            }
            fclose($out);
        }
        exit;
    }
    if ($which === 'devices') return apppanel_devices($pdo, $msg);
    if ($which === 'push')    return apppanel_push($pdo, $msg);
    return apppanel_dash($pdo, $msg);
}
