<?php
declare(strict_types=1);
/**
 * 在下 Zaixia · 数据大屏（独立全屏页）
 * 作者：Holin
 *
 * 与后台内嵌版共用 inc/dashpanel.php 的数据与图表，只换外壳：去掉侧栏与头部，
 * 整页铺满视口。默认按内容自然高度排版（可滚动，永不塌），
 * 内容超出一屏时自动等比缩到一屏；左下角可手动开关。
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
body.sc-alone { background: #070D18; overflow: auto; -webkit-font-smoothing: antialiased; }

/* 外壳只换留白与字号，不动内部栅格：
   .sc 是普通块容器，在这里给它加 display:grid 会把 KPI 和各分组挤成竖条。 */
body.sc-alone .sc {
  min-height: 100dvh;
  box-sizing: border-box;
  padding: 14px 18px 20px;
}
body.sc-alone .sc-top { margin-bottom: 16px; }

@media (min-width: 1700px) {
  body.sc-alone .sc { padding: 18px 26px 26px; }
  body.sc-alone .sc-kpi, body.sc-alone .sc-g12 { gap: 16px; }
}

body.sc-alone .sc-title { font-size: clamp(20px, 1.15vw, 30px); }
body.sc-alone .sc-sub { font-size: clamp(11.5px, 0.66vw, 16px); }
body.sc-alone .sc-kn { font-size: clamp(26px, 1.55vw, 42px); }
body.sc-alone .sc-kd { font-size: clamp(11px, 0.62vw, 15px); }
body.sc-alone .sc-box h4 { font-size: clamp(13.5px, 0.8vw, 21px); }

/* 地图按视口高度收一点，别把一屏吃掉一半 */
body.sc-alone #sc-map {
  aspect-ratio: auto;
  height: clamp(260px, 34vh, 420px);
  min-height: 240px;
  max-height: 420px;
  max-width: 1120px;
  margin: 0 auto;
}
body.sc-alone #sc-map[data-map="china"] {
  height: clamp(260px, 38vh, 460px);
  max-height: 460px;
  max-width: 720px;
}

body.is-fit { overflow: hidden; }

