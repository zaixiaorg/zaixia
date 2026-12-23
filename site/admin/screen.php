<?php
declare(strict_types=1);
/**
 * 在下 Zaixia · 数据大屏（独立全屏页）
 * 作者：Holin
 *
 * 与后台内嵌版共用 inc/dashpanel.php 的数据与图表，只换外壳：
 * 这里没有侧栏、没有头图，整页就是一屏 16:9 大屏，图表按视口剩余高度分配。
 */
require_once __DIR__ . '/inc/boot.php';
require_once __DIR__ . '/inc/dashpanel.php';

require_login();
$csrf = csrf_token();
$body = dashpanel_page($csrf);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>数据大屏 · 在下</title>
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#070D18">
<style>
html, body { height: 100%; margin: 0; }
body.sc-alone { background: #070D18; overflow: hidden; -webkit-font-smoothing: antialiased; }

/* 整页一屏：顶栏 / 6 个 KPI / 四组图表按 fr 分高度，永不出现滚动条。
   行高用 minmax(0, xfr) 才能让内部 ECharts 真正收缩，否则 min-height:auto 会把行顶开。 */
body.sc-alone .sc {
  height: 100dvh;
  display: grid;
  grid-template-rows: auto auto minmax(0, 1.5fr) minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1fr);
  gap: 12px;
  padding: 12px 16px 14px;
  overflow: hidden;
}
body.sc-alone .sc-top { margin-bottom: 0; padding-bottom: 10px; align-items: center; flex-wrap: nowrap; }
body.sc-alone .sc-kpi { margin-bottom: 0; }
body.sc-alone .sc-g12 { margin-bottom: 0; min-height: 0; gap: 12px; align-content: stretch; }
body.sc-alone .sc-box {
  min-height: 0; padding: 12px 14px;
  display: flex; flex-direction: column; overflow: hidden;
}
body.sc-alone .sc-box h4 { margin-bottom: 2px; }
body.sc-alone .sc-chart { min-height: 0 !important; height: auto !important; flex: 1 1 auto; }
body.sc-alone .sc-stack { gap: 12px; min-height: 0; }
body.sc-alone .sc-stack .sc-chart { min-height: 0 !important; height: auto !important; flex: 1 1 auto; }
body.sc-alone .sc-rank { max-height: none; flex: 1 1 auto; min-height: 0; overflow-y: auto; }

/* 地图：全屏里高度交给栅格行，不再按比例锁死（内嵌版按 2.15:1 / 1.45:1 走） */
body.sc-alone #sc-map,
body.sc-alone #sc-map[data-map="china"] {
  aspect-ratio: auto; height: 100%; max-width: none; max-height: none; min-height: 0;
}

/* 字号随视口走：1366 笔记本不挤，2K/4K 投屏不空 */
body.sc-alone { font-size: clamp(13px, 0.78vw, 20px); }
body.sc-alone .sc-title { font-size: clamp(18px, 1.05vw, 32px); }
body.sc-alone .sc-sub { font-size: clamp(11px, 0.64vw, 16px); }
body.sc-alone .sc-kn { font-size: clamp(24px, 1.5vw, 46px); }
body.sc-alone .sc-kd { font-size: clamp(10.5px, 0.6vw, 15px); }
body.sc-alone .sc-box h4 { font-size: clamp(13px, 0.78vw, 22px); }
body.sc-alone .sc-rn, body.sc-alone .sc-rv { font-size: clamp(11px, 0.7vw, 17px); }

/* 左下角浮动条：不占栅格，鼠标移上去才显形 */
.sc-bar {
  position: fixed; left: 16px; bottom: 12px; z-index: 30;
  display: flex; align-items: center; gap: 8px;
  padding: 6px 10px; border-radius: 10px;
  background: rgba(15, 27, 46, .88);
  border: 1px solid rgba(56, 110, 190, .45);
  color: #9FB6D2; font: 500 12px/1 -apple-system, "Segoe UI", "Microsoft YaHei", sans-serif;
  opacity: .32; transition: opacity .16s;
}
.sc-bar:hover { opacity: 1; }
.sc-bar span { letter-spacing: .4px; }
.sc-bar button, .sc-bar a {
  appearance: none; border: 1px solid rgba(56, 110, 190, .5); background: rgba(37, 99, 235, .2);
  color: #CFE0F5; font: inherit; border-radius: 7px; padding: 5px 9px;
  cursor: pointer; text-decoration: none;
}
.sc-bar button:hover, .sc-bar a:hover { background: rgba(37, 99, 235, .38); }

/* 小于 900px 宽的窗口：退化成可滚动，别硬塞 */
@media (max-width: 900px), (max-height: 620px) {
  body.sc-alone .sc { height: auto; min-height: 100dvh; grid-template-rows: none; overflow: visible; }
  body.sc-alone { overflow: auto; }
  body.sc-alone .sc-g12 { grid-template-columns: 1fr; }
}
</style>
</head>
<body class="sc-alone">
<?php echo $body; ?>
<div class="sc-bar">
  <span>大屏</span>
  <button type="button" id="sc-fs">全屏 F</button>
  <a href="/zx-9f2c7e/index.php?p=screen">后台版</a>
</div>
<script>
(function () {
  var btn = document.getElementById('sc-fs');
  function toggle() {
    if (document.fullscreenElement) {
      document.exitFullscreen().catch(function () {});
    } else if (document.documentElement.requestFullscreen) {
      document.documentElement.requestFullscreen().catch(function () {});
    }
  }
  if (btn) btn.addEventListener('click', toggle);
  document.addEventListener('keydown', function (e) {
    if ((e.key === 'f' || e.key === 'F') && e.target.tagName !== 'INPUT' && e.target.tagName !== 'TEXTAREA') {
      toggle();
    }
  });
  // 直接开页能进全屏就进，进不去（缺用户手势）就保持铺满视口
  try { document.documentElement.requestFullscreen().catch(function () {}); } catch (e) {}

  // ECharts 跟着容器重排：栅格换行、窗口缩放、进出全屏都要 resize
  function relayout() {
    if (!window.echarts) return;
    var nodes = document.querySelectorAll('.sc-chart');
    for (var i = 0; i < nodes.length; i++) {
      var ins = window.echarts.getInstanceByDom(nodes[i]);
      if (ins) ins.resize();
    }
  }
  var t = null;
  window.addEventListener('resize', function () {
    clearTimeout(t);
    t = setTimeout(relayout, 140);
  });
  document.addEventListener('fullscreenchange', function () { setTimeout(relayout, 240); });
  setTimeout(relayout, 320);
})();
</script>
</body>
</html>
