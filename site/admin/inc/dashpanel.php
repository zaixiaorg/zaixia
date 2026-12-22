<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​​‌​​​‌‌​​​​‌​‌‌‌​​‌‌​‌‌​‌​​​​‌‌‌​​​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​‌​‌‌​‌‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 数据大屏
 * 作者：Holin
 *
 * 一张页面看四件事：有多少人在用、什么设备在用、人在哪、在想找什么。
 * 数据全部来自 app_store.php 的查询层，本文件只负责画。
 */

require_once dirname(dirname(__DIR__)) . '/api/app_store.php';

function sc_h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function sc_num(int $n): string
{
    if ($n >= 10000) return round($n / 10000, 1) . ' 万';
    return (string)$n;
}

function dashpanel_page(string $csrf): string
{
    $pdo = appOpen();
    if (!$pdo) {
        return '<div class="card"><div class="alert err">数据层打不开：/tmp/zaixia-data 不可写</div></div>';
    }

    // 手动补地理：默认只补没坐标的；带 force=1 是全量重算（换库后必跑一次）
    if (($_GET['geo'] ?? '') === '1' && ($_GET['t'] ?? '') === $csrf) {
        $force = (string)($_GET['force'] ?? '') === '1';
        $n = 0;
        for ($i = 0; $i < 10; $i++) {
            $got = appGeoBackfill($pdo, 300, $force);
            $n += $got;
            if ($got < 300) break;
        }
        appOpLog($pdo, $force ? 'geo_recalc' : 'geo_fill', '大屏处理 ' . $n . ' 台');
        $left = $force ? 0 : appCount($pdo, 'SELECT COUNT(*) FROM dev WHERE ip <> "" AND geo_ts = 0');
        header('Location: /admin/index.php?p=screen&geo_done=' . $n . '&geo_left=' . $left);
        exit;
    }

    $d = appScreen($pdo);
    $o = $d;
    $geoDone = (int)($_GET['geo_done'] ?? 0);
    $geoLeft = (int)($_GET['geo_left'] ?? 0);

    $dauPct = $o['dau_y'] > 0 ? round(($o['dau'] - $o['dau_y']) / $o['dau_y'] * 100, 1) : 0;
    $retPct = $o['ret_d1_base'] > 0 ? round($o['ret_d1'] / $o['ret_d1_base'] * 100, 1) : 0;
    $evToday = $o['launch_today'] + $o['search_today'] + $o['down_today'] + $o['play_today'];

    $json = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $geoPoints = count($d['geo']['points']);
    $unlocated = (int)$d['geo']['unlocated'];
    // 精度口径：纯真库有只到国家的段，必须和"精确到市"分开报，否则地图可信度被高估
    $gPrec = $d['geo']['precision'] ?? ['city' => 0, 'region' => 0, 'country' => 0, 'none' => 0];
    $precTxt = '市 ' . (int)$gPrec['city'] . ' · 省 ' . (int)$gPrec['region']
        . ' · 仅国家 ' . (int)$gPrec['country'];
    $hasData = $o['total'] > 0;

    $tip = '';
    if ($geoDone > 0) {
        $tip .= '<div class="alert ok">已补全 ' . $geoDone . ' 台，还剩 ' . $geoLeft . ' 台待解析</div>';
    }

    $h = $tip;
$h .= '<style>
.sc{--bg:#070E1A;--pnl:#0F1B2E;--pnl2:#13233A;--line:rgba(56,110,190,.26);--txt:#E6EDF7;--dim:#8AA0BE;
 --blue:#2563EB;--cyan:#38BDF8;--amber:#F59E0B;--red:#EF4444;--green:#22C55E;--violet:#8B5CF6;
 position:relative;isolation:isolate;color:var(--txt);padding:24px 28px 32px;
 min-height:calc(100vh - 66px);font-family:inherit;
 background:
 radial-gradient(1400px 700px at 10% -12%, rgba(37,99,235,.30), transparent 62%),
 radial-gradient(1000px 560px at 90% -6%, rgba(56,189,248,.18), transparent 64%),
 radial-gradient(900px 800px at 50% 124%, rgba(37,99,235,.14), transparent 62%),
 #070E1A;
 box-shadow:inset 0 0 0 1px rgba(56,110,190,.16)}
/* 极淡点阵网格：只在顶部区域显形，给深色底一层结构感，不抢图表 */
.sc:before{content:"";position:absolute;inset:0;z-index:0;pointer-events:none;
 background-image:linear-gradient(rgba(56,110,190,.06) 1px,transparent 1px),
 linear-gradient(90deg,rgba(56,110,190,.06) 1px,transparent 1px);
 background-size:56px 56px;
 -webkit-mask-image:radial-gradient(1300px 780px at 50% 0%,#000 26%,transparent 76%);
 mask-image:radial-gradient(1300px 780px at 50% 0%,#000 26%,transparent 76%)}
.sc>*{position:relative;z-index:1}
.sc *{box-sizing:border-box}
.sc-top{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;margin-bottom:22px;flex-wrap:wrap;position:relative;padding-bottom:16px}
.sc-top:after{content:"";position:absolute;left:0;right:0;bottom:0;height:1px;
 background:linear-gradient(90deg,rgba(56,189,248,.7),rgba(37,99,235,.25) 45%,transparent)}
.sc-title{font-size:clamp(20px,1.6vw,32px);font-weight:700;letter-spacing:1.2px;line-height:1.2}
.sc-title b{background:linear-gradient(92deg,#7DD3FC,#38BDF8 45%,#2563EB);
 -webkit-background-clip:text;background-clip:text;color:transparent}
.sc-sub{font-size:12px;color:var(--dim);margin-top:6px;line-height:1.7}
.sc-act{display:flex;gap:8px;flex-wrap:wrap}
.sc-btn{background:rgba(37,99,235,.16);border:1px solid var(--line);color:var(--txt);border-radius:9px;
 padding:9px 16px;font-size:13px;cursor:pointer;text-decoration:none;transition:background .16s,border-color .16s}
.sc-btn:hover{background:rgba(37,99,235,.3);border-color:rgba(56,189,248,.45)}
.sc-live{display:inline-flex;align-items:center;gap:6px;font-size:11.5px;color:#8AA0BE}
.sc-live i{width:7px;height:7px;border-radius:50%;background:#22C55E;box-shadow:0 0 0 0 rgba(34,197,94,.7);animation:scpulse 1.8s infinite}
@keyframes scpulse{0%{box-shadow:0 0 0 0 rgba(34,197,94,.6)}70%{box-shadow:0 0 0 9px rgba(34,197,94,0)}100%{box-shadow:0 0 0 0 rgba(34,197,94,0)}}

/* ---- KPI ---- */
.sc-kpi{display:grid;grid-template-columns:repeat(6,1fr);gap:18px;margin-bottom:20px}
.sc-k{background:linear-gradient(160deg,rgba(19,35,58,.95),rgba(11,21,37,.92));
 border:1px solid var(--line);border-radius:16px;padding:20px 22px 18px;position:relative;overflow:hidden;
 box-shadow:0 10px 26px rgba(3,8,18,.38), inset 0 1px 0 rgba(255,255,255,.045);
 transition:transform .18s,box-shadow .18s}
.sc-k:before{content:"";position:absolute;left:0;top:14px;bottom:14px;width:3px;border-radius:0 3px 3px 0;
 background:var(--blue);box-shadow:0 0 14px rgba(56,189,248,.55)}
.sc-k.g:before{background:var(--green)}.sc-k.a:before{background:var(--amber)}
.sc-k.c:before{background:var(--cyan)}.sc-k.r:before{background:var(--red)}
.sc-k:hover{transform:translateY(-2px);box-shadow:0 16px 34px rgba(3,8,18,.52), inset 0 1px 0 rgba(255,255,255,.07)}
.sc-kn{font-size:clamp(28px,2.4vw,46px);font-weight:700;line-height:1.08;letter-spacing:.4px;font-variant-numeric:tabular-nums;
 background:linear-gradient(180deg,#FFFFFF,#BFDBFE);-webkit-background-clip:text;background-clip:text;color:transparent}
.sc-kl{font-size:13.5px;color:#B7C8DE;margin-top:7px;letter-spacing:.2px}
.sc-kd{font-size:11.5px;margin-top:6px;color:var(--dim);line-height:1.5}
.sc-up{color:var(--green)}.sc-dn{color:var(--red)}

/* ---- 12 列骨架 ---- */
.sc-g12{display:grid;grid-template-columns:repeat(12,1fr);gap:20px;margin-bottom:20px}
.sp3{grid-column:span 3}.sp4{grid-column:span 4}.sp6{grid-column:span 6}
.sp8{grid-column:span 8}.sp12{grid-column:span 12}
.sc-stack{display:grid;grid-template-rows:1fr 1fr;gap:20px;min-height:0}
.sc-stack>.sc-box{display:flex;flex-direction:column;min-height:0}

/* ---- 卡片 ---- */
.sc-box{background:linear-gradient(170deg,rgba(15,27,46,.95),rgba(10,19,33,.93));
 border:1px solid var(--line);border-radius:16px;padding:20px 22px 18px;position:relative;overflow:hidden;
 box-shadow:0 12px 30px rgba(3,8,18,.34), inset 0 1px 0 rgba(255,255,255,.04)}
.sc-box:after{content:"";position:absolute;left:16px;right:16px;top:0;height:1px;
 background:linear-gradient(90deg,transparent,rgba(56,189,248,.34),transparent);pointer-events:none}
.sc-box h4{margin:0 0 4px;font-size:14.5px;font-weight:600;letter-spacing:.35px;
 display:flex;align-items:center;justify-content:space-between;gap:10px;padding-left:12px;position:relative}
.sc-box h4:before{content:"";position:absolute;left:0;top:3px;bottom:3px;width:3px;border-radius:2px;
 background:linear-gradient(180deg,var(--cyan),var(--blue))}
.sc-box p{margin:0 0 12px;font-size:11.5px;color:var(--dim);padding-left:12px}
.sc-chart{width:100%}
.sc-stack .sc-chart{flex:1;min-height:140px}
.sc-map{height:clamp(380px,46vh,640px)}
.sc-h300{height:clamp(260px,26vh,380px)}
.sc-h280{height:clamp(240px,24vh,340px)}
.sc-legend{display:flex;gap:18px;font-size:11.5px;color:var(--dim);margin-top:10px;flex-wrap:wrap}
.sc-dot{display:inline-block;width:7px;height:7px;border-radius:50%;margin-right:5px;vertical-align:1px}

/* ---- 排行列表 ---- */
.sc-rank{overflow:auto;max-height:360px;padding-right:2px}
.sc-rank::-webkit-scrollbar{width:5px}
.sc-rank::-webkit-scrollbar-thumb{background:rgba(148,163,184,.26);border-radius:5px}
.sc-r{display:flex;align-items:center;gap:9px;padding:6px 0;border-bottom:1px dashed rgba(56,110,190,.14);font-size:12.5px}
.sc-r:last-child{border:0}
.sc-rk{width:18px;color:var(--dim);font-size:10.5px;text-align:right;flex:none;font-variant-numeric:tabular-nums}
.sc-rn{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sc-rv{color:var(--cyan);font-variant-numeric:tabular-nums;font-size:11.5px;flex:none}
.sc-empty{padding:30px 0;text-align:center;color:var(--dim);font-size:12px}

/* ---- 地图内切换 ---- */
.sc-tabs{display:inline-flex;background:rgba(9,18,32,.9);border:1px solid rgba(56,110,190,.3);border-radius:8px;padding:2px;flex:none}
.sc-tab{appearance:none;border:0;background:transparent;color:#8AA0BE;font-size:11px;line-height:1;padding:5px 10px;border-radius:6px;cursor:pointer;font-family:inherit;transition:all .16s}
.sc-tab:hover{color:#C7D5E8}
.sc-tab.on{background:linear-gradient(180deg,rgba(56,189,248,.28),rgba(37,99,235,.34));color:#EAF4FF;box-shadow:inset 0 0 0 1px rgba(56,189,248,.35)}

/* ---- 响应式：先 6 列再单列，地图高随宽度收 ---- */
@media (max-width:1500px){
 .sc-kn{font-size:clamp(26px,2.6vw,38px)}
 .sc-g12{gap:16px}
}
@media (max-width:1200px){
 .sc-g12{grid-template-columns:repeat(6,1fr)}
 .sp8,.sp6{grid-column:span 6}.sp4,.sp3{grid-column:span 3}
 .sc-kpi{grid-template-columns:repeat(3,1fr);gap:14px}
 .sc-map{height:clamp(320px,46vw,460px)}
 .sc-stack{grid-template-rows:auto auto;gap:14px}
 .sc-stack .sc-chart{min-height:180px;height:180px;flex:none}
}
@media (max-width:820px){
 .sc{padding:16px 14px 22px}
 .sc-g12{grid-template-columns:1fr;gap:13px}
 .sp3,.sp4,.sp6,.sp8,.sp12{grid-column:span 1}
 .sc-kpi{grid-template-columns:1fr 1fr}
 .sc-box{padding:14px 14px 12px}
 .sc-rank{max-height:260px}
}
</style>
<div class="sc">';

    // ---------- 顶部 ----------
    $h .= '<div class="sc-top"><div><div class="sc-title">在下 · <b>App 数据大屏</b></div>'
        . '<div class="sc-sub"><span class="sc-live"><i></i>实时</span> ' . sc_h(date('Y-m-d H:i:s')) . ' · 在线口径 ' . (APP_ONLINE_WINDOW / 60) . ' 分钟内有心跳 · 安卓 / Windows / Win7 同池 · 地理：纯真库本地解析</div></div>'
        . '<div class="sc-act">'
        . '<a class="sc-btn" href="/admin/index.php?p=screen">刷新</a>'
        . '<a class="sc-btn" href="/admin/index.php?p=screen&geo=1&t=' . sc_h($csrf) . '">补全地理 ' . ($unlocated > 0 ? '(' . $unlocated . ')' : '') . '</a>'
        . '<a class="sc-btn" href="/admin/index.php?p=screen&geo=1&force=1&t=' . sc_h($csrf) . '">全量重算</a>'
        . '<a class="sc-btn" href="/admin/index.php?p=devices">设备明细</a>'
        . '</div></div>';

    // ---------- KPI ----------
    $h .= '<div class="sc-kpi">';
    $h .= '<div class="sc-k"><div class="sc-kn">' . sc_num((int)$o['total']) . '</div><div class="sc-kl">累计设备</div>'
        . '<div class="sc-kd">在线 ' . (int)$o['online'] . ' · 封禁 ' . (int)$o['banned'] . '</div></div>';
    $h .= '<div class="sc-k g"><div class="sc-kn">' . (int)$o['online'] . '</div><div class="sc-kl">当前在线</div>'
        . '<div class="sc-kd">' . (APP_ONLINE_WINDOW / 60) . ' 分钟内有心跳</div></div>';
    $h .= '<div class="sc-k a"><div class="sc-kn">' . sc_num((int)$o['dau']) . '</div><div class="sc-kl">今日活跃</div>'
        . '<div class="sc-kd">较昨日 <span class="' . ($dauPct >= 0 ? 'sc-up' : 'sc-dn') . '">' . ($dauPct >= 0 ? '+' : '') . $dauPct . '%</span></div></div>';
    $h .= '<div class="sc-k c"><div class="sc-kn">' . sc_num((int)$o['new_today']) . '</div><div class="sc-kl">今日新增</div>'
        . '<div class="sc-kd">近 7 天 ' . (int)$o['new_7d'] . '</div></div>';
    $h .= '<div class="sc-k"><div class="sc-kn">' . sc_num($evToday) . '</div><div class="sc-kl">今日事件</div>'
        . '<div class="sc-kd">搜 ' . (int)$o['search_today'] . ' · 下 ' . (int)$o['down_today'] . ' · 播 ' . (int)$o['play_today'] . '</div></div>';
    $h .= '<div class="sc-k r"><div class="sc-kn">' . ($o['ret_d1_base'] > 0 ? $retPct . '%' : '—') . '</div><div class="sc-kl">次日留存</div>'
        . '<div class="sc-kd">' . (int)$o['ret_d1'] . ' / ' . (int)$o['ret_d1_base'] . ' 台</div></div>';
    $h .= '</div>';

    if (!$hasData) {
        $h .= '<div class="sc-box" style="margin-top:4px"><div class="sc-empty">还没有客户端上报。装一次 1.0.6 / 1.2.7 以上版本，启动后 10 秒内就会出现第一台设备。</div></div></div>';
        return $h;
    }

    // ---------- 地图 + 平台 + 24h ----------
    $h .= '<div class="sc-g12">';
    $h .= '<div class="sc-box sp6"><h4>用户地理分布'
        . '<span class="sc-tabs"><button type="button" class="sc-tab on" data-map="world">世界</button>'
        . '<button type="button" class="sc-tab" data-map="china">中国</button></span></h4>'
        . '<p id="sc-map-sub">按国家聚合，蓝点在线、灰点离线；点大小=设备数</p>'
        . '<div id="sc-map" class="sc-chart sc-map"></div>'
        . '<div class="sc-legend"><span><i class="sc-dot" style="background:#38BDF8"></i>在线</span>'
        . '<span><i class="sc-dot" style="background:#64748B"></i>离线</span>'
        . '<span id="sc-map-foot">已定位 ' . $geoPoints . ' 个国家/地区 · 精度：' . h($precTxt) . ' · 待定位 ' . $unlocated . ' 台</span></div></div>';
    $h .= '<div class="sc-stack sp6">';
    $h .= '<div class="sc-box"><h4>24 小时事件量</h4><p>每小时全部客户端行为条数</p><div id="sc-hour" class="sc-chart"></div></div>';
    $h .= '<div class="sc-box"><h4>平台占比</h4><p>全部设备按端拆分，安卓 / Windows / Win7 同池</p><div id="sc-pf" class="sc-chart"></div></div>';
    $h .= '</div>';
    $h .= '</div>';

    // ---------- 趋势 + 版本 ----------
    $h .= '<div class="sc-g12">';
    $h .= '<div class="sc-box sp8"><h4>近 14 天活跃 / 新增</h4><p>活跃=当天有任意上报的设备数，新增=首次出现的设备</p><div id="sc-trend" class="sc-chart sc-h300"></div></div>';
    $h .= '<div class="sc-box sp4"><h4>版本 × 平台分布</h4><p>决定下次修复投给哪个版本</p><div id="sc-ver" class="sc-chart sc-h300"></div></div>';
    $h .= '</div>';

    // ---------- 画像三连 ----------
    $h .= '<div class="sc-g12">';
    $h .= '<div class="sc-box sp4"><h4>机型 / CPU Top 10</h4><p>安卓取机型，PC 取处理器</p><div class="sc-rank">';
    $modelRows = '';
    foreach ($o['profile']['model'] as $i => $r) {
        $label = mb_substr((string)$r['k'], 0, 26);
        $modelRows .= '<div class="sc-r"><span class="sc-rk">' . ($i + 1) . '</span><span class="sc-rn" title="' . sc_h($r['k']) . '">'
            . sc_h($label) . ' <span style="color:#8AA0BE;font-size:10.5px">' . sc_h((string)$r['pf']) . '</span></span>'
            . '<span class="sc-rv">' . (int)$r['n'] . '</span></div>';
    }
    $h .= $modelRows !== '' ? $modelRows : '<div class="sc-empty">暂无</div>';
    $h .= '</div></div>';
    $h .= '<div class="sc-box sp4"><h4>屏幕分辨率</h4><p>近 3000 次启动取样</p><div id="sc-res" class="sc-chart sc-h280"></div></div>';
    $h .= '<div class="sc-box sp4"><h4>系统语言 / 系统版本</h4><p>语言取启动时的 Locale</p><div id="sc-lang" class="sc-chart sc-h280"></div></div>';
    $h .= '</div>';

    // ---------- 地区 + 城市 + 运营商 + 热词 ----------
    $h .= '<div class="sc-g12">';
    $h .= '<div class="sc-box sp3"><h4>国家 / 地区 Top</h4><p>在线 / 总数</p><div class="sc-rank">';
    $geoRows = '';
    foreach (array_slice($o['geo']['points'], 0, 12) as $i => $p) {
        $pct = $p['n'] > 0 ? round($p['on'] / $p['n'] * 100) : 0;
        $geoRows .= '<div class="sc-r"><span class="sc-rk">' . ($i + 1) . '</span><span class="sc-rn">' . sc_h($p['c']) . '</span>'
            . '<span class="sc-rv">' . $p['on'] . ' / ' . $p['n'] . '　<span style="color:#8AA0BE">' . $pct . '%</span></span></div>';
    }
    $h .= $geoRows !== '' ? $geoRows : '<div class="sc-empty">还没有地理数据，点右上「补全地理」</div>';
    $h .= '</div></div>';
    $h .= '<div class="sc-box sp3"><h4>城市 Top 12</h4><p>精确到市，用于投放决策</p><div class="sc-rank">';
    $cityRows = '';
    foreach ($o['geo']['cities'] as $i => $c) {
        $cityRows .= '<div class="sc-r"><span class="sc-rk">' . ($i + 1) . '</span><span class="sc-rn">' . sc_h($c['country'] . ' · ' . $c['city']) . '</span>'
            . '<span class="sc-rv">' . (int)$c['online'] . ' / ' . (int)$c['n'] . '</span></div>';
    }
    $h .= $cityRows !== '' ? $cityRows : '<div class="sc-empty">暂无</div>';
    $h .= '</div></div>';
    $h .= '<div class="sc-box sp3"><h4>运营商 / 机房 Top 10</h4><p>纯真库 isp 字段，识别家宽与机房</p><div class="sc-rank">';
    $ispRows = '';
    foreach (array_slice((array)($o['geo']['isp'] ?? []), 0, 10) as $i => $s) {
        $ispRows .= '<div class="sc-r"><span class="sc-rk">' . ($i + 1) . '</span>'
            . '<span class="sc-rn" title="' . sc_h((string)$s['isp']) . '">' . sc_h(mb_substr((string)$s['isp'], 0, 18)) . '</span>'
            . '<span class="sc-rv">' . (int)$s['online'] . ' / ' . (int)$s['n'] . '</span></div>';
    }
    $h .= $ispRows !== '' ? $ispRows : '<div class="sc-empty">暂无（先跑一次全量重算）</div>';
    $h .= '</div></div>';
    $h .= '<div class="sc-box sp3"><h4>搜索热词 Top 15</h4><p>近 30 天，用户到底在找什么</p><div class="sc-rank">';
    $wordRows = '';
    foreach ($o['hot_word'] as $i => $w) {
        $wordRows .= '<div class="sc-r"><span class="sc-rk">' . ($i + 1) . '</span><span class="sc-rn">' . sc_h($w['w']) . '</span>'
            . '<span class="sc-rv">' . (int)$w['n'] . '</span></div>';
    }
    $h .= $wordRows !== '' ? $wordRows : '<div class="sc-empty">暂无</div>';
    $h .= '</div></div>';
    $h .= '</div>';

    // ---------- 崩溃 ----------
    if ($o['hot_crash']) {
        $h .= '<div class="sc-box sp12" style="margin-top:16px"><h4>崩溃 Top 10</h4><p>近 30 天异常摘要</p><div class="sc-rank" style="max-height:220px">';
        foreach ($o['hot_crash'] as $i => $c) {
            $h .= '<div class="sc-r"><span class="sc-rk">' . ($i + 1) . '</span><span class="sc-rn" title="' . sc_h($c['w']) . '">'
                . sc_h(mb_substr((string)$c['w'], 0, 70)) . '</span><span class="sc-rv">' . (int)$c['n'] . '</span></div>';
        }
        $h .= '</div></div>';
    }

    $h .= '</div>';

    // ---------- 脚本 ----------
    $h .= '<script src="/admin/assets/echarts.min.js"></script>
<script>
(function(){
  var D = ' . $json . ';
  if (!window.echarts) { return; }
  var AX = {axisLine:{lineStyle:{color:"rgba(56,110,190,.35)"}},axisLabel:{color:"#8AA0BE",fontSize:11},
            splitLine:{lineStyle:{color:"rgba(56,110,190,.12)"}}};
  var TXT = {color:"#E6EDF7",fontSize:11};
  function mk(id, opt){ var el = document.getElementById(id); if(!el) return null;
    var c = echarts.init(el, null, {renderer:"canvas"});
    c.setOption(opt); return c; }
  window.addEventListener("resize", function(){
    ["sc-hour","sc-map","sc-pf","sc-trend","sc-ver","sc-res","sc-lang"].forEach(function(id){
      var el = document.getElementById(id); if(!el) return;
      var ins = echarts.getInstanceByDom(el); if(ins) ins.resize();
    });
  });

  // 24 小时
  mk("sc-hour", {
    grid:{left:36,right:10,top:14,bottom:22},
    tooltip:{trigger:"axis"},
    xAxis:{type:"category",data:D.hourly.map(function(x){return x.h;}),axisLine:AX.axisLine,axisLabel:{color:"#8AA0BE",fontSize:9},axisTick:{show:false}},
    yAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    series:[{type:"bar",data:D.hourly.map(function(x){return x.n;}),barWidth:"55%",
      itemStyle:{borderRadius:[3,3,0,0],color:{type:"linear",x:0,y:0,x2:0,y2:1,colorStops:[{offset:0,color:"#38BDF8"},{offset:1,color:"rgba(37,99,235,.25)"}]}}}]
  });

  // 世界地图 / 中国省级下钻
  var on = [], off = [];
  (D.geo.points || []).forEach(function(p){
    if (p.on > 0) on.push({name:p.c, value:[p.lon, p.lat, p.on, p.n]});
    if (p.off > 0) off.push({name:p.c, value:[p.lon, p.lat, p.off, p.n]});
  });
  var MAP = null, provIdx = {}, mapMode = "world";
  // 纯真库给的是简称（浙江/广东/北京），GeoJSON 是全称（浙江省），这里建一张归一化索引
  function normProv(s){
    return String(s || "").replace(/(维吾尔|壮族|回族|特别行政区|自治区|省|市)/g, "").replace(/内蒙古.*/, "内蒙古");
  }
  function drawWorld(){ return {
    tooltip:{trigger:"item",backgroundColor:"rgba(15,27,46,.95)",borderColor:"rgba(56,110,190,.5)",
      textStyle:{color:"#E6EDF7",fontSize:11},
      formatter:function(pp){
        if (!pp.value) return pp.name;
        var v = pp.value;
        return "<b>" + pp.name + "</b><br/>" + (pp.seriesName === "在线" ? "在线 " : "离线 ") + v[2] + " 台<br/>该地区总设备 " + v[3] + " 台";
      }},
    geo:{map:"world",roam:true,silent:false,layoutCenter:["50%","51%"],layoutSize:"114%",itemStyle:{areaColor:"#12233B",borderColor:"rgba(56,110,190,.35)",borderWidth:.6},
      emphasis:{itemStyle:{areaColor:"#1B3557"},label:{show:false}}},
    series:[
      {name:"在线",type:"effectScatter",coordinateSystem:"geo",data:on,
        symbolSize:function(v){ return Math.min(26, 7 + Math.log(v[2]+1) * 4.2); },
        rippleEffect:{scale:3.2,brushType:"stroke"},
        itemStyle:{color:"#38BDF8",shadowBlur:12,shadowColor:"rgba(56,189,248,.85)"},
        zlevel:2},
      {name:"离线",type:"scatter",coordinateSystem:"geo",data:off,
        symbolSize:function(v){ return Math.min(22, 6.5 + Math.log(v[2]+1) * 3.6); },
        itemStyle:{color:"#7C9BC4",borderColor:"rgba(147,197,253,.6)",borderWidth:.8,
          shadowBlur:9,shadowColor:"rgba(96,165,250,.45)"},
        zlevel:1}
    ]
  }; }
  function drawChina(){
    var rows = (D.geo.provinces || []);
    var data = rows.map(function(p){
      return {name: provIdx[p.name] || p.name, value: p.n, online: p.on, off: p.off};
    });
    var maxN = 0; data.forEach(function(d){ if (d.value > maxN) maxN = d.value; });
    return {
      tooltip:{trigger:"item",backgroundColor:"rgba(15,27,46,.95)",borderColor:"rgba(56,110,190,.5)",
        textStyle:{color:"#E6EDF7",fontSize:11},
        formatter:function(pp){
          if (!pp.data || pp.data.value == null) return pp.name + "<br/>暂无设备";
          return "<b>" + pp.name + "</b><br/>在线 " + (pp.data.online || 0) + " 台<br/>"
            + "总设备 " + pp.data.value + " 台<br/>在线率 "
            + (pp.data.value ? Math.round((pp.data.online||0) / pp.data.value * 100) : 0) + "%";
        }},
      visualMap:{min:0,max:Math.max(1, maxN),left:8,bottom:8,calculable:false,
        text:["多","少"],textStyle:{color:"#8AA0BE",fontSize:11},itemWidth:9,itemHeight:52,
        inRange:{color:["#14263F","#1E4B8F","#2563EB","#38BDF8"]}},
      geo:{map:"china",roam:true,silent:true,layoutCenter:["50%","52%"],layoutSize:"112%",
        itemStyle:{areaColor:"#12233B",borderColor:"rgba(56,110,190,.35)",borderWidth:.6}},
      series:[{type:"map",map:"china",geoIndex:0,data:data,
        label:{show:true,color:"#C7D5E8",fontSize:9,formatter:function(p){
          return p.data && p.data.value ? p.data.value : "";
        }},
        emphasis:{label:{show:true,color:"#fff",fontSize:11},itemStyle:{areaColor:"#1B3557"}},
        select:{disabled:true}}]
    };
  }
  function drawMap(){
    var opt = mapMode === "china" ? drawChina() : drawWorld();
    if (!MAP) { MAP = mk("sc-map", opt); }
    else { MAP.setOption(opt, true); }
    var sub = document.getElementById("sc-map-sub"), foot = document.getElementById("sc-map-foot");
    if (sub) sub.textContent = mapMode === "china"
      ? "中国省级分布，颜色越亮设备越多；点「世界」回上级"
      : "按国家聚合，蓝点在线、灰点离线；点大小=设备数";
    if (foot && mapMode === "china") foot.textContent = "国内已定位 " + (D.geo.cnTotal || 0) + " 台 · 覆盖 "
      + ((D.geo.provinces || []).length) + " 个省/直辖市";
    else if (foot) foot.textContent = "已覆盖 " + (D.geo.points || []).length + " 个国家/地区 · 在线 "
      + on.length + " 处 · 精度："
      + (function(){
          var p = D.geo.precision || {city:0, region:0, country:0};
          return "市 " + (p.city||0) + " · 省 " + (p.region||0) + " · 仅国家 " + (p.country||0);
        })() + " · 待定位 " + (D.geo.unlocated || 0) + " 台";
    return MAP;
  }
  // 地图必须先把 GeoJSON 注册进 ECharts 再建实例，
  // 否则 geo.map 指向一个还不存在的注册名，内部取 regions 时会抛错、整块图表白屏
  var worldReady = fetch("/admin/assets/world.json").then(function(r){ return r.json(); })
    .then(function(j){ echarts.registerMap("world", j); }).catch(function(){});
  var chinaReady = fetch("/admin/assets/china.json").then(function(r){ return r.json(); })
    .then(function(j){
      (j.features || []).forEach(function(f){ provIdx[normProv(f.properties && f.properties.name)] = f.properties.name; });
      echarts.registerMap("china", j);
    }).catch(function(){});
  Promise.all([worldReady, chinaReady]).then(function(){
    drawMap();
    // 世界视图点中国 → 直接下钻到省级；这是老板点过头的交互，别做成"再点一个按钮"
    if (MAP) MAP.on("click", function(e){
      if (mapMode === "world" && e && (e.name === "中国" || e.name === "China")) {
        mapMode = "china";
        document.querySelectorAll(".sc-tab").forEach(function(b){
          b.classList.toggle("on", b.getAttribute("data-map") === "china");
        });
        drawMap();
      }
    });
    document.querySelectorAll(".sc-tab").forEach(function(b){
      b.addEventListener("click", function(){
        var m = b.getAttribute("data-map");
        if (m === mapMode) return;
        mapMode = m;
        document.querySelectorAll(".sc-tab").forEach(function(x){ x.classList.toggle("on", x === b); });
        drawMap();
      });
    });
  }).catch(function(){ drawMap(); });

  // 平台占比
  var pfName = {"android":"Android","windows":"Windows","windows7":"Win7","":"未知"};
  var pfData = (D.profile.online_pf.length ? D.profile.online_pf : D.profile.by_pf).map(function(x){
    return {name: pfName[x.pf] || x.pf, value: x.n};
  });
  mk("sc-pf", {
    tooltip:{trigger:"item",backgroundColor:"rgba(15,27,46,.95)",borderColor:"rgba(56,110,190,.5)",textStyle:{color:"#E6EDF7",fontSize:11}},
    legend:{bottom:0,textStyle:{color:"#8AA0BE",fontSize:11},itemWidth:9,itemHeight:9,
      formatter:function(n){
        var tot = 0, sel = 0;
        pfData.forEach(function(x){ tot += x.value; if (x.name === n) sel = x.value; });
        return n + " " + (tot ? (sel / tot * 100).toFixed(tot % 100 === 0 ? 0 : 1) : 0) + "%";
      }},
    color:["#2563EB","#38BDF8","#F59E0B","#64748B"],
    series:[{type:"pie",radius:["56%","80%"],center:["50%","44%"],avoidLabelOverlap:true,
      label:{show:false},
      labelLine:{show:false},
      emphasis:{label:{show:true,color:"#E6EDF7",fontSize:11,formatter:"{b} {d}%"}},
      itemStyle:{borderColor:"#0F1B2E",borderWidth:2},
      data:pfData.length?pfData:[{name:"暂无",value:1}]}]
  });

  // 趋势
  mk("sc-trend", {
    grid:{left:36,right:12,top:30,bottom:22},
    tooltip:{trigger:"axis"},
    legend:{top:0,right:0,textStyle:{color:"#8AA0BE",fontSize:11},itemWidth:10,itemHeight:8},
    xAxis:{type:"category",boundaryGap:false,data:D.trend.map(function(x){return x.day;}),axisLine:AX.axisLine,axisLabel:{color:"#8AA0BE",fontSize:9},axisTick:{show:false}},
    yAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    series:[
      {name:"活跃",type:"line",smooth:true,symbolSize:4,data:D.trend.map(function(x){return x.act;}),
        lineStyle:{width:2,color:"#38BDF8"},itemStyle:{color:"#38BDF8"},
        areaStyle:{color:{type:"linear",x:0,y:0,x2:0,y2:1,colorStops:[{offset:0,color:"rgba(56,189,248,.32)"},{offset:1,color:"rgba(56,189,248,0)"}]}}},
      {name:"新增",type:"line",smooth:true,symbolSize:4,data:D.trend.map(function(x){return x.new;}),
        lineStyle:{width:2,color:"#F59E0B",type:"dashed"},itemStyle:{color:"#F59E0B"}}
    ]
  });

  // 版本
  var vd = D.profile.pf_ver.map(function(x){ return {name:(pfName[x.pf]||x.pf)+" "+x.ver, value:x.n}; });
  mk("sc-ver", {
    grid:{left:80,right:24,top:10,bottom:16},
    tooltip:{trigger:"axis",axisPointer:{type:"shadow"}},
    xAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    yAxis:{type:"category",data:vd.map(function(x){return x.name;}).reverse(),axisLine:AX.axisLine,axisLabel:{color:"#8AA0BE",fontSize:11},axisTick:{show:false}},
    series:[{type:"bar",data:vd.map(function(x){return x.value;}).reverse(),barWidth:"52%",
      itemStyle:{borderRadius:[0,4,4,0],color:{type:"linear",x:0,y:0,x2:1,y2:0,colorStops:[{offset:0,color:"#2563EB"},{offset:1,color:"#38BDF8"}]}},
      label:{show:true,position:"right",color:"#8AA0BE",fontSize:11}}]
  });

  // 分辨率
  mk("sc-res", {
    grid:{left:34,right:12,top:8,bottom:20},
    tooltip:{trigger:"axis"},
    xAxis:{type:"category",data:D.profile.res.map(function(x){return x.k;}),axisLine:AX.axisLine,axisLabel:{color:"#8AA0BE",fontSize:9,rotate:32},axisTick:{show:false}},
    yAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    series:[{type:"bar",data:D.profile.res.map(function(x){return x.n;}),barWidth:"52%",
      itemStyle:{borderRadius:[3,3,0,0],color:"#38BDF8"}}]
  });

  // 语言
  mk("sc-lang", {
    grid:{left:60,right:24,top:8,bottom:16},
    tooltip:{trigger:"axis",axisPointer:{type:"shadow"}},
    xAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    yAxis:{type:"category",data:D.profile.lang.map(function(x){return x.k;}).reverse(),axisLine:AX.axisLine,axisLabel:{color:"#8AA0BE",fontSize:11},axisTick:{show:false}},
    series:[{type:"bar",data:D.profile.lang.map(function(x){return x.n;}).reverse(),barWidth:"50%",
      itemStyle:{borderRadius:[0,4,4,0],color:"#F59E0B"}}]
  });
})();
</script>';

    return $h;
}