/* 左下角浮动条：不抢注意力，鼠标靠近才实心 */
.sc-bar {
  position: fixed; left: 14px; bottom: 10px; z-index: 30;
  display: flex; align-items: center; gap: 7px;
  padding: 5px 9px; border-radius: 9px;
  background: rgba(15, 27, 46, .82);
  border: 1px solid rgba(56, 110, 190, .4);
  color: #9FB6D2; font: 500 12px/1 -apple-system, "Segoe UI", "Microsoft YaHei", sans-serif;
  opacity: .32; transition: opacity .16s;
}
.sc-bar:hover { opacity: 1; }
.sc-bar span { letter-spacing: .4px; }
.sc-bar button, .sc-bar a {
  appearance: none; border: 1px solid rgba(56, 110, 190, .5); background: rgba(37, 99, 235, .18);
  color: #CFE0F5; font: inherit; border-radius: 6px; padding: 4px 8px;
  cursor: pointer; text-decoration: none;
}
.sc-bar button:hover, .sc-bar a:hover { background: rgba(37, 99, 235, .36); }
.sc-bar button.on { background: rgba(37, 99, 235, .55); color: #fff; }

@media (max-width: 900px) {
  body.sc-alone .sc { padding: 10px 12px 16px; }
}
</style>
</head>
<body class="sc-alone">
<?php echo $body; ?>
<div class="sc-bar">
  <span>大屏</span>
  <button type="button" id="sc-fs">全屏 F</button>
  <button type="button" id="sc-fit">适应一屏 G</button>
  <a href="/zx-9f2c7e/index.php?p=screen">后台版</a>
</div>
<script>
window.addEventListener('load', function () {
  function byId(id) { return document.getElementById(id); }
  function root() { return document.querySelector('.sc'); }

  var fitted = false;
  // 可读下限：缩到这个比例以下，KPI 数字与表格就开始糊，不如让它自然滚
  var MIN_FIT = 0.62;

  function relayout() {
    if (!window.echarts) return;
    var ns = document.querySelectorAll('.sc-chart');
    for (var i = 0; i < ns.length; i++) {
      var ins = window.echarts.getInstanceByDom(ns[i]);
      if (ins) { ins.resize(); }
    }
  }

  function toggleFs() {
    if (document.fullscreenElement) {
      if (document.exitFullscreen) { document.exitFullscreen(); }
    } else if (document.documentElement.requestFullscreen) {
      document.documentElement.requestFullscreen();
    }
  }

  function setFit(on) {
    var sc = root();
    if (!sc) { return; }
    fitted = !!on;
    sc.style.transformOrigin = 'top left';
    sc.style.transform = '';
    sc.style.width = '';
    document.body.classList.remove('is-fit');
    var b = byId('sc-fit');
    if (b) { b.className = fitted ? 'on' : ''; }
    if (!fitted) { setTimeout(relayout, 60); return; }

    var vh = window.innerHeight || document.documentElement.clientHeight;
    var vw = window.innerWidth || document.documentElement.clientWidth;
    var s = 1;
    for (var k = 0; k < 4; k++) {
      var h = sc.getBoundingClientRect().height;
      if (!h) { return; }
      if (h <= vh + 1) { break; }
      s = s * (vh / h) * 0.997;
      if (s > 1) { s = 1; }
      if (s < 0.25) { s = 0.25; }
      sc.style.width = Math.round(vw / s) + 'px';
      sc.style.transform = 'scale(' + s + ')';
    }
    document.body.classList.add('is-fit');
    setTimeout(relayout, 80);
  }

  function autoFit() {
    if (fitted) { return; }
    var sc = root();
    if (!sc) { return; }
    var vh = window.innerHeight || document.documentElement.clientHeight;
    var h = sc.scrollHeight || 0;
    if (h <= vh + 6) { return; }
    if (vh / h < MIN_FIT) { return; }   // 低于可读下限就别硬压，宁可留滚动
    setFit(true);
  }

  var fsBtn = byId('sc-fs');
  var fitBtn = byId('sc-fit');
  if (fsBtn) { fsBtn.addEventListener('click', toggleFs); }
  if (fitBtn) { fitBtn.addEventListener('click', function () { setFit(!fitted); }); }

  document.addEventListener('keydown', function (e) {
    var tag = (e.target && e.target.tagName) || '';
    if (tag === 'INPUT' || tag === 'TEXTAREA') { return; }
    if (e.key === 'f' || e.key === 'F') { toggleFs(); }
    if (e.key === 'g' || e.key === 'G') { setFit(!fitted); }
  });

  // 默认尝试「一屏」：能缩到 MIN_FIT 以上就缩成一屏，缩不动就按自然高度滚。
  // 版面本身永远是普通块流（.sc 不设 grid/flex），所以只会滚、不会塌成竖条。
  var AUTO_FIT = true;
  var tries = 0;
  function retry() {
    if (!AUTO_FIT || fitted || tries >= 6) { return; }
    tries++;
    autoFit();
    setTimeout(retry, 350);
  }
  setTimeout(retry, 250);

  // ?fs=1：从后台点「全屏页」进来时直接进全屏（新窗口打开算用户手势，被拦就静默留普通窗口）
  try {
    if (/[?&]fs=1\b/.test(location.search) && document.documentElement.requestFullscreen) {
      var pr = document.documentElement.requestFullscreen();
      if (pr && pr.catch) { pr.catch(function () {}); }
    }
  } catch (e) {}

  var t = null;
  window.addEventListener('resize', function () {
    clearTimeout(t);
    t = setTimeout(relayout, 140);
  });
  document.addEventListener('fullscreenchange', function () { setTimeout(relayout, 260); });
  setTimeout(relayout, 400);
});
</script>
</body>
</html>
