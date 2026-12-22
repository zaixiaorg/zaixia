<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​‌‌​‌​‌‌​​​​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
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

/**
 * 热词榜的内容底线：后台大屏是要给外部看的（软著截图、对外演示），
 * 用户搜过的成人向、赌博、违禁品类词不能直接挂在这上面。
 * 只做词根命中，不追求穷举，够挡住绝大多数难看的条目。
 */
function sc_word_blocked(string $t): bool
{
    static $bad = [
        '色情', '成人', '情色', '裸', '性爱', '做爱', '自慰', '口交', '淫', '嫖', '妓', '约炮',
        '一夜情', '丝袜', '萝莉', '幼女', '强奸', '兽交', '乱伦', '三级片', '黄片',
        '赌博', '百家乐', '博彩', '赌场', '六合彩', '时时彩', '足彩',
        '冰毒', '大麻', '摇头丸', '麻古', 'k粉', '海洛因',
        '枪支', '弹药', '炸药', '代开发票', '洗钱',
        'porn', 'xxx', 'nsfw', 'hentai', 'onlyfans',
    ];
    $low = mb_strtolower($t);
    foreach ($bad as $b) {
        if ($b !== '' && mb_strpos($low, $b) !== false) {
            return true;
        }
    }
    return false;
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
        header('Location: ' . adm_fix('/admin/index.php?p=screen&geo_done=' . $n . '&geo_left=' . $left));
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
/* v18：整页从深色改浅色。老板说深色"太压抑"，大屏面积最大，改成浅灰底 + 白卡 + 主蓝数据，
   信息密度不变，读起来轻。 */
.sc{--bg:#EDF2F9;--pnl:#FAFCFE;--pnl2:#EEF4FB;--line:#DFE7F2;--txt:#0F172A;--dim:#64748B;
 --blue:#2563EB;--cyan:#0EA5E9;--amber:#F59E0B;--red:#EF4444;--green:#16A34A;--violet:#8B5CF6;
 position:relative;isolation:isolate;color:var(--txt);padding:24px 28px 32px;
 min-height:calc(100vh - 66px);font-family:inherit;
 background:
 radial-gradient(1400px 700px at 10% -12%, rgba(37,99,235,.07), transparent 62%),
 radial-gradient(1000px 560px at 90% -6%, rgba(14,165,233,.06), transparent 64%),
 radial-gradient(900px 800px at 50% 124%, rgba(37,99,235,.05), transparent 62%),
 #EDF2F9;
 box-shadow:inset 0 0 0 1px rgba(15,23,42,.04)}
/* 极淡点阵网格：只在顶部区域显形，给浅色底一层结构感，不抢图表 */
.sc:before{content:"";position:absolute;inset:0;z-index:0;pointer-events:none;
 background-image:linear-gradient(rgba(37,99,235,.045) 1px,transparent 1px),
 linear-gradient(90deg,rgba(37,99,235,.045) 1px,transparent 1px);
 background-size:56px 56px;
 -webkit-mask-image:radial-gradient(1300px 780px at 50% 0%,#000 20%,transparent 72%);
 mask-image:radial-gradient(1300px 780px at 50% 0%,#000 20%,transparent 72%)}
.sc>*{position:relative;z-index:1}
.sc *{box-sizing:border-box}
.sc-top{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:14px;flex-wrap:wrap;position:relative;padding-bottom:11px}
.sc-head{display:flex;align-items:center;gap:12px;flex-wrap:wrap;min-width:0}
.sc-top:after{content:"";position:absolute;left:0;right:0;bottom:0;height:1px;
 background:linear-gradient(90deg,rgba(37,99,235,.45),rgba(37,99,235,.12) 45%,transparent)}
.sc-title{font-size:clamp(16px,1.1vw,20px);font-weight:700;letter-spacing:.4px;line-height:1.2;color:#0F172A;flex:none}
.sc-title b{background:linear-gradient(92deg,#2563EB,#0EA5E9 60%,#2563EB);
 -webkit-background-clip:text;background-clip:text;color:transparent}
.sc-sub{font-size:11.5px;color:var(--dim);margin-top:0;line-height:1.6}
.sc-act{display:flex;gap:7px;flex-wrap:wrap}
.sc-btn{background:#F3F8FC;border:1px solid var(--line);color:#334155;border-radius:8px;
 padding:6px 12px;font-size:12px;cursor:pointer;text-decoration:none;box-shadow:0 1px 2px rgba(15,23,42,.05);
 transition:background .16s,border-color .16s,color .16s}
.sc-btn:hover{background:#EFF6FF;border-color:#BFDBFE;color:var(--blue)}
.sc-live{display:inline-flex;align-items:center;gap:6px;font-size:11.5px;color:#16A34A}
.sc-live i{width:7px;height:7px;border-radius:50%;background:#22C55E;box-shadow:0 0 0 0 rgba(34,197,94,.7);animation:scpulse 1.8s infinite}
@keyframes scpulse{0%{box-shadow:0 0 0 0 rgba(34,197,94,.6)}70%{box-shadow:0 0 0 9px rgba(34,197,94,0)}100%{box-shadow:0 0 0 0 rgba(34,197,94,0)}}

/* ---- KPI：v19 收成一行 6 列，卡片压薄，数字不再撑满 ---- */
.sc-kpi{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:14px}
.sc-k{background:#FAFCFE;
 border:1px solid var(--line);border-radius:13px;padding:13px 15px 12px;position:relative;overflow:hidden;
 box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 22px -20px rgba(15,23,42,.3);
 transition:transform .18s,box-shadow .18s}
.sc-k:before{content:"";position:absolute;left:0;top:11px;bottom:11px;width:3px;border-radius:0 3px 3px 0;
 background:var(--blue)}
.sc-k.g:before{background:var(--green)}.sc-k.a:before{background:var(--amber)}
.sc-k.c:before{background:var(--cyan)}.sc-k.r:before{background:var(--red)}
.sc-k:hover{transform:translateY(-1px);box-shadow:0 12px 26px -20px rgba(15,23,42,.4)}
.sc-kn{font-size:clamp(23px,2vw,31px);font-weight:700;line-height:1.1;letter-spacing:.3px;font-variant-numeric:tabular-nums;
 background:linear-gradient(180deg,#0F172A,#1D4ED8);-webkit-background-clip:text;background-clip:text;color:transparent}
/* 没有基数时显示破折号，破折号走渐变会渲染成一条蓝色实心横杠，得单独压掉 */
.sc-kn.na{background:none;color:#CBD5E1;-webkit-text-fill-color:#CBD5E1}
.sc-kl{font-size:12px;color:#475569;margin-top:4px;letter-spacing:.2px}
.sc-kd{font-size:10.5px;margin-top:3px;color:#94A3B8;line-height:1.45;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.sc-up{color:var(--green)}.sc-dn{color:var(--red)}

/* ---- 12 列骨架 ---- */
.sc-g12{display:grid;grid-template-columns:repeat(12,1fr);gap:14px;margin-bottom:14px}
.sp3{grid-column:span 3}.sp4{grid-column:span 4}.sp5{grid-column:span 5}
.sp6{grid-column:span 6}.sp7{grid-column:span 7}
.sp8{grid-column:span 8}.sp12{grid-column:span 12}
.sc-stack{display:grid;grid-template-rows:1fr 1fr;gap:20px;min-height:0}
.sc-stack>.sc-box{display:flex;flex-direction:column;min-height:0}

/* ---- 卡片 ---- */
.sc-box{background:#FAFCFE;
 border:1px solid var(--line);border-radius:13px;padding:13px 15px 11px;position:relative;overflow:hidden;
 box-shadow:0 1px 2px rgba(15,23,42,.04),0 10px 22px -22px rgba(15,23,42,.28)}
.sc-box:after{content:"";position:absolute;left:14px;right:14px;top:0;height:1px;
 background:linear-gradient(90deg,transparent,rgba(37,99,235,.22),transparent);pointer-events:none}
.sc-box h4{margin:0 0 3px;font-size:13px;font-weight:600;letter-spacing:.3px;color:#0F172A;
 display:flex;align-items:center;justify-content:space-between;gap:10px;padding-left:11px;position:relative}
.sc-box h4:before{content:"";position:absolute;left:0;top:3px;bottom:3px;width:3px;border-radius:2px;
 background:linear-gradient(180deg,var(--blue),var(--cyan))}
.sc-box p{margin:0 0 8px;font-size:11px;color:#94A3B8;padding-left:11px}
.sc-chart{width:100%}
.sc-stack .sc-chart{flex:1;min-height:120px}
/* v19b：地图不再用固定高度——固定高度在宽屏上会被拉成 3~4:1，
   世界地图本体约 1.9:1，硬撑就变形压扁。改成按宽度算高度的等比容器，
   并给一个最大宽，保证 1920 以上也不会越拉越扁 */
.sc-map{aspect-ratio:2.1;height:auto;min-height:250px;max-height:660px}
#sc-map{max-width:1180px;margin-left:auto;margin-right:auto}
.sc-h300{height:clamp(185px,19vh,235px)}
.sc-h280{height:clamp(170px,17vh,210px)}
.sc-legend{display:flex;gap:16px;font-size:11px;color:var(--dim);margin-top:7px;flex-wrap:wrap}
.sc-dot{display:inline-block;width:7px;height:7px;border-radius:50%;margin-right:5px;vertical-align:1px}

/* ---- 排行列表 ---- */
.sc-rank{overflow:auto;max-height:250px;padding-right:2px}
.sc-rank::-webkit-scrollbar{width:5px}
.sc-rank::-webkit-scrollbar-thumb{background:#D5DEEA;border-radius:5px}
.sc-r{display:flex;align-items:center;gap:9px;padding:6px 0;border-bottom:1px dashed #EDF1F7;font-size:12.5px}
.sc-r:last-child{border:0}
.sc-rk{width:20px;color:#94A3B8;font-size:11px;text-align:right;flex:none;font-variant-numeric:tabular-nums}
.sc-rn{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#1E293B}
.sc-rv{color:var(--blue);font-variant-numeric:tabular-nums;font-size:12px;flex:none;font-weight:600}
.sc-src{flex:none;width:30px;text-align:center;font-size:10px;line-height:15px;border-radius:4px;color:#fff;font-weight:600}
.sc-hotfoot{margin-top:9px;padding-top:8px;border-top:1px dashed #E1E8F2;font-size:11px;color:#64748B;line-height:1.5;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sc-empty{padding:30px 0;text-align:center;color:#94A3B8;font-size:12px}

/* ---- 地图内切换 ---- */
.sc-tabs{display:inline-flex;background:#E8EFF8;border:1px solid var(--line);border-radius:8px;padding:2px;flex:none}
.sc-tab{appearance:none;border:0;background:transparent;color:#64748B;font-size:11px;line-height:1;padding:5px 10px;border-radius:6px;cursor:pointer;font-family:inherit;transition:all .16s}
.sc-tab:hover{color:#0F172A}
.sc-tab.on{background:#FAFCFE;color:var(--blue);font-weight:600;box-shadow:0 1px 3px rgba(15,23,42,.12)}

/* ---- 响应式：先 3 列再 2 列再单列，地图高随宽度收 ---- */
@media (max-width:1320px){
 .sc-kpi{grid-template-columns:repeat(3,1fr);gap:11px}
 .sc-g12{gap:13px;margin-bottom:13px}
}
@media (max-width:1200px){
 .sc-g12{grid-template-columns:repeat(6,1fr)}
 .sp8,.sp6,.sp7{grid-column:span 6}.sp4,.sp3,.sp5{grid-column:span 3}
 .sc-kpi{grid-template-columns:repeat(2,1fr);gap:11px}
 .sc-map{aspect-ratio:1.75;min-height:230px;max-height:none}
 .sc-stack{grid-template-rows:auto auto;gap:13px}
 .sc-stack .sc-chart{min-height:160px;height:160px;flex:none}
}
@media (max-width:820px){
 .sc{padding:16px 14px 22px}
 .sc-g12{grid-template-columns:1fr;gap:13px}
 .sp3,.sp4,.sp5,.sp6,.sp7,.sp8,.sp12{grid-column:span 1}
 .sc-kpi{grid-template-columns:1fr}
 .sc-box{padding:14px 14px 12px}
 .sc-map{aspect-ratio:1.45;min-height:200px;max-height:none}
 .sc-rank{max-height:260px}
}
</style>
<div class="sc">';

    // ---------- 顶部 ----------
    $h .= '<div class="sc-top"><div class="sc-head"><span class="sc-title">App <b>数据大屏</b></span>'
        . '<span class="sc-sub"><span class="sc-live"><i></i>实时</span> ' . sc_h(date('Y-m-d H:i:s')) . ' · 在线口径 ' . (APP_ONLINE_WINDOW / 60) . ' 分钟 · 安卓 / Windows / Win7 同池 · 纯真库</span></div>'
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
    $h .= '<div class="sc-k r"><div class="sc-kn' . ($o['ret_d1_base'] > 0 ? '' : ' na') . '">' . ($o['ret_d1_base'] > 0 ? $retPct . '%' : '—') . '</div><div class="sc-kl">次日留存</div>'
        . '<div class="sc-kd">' . (int)$o['ret_d1'] . ' / ' . (int)$o['ret_d1_base'] . ' 台</div></div>';
    $h .= '</div>';

    if (!$hasData) {
        $h .= '<div class="sc-box" style="margin-top:4px"><div class="sc-empty">还没有客户端上报。装一次 1.0.6 / 1.2.7 以上版本，启动后 10 秒内就会出现第一台设备。</div></div></div>';
        return $h;
    }

    // ---------- 地图（v18：独占整行横向撑满。之前挤在 sp7 里，世界地图被高度锁死，四周一大片空，显得小气） ----------
    $h .= '<div class="sc-g12">';
    $h .= '<div class="sc-box sp12"><h4>用户地理分布'
        . '<span class="sc-tabs"><button type="button" class="sc-tab on" data-map="world">世界</button>'
        . '<button type="button" class="sc-tab" data-map="china">中国</button></span></h4>'
        . '<p id="sc-map-sub">按国家聚合，蓝点在线、灰点离线；点大小=设备数</p>'
        . '<div id="sc-map" class="sc-chart sc-map"></div>'
        . '<div class="sc-legend"><span><i class="sc-dot" style="background:#0EA5E9"></i>在线</span>'
        . '<span><i class="sc-dot" style="background:#64748B"></i>离线</span>'
        . '<span id="sc-map-foot">已定位 ' . $geoPoints . ' 个国家/地区 · 精度：' . h($precTxt) . ' · 待定位 ' . $unlocated . ' 台</span></div></div>';
    $h .= '</div>';

    // ---------- 24h + 平台 ----------
    $h .= '<div class="sc-g12">';
    $h .= '<div class="sc-box sp7"><h4>24 小时事件量</h4><p>每小时全部客户端行为条数</p><div id="sc-hour" class="sc-chart sc-h300"></div></div>';
    $h .= '<div class="sc-box sp5"><h4>平台占比</h4><p>全部设备按端拆分，安卓 / Windows / Win7 同池</p><div id="sc-pf" class="sc-chart sc-h300"></div></div>';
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
            . sc_h($label) . ' <span style="color:#94A3B8;font-size:10.5px">' . sc_h((string)$r['pf']) . '</span></span>'
            . '<span class="sc-rv">' . (int)$r['n'] . '</span></div>';
    }
    $h .= $modelRows !== '' ? $modelRows : '<div class="sc-empty">暂无</div>';
    $h .= '</div></div>';
    $h .= '<div class="sc-box sp4"><h4>屏幕分辨率</h4><p>近 3000 次启动取样</p><div id="sc-res" class="sc-chart sc-h280"></div></div>';
    $h .= '<div class="sc-box sp4"><h4>系统语言 / 系统版本</h4><p>语言取启动时的 Locale</p><div id="sc-lang" class="sc-chart sc-h280"></div></div>';
    $h .= '</div>';

    // ---------- 实时热榜数据（与 api/hotwords.php 共用同一份缓存文件） ----------
    $HOT = [];
    $hotRoot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    $hotCache = ($hotRoot !== '' ? $hotRoot : dirname(dirname(__DIR__))) . '/api/cache/hotwords.json';
    if (is_file($hotCache) && (time() - (int)@filemtime($hotCache)) < 600) {
        $hotTmp = json_decode((string)@file_get_contents($hotCache), true);
        if (is_array($hotTmp) && !empty($hotTmp['lists'])) { $HOT = $hotTmp; }
    }
    if (!$HOT) {
        // 缓存空或已过期：顺手拉一次接口让它自行刷新；3 秒拿不到就放弃，绝不拖慢大屏
        $hotCtx = stream_context_create(['http' => ['timeout' => 3, 'header' => "User-Agent: ZaixiaDash/1.0\r\n"]]);
        $hotRaw = @file_get_contents('https://www.zaixia.org/api/hotwords.php?raw=1', false, $hotCtx);
        $hotTmp = $hotRaw !== false ? json_decode($hotRaw, true) : null;
        if (is_array($hotTmp) && !empty($hotTmp['lists'])) { $HOT = $hotTmp; }
    }

    // ---------- 地区 + 城市 + 运营商 + 热词 ----------
    $h .= '<div class="sc-g12">';
    $h .= '<div class="sc-box sp3"><h4>国家 / 地区 Top</h4><p>在线 / 总数</p><div class="sc-rank">';
    $geoRows = '';
    foreach (array_slice($o['geo']['points'], 0, 12) as $i => $p) {
        $pct = $p['n'] > 0 ? round($p['on'] / $p['n'] * 100) : 0;
        $geoRows .= '<div class="sc-r"><span class="sc-rk">' . ($i + 1) . '</span><span class="sc-rn">' . sc_h($p['c']) . '</span>'
            . '<span class="sc-rv">' . $p['on'] . ' / ' . $p['n'] . '　<span style="color:#94A3B8">' . $pct . '%</span></span></div>';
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
    $h .= '<div class="sc-box sp3"><h4>实时热榜 Top 15</h4><p>微博 / 百度 / 知乎 · 每 10 分钟刷新</p><div class="sc-rank">';
    // 三源各取 5 条：大屏要给人看的是"外面此刻在聊什么"，
    // 与客户端搜索推荐共用同一次抓取、同一份缓存，不额外打源站
    $hotRows = '';
    $SRCMETA = ['weibo' => ['微博', '#E6162D'], 'baidu' => ['百度', '#2932E1'], 'zhihu' => ['知乎', '#0084FF']];
    $hk = 0;
    foreach ($SRCMETA as $sk => $sm) {
        foreach (array_slice((array)($HOT['lists'][$sk] ?? []), 0, 5) as $hw) {
            $ht = trim((string)$hw);
            if ($ht === '') { continue; }
            $hk++;
            $hotRows .= '<div class="sc-r"><span class="sc-src" style="background:' . $sm[1] . '">' . $sm[0] . '</span>'
                . '<span class="sc-rn" title="' . sc_h($ht) . '">' . sc_h(mb_substr($ht, 0, 22)) . (mb_strlen($ht) > 22 ? '…' : '') . '</span>'
                . '<span class="sc-rv">' . $hk . '</span></div>';
        }
    }
    $h .= $hotRows !== '' ? $hotRows : '<div class="sc-empty">热榜暂时取不到，10 分钟后自动重试</div>';
    $h .= '</div>';

    // 用户真实搜过的词仍有价值（能看出用户口味和热榜差多少），压成一行放在卡片底部
    $wordList = [];
    $wordSeen = [];
    foreach ($o['hot_word'] as $w) {
        $t = trim((string)($w['w'] ?? ''));
        $t = (string)preg_replace('/\\\\u([0-9a-fA-F]{4})/', '', $t);
        $t = strip_tags($t);
        $t = trim((string)preg_replace('/\s+/u', ' ', $t));
        if ($t === '' || mb_strlen($t) < 2 || mb_strlen($t) > 60) { continue; }
        if (preg_match('/[<>{}"\']/u', $t)) { continue; }
        if (sc_word_blocked($t)) { continue; }
        if (isset($wordSeen[$t])) { continue; }
        $wordSeen[$t] = 1;
        if (preg_match('/^(.)\1+$/u', $t)) { continue; }
        if (preg_match('/^(.{2,4})\1+$/u', $t, $m3)) { $t = $m3[1]; }
        $chars = preg_split('//u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $uniq = count(array_unique($chars));
        if ($uniq <= 1 || ($uniq <= 2 && count($chars) > 8)) { continue; }
        $wordList[] = mb_strlen($t) > 10 ? mb_substr($t, 0, 10) . '…' : $t;
        if (count($wordList) >= 3) { break; }
    }
    $h .= '<div class="sc-hotfoot">用户搜索 Top3：' . ($wordList !== [] ? sc_h(implode(' · ', $wordList)) : '暂无') . '</div>';
    $h .= '</div>';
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
  var AX = {axisLine:{lineStyle:{color:"rgba(15,23,42,.10)"}},axisLabel:{color:"#94A3B8",fontSize:11},
            splitLine:{lineStyle:{color:"rgba(15,23,42,.06)"}}};
  var TXT = {color:"#334155",fontSize:11};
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
    xAxis:{type:"category",data:D.hourly.map(function(x){return x.h;}),axisLine:AX.axisLine,axisLabel:{color:"#94A3B8",fontSize:9},axisTick:{show:false}},
    yAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    series:[{type:"bar",data:D.hourly.map(function(x){return x.n;}),barWidth:"55%",
      itemStyle:{borderRadius:[3,3,0,0],color:{type:"linear",x:0,y:0,x2:0,y2:1,colorStops:[{offset:0,color:"#0EA5E9"},{offset:1,color:"rgba(37,99,235,.25)"}]}}}]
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
    tooltip:{trigger:"item",backgroundColor:"rgba(255,255,255,.98)",borderColor:"#E2E8F0",
      textStyle:{color:"#334155",fontSize:11},
      formatter:function(pp){
        if (!pp.value) return pp.name;
        var v = pp.value;
        return "<b>" + pp.name + "</b><br/>" + (pp.seriesName === "在线" ? "在线 " : "离线 ") + v[2] + " 台<br/>该地区总设备 " + v[3] + " 台";
      }},
    geo:{map:"world",roam:true,silent:false,left:18,right:18,top:6,bottom:22,itemStyle:{areaColor:"#E8EFF9",borderColor:"rgba(15,23,42,.10)",borderWidth:.6},
      emphasis:{itemStyle:{areaColor:"#D8E6F8"},label:{show:false}}},
    series:[
      {name:"在线",type:"effectScatter",coordinateSystem:"geo",data:on,
        symbolSize:function(v){ return Math.min(26, 7 + Math.log(v[2]+1) * 4.2); },
        rippleEffect:{scale:3.2,brushType:"stroke"},
        itemStyle:{color:"#0EA5E9",shadowBlur:12,shadowColor:"rgba(14,165,233,.65)"},
        zlevel:2},
      {name:"离线",type:"scatter",coordinateSystem:"geo",data:off,
        symbolSize:function(v){ return Math.min(22, 6.5 + Math.log(v[2]+1) * 3.6); },
        itemStyle:{color:"#94A3B8",borderColor:"rgba(148,163,184,.75)",borderWidth:.8,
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
      tooltip:{trigger:"item",backgroundColor:"rgba(255,255,255,.98)",borderColor:"#E2E8F0",
        textStyle:{color:"#334155",fontSize:11},
        formatter:function(pp){
          if (!pp.data || pp.data.value == null) return pp.name + "<br/>暂无设备";
          return "<b>" + pp.name + "</b><br/>在线 " + (pp.data.online || 0) + " 台<br/>"
            + "总设备 " + pp.data.value + " 台<br/>在线率 "
            + (pp.data.value ? Math.round((pp.data.online||0) / pp.data.value * 100) : 0) + "%";
        }},
      visualMap:{min:0,max:Math.max(1, maxN),left:8,bottom:8,calculable:false,
        text:["多","少"],textStyle:{color:"#94A3B8",fontSize:11},itemWidth:9,itemHeight:52,
        inRange:{color:["#E4EEFB","#9CBBF6","#2563EB","#0EA5E9"]}},
      geo:{map:"china",roam:true,silent:true,left:18,right:18,top:10,bottom:28,
        itemStyle:{areaColor:"#E8EFF9",borderColor:"rgba(15,23,42,.10)",borderWidth:.6}},
      series:[{type:"map",map:"china",geoIndex:0,data:data,
        label:{show:true,color:"#475569",fontSize:9,formatter:function(p){
          return p.data && p.data.value ? p.data.value : "";
        }},
        emphasis:{label:{show:true,color:"#0F172A",fontSize:11},itemStyle:{areaColor:"#D8E6F8"}},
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
    tooltip:{trigger:"item",backgroundColor:"rgba(255,255,255,.98)",borderColor:"#E2E8F0",textStyle:{color:"#334155",fontSize:11}},
    legend:{bottom:0,textStyle:{color:"#94A3B8",fontSize:11},itemWidth:9,itemHeight:9,
      formatter:function(n){
        var tot = 0, sel = 0;
        pfData.forEach(function(x){ tot += x.value; if (x.name === n) sel = x.value; });
        return n + " " + (tot ? (sel / tot * 100).toFixed(tot % 100 === 0 ? 0 : 1) : 0) + "%";
      }},
    color:["#2563EB","#0EA5E9","#F59E0B","#64748B"],
    series:[{type:"pie",radius:["56%","80%"],center:["50%","44%"],avoidLabelOverlap:true,
      label:{show:false},
      labelLine:{show:false},
      emphasis:{label:{show:true,color:"#334155",fontSize:11,formatter:"{b} {d}%"}},
      itemStyle:{borderColor:"#FFFFFF",borderWidth:2},
      data:pfData.length?pfData:[{name:"暂无",value:1}]}]
  });

  // 趋势
  mk("sc-trend", {
    grid:{left:36,right:12,top:30,bottom:22},
    tooltip:{trigger:"axis"},
    legend:{top:0,right:0,textStyle:{color:"#94A3B8",fontSize:11},itemWidth:10,itemHeight:8},
    xAxis:{type:"category",boundaryGap:false,data:D.trend.map(function(x){return x.day;}),axisLine:AX.axisLine,axisLabel:{color:"#94A3B8",fontSize:9},axisTick:{show:false}},
    yAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    series:[
      {name:"活跃",type:"line",smooth:true,symbolSize:4,data:D.trend.map(function(x){return x.act;}),
        lineStyle:{width:2,color:"#0EA5E9"},itemStyle:{color:"#0EA5E9"},
        areaStyle:{color:{type:"linear",x:0,y:0,x2:0,y2:1,colorStops:[{offset:0,color:"rgba(14,165,233,.20)"},{offset:1,color:"rgba(14,165,233,0)"}]}}},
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
    yAxis:{type:"category",data:vd.map(function(x){return x.name;}).reverse(),axisLine:AX.axisLine,axisLabel:{color:"#94A3B8",fontSize:11},axisTick:{show:false}},
    series:[{type:"bar",data:vd.map(function(x){return x.value;}).reverse(),barWidth:"52%",
      itemStyle:{borderRadius:[0,4,4,0],color:{type:"linear",x:0,y:0,x2:1,y2:0,colorStops:[{offset:0,color:"#2563EB"},{offset:1,color:"#0EA5E9"}]}},
      label:{show:true,position:"right",color:"#94A3B8",fontSize:11}}]
  });

  // 分辨率
  mk("sc-res", {
    grid:{left:34,right:12,top:8,bottom:20},
    tooltip:{trigger:"axis"},
    xAxis:{type:"category",data:D.profile.res.map(function(x){return x.k;}),axisLine:AX.axisLine,axisLabel:{color:"#94A3B8",fontSize:9,rotate:32},axisTick:{show:false}},
    yAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    series:[{type:"bar",data:D.profile.res.map(function(x){return x.n;}),barWidth:"52%",
      itemStyle:{borderRadius:[3,3,0,0],color:"#0EA5E9"}}]
  });

  // 语言
  mk("sc-lang", {
    grid:{left:60,right:24,top:8,bottom:16},
    tooltip:{trigger:"axis",axisPointer:{type:"shadow"}},
    xAxis:{type:"value",axisLine:{show:false},axisLabel:AX.axisLabel,splitLine:AX.splitLine},
    yAxis:{type:"category",data:D.profile.lang.map(function(x){return x.k;}).reverse(),axisLine:AX.axisLine,axisLabel:{color:"#94A3B8",fontSize:11},axisTick:{show:false}},
    series:[{type:"bar",data:D.profile.lang.map(function(x){return x.n;}).reverse(),barWidth:"50%",
      itemStyle:{borderRadius:[0,4,4,0],color:"#F59E0B"}}]
  });
})();
</script>';

    return $h;
}
