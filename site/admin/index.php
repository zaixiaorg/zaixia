<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌​​‌​‌​‌‌‌‌​​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
require_once __DIR__ . '/inc/build.php';
require_once __DIR__ . '/inc/upload.php';
require_once __DIR__ . '/inc/collect.php';
require_once __DIR__ . '/inc/libauto.php';
require_once __DIR__ . '/inc/libpanel.php';
require_once __DIR__ . '/inc/apppanel.php';
require_once __DIR__ . '/inc/dashpanel.php';
require_once __DIR__ . '/inc/navpanel.php';
require_once __DIR__ . '/inc/account.php';
/* 留言板存储层与前台 /feedback/ 共用同一份，字段和编解码只有一处实现。
   必须用 DOCUMENT_ROOT 拼绝对路径：open_basedir 不认含 ".." 的字面路径，
   __DIR__ . '/../../feedback/lib.php' 会被判成越界直接 fatal。 */
$fbLib = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/') . '/feedback/lib.php';
if (!is_file($fbLib)) {
    $fbLib = '/www/wwwroot/www.zaixia.org/feedback/lib.php';
}
require_once $fbLib;

boot_session();
$p     = $_GET['p'] ?? 'list';
$msg   = '';
$err   = '';
$redir = null;

/* ---------------- POST 处理 ---------------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';

    // 图片上传走 AJAX，只回 JSON，不参与页面跳转
    if ($act === 'upload') {
        header('Content-Type: application/json; charset=utf-8');
        if (!logged_in()) {
            http_response_code(401);
            exit(json_encode(['ok' => false, 'msg' => '登录已失效，刷新页面重新登录'], JSON_UNESCAPED_UNICODE));
        }
        csrf_check();
        $r = upload_save($_FILES['file'] ?? []);
        echo json_encode($r, JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 正文预览：直接调线上同一套 md_render，预览和最终生成的文章不会有两个样子
    if ($act === 'preview') {
        header('Content-Type: application/json; charset=utf-8');
        if (!logged_in()) {
            http_response_code(401);
            exit(json_encode(['ok' => false, 'msg' => '登录已失效，刷新页面重新登录'], JSON_UNESCAPED_UNICODE));
        }
        csrf_check();
        echo json_encode(
            ['ok' => true, 'html' => md_render((string)($_POST['content'] ?? ''))],
            JSON_UNESCAPED_UNICODE
        );
        exit;
    }

    if ($act === 'login') {
        $wait = login_locked();
        if ($wait > 0) {
            $err = '尝试过于频繁，请 ' . (int)ceil($wait / 60) . ' 分钟后再试';
        } else {
            $u   = trim((string)($_POST['user'] ?? ''));
            $pw  = (string)($_POST['pass'] ?? '');
            $row = $u !== '' ? user_by_name($u) : null;
            if ($row && password_verify($pw, (string)$row['pass'])) {
                $_SESSION['uid']   = (int)$row['id'];
                $_SESSION['uname'] = $row['user'];
                session_regenerate_id(true);
                login_clear();
                user_touch((int)$row['id']);
                redirect('/admin/index.php?p=list');
            }
            login_fail();
            $err = '账号或密码不正确';
        }
    } elseif ($act === 'logout') {
        $_SESSION = [];
        session_destroy();
        redirect('/admin/index.php?p=login');
    } else {
        require_login();
        csrf_check();

        if ($act === 'save') {
            $id     = (int)($_POST['id'] ?? 0);
            $slug   = strtolower(trim((string)($_POST['slug'] ?? '')));
            $title  = trim((string)($_POST['title'] ?? ''));
            $status = ($_POST['status'] ?? 'draft') === 'published' ? 'published' : 'draft';

            if ($title === '') {
                $err = '标题不能为空';
            } elseif (!slug_ok($slug)) {
                $err = 'URL 别名只能用 2–60 位小写字母、数字、连字符，且以字母或数字开头';
            } elseif (!slug_unique($slug, $id)) {
                $err = '这个 URL 别名已被占用，换一个';
            } else {
                $newId = post_save([
                    'id'        => $id,
                    'slug'      => $slug,
                    'title'     => $title,
                    'category'  => trim((string)($_POST['category'] ?? '帮助中心')) ?: '帮助中心',
                    'excerpt'   => trim((string)($_POST['excerpt'] ?? '')),
                    'content'   => (string)($_POST['content'] ?? ''),
                    'tags'      => trim((string)($_POST['tags'] ?? '')),
                    'seo_title' => trim((string)($_POST['seo_title'] ?? '')),
                    'seo_desc'  => trim((string)($_POST['seo_desc'] ?? '')),
                    'seo_kw'    => trim((string)($_POST['seo_kw'] ?? '')),
                    'status'    => $status,
                    'updated'   => now(),
                ]);

                if ($status === 'published') {
                    publish_one($newId);
                    $m = '已保存并发布，静态页与 sitemap 已同步';
                } else {
                    unpublish_one($newId);
                    $m = '已存为草稿，未对外发布';
                }
                $redir = '/admin/index.php?p=edit&id=' . $newId . '&ok=' . rawurlencode($m);
            }
        } elseif ($act === 'del') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                // 先撤掉静态目录，再从数据里删，最后重建索引
                // 顺序不能反：若先重建索引，会把这篇已删文章又写回列表，留下死链
                unpublish_one($id);
                post_delete($id);
                build_index();
                build_sitemap();
                build_llms_index();
                $redir = '/admin/index.php?p=list&ok=' . rawurlencode('已删除');
            }
        } elseif ($act === 'rebuild') {
            $r = rebuild_all();
            $m = '已重建 ' . $r['ok'] . ' 篇';
            if ($r['fail']) {
                $m .= '，失败：' . implode(', ', $r['fail']);
            }
            $redir = '/admin/index.php?p=list&ok=' . rawurlencode($m);
        } elseif ($act === 'setting') {
            foreach (['site_name', 'site_desc', 'blog_title', 'blog_desc', 'author', 'per_page'] as $k) {
                if (isset($_POST[$k])) {
                    set_setting($k, trim((string)$_POST[$k]));
                }
            }
            build_index();
            $redir = '/admin/index.php?p=setting&ok=' . rawurlencode('设置已保存');
        } elseif ($act === 'hitsclear') {
            hits_clear();
            $redir = '/admin/index.php?p=setting&ok=' . rawurlencode('蜜罐日志已清空');
        } elseif ($act === 'passwd') {
            $old = (string)($_POST['old'] ?? '');
            $new = (string)($_POST['new'] ?? '');
            $rep = (string)($_POST['rep'] ?? '');
            $row = user_by_id((int)($_SESSION['uid'] ?? 0));
            if (!$row || !password_verify($old, (string)$row['pass'])) {
                $err = '原密码不对';
            } elseif (strlen($new) < 8) {
                $err = '新密码至少 8 位';
            } elseif ($new !== $rep) {
                $err = '两次输入的新密码不一致';
            } else {
                user_set_pass((int)$row['id'], $new);
                $redir = '/admin/index.php?p=setting&ok=' . rawurlencode('密码已更新');
            }
        } elseif ($act === 'fetch') {
            $st = collect_fetch(false, false);
            $m  = '抓取完成：新增 ' . $st['new'] . ' 条，已有跳过 ' . $st['skip'] . ' 条，无关过滤 ' . $st['offtopic'] . ' 条，过旧跳过 ' . $st['stale'] . ' 条，可用源 ' . $st['ok'] . ' 个';
            if ($st['fail']) {
                $m .= '；失败：' . implode('、', $st['fail']);
            }
            $redir = '/admin/index.php?p=collect&ok=' . rawurlencode($m);
        } elseif ($act === 'makepost') {
            $r     = collect_make_draft((int)($_POST['id'] ?? 0), false);
            $redir = $r['ok']
                ? '/admin/index.php?p=edit&id=' . (int)$r['post'] . '&ok=' . rawurlencode($r['msg'] . '，改完点保存')
                : '/admin/index.php?p=collect&err=' . rawurlencode($r['msg']);
        } elseif ($act === 'dropitem') {
            collect_drop((int)($_POST['id'] ?? 0));
            $redir = '/admin/index.php?p=collect&ok=' . rawurlencode('素材已删除');
        } elseif ($act === 'srcsave') {
            collect_source_save(
                (int)($_POST['id'] ?? 0),
                (string)($_POST['name'] ?? ''),
                (string)($_POST['url'] ?? ''),
                (string)($_POST['kind'] ?? 'rss'),
                !empty($_POST['on'])
            );
            $redir = '/admin/index.php?p=collect&ok=' . rawurlencode('订阅源已保存');
        } elseif ($act === 'srcdrop') {
            collect_source_drop((int)($_POST['id'] ?? 0));
            $redir = '/admin/index.php?p=collect&ok=' . rawurlencode('订阅源已删除');
        } elseif ($act === 'srctoggle') {
            collect_source_toggle((int)($_POST['id'] ?? 0));
            $redir = '/admin/index.php?p=collect';
        } elseif ($act === 'cmode') {
            $mode = (string)($_POST['collect_mode'] ?? 'off');
            if (!in_array($mode, ['off', 'draft', 'publish'], true)) {
                $mode = 'off';
            }
            set_setting('collect_mode', $mode);
            $redir = '/admin/index.php?p=collect&ok=' . rawurlencode('采集模式已更新');
        } elseif ($act === 'cronkey') {
            set_setting('cron_key', bin2hex(random_bytes(16)));
            $redir = '/admin/index.php?p=collect&ok=' . rawurlencode('定时密钥已重置，记得去宝塔改计划任务地址');
        } elseif ($act === 'msgread') {
            fb_read_all();
            $redir = '/admin/index.php?p=msgs&ok=' . rawurlencode('已全部标记为读过');
        } elseif ($act === 'msghide') {
            $to = (int)($_POST['to'] ?? 1) === 1 ? 1 : 0;
            fb_patch((int)($_POST['id'] ?? 0), ['hidden' => $to, 'read' => 1]);
            $redir = '/admin/index.php?p=msgs&ok=' . rawurlencode($to === 1 ? '已从留言板撤下，前台不再显示' : '已放出，前台立即可见');
        } elseif ($act === 'msgreply') {
            $txt = trim((string)($_POST['reply'] ?? ''));
            fb_patch((int)($_POST['id'] ?? 0), [
                'reply' => $txt,
                'rep_t' => $txt !== '' ? now() : '',
                'read'  => 1,
            ]);
            $redir = '/admin/index.php?p=msgs&ok=' . rawurlencode($txt !== '' ? '回复已发布，留言下方即时可见' : '回复已清空');
        } elseif ($act === 'msgdel') {
            fb_delete((int)($_POST['id'] ?? 0));
            $redir = '/admin/index.php?p=msgs&ok=' . rawurlencode('留言已删除');
        } elseif ($act === 'msgclear') {
            fb_clear_all();
            $redir = '/admin/index.php?p=msgs&ok=' . rawurlencode('留言已全部清空');
        } elseif ($act === 'msghook') {
            fb_conf_set('hook', trim((string)($_POST['msgs_hook'] ?? '')));
            $redir = '/admin/index.php?p=setting&ok=' . rawurlencode('通知地址已保存，下一条留言就会推过去');
        } elseif ($act === 'linksave') {
            $ln = trim((string)($_POST['name'] ?? ''));
            $lu = trim((string)($_POST['url'] ?? ''));
            if ($ln === '' || $lu === '') {
                $redir = '/admin/index.php?p=links&err=' . rawurlencode('名称和地址都必须填');
            } else {
                link_save([
                    'id'   => (int)($_POST['id'] ?? 0),
                    'name' => $ln,
                    'url'  => $lu,
                    'desc' => (string)($_POST['desc'] ?? ''),
                    'sort' => (int)($_POST['sort'] ?? 100),
                    'on'   => !empty($_POST['on']),
                ]);
                $okIdx = links_apply_index();
                $redir = '/admin/index.php?p=links&ok=' . rawurlencode(
                    $okIdx ? '友链已保存，首页已同步' : '友链已保存，但首页文件没写进去（检查 index.html 是否有 LINKS 标记）'
                );
            }
        } elseif ($act === 'linkdel') {
            link_delete((int)($_POST['id'] ?? 0));
            links_apply_index();
            $redir = '/admin/index.php?p=links&ok=' . rawurlencode('友链已删除，首页已同步');
        } elseif ($act === 'linktoggle') {
            link_toggle((int)($_POST['id'] ?? 0));
            links_apply_index();
            $redir = '/admin/index.php?p=links';
        }
    }
}

if ($redir) {
    redirect($redir);
}
$ok = (string)($_GET['ok'] ?? '');
if ($ok === '' && isset($_GET['err'])) {
    $err = (string)$_GET['err'];
}

/* ---------------- 登录页 ---------------- */

