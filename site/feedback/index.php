<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​‌‌​​‌‌​​‌​‌​‌‌​​‌​‌​‌‌​​‌​​​‌‌​​​‌​​‌‌​​​​‌​‌‌​​​‌‌​‌‌​‌​‌‌​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌​​‌​‌​‌‌‌‌​​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 留言板（前台）
 * 作者：Holin
 *
 * 独立于后台 CMS 渲染：留言是实时列表，静态化反而要多一次重建，
 * 而且后台不在的时候前台也得能收留言。
 */

require __DIR__ . '/lib.php';

function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 近 7 天用相对时间，再往前给具体日期，扫列表时不用换算 */
function fb_time(string $t): string
{
    $ts = strtotime($t) ?: 0;
    if ($ts <= 0) {
        return $t;
    }
    $d = time() - $ts;
    if ($d < 60) {
        return '刚刚';
    }
    if ($d < 3600) {
        return (int)($d / 60) . ' 分钟前';
    }
    if ($d < 86400) {
        return (int)($d / 3600) . ' 小时前';
    }
    if ($d < 86400 * 7) {
        return (int)($d / 86400) . ' 天前';
    }
    return date('Y-m-d', $ts);
}

$ok   = (string)($_GET['ok'] ?? '');
$err  = (string)($_GET['err'] ?? '');
$msgs = fb_public(80);
$cnt  = count($msgs);

$alert = '';
if ($ok === '2') {
    $alert = '<div class="fm-alert ok">收到了。这条含链接，先过一遍人工，审核后出现在下面。</div>';
} elseif ($ok !== '') {
    $alert = '<div class="fm-alert ok">收到了，已经推到作者手机上。</div>';
} elseif ($err !== '') {
    $alert = '<div class="fm-alert err">' . e($err) . '</div>';
}

$kindOpt = '';
foreach (FB_KINDS as $k => $v) {
    $chk = $k === 'other' ? ' checked' : '';
    $kindOpt .= '<input type="radio" name="kind" id="fk-' . $k . '" value="' . $k . '"' . $chk . '>'
              . '<label for="fk-' . $k . '">' . e($v) . '</label>';
}