if (!logged_in()) {
    $csrf = csrf_token();
    $e = h($err);
    $errBox = $e !== '' ? '<div class="alert err">' . $e . '</div>' : '';
    echo <<<HTML
<!DOCTYPE html><html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>登录 · 在下内容管理</title>
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="stylesheet" href="/style.css?v=1217d">
<style>
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;
  background:#0B1526;font:14px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;
  background-image:radial-gradient(900px 520px at 18% -10%,rgba(37,99,235,.42),transparent 62%),
  radial-gradient(760px 460px at 92% 110%,rgba(56,189,248,.22),transparent 60%)}
.lg-wrap{display:grid;grid-template-columns:1fr 420px;width:min(980px,calc(100% - 48px));
  background:#0A1524;border-radius:22px;overflow:hidden;isolation:isolate;box-shadow:0 26px 70px rgba(3,8,18,.5);margin:24px}
.lg-side{padding:46px 44px;color:#E6EDF7;position:relative;overflow:hidden;
  border-radius:22px 0 0 22px;
  background:linear-gradient(160deg,#0E1B2E,#0A1524 60%,#0D2A55);
  display:flex;flex-direction:column;justify-content:center}
.lg-side::after{content:"";position:absolute;inset:0;pointer-events:none;
  background:radial-gradient(560px 320px at 12% 0%,rgba(37,99,235,.35),transparent 62%),
  radial-gradient(420px 300px at 100% 100%,rgba(56,189,248,.18),transparent 60%)}
.lg-logo{width:52px;height:52px;border-radius:12px;display:block;margin-bottom:18px;
  box-shadow:0 8px 26px rgba(2,8,23,.5),0 0 0 1px rgba(148,163,184,.18)}
.lg-side h2{margin:0;font-size:22px;letter-spacing:.6px}
.lg-side h2 b{background:linear-gradient(92deg,#7DD3FC,#38BDF8 45%,#60A5FA);
  -webkit-background-clip:text;background-clip:text;color:transparent}
.lg-side p{margin:8px 0 20px;font-size:13px;color:#8AA0BE;line-height:1.8}
.lg-side ul{margin:0;padding:0;list-style:none;font-size:13px;color:#B9CBDD;line-height:2.1}
.lg-side li::before{content:"";display:inline-block;width:5px;height:5px;border-radius:50%;
  background:#38BDF8;margin-right:9px;vertical-align:2px}
.box{width:100%;padding:44px 40px 40px;background:#fff;border-radius:0 22px 22px 0}
.box h1{font-size:20px;margin:0 0 6px;color:#0F172A;letter-spacing:.2px}
.box p.s{font-size:12.5px;color:#64748B;margin:0 0 24px}
.box label{display:block;font-size:12.5px;color:#334155;margin:16px 0 6px;font-weight:600}
.box input{width:100%;box-sizing:border-box;padding:11px 13px;border:1px solid #D7DEE8;
  border-radius:10px;font-size:15px;outline:none;transition:border-color .15s,box-shadow .15s}
.box input:focus{border-color:#2563EB;box-shadow:0 0 0 3px rgba(37,99,235,.14)}
.box button{width:100%;margin-top:24px;padding:12px;border:0;border-radius:10px;background:#2563EB;
  color:#fff;font-size:15px;font-weight:600;cursor:pointer;transition:background .15s}
.box button:hover{background:#1D4ED8}
.alert.err{background:#FEF2F2;border:1px solid #FECACA;color:#B91C1C;padding:10px 13px;
  border-radius:10px;font-size:13px;margin-bottom:8px}
@media (max-width:860px){
  .lg-wrap{grid-template-columns:1fr;width:min(420px,calc(100% - 40px))}
  .lg-side{padding:28px 26px;border-radius:22px 22px 0 0}
  .box{border-radius:0 0 22px 22px}
  .lg-side ul{display:none}
  .lg-side p{margin-bottom:0}
  .lg-logo{width:42px;height:42px;margin-bottom:12px}
  .box{padding:28px 26px 30px}
}
</style></head><body>
<div class="lg-wrap">
  <div class="lg-side">
    <img class="lg-logo" src="/logo.png" alt="在下" width="52" height="52">
    <h2>在下 · <b>内容管理</b></h2>
    <p>Windows 多协议下载器 zaixia.org 的内容后台：文章、数据大屏、资源库、推送都在这里。</p>
    <ul><li>文章与帮助中心，保存即上线</li><li>App 数据大屏，设备与地域一张图</li><li>资源库、推送、留言一处管</li></ul>
  </div>
<form class="box" method="post" action="/admin/index.php?p=login">
  <h1>登录</h1>
  <p class="s">仅站点管理员可访问</p>
  {$errBox}
  <input type="hidden" name="act" value="login">
  <input type="hidden" name="_t" value="{$csrf}">
  <label>账号</label>
  <input name="user" autocomplete="username" required>
  <label>密码</label>
  <input name="pass" type="password" autocomplete="current-password" required>
  <button type="submit">登录</button>
</form>
</div>
</body></html>
HTML;
    exit;
}

/* ---------------- 后台界面 ---------------- */

$csrf = csrf_token();
$unread = fb_unread();

/* 侧栏分组：内容生产 → 数据运营 → 站点维护，按干活顺序排，不按功能表排 */
$navGroups = [
    '内容' => [
        ['list', '文章', 'M4 6h16M4 12h16M4 18h10'],
        ['new', '写新文章', 'M12 5v14M5 12h14'],
        ['collect', '素材库', 'M4 7h16M4 7v12h16V7M8 7V5h8v2'],
        ['lib', '片库', 'M4 5h6v14H4zM14 5h6v14h-6z'],
    ],
    '数据' => [
        ['screen', '数据大屏', 'M3 4h18v12H3zM8 20h8M12 16v4'],
        ['app', 'App 数据', 'M4 10h6V4H4zM14 20h6v-6h-6zM14 10h6V4h-6zM4 20h6v-6H4z'],
        ['devices', '设备', 'M3 5h13v10H3zM18 9h3v10h-3M8 19h4'],
    ],
    '运营' => [
        ['push', '推送', 'M4 10v4l10 5V5L4 10zM18 9a4 4 0 010 6'],
        ['nav', '资源库', 'M12 3l9 5-9 5-9-5 9-5zM3 13l9 5 9-5'],
        ['msgs', '留言', 'M4 5h16v11H8l-4 4V5z', $unread],
    ],
    '站点' => [
        ['links', '友情链接', 'M9 15l6-6M8 12l-2 2a3 3 0 004 4l2-2M16 12l2-2a3 3 0 00-4-4l-2 2'],
        ['setting', '设置', 'M12 9a3 3 0 100 6 3 3 0 000-6zM4 12h2M18 12h2M12 4v2M12 18v2'],
        ['account', '账号', 'M12 8a4 4 0 100 8 4 4 0 000-8zM4 21a8 8 0 0116 0'],
    ],
];

/* 页头标题 + 一句话说明（现在干到哪一步） */
$pageMeta = [
    'list'    => ['文章', '帮助中心与资讯的长尾内容，发布后进 sitemap'],
    'new'     => ['写新文章', '标题、SEO、正文一次填完，保存即生成页面'],
    'edit'    => ['编辑文章', '改完点保存，线上 20 秒内生效'],
    'collect' => ['素材库', '抓来的原始素材，成稿后进文章'],
    'lib'     => ['片库', '站内可播条目与片源状态'],
    'screen'  => ['数据大屏', '在线、地域、设备画像一张图看全'],
    'app'     => ['App 数据', '活跃、留存、版本分布与崩溃'],
    'devices' => ['设备台账', '按平台 / 在线 / 地区 / 版本筛，可导出'],
    'push'    => ['推送', '定向投放、覆盖测算、送达统计'],
    'nav'     => ['资源库', '客户端「资源库」页签的站点目录'],
    'msgs'    => ['留言', '前台留言板与回复'],
    'links'   => ['友情链接', '首页底部友链，保存后立刻同步'],
    'setting' => ['设置', '站点信息、采集、通知与安全'],
    'account' => ['账号', '管理员密码'],
    'login'   => ['登录', ''],
];

$navHtml = '';
foreach ($navGroups as $groupName => $items) {
    $navHtml .= '<div class="sb-grp"><div class="sb-grp-t">' . $groupName . '</div>';
    foreach ($items as $it) {
        $k = $it[0];
        $label = $it[1];
        $d = $it[2];
        $dot = (int)($it[3] ?? 0);
        $cls = $p === $k ? ' class="on"' : '';
        $navHtml .= '<a href="/admin/index.php?p=' . $k . '"' . $cls . ' title="' . $label . '">'
            . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="' . $d . '"/></svg>'
            . '<span>' . $label . '</span>'
            . ($dot > 0 ? '<b class="sb-dot">' . $dot . '</b>' : '')
            . '</a>';
    }
    $navHtml .= '</div>';
}

$pm = $pageMeta[$p] ?? ['内容管理', ''];
$pageTitle = $pm[0];
$pageDesc  = $pm[1];

$flash = '';
if ($ok !== '') {
    $flash .= '<div class="alert ok">' . h($ok) . '</div>';
}
if ($err !== '') {
    $flash .= '<div class="alert err">' . h($err) . '</div>';
}

$body = '';

if ($p === 'lib') {
    $body = $flash . libpanel_page();
} elseif ($p === 'screen') {
    $body = $flash . dashpanel_page($csrf);
} elseif ($p === 'nav') {
    $body = $flash . navpanel_page($csrf);
} elseif ($p === 'app') {
    $body = $flash . apppanel_page('dash');
} elseif ($p === 'devices') {
    $body = $flash . apppanel_page('devices');
} elseif ($p === 'push') {
    $body = $flash . apppanel_page('push');
} elseif ($p === 'account') {
    $body = account_page();
} elseif ($p === 'edit' || $p === 'new') {
    $id   = (int)($_GET['id'] ?? 0);
    $post = $id > 0 ? post_get($id) : null;
    if ($p === 'edit' && !$post) {
        $body = '<div class="card"><div class="alert err">文章不存在或已删除</div>'
              . '<a class="btn btn-ghost btn-sm" href="/admin/index.php?p=list">返回列表</a></div>';
    } else {
        $post = $post ?: [
            'id' => 0, 'slug' => '', 'title' => '', 'category' => '帮助中心', 'excerpt' => '',
            'content' => '', 'tags' => '', 'seo_title' => '', 'seo_desc' => '', 'seo_kw' => '',
            'status' => 'draft', 'published' => '', 'updated' => '', 'created' => '',
        ];
        $cats = ['帮助中心', '故障排查', '技术原理', '版本说明', '资讯'];
        if ((string)$post['category'] !== '' && !in_array($post['category'], $cats, true)) {
            $cats[] = $post['category'];
        }
        $opt = '';
        foreach ($cats as $c) {
            $sel = $post['category'] === $c ? ' selected' : '';
            $opt .= '<option' . $sel . '>' . h($c) . '</option>';
        }
        $pubSel = $post['status'] === 'published' ? ' selected' : '';
        $draSel = $post['status'] !== 'published' ? ' selected' : '';
        $pwarn = ($post['published'] !== '' && $post['status'] === 'published')
            ? '<a class="mini" target="_blank" rel="noopener" href="/blog/' . rawurlencode((string)$post['slug']) . '/">查看线上页 ↗</a>'
            : '<span class="mini muted">草稿不生成页面</span>';

        $vTitle = h($post['title']);
        $vSlug  = h($post['slug']);
        $vExc   = h($post['excerpt']);
        $vCont  = h($post['content']);
        $vSeoT  = h($post['seo_title']);
        $vSeoD  = h($post['seo_desc']);
        $vSeoK  = h($post['seo_kw']);
        $vTags  = h($post['tags']);
        $vId    = (int)$post['id'];

        $body = <<<HTML
{$flash}
<form method="post" action="/admin/index.php" class="card">
  <input type="hidden" name="act" value="save">
  <input type="hidden" name="_t" value="{$csrf}">
  <input type="hidden" name="id" value="{$vId}">

  <div class="row2">
    <div>
      <label>标题</label>
      <input name="title" required value="{$vTitle}" placeholder="BT 下载没有速度怎么排查">
    </div>
    <div>
      <label>URL 别名 <span class="hint">小写英文与连字符</span></label>
      <input name="slug" required value="{$vSlug}" placeholder="bt-no-speed" pattern="[a-z0-9][a-z0-9\-]{1,60}">
    </div>
  </div>

  <div class="row2">
    <div>
      <label>分类</label>
      <select name="category">{$opt}</select>
    </div>
    <div>
      <label>状态</label>
      <select name="status">
        <option value="draft"{$draSel}>草稿（仅自己可见）</option>
        <option value="published"{$pubSel}>发布（生成静态页）</option>
      </select>
    </div>
  </div>

  <label>摘要 <span class="hint">列表页与搜索结果用，留空自动截取正文</span></label>
  <textarea name="excerpt" rows="2" placeholder="留空自动生成">{$vExc}</textarea>

  <div class="ed-head">
    <label style="margin:0">正文（Markdown）</label>
    <span class="ed-stat" id="edStat">0 字</span>
  </div>

  <div class="ed-tools" id="edTools">
    <div class="ed-grp">
      <button type="button" data-w="**|**" title="粗体 Ctrl+B"><b>B</b></button>
      <button type="button" data-w="*|*" title="斜体 Ctrl+I"><i>I</i></button>
      <button type="button" data-w="~~|~~" title="删除线"><s>S</s></button>
      <button type="button" data-w="`|`" title="行内代码">&#60;/&#62;</button>
    </div>
    <div class="ed-grp">
      <button type="button" data-line="## " title="二级标题">H2</button>
      <button type="button" data-line="### " title="三级标题">H3</button>
    </div>
    <div class="ed-grp">
      <button type="button" data-line="- " title="无序列表">• 列表</button>
      <button type="button" data-line="1. " title="有序列表">1. 列表</button>
      <button type="button" data-line="&#62; " title="引用">❝ 引用</button>
    </div>
    <div class="ed-grp">
      <button type="button" data-link title="插入链接 Ctrl+K">链接</button>
      <button type="button" data-table title="插入表格">表格</button>
      <button type="button" data-block title="代码块">代码块</button>
      <button type="button" data-hr title="分割线">分割线</button>
    </div>
    <div class="ed-grp ed-grp-right">
      <button type="button" id="pickImg" title="上传图片，也可以直接粘贴或拖进来">图片</button>
      <button type="button" id="edPrevToggle" class="on" title="显示 / 隐藏右侧预览">预览</button>
    </div>
    <input type="file" id="imgFile" accept="image/png,image/jpeg,image/gif,image/webp" hidden multiple>
  </div>

  <div class="ed-split" id="edSplit">
    <textarea name="content" rows="26" class="mono" id="mdBody" spellcheck="false">{$vCont}</textarea>
    <div class="ed-prev" id="edPrev">
      <article class="art-body" id="edPrevIn"></article>
      <p class="ed-ph" id="edPh">左边写，这里实时出效果</p>
    </div>
  </div>

  <div class="ed-foot">
    <span class="ed-tip" id="upTip">直接粘贴或拖入图片即上传；Ctrl+S 保存，Ctrl+B / I / K 加粗、斜体、链接</span>
    <span class="ed-save" id="edSave"></span>
  </div>

  <details class="seo">
    <summary>搜索引擎字段（可选，留空用默认值）</summary>
    <label>SEO 标题 <span class="hint">留空＝「标题 · 帮助中心 · 在下 Zaixia」</span></label>
    <input name="seo_title" value="{$vSeoT}" placeholder="不超过 40 字">
    <label>SEO 描述</label>
    <textarea name="seo_desc" rows="2" placeholder="留空用摘要，建议 60–120 字">{$vSeoD}</textarea>
    <label>关键词 <span class="hint">逗号分隔</span></label>
    <input name="seo_kw" value="{$vSeoK}" placeholder="BT下载没速度,下载器排查">
    <label>标签</label>
    <input name="tags" value="{$vTags}" placeholder="BT, 排查">
  </details>

  <div class="actions">
    <button class="btn btn-primary" type="submit">保存</button>
    {$pwarn}
    <a class="btn btn-ghost btn-sm" href="/admin/index.php?p=list">返回列表</a>
  </div>
</form>
<script>
(function () {
  var ta = document.getElementById('mdBody');
  if (!ta) return;
  var CSRF   = '{$csrf}';
  var tools  = document.getElementById('edTools');
  var prev   = document.getElementById('edPrev');
  var prevIn = document.getElementById('edPrevIn');
  var ph     = document.getElementById('edPh');
  var stat   = document.getElementById('edStat');
  var tip    = document.getElementById('upTip');
  var saveEl = document.getElementById('edSave');
  var fileEl = document.getElementById('imgFile');
  var split  = document.getElementById('edSplit');
  var form   = ta.form;
  var idEl   = form.querySelector('input[name=id]');
  var KEY    = 'zx_draft_' + (idEl ? idEl.value : '0');
  var INIT   = ta.value;

  function fire() { ta.dispatchEvent(new Event('input')); }

  function wrap(pre, suf) {
    var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value, sel = v.slice(s, e);
    ta.value = v.slice(0, s) + pre + sel + suf + v.slice(e);
    ta.focus();
    ta.selectionStart = s + pre.length;
    ta.selectionEnd   = s + pre.length + sel.length;
    fire();
  }

  function prefixLine(px) {
    var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
    var ls = v.lastIndexOf('\\n', s - 1) + 1;
    var le = v.indexOf('\\n', e); if (le < 0) le = v.length;
    var out = v.slice(ls, le).split('\\n').map(function (l) { return px + l; }).join('\\n');
    ta.value = v.slice(0, ls) + out + v.slice(le);
    ta.focus(); ta.selectionStart = ls; ta.selectionEnd = ls + out.length;
    fire();
  }

  function insertBlock(txt) {
    var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
    var before = (s > 0 && v.charAt(s - 1) !== '\\n') ? '\\n\\n' : '';
    ta.value = v.slice(0, s) + before + txt + v.slice(e);
    ta.focus(); ta.selectionStart = ta.selectionEnd = s + before.length + txt.length;
    fire();
  }

  function doLink() {
    var url = window.prompt('链接地址（https:// 开头）', 'https://');
    if (!url) return;
    var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
    var sel = v.slice(s, e) || window.prompt('链接上显示的文字', '这里写字') || '链接';
    var out = '[' + sel + '](' + url + ')';
    ta.value = v.slice(0, s) + out + v.slice(e);
    ta.focus(); ta.selectionStart = ta.selectionEnd = s + out.length;
    fire();
  }

  function doTable() {
    var inp = window.prompt('几行几列？写成 3x4 就是 3 行 4 列', '3x3');
    if (!inp) return;
    var m = /^(\\d+)\\s*[x×*]\\s*(\\d+)$/i.exec(inp.replace(/\\s/g, ''));
    var r = m ? Math.min(12, Math.max(1, parseInt(m[1], 10))) : 3;
    var c = m ? Math.min(8, Math.max(1, parseInt(m[2], 10))) : 3;
    var head = '|', sep = '|';
    for (var i = 0; i < c; i++) { head += ' 表头 ' + (i + 1) + ' |'; sep += ' --- |'; }
    var row = '|';
    for (var j = 0; j < c; j++) row += ' 内容 |';
    var lines = [head, sep];
    for (var k = 0; k < r; k++) lines.push(row);
    insertBlock(lines.join('\\n') + '\\n');
  }

  if (tools) {
    tools.addEventListener('click', function (ev) {
      var b = ev.target.closest ? ev.target.closest('button') : null;
      if (!b) return;
      if (b.id === 'pickImg') { fileEl.click(); return; }
      if (b.id === 'edPrevToggle') {
        var off = split.classList.toggle('single');
        b.classList.toggle('on', !off);
        if (!off) preview();
        return;
      }
      var w = b.getAttribute('data-w');
      if (w) { var p = w.split('|'); wrap(p[0], p[1]); return; }
      var ln = b.getAttribute('data-line');
      if (ln) { prefixLine(ln); return; }
      if (b.hasAttribute('data-link')) { doLink(); return; }
      if (b.hasAttribute('data-table')) { doTable(); return; }
      if (b.hasAttribute('data-block')) {
        var s = ta.selectionStart, e = ta.selectionEnd, sel = ta.value.slice(s, e);
        insertBlock('```\\n' + (sel || '') + '\\n```\\n');
        return;
      }
      if (b.hasAttribute('data-hr')) { insertBlock('---\\n'); return; }
    });
  }

  /* ---------- 图片：选择 / 粘贴 / 拖拽 ---------- */
  var pending = 0;
  function upload(f) {
    if (!f) return;
    var fd = new FormData();
    fd.append('act', 'upload');
    fd.append('_t', CSRF);
    fd.append('file', f);
    pending++;
    tip.textContent = '上传中…' + (pending > 1 ? '（' + pending + ' 张）' : '');
    fetch('/admin/index.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j.ok) { tip.textContent = '上传失败：' + (j.msg || '未知错误'); return; }
        insertBlock('![配图](' + j.url + ')\\n');
        tip.textContent = '已插入 ' + j.w + '×' + j.h + '，可继续粘贴';
      })
      .catch(function () { tip.textContent = '上传失败，检查网络后重试'; })
      .finally(function () {
        pending = Math.max(0, pending - 1);
        fileEl.value = '';
      });
  }

  fileEl.addEventListener('change', function () {
    for (var i = 0; i < fileEl.files.length; i++) upload(fileEl.files[i]);
  });

  ta.addEventListener('paste', function (ev) {
    var items = ev.clipboardData && ev.clipboardData.items;
    if (!items) return;
    for (var i = 0; i < items.length; i++) {
      if (items[i].kind === 'file' && items[i].type.indexOf('image/') === 0) {
        ev.preventDefault();
        upload(items[i].getAsFile());
        return;
      }
    }
  });

  ta.addEventListener('dragover', function (ev) { ev.preventDefault(); });
  ta.addEventListener('drop', function (ev) {
    var fs = ev.dataTransfer && ev.dataTransfer.files;
    if (!fs || !fs.length) return;
    var imgs = [];
    for (var i = 0; i < fs.length; i++) {
      if (fs[i].type.indexOf('image/') === 0) imgs.push(fs[i]);
    }
    if (!imgs.length) return;
    ev.preventDefault();
    imgs.forEach(upload);
  });

  /* ---------- 快捷键 ---------- */
  ta.addEventListener('keydown', function (ev) {
    var ctrl = ev.ctrlKey || ev.metaKey;
    var k = (ev.key || '').toLowerCase();
    if (ctrl && k === 'b') { ev.preventDefault(); wrap('**', '**'); }
    else if (ctrl && k === 'i') { ev.preventDefault(); wrap('*', '*'); }
    else if (ctrl && k === 'k') { ev.preventDefault(); doLink(); }
    else if (ctrl && k === 's') { ev.preventDefault(); saveDraft(); form.submit(); }
    else if (ev.key === 'Tab') {
      ev.preventDefault();
      var s = ta.selectionStart, e = ta.selectionEnd, v = ta.value;
      ta.value = v.slice(0, s) + '  ' + v.slice(e);
      ta.selectionStart = ta.selectionEnd = s + 2;
      fire();
    }
  });

  /* ---------- 字数 ---------- */
  function count() {
    var n = ta.value.replace(/\\s/g, '').length;
    stat.textContent = n + ' 字 · 约 ' + Math.max(1, Math.round(n / 400)) + ' 分钟读完';
  }

  /* ---------- 实时预览：交给后端渲染，跟线上文章同一个 md_render ---------- */
  var ptimer = null, seq = 0;
  function preview() {
    if (!prev || !split || split.classList.contains('single')) return;
    var mine = ++seq;
    var fd = new FormData();
    fd.append('act', 'preview');
    fd.append('_t', CSRF);
    fd.append('content', ta.value);
    fetch('/admin/index.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (mine !== seq || !j.ok) return;
        var html = j.html || '';
        prevIn.innerHTML = html;
        ph.hidden = html.replace(/\\s/g, '') !== '';
      })
      .catch(function () {});
  }
  function schedule() {
    if (ptimer) clearTimeout(ptimer);
    ptimer = setTimeout(preview, 700);
  }

  /* ---------- 本地草稿 ---------- */
  function saveDraft() {
    try {
      localStorage.setItem(KEY, JSON.stringify({ v: ta.value, t: Date.now() }));
      var d = new Date();
      saveEl.textContent = '草稿已暂存 ' + ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
    } catch (e) {}
  }
  var stimer = null;
  ta.addEventListener('input', function () {
    count(); schedule();
    if (stimer) clearTimeout(stimer);
    stimer = setTimeout(saveDraft, 4000);
  });

  try {
    var raw = localStorage.getItem(KEY);
    if (raw) {
      var o = JSON.parse(raw);
      if (o && typeof o.v === 'string' && o.v !== INIT) {
        var dd = new Date(o.t || Date.now());
        saveEl.innerHTML = '发现本地草稿 ' + ('0' + dd.getHours()).slice(-2) + ':' + ('0' + dd.getMinutes()).slice(-2)
          + ' <a id="drR">恢复</a><a id="drD">忽略</a>';
        var rEl = document.getElementById('drR'), dEl = document.getElementById('drD');
        if (rEl) rEl.onclick = function () {
          ta.value = o.v; count(); schedule(); fire(); saveEl.textContent = '已恢复本地草稿，记得点保存';
        };
        if (dEl) dEl.onclick = function () {
          try { localStorage.removeItem(KEY); } catch (e) {}
          saveEl.textContent = '';
        };
      }
    }
  } catch (e) {}

  form.addEventListener('submit', function () {
    try { localStorage.removeItem(KEY); } catch (e) {}
  });

  count(); schedule();
})();
</script>
HTML;
    }
} elseif ($p === 'collect') {
    $c     = &C();
    // 按上游发布日期倒序，最新的排最上面（抓取顺序不等于发布时间）
    $items = $c['items'];
    usort($items, static function (array $a, array $b): int {
        $d = strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? ''));
        return $d !== 0 ? $d : ((int)($b['id'] ?? 0) <=> (int)($a['id'] ?? 0));
    });
    $total = count($c['items']);
    $unused = 0;
    foreach ($c['items'] as $it) {
        if (empty($it['used'])) {
            $unused++;
        }
    }
    $srcOn = 0;
    foreach ($c['sources'] as $s) {
        if (!empty($s['on'])) {
            $srcOn++;
        }
    }
    $srcAll = count($c['sources']);
    $mode    = (string)setting('collect_mode', 'off');
    $lastRun = (string)($c['last'] !== '' ? $c['last'] : '还没跑过');
    $key     = collect_cron_key();
    $cronUrl = SITE_URL . '/admin/cron.php?k=' . $key;

    $mOff = $mode === 'off' ? ' checked' : '';
    $mDra = $mode === 'draft' ? ' checked' : '';
    $mPub = $mode === 'publish' ? ' checked' : '';

    $tr = '';
    foreach ($items as $it) {
        $used = !empty($it['used']);
        $st   = $used
            ? '<a class="tag ok" href="/admin/index.php?p=edit&id=' . (int)$it['post'] . '">已成稿</a>'
            : '<span class="tag">未用</span>';
        $iid  = (int)$it['id'];
        $sm   = mb_substr((string)$it['summary'], 0, 80, 'UTF-8');
        if (mb_strlen((string)$it['summary'], 'UTF-8') > 80) {
            $sm .= '…';
        }
        $tr .= '<tr>'
            . '<td class="d">' . h((string)$it['fetch']) . '</td>'
            . '<td>' . h((string)$it['src']) . '</td>'
            . '<td><a class="tt" href="' . h((string)$it['link']) . '" target="_blank" rel="noopener nofollow">'
            . h((string)$it['title']) . '</a><div class="sl">' . h($sm) . '</div></td>'
            . '<td>' . $st . '</td>'
            . '<td class="op">'
            . ($used ? '' :
                '<form method="post" style="display:inline">'
                . '<input type="hidden" name="act" value="makepost"><input type="hidden" name="_t" value="' . $csrf . '">'
                . '<input type="hidden" name="id" value="' . $iid . '">'
                . '<button class="mini" type="submit">成稿</button></form>')
            . '<form method="post" style="display:inline" onsubmit="return confirm(\'删掉这条素材？\')">'
            . '<input type="hidden" name="act" value="dropitem"><input type="hidden" name="_t" value="' . $csrf . '">'
            . '<input type="hidden" name="id" value="' . $iid . '">'
            . '<button class="mini danger" type="submit">删除</button></form>'
            . '</td></tr>';
    }
    if ($tr === '') {
        $tr = '<tr><td colspan="5" class="empty">素材池是空的。先在下面打开至少一个订阅源，再点「立即抓取」。</td></tr>';
    }

    $sr = '';
    foreach ($c['sources'] as $s) {
        $on = !empty($s['on']);
        $sid = (int)$s['id'];
        $sr .= '<tr>'
            . '<td>' . h((string)$s['name']) . '</td>'
            . '<td class="sl" style="max-width:340px;word-break:break-all">' . h((string)$s['url']) . '</td>'
            . '<td>' . ($s['kind'] === 'github' ? 'GitHub' : 'RSS') . '</td>'
            . '<td>' . ($on ? '<span class="tag ok">开</span>' : '<span class="tag">关</span>') . '</td>'
            . '<td class="d">' . h((string)($s['last'] !== '' ? $s['last'] : '—')) . '</td>'
            . '<td class="op">'
            . '<form method="post" style="display:inline">'
            . '<input type="hidden" name="act" value="srctoggle"><input type="hidden" name="_t" value="' . $csrf . '">'
            . '<input type="hidden" name="id" value="' . $sid . '">'
            . '<button class="mini" type="submit">' . ($on ? '关掉' : '打开') . '</button></form>'
            . '<form method="post" style="display:inline" onsubmit="return confirm(\'删除这个订阅源？\')">'
            . '<input type="hidden" name="act" value="srcdrop"><input type="hidden" name="_t" value="' . $csrf . '">'
            . '<input type="hidden" name="id" value="' . $sid . '">'
            . '<button class="mini danger" type="submit">删除</button></form>'
            . '</td></tr>';
    }

    $body = <<<HTML
{$flash}
<div class="card">
  <div class="list-head">
    <h2 class="ct" style="margin:0">素材库 <span class="hint">{$total} 条 · 未用 {$unused} 条 · 开启源 {$srcOn} 个</span></h2>
    <form method="post" style="margin:0">
      <input type="hidden" name="act" value="fetch"><input type="hidden" name="_t" value="{$csrf}">
      <button class="btn btn-primary btn-sm" type="submit">立即抓取</button>
    </form>
  </div>
  <p class="sub">上次抓取：{$lastRun}。抓取只把标题、摘要和原文链接收进素材池，不照搬全文。点「成稿」才会生成一篇带本站判断的草稿。</p>
  <div class="tbl-wrap">
  <table class="tbl">
    <thead><tr><th>抓取时间</th><th>来源</th><th>标题</th><th>状态</th><th>操作</th></tr></thead>
    <tbody>{$tr}</tbody>
  </table>
  </div>
</div>

<form method="post" class="card">
  <input type="hidden" name="act" value="cmode"><input type="hidden" name="_t" value="{$csrf}">
  <h2 class="ct">自动模式</h2>
  <label class="rd"><input type="radio" name="collect_mode" value="off"{$mOff}> 只抓素材 <span class="hint">默认。抓回来堆着，你想用再点成稿</span></label>
  <label class="rd"><input type="radio" name="collect_mode" value="draft"{$mDra}> 抓完自动成草稿 <span class="hint">每次最多 3 篇，仍需你点保存才上线</span></label>
  <label class="rd"><input type="radio" name="collect_mode" value="publish"{$mPub}> 抓完直接发布 <span class="hint">省事，但机器整理的内容直接上线，搜索引擎可能判重复内容，不建议长期开</span></label>
  <div class="actions"><button class="btn btn-primary" type="submit">保存模式</button></div>
</form>

<div class="card">
  <h2 class="ct">定时抓取</h2>
  <p class="sub">把这个地址填进宝塔「计划任务 → 访问URL」，设成每天 1 次，剩下的它自己跑。密钥泄露就点右边重置。</p>
  <div class="cron-box"><code>{$cronUrl}</code></div>
  <div class="actions">
    <form method="post" style="margin:0">
      <input type="hidden" name="act" value="cronkey"><input type="hidden" name="_t" value="{$csrf}">
      <button class="btn btn-ghost btn-sm" type="submit">重置密钥</button>
    </form>
  </div>
</div>

<details class="seo">
<summary>订阅源管理（{$srcOn} 个开着 / 共 {$srcAll} 个）</summary>
<div class="tbl-wrap">
<table class="tbl">
  <thead><tr><th>名称</th><th>地址</th><th>类型</th><th>状态</th><th>上次</th><th>操作</th></tr></thead>
  <tbody>{$sr}</tbody>
</table>
</div>
<form method="post" class="src-add">
  <input type="hidden" name="act" value="srcsave"><input type="hidden" name="_t" value="{$csrf}">
  <input type="hidden" name="id" value="0">
  <div class="row3">
    <div><label>名称</label><input name="name" required placeholder="某某博客"></div>
    <div><label>RSS / API 地址</label><input name="url" required placeholder="https://example.com/feed"></div>
    <div><label>类型</label>
      <select name="kind"><option value="rss">RSS / Atom</option><option value="github">GitHub Releases</option></select>
    </div>
  </div>
  <label class="rd"><input type="checkbox" name="on" value="1" checked> 加进来就打开</label>
  <div class="actions"><button class="btn btn-primary btn-sm" type="submit">新增订阅源</button></div>
</form>
</details>
HTML;
} elseif ($p === 'links') {
    $editId = (int)($_GET['id'] ?? 0);
    $edit   = $editId > 0 ? link_get($editId) : null;
    $all    = links_all();
    $vId    = $edit ? (int)$edit['id'] : 0;
    $vName  = h(($edit ?? [])['name'] ?? '');
    $vUrl   = h(($edit ?? [])['url'] ?? '');
    $vDesc  = h(($edit ?? [])['desc'] ?? '');
    $vSort  = (int)(($edit ?? [])['sort'] ?? 100);
    $vOn    = $edit ? (int)($edit['on'] ?? 1) : 1;
    $onChk  = $vOn === 1 ? ' checked' : '';
    $head   = $edit ? '编辑友链' : '新增友链';
    $cnt    = count($all);

    $rows = '';
    foreach ($all as $l) {
        $on = (int)($l['on'] ?? 1) === 1;
        $rows .= '<tr>'
            . '<td>' . h($l['name'] ?? '') . '</td>'
            . '<td class="cell-dim"><a href="' . h($l['url'] ?? '') . '" target="_blank" rel="noopener">' . h($l['url'] ?? '') . '</a></td>'
            . '<td class="cell-dim" title="' . h($l['desc'] ?? '') . '">' . h($l['desc'] ?? '') . '</td>'
            . '<td>' . (int)($l['sort'] ?? 100) . '</td>'
            . '<td>' . ($on ? '显示' : '隐藏') . '</td>'
            . '<td class="ops">'
            . '<a class="btn btn-ghost btn-sm" href="/admin/index.php?p=links&id=' . (int)$l['id'] . '">编辑</a>'
            . '<form method="post" style="display:inline"><input type="hidden" name="act" value="linktoggle"><input type="hidden" name="_t" value="' . $csrf . '"><input type="hidden" name="id" value="' . (int)$l['id'] . '"><button class="btn btn-ghost btn-sm" type="submit">' . ($on ? '隐藏' : '显示') . '</button></form>'
            . '<form method="post" style="display:inline" onsubmit="return confirm(\'删除这条友链？首页会立刻更新\')"><input type="hidden" name="act" value="linkdel"><input type="hidden" name="_t" value="' . $csrf . '"><input type="hidden" name="id" value="' . (int)$l['id'] . '"><button class="btn btn-ghost btn-sm" type="submit">删除</button></form>'
            . '</td></tr>';
    }
    if ($rows === '') {
        $rows = '<tr><td colspan="6">还没有友链。填上面的表单，保存后首页页脚立刻出现。</td></tr>';
    }

    $body = <<<HTML
{$flash}
<div class="card">
  <h2>{$head}</h2>
  <p class="s">友链只在首页页脚输出，服务端静态渲染，搜索引擎能直接抓到链接。排序值越小越靠前。</p>
  <form method="post" action="/admin/index.php">
    <input type="hidden" name="act" value="linksave">
    <input type="hidden" name="_t" value="{$csrf}">
    <input type="hidden" name="id" value="{$vId}">
    <div class="row2">
      <div><label>站点名称</label><input name="name" required value="{$vName}" placeholder="资源站名称"></div>
      <div><label>链接地址</label><input name="url" required value="{$vUrl}" placeholder="https://example.com"></div>
    </div>
    <div class="row2">
      <div><label>一句话描述</label><input name="desc" value="{$vDesc}" placeholder="鼠标悬停时显示，可留空"></div>
      <div><label>排序</label><input name="sort" type="number" value="{$vSort}"></div>
    </div>
    <label style="display:flex;align-items:center;gap:8px;margin:16px 0;font-weight:600">
      <input type="checkbox" name="on" value="1"{$onChk} style="width:auto"> 在首页显示
    </label>
    <button class="btn" type="submit">保存友链</button>
  </form>
</div>

<div class="card">
  <h2>已添加 {$cnt} 条</h2>
  <table class="tbl tbl-links">
    <thead><tr><th>名称</th><th>地址</th><th>描述</th><th>排序</th><th>状态</th><th>操作</th></tr></thead>
    <tbody>{$rows}</tbody>
  </table>
</div>
HTML;
} elseif ($p === 'msgs') {
    $all   = fb_all();
    $total = count($all);
    $hook  = fb_conf('hook');

    $rows = '';
    foreach ($all as $m) {
        $mid    = (int)$m['id'];
        $hidden = !empty($m['hidden']);
        $isNew  = empty($m['read']);
        $rep    = trim((string)($m['reply'] ?? ''));
        $kind   = FB_KINDS[$m['kind'] ?? ''] ?? '其他';
        $contact = trim((string)($m['contact'] ?? ''));

        $tags = '<span class="tag">' . h($kind) . '</span>';
        if ($hidden) {
            $tags .= '<span class="tag" style="background:#fff7ed;color:#c2410c">已撤下</span>';
        }
        if ($isNew) {
            $tags .= '<span class="tag" style="background:#eff6ff;color:#1d4ed8">未读</span>';
        }

        $rows .= '<div class="m-item' . ($isNew ? ' unread' : '') . '">'
            . '<div class="m-head"><b>#' . $mid . ' ' . h((string)$m['name']) . '</b>' . $tags
            . '<span class="d">' . h((string)$m['t']) . '</span></div>'
            . '<div class="m-body">' . h(preg_replace('/\R{2,}/u', "\n", (string)$m['body'])) . '</div>'
            . '<div class="m-meta">'
            . ($contact !== ''
                ? '<span>联系方式 <code>' . h($contact) . '</code></span>'
                : '<span>未留联系方式</span>')
            . '<span>IP <code>' . h((string)$m['ip']) . '</code></span>'
            . '</div>'
            . ($rep !== ''
                ? '<div class="m-reply-show"><b>我的回复 · ' . h((string)($m['rep_t'] ?? '')) . '</b><span>' . h($rep) . '</span></div>'
                : '')
            . '<div class="m-ops">'
            . '<form method="post" class="m-rep">'
            . '<input type="hidden" name="act" value="msgreply"><input type="hidden" name="_t" value="' . $csrf . '">'
            . '<input type="hidden" name="id" value="' . $mid . '">'
            . '<input type="text" name="reply" value="' . h($rep) . '" placeholder="回一句，会显示在这条留言下面">'
            . '<button class="mini" type="submit">' . ($rep !== '' ? '更新回复' : '回复') . '</button>'
            . '</form>'
            . '<form method="post">'
            . '<input type="hidden" name="act" value="msghide"><input type="hidden" name="_t" value="' . $csrf . '">'
            . '<input type="hidden" name="id" value="' . $mid . '">'
            . '<input type="hidden" name="to" value="' . ($hidden ? 0 : 1) . '">'
            . '<button class="mini" type="submit">' . ($hidden ? '放出' : '撤下') . '</button>'
            . '</form>'
            . '<form method="post" onsubmit="return confirm(\'删除后不可恢复，确定？\')">'
            . '<input type="hidden" name="act" value="msgdel"><input type="hidden" name="_t" value="' . $csrf . '">'
            . '<input type="hidden" name="id" value="' . $mid . '">'
            . '<button class="mini danger" type="submit">删除</button>'
            . '</form>'
            . '</div></div>';
    }
    if ($rows === '') {
        $rows = '<div class="m-item"><p class="sub" style="margin:0">还没有留言。前台地址：<code>/feedback/</code></p></div>';
    }

    $hookBox = $hook !== ''
        ? '<div class="alert ok" style="margin:14px 0 0">通知已开启：新留言会同时推到配置的地址。</div>'
        : '<div class="alert" style="margin:14px 0 0;background:#f8fafc;border:1px solid #eef2f7;color:#64748b">还没配通知地址。去「设置」填一个飞书 / 钉钉 / 企业微信机器人地址，新留言会直接推到你手机。</div>';

    $body = <<<HTML
{$flash}
<div class="card">
  <div class="list-head">
    <h2 class="ct" style="margin:0">留言 <span class="hint">共 {$total} 条 · 未读 {$unread} 条</span></h2>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <a class="btn btn-ghost btn-sm" href="/feedback/" target="_blank" rel="noopener">打开留言板 ↗</a>
      <form method="post" style="margin:0">
        <input type="hidden" name="act" value="msgread"><input type="hidden" name="_t" value="{$csrf}">
        <button class="btn btn-ghost btn-sm" type="submit">全部已读</button>
      </form>
      <form method="post" style="margin:0" onsubmit="return confirm('清空全部留言？不可恢复')">
        <input type="hidden" name="act" value="msgclear"><input type="hidden" name="_t" value="{$csrf}">
        <button class="btn btn-ghost btn-sm" type="submit">清空</button>
      </form>
    </div>
  </div>
  <p class="sub">带链接的帖子会自动撤下待审，确认不是广告再点「放出」。回复会公开显示在留言下方。</p>
  {$hookBox}
  {$rows}
</div>
HTML;
} elseif ($p === 'setting') {
    $sn = h(setting('site_name'));
    $sd = h(setting('site_desc'));
    $hookVal = h(fb_conf('hook'));
    $bt = h(setting('blog_title'));
    $bd = h(setting('blog_desc'));
    $au = h(setting('author'));
    $pp = h(setting('per_page'));

    $hits   = hits_read(20);
    $hTotal = hits_count();
    $htr    = '';
    foreach ($hits as $h) {
        $htr .= '<tr>'
            . '<td class="d">' . h((string)($h['t'] ?? '')) . '</td>'
            . '<td class="sl">' . h((string)($h['ip'] ?? '')) . '</td>'
            . '<td>' . h((string)($h['u'] ?? '')) . '</td>'
            . '<td class="d">' . (int)($h['pl'] ?? 0) . ' 位</td>'
            . '<td class="sl">' . h(mb_substr((string)($h['ua'] ?? ''), 0, 44, 'UTF-8')) . '</td>'
            . '</tr>';
    }
    if ($htr === '') {
        $htr = '<tr><td colspan="5" class="empty">还没有人碰过假后台。安静是好事。</td></tr>';
    }

    $body = <<<HTML
{$flash}
<form method="post" action="/admin/index.php" class="card">
  <input type="hidden" name="act" value="setting">
  <input type="hidden" name="_t" value="{$csrf}">
  <h2 class="ct">站点信息</h2>
  <div class="row2">
    <div><label>站点名</label><input name="site_name" value="{$sn}"></div>
    <div><label>作者</label><input name="author" value="{$au}"></div>
  </div>
  <label>站点描述</label><input name="site_desc" value="{$sd}">
  <div class="row2">
    <div><label>帮助中心标题</label><input name="blog_title" value="{$bt}"></div>
    <div><label>每页条数</label><input name="per_page" value="{$pp}"></div>
  </div>
  <label>帮助中心描述</label>
  <textarea name="blog_desc" rows="2">{$bd}</textarea>
  <div class="actions"><button class="btn btn-primary" type="submit">保存设置</button></div>
</form>

<form method="post" action="/admin/index.php" class="card">
  <input type="hidden" name="act" value="rebuild">
  <input type="hidden" name="_t" value="{$csrf}">
  <h2 class="ct">重建全站静态页</h2>
  <p class="sub">改了模板或发现页面不同步时点一次。会重新生成所有已发布文章、列表页、sitemap 与 llms 索引。</p>
  <div class="actions"><button class="btn btn-primary" type="submit">立即重建</button></div>
</form>

<form method="post" action="/admin/index.php" class="card">
  <input type="hidden" name="act" value="msghook">
  <input type="hidden" name="_t" value="{$csrf}">
  <h2 class="ct">留言通知</h2>
  <p class="sub">填一个机器人 Webhook，有人留言就推到你手机，不用天天开后台看。<br>
  飞书：群设置 → 群机器人 → 添加「自定义机器人」，复制地址；钉钉、企业微信同理。留空就是关掉推送。</p>
  <label>Webhook 地址 <span class="hint">按域名自动识别飞书 / 钉钉 / 企业微信格式</span></label>
  <input type="text" name="msgs_hook" value="{$hookVal}" placeholder="https://open.feishu.cn/open-apis/bot/v2/hook/xxxxxxxx">
  <div class="actions"><button class="btn btn-primary" type="submit">保存通知地址</button></div>
</form>

<div class="card">
  <div class="list-head">
    <h2 class="ct" style="margin:0">蜜罐日志 <span class="hint">共 {$hTotal} 次</span></h2>
    <form method="post" action="/admin/index.php" style="margin:0" onsubmit="return confirm('清空全部记录？')">
      <input type="hidden" name="act" value="hitsclear"><input type="hidden" name="_t" value="{$csrf}">
      <button class="btn btn-ghost btn-sm" type="submit">清空</button>
    </form>
  </div>
  <p class="sub">外面那个 <code>/admin/</code> 是假的，谁在那儿试账号密码都记在这里。密码只存长度和前 8 位哈希，不留明文。</p>
  <div class="tbl-wrap">
  <table class="tbl">
    <thead><tr><th>时间</th><th>IP</th><th>账号</th><th>密码</th><th>UA</th></tr></thead>
    <tbody>{$htr}</tbody>
  </table>
  </div>
</div>

<form method="post" action="/admin/index.php" class="card">
  <input type="hidden" name="act" value="passwd">
  <input type="hidden" name="_t" value="{$csrf}">
  <h2 class="ct">修改密码</h2>
  <div class="row3">
    <div><label>原密码</label><input type="password" name="old" required autocomplete="current-password"></div>
    <div><label>新密码</label><input type="password" name="new" required autocomplete="new-password"></div>
    <div><label>确认新密码</label><input type="password" name="rep" required autocomplete="new-password"></div>
  </div>
  <div class="actions"><button class="btn btn-primary" type="submit">更新密码</button></div>
</form>

<form method="post" action="/admin/index.php" class="card">
  <input type="hidden" name="act" value="logout">
  <div class="actions"><button class="btn btn-ghost" type="submit">退出登录</button></div>
</form>
HTML;
} else {
    $rows = posts_all();
    $tr = '';
    foreach ($rows as $r) {
        $st = $r['status'] === 'published'
            ? '<span class="tag ok">已发布</span>'
            : '<span class="tag">草稿</span>';
        $d = date('Y-m-d H:i', strtotime((string)($r['updated'] ?: $r['created'])));
        $rid = (int)$r['id'];
        $rs  = h((string)$r['slug']);
        $tr .= '<tr>'
            . '<td><a class="tt" href="/admin/index.php?p=edit&id=' . $rid . '">' . h($r['title']) . '</a>'
            . '<div class="sl">/blog/' . $rs . '/</div></td>'
            . '<td>' . h($r['category']) . '</td>'
            . '<td>' . $st . '</td>'
            . '<td class="d">' . $d . '</td>'
            . '<td class="op">'
            . '<a class="mini" href="/admin/index.php?p=edit&id=' . $rid . '">编辑</a>'
            . ($r['status'] === 'published'
                ? '<a class="mini" target="_blank" rel="noopener" href="/blog/' . rawurlencode((string)$r['slug']) . '/">查看</a>'
                : '')
            . '<form method="post" onsubmit="return confirm(\'删除后不可恢复，确定？\')" style="display:inline">'
            . '<input type="hidden" name="act" value="del"><input type="hidden" name="_t" value="' . $csrf . '">'
            . '<input type="hidden" name="id" value="' . $rid . '">'
            . '<button class="mini danger" type="submit">删除</button></form>'
            . '</td></tr>';
    }
    if ($tr === '') {
        $tr = '<tr><td colspan="5" class="empty">还没有文章，点「写新文章」开始。</td></tr>';
    }
    $cnt = count($rows);
    $body = <<<HTML
{$flash}
<div class="card">
  <div class="list-head">
    <h2 class="ct" style="margin:0">全部文章 <span class="hint">{$cnt} 篇</span></h2>
    <div>
      <a class="btn btn-ghost btn-sm" href="/blog/" target="_blank" rel="noopener">打开帮助中心 ↗</a>
      <a class="btn btn-primary btn-sm" href="/admin/index.php?p=new">写新文章</a>
    </div>
  </div>
  <div class="tbl-wrap">
  <table class="tbl">
    <thead><tr><th>标题</th><th>分类</th><th>状态</th><th>更新</th><th>操作</th></tr></thead>
    <tbody>{$tr}</tbody>
  </table>
  </div>
</div>
HTML;
}

$uname = h((string)($_SESSION['uname'] ?? 'admin'));
$ver = CMS_VER;
$unameInitial = h(mb_strtoupper(mb_substr((string)($_SESSION['uname'] ?? 'admin'), 0, 1)));
$pageDescHtml = $pageDesc !== '' ? '<p>' . h($pageDesc) . '</p>' : '';
// v15：数据大屏整幅贴边（深底 + 全宽），其余页面走 1560px 内容区
$bodyCls = ($p === 'screen') ? 'admin page-screen' : 'admin';
echo <<<HTML
<!DOCTYPE html><html lang="zh-CN"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>内容管理 · 在下</title>
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="stylesheet" href="/style.css?v=1217d">
<link rel="stylesheet" href="/admin/assets/admin.css?v=18">
</head><body class="{$bodyCls}">
<input type="checkbox" id="sbToggle" class="sb-toggle-cb" hidden>
<aside class="adm-side">
  <a class="adm-brand" href="/admin/index.php?p=list">
    <img src="/logo.png" alt="在下" width="30" height="30">
    <span class="adm-brand-t"><b>在下</b><i>内容管理</i></span>
  </a>
  <nav class="adm-nav">{$navHtml}</nav>
  <div class="adm-side-foot">
    <a class="adm-side-link" href="/" target="_blank" rel="noopener">打开前台 ↗</a>
    <div class="adm-user"><span class="adm-ava">{$unameInitial}</span><span class="adm-uname">{$uname}</span><span class="v">v{$ver}</span></div>
  </div>
</aside>
<label for="sbToggle" class="sb-mask"></label>
<div class="adm-shell">
  <header class="adm-head">
    <label for="sbToggle" class="adm-burger" aria-label="菜单">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
    </label>
    <div class="adm-head-t">
      <h1>{$pageTitle}</h1>
      {$pageDescHtml}
    </div>
    <div class="adm-tools">
      <button type="button" class="adm-tool adm-mini-btn" id="miniBtn" title="收起侧栏（只留图标）">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 6h6v12H4zM14 6h6M14 12h6M14 18h6"/></svg>
        <span>收起</span>
      </button>
      <a class="adm-tool" href="/admin/index.php?p=screen">数据大屏</a>
      <a class="adm-tool" href="/admin/index.php?p=list">刷新</a>
    </div>
  </header>
  <main class="adm-main">{$body}</main>
</div>
<script>
// 侧栏收起：只留图标，状态记在 localStorage，下次进来还是收起的
(function(){
  var KEY = 'zx_side_mini';
  var body = document.body;
  function apply(mini){
    body.classList.toggle('side-mini', !!mini);
    var b = document.getElementById('miniBtn');
    if (b) {
      b.classList.toggle('on', !!mini);
      b.title = mini ? '展开侧栏' : '收起侧栏（只留图标）';
      var s = b.querySelector('span'); if (s) s.textContent = mini ? '展开' : '收起';
    }
  }
  var saved = false;
  try { saved = localStorage.getItem(KEY) === '1'; } catch (e) {}
  apply(saved);
  var btn = document.getElementById('miniBtn');
  if (btn) btn.addEventListener('click', function(){
    var next = !body.classList.contains('side-mini');
    apply(next);
    try { localStorage.setItem(KEY, next ? '1' : '0'); } catch (e) {}
  });
  // 窄屏走抽屉，收起态在抽屉里没意义，进来时临时取消
  var mq = window.matchMedia('(max-width:1080px)');
  function onMq(){ if (mq.matches) body.classList.remove('side-mini'); else apply(localStorage.getItem(KEY) === '1'); }
  if (mq.addEventListener) mq.addEventListener('change', onMq);
})();
</script>
</body></html>
HTML;