$list = '';
foreach ($msgs as $m) {
    $kind = FB_KINDS[$m['kind'] ?? ''] ?? '其他';
    $rep  = trim((string)($m['reply'] ?? ''));
    $list .= '<article class="fm-item">'
           . '<div class="fm-head">'
           . '<b class="fm-name">' . e((string)$m['name']) . '</b>'
           . '<span class="fm-kind k-' . e((string)($m['kind'] ?? 'other')) . '">' . e($kind) . '</span>'
           . '<time class="fm-t">' . e(fb_time((string)$m['t'])) . '</time>'
           . '</div>'
           . '<div class="fm-body">' . nl2br(e((string)$m['body'])) . '</div>'
           . ($rep !== ''
                ? '<div class="fm-reply"><b>作者回复</b><span>' . nl2br(e($rep)) . '</span></div>'
                : '')
           . '</article>';
}
if ($list === '') {
    $list = '<div class="fm-empty">还没有人留言。有想法就直接写，第一条往往最有用。</div>';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>留言板｜在下 Zaixia</title>
<meta name="description" content="在下 Zaixia 的用户留言板：问题反馈、功能建议、使用疑问都可以直接写在这里，作者会看，也会回复。">
<meta name="robots" content="index,follow,max-image-preview:large,max-snippet:-1">
<meta name="theme-color" content="#2563EB">
<link rel="canonical" href="https://www.zaixia.org/feedback/">
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="apple-touch-icon" href="/apple-touch-icon.png" sizes="180x180">
<link rel="stylesheet" href="/style.css?v=1217e">
<meta property="og:site_name" content="在下 Zaixia">
<meta property="og:title" content="留言板｜在下 Zaixia">
<meta property="og:description" content="问题反馈、功能建议、使用疑问，直接写，作者会看。">
<meta property="og:type" content="website">
<meta property="og:url" content="https://www.zaixia.org/feedback/">
<script type="application/ld+json">
{"@context":"https://schema.org","@type":"BreadcrumbList","itemListElement":[
{"@type":"ListItem","position":1,"name":"首页","item":"https://www.zaixia.org/"},
{"@type":"ListItem","position":2,"name":"留言板","item":"https://www.zaixia.org/feedback/"}]}
</script>
<style>
.fm-grid{display:grid;gap:14px;max-width:760px;margin:0 auto}
.fm-card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:26px 26px 22px}
.fm-row2{display:grid;grid-template-columns:1fr 1fr;gap:14px}
.fm-grid label.lb{display:block;font-size:13px;font-weight:600;color:#374151;margin:0 0 7px}
.fm-grid label.lb span{font-weight:400;color:#9AA6B8;margin-left:6px}
.fm-grid input[type=text],.fm-grid textarea{
  width:100%;box-sizing:border-box;padding:11px 13px;border:1px solid #DFE6F0;border-radius:10px;
  font-size:14.5px;font-family:inherit;color:#0F172A;background:#fff;outline:none;transition:border-color .15s,box-shadow .15s}
.fm-grid input[type=text]:focus,.fm-grid textarea:focus{border-color:#2563EB;box-shadow:0 0 0 3px rgba(37,99,235,.1)}
.fm-grid textarea{resize:vertical;min-height:130px;line-height:1.7}
.fm-kinds{display:flex;gap:8px;flex-wrap:wrap;margin:2px 0 4px}
.fm-kinds input{position:absolute;opacity:0;pointer-events:none}
.fm-kinds label{font-size:13px;padding:7px 14px;border:1px solid #DFE6F0;border-radius:999px;
  color:#5B6B80;cursor:pointer;transition:.15s;background:#fff}
.fm-kinds input:checked+label{border-color:#2563EB;color:#1D4ED8;background:#F2F7FF;font-weight:600}
.fm-kinds input:focus-visible+label{box-shadow:0 0 0 3px rgba(37,99,235,.15)}
.fm-foot{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-top:16px;flex-wrap:wrap}
/* 主站 .btn 只给了 btn-sm / btn-lg 的尺寸，裸 .btn 会塌成一行小字，这里补默认尺寸 */
.fm-foot .btn{height:44px;padding:0 24px;font-size:14.5px;flex:0 0 auto}
.fm-cnt{font-size:12.5px;color:#9AA6B8;font-variant-numeric:tabular-nums}
.fm-cnt.over{color:#C23B2B}
.fm-alert{border-radius:12px;padding:12px 15px;font-size:13.5px;margin:0 auto 16px;max-width:760px}
.fm-alert.ok{background:#F0FBF4;border:1px solid #C7EDD6;color:#1B6B3A}
.fm-alert.err{background:#FEF3F2;border:1px solid #FBD5D0;color:#B42318}
.fm-hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.fm-list{max-width:760px;margin:34px auto 0;display:grid;gap:12px}
.fm-item{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px 20px}
.fm-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:9px}
.fm-name{font-size:14px;color:#0F172A}
.fm-kind{font-size:11.5px;padding:2px 8px;border-radius:999px;font-weight:600;letter-spacing:.02em}
.k-bug{background:#FEF1EF;color:#C23B2B}
.k-idea{background:#EFF6FF;color:#1D4ED8}
.k-other{background:#F4F6FA;color:#5B6B80}
.fm-t{margin-left:auto;font-size:12px;color:#9AA6B8}
.fm-body{font-size:14.5px;line-height:1.8;color:#2A3648;word-break:break-word}
.fm-reply{margin-top:12px;padding:11px 14px;background:#F7FAFE;border-left:2px solid #2563EB;border-radius:0 8px 8px 0}
.fm-reply b{display:block;font-size:11.5px;color:#2563EB;letter-spacing:.06em;margin-bottom:4px}
.fm-reply span{font-size:14px;line-height:1.78;color:#334155}
.fm-empty{text-align:center;color:#8B98AC;font-size:14px;padding:38px 20px;background:#fff;
  border:1px dashed #DFE6F0;border-radius:14px}
@media(max-width:600px){
  .fm-card{padding:20px 16px 18px}
  .fm-row2{grid-template-columns:1fr}
  .fm-item{padding:15px 15px}
  .fm-t{margin-left:0;width:100%}
}
</style>
</head>
<body>

<header id="top">
  <div class="wrap nav">
    <a class="brand" href="/">
      <img src="/logo.png" alt="在下" width="128" height="128">
      <span>在下</span>
    </a>
    <nav>
      <a href="/#features">功能</a>
      <a href="/#spec">规格</a>
      <a href="/#speed">速度</a>
      <a href="/#shots">界面</a>
      <a href="/#plugins">插件</a>
      <a href="/changelog/">更新</a>
      <a href="/#faq">问答</a>
      <a href="/blog/">帮助</a>
      <a href="/feedback/" style="color:var(--blue)">留言</a>
    </nav>
    <a class="btn btn-primary btn-sm" href="/#download">下载</a>
  </div>
</header>

<section class="section" style="padding-top:52px">
  <div class="wrap">
    <div class="sec-head">
      <h1>留言板</h1>
      <p>问题、建议、说不清哪里不对，都写这里。直接落到作者手上。</p>
    </div>

    <?= $alert ?>

    <form class="fm-grid" method="post" action="/feedback/post.php" id="fmForm">
      <div class="fm-card">
        <div class="fm-row2">
          <div>
            <label class="lb" for="fmName">昵称<span>可不填</span></label>
            <input type="text" id="fmName" name="name" maxlength="20" placeholder="匿名用户">
          </div>
          <div>
            <label class="lb" for="fmContact">联系方式<span>邮箱或微信，只有作者看得到</span></label>
            <input type="text" id="fmContact" name="contact" maxlength="60" placeholder="不填也能收到回复">
          </div>
        </div>

        <label class="lb" style="margin-top:18px">类型</label>
        <div class="fm-kinds"><?= $kindOpt ?></div>

        <label class="lb" for="fmBody" style="margin-top:14px">说点什么<span>至少 5 个字，最多 1000</span></label>
        <textarea id="fmBody" name="body" maxlength="1000" required
          placeholder="比如：Win10 22H2 下 BT 前 30 秒有速度，之后就掉到几十 K，用别的一样种子能跑满。"></textarea>

        <div class="fm-hp"><label for="fmHp">请不要填写</label><input type="text" id="fmHp" name="_hp" tabindex="-1" autocomplete="off"></div>
        <input type="hidden" name="ts" id="fmTs" value="0">

        <div class="fm-foot">
          <span class="fm-cnt" id="fmCnt">0 / 1000</span>
          <button class="btn btn-primary" type="submit">提交留言</button>
        </div>
      </div>
    </form>

    <div class="fm-list">
      <div style="display:flex;align-items:baseline;gap:10px;margin:6px 2px 0">
        <h2 style="font-size:19px;margin:0">全部留言</h2>
        <span style="font-size:12.5px;color:#9AA6B8"><?= $cnt ?> 条</span>
      </div>
      <?= $list ?>
    </div>
  </div>
</section>

<footer>
  <div class="wrap foot">
    <div class="foot-left">
      <img src="/logo.png" alt="在下" width="128" height="128">
      <div>
        <b>在下</b>
        <span>www.zaixia.org</span>
      </div>
    </div>
    <div class="foot-right">
      <a href="/#download">下载</a>
      <a href="/#features">功能</a>
      <a href="/#spec">规格</a>
      <a href="/#plugins">插件与扩展</a>
      <a href="/#faq">常见问题</a>
      <a href="/blog/">帮助中心</a>
      <span class="foot-sep">·</span>
      <span>作者 Holin</span>
      <span>© 2026 在下</span>
    </div>
  </div>
</footer>

<script>
(function () {
  var ts = document.getElementById('fmTs');
  var body = document.getElementById('fmBody');
  var cnt = document.getElementById('fmCnt');
  if (ts) ts.value = Date.now();
  if (!body || !cnt) return;
  function upd() {
    var n = body.value.length;
    cnt.textContent = n + ' / 1000';
    cnt.classList.toggle('over', n > 980);
  }
  body.addEventListener('input', upd);
  upd();
})();
</script>

</body>
</html>
