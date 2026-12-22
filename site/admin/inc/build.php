<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​​​‌​​‌‌‌​‌​‌​‌‌​‌​​‌​‌‌​‌‌​​​‌‌​​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/md.php';

/**
 * 静态页生成器
 * 后台点「发布」时把文章渲染成真静态 HTML，不依赖 rewrite、不依赖 PHP 运行时。
 * 好处：抓取零延迟、无伪静态配置、单篇出错不影响其他页。
 */

const BLOG_DIR = SITE_ROOT . 'blog';

function blog_ensure(): void
{
    if (!is_dir(BLOG_DIR)) {
        @mkdir(BLOG_DIR, 0755, true);
    }
}

/** 文章页与列表页共用的样式补丁（不动主站 style.css，避免影响首页） */
function article_css(): string
{
    return <<<'CSS'
<style>
.art-wrap{max-width:760px;margin:0 auto;padding:0 22px}
.crumb{font-size:13px;color:var(--muted,#6b7280);padding:26px 0 0;letter-spacing:.01em}
.crumb a{color:var(--muted,#6b7280);text-decoration:none}
.crumb a:hover{color:#2563EB}
.crumb span{margin:0 6px;opacity:.5}
.art-head{padding:14px 0 22px;border-bottom:1px solid var(--line,#e5e7eb)}
.art-head h1{font-size:clamp(26px,4.6vw,38px);line-height:1.28;margin:0 0 14px;letter-spacing:-.01em}
.art-meta{display:flex;flex-wrap:wrap;gap:8px 16px;font-size:13px;color:var(--muted,#6b7280)}
.art-meta b{font-weight:600;color:#2563EB;background:rgba(37,99,235,.08);padding:2px 8px;border-radius:6px}
.art-body{padding:30px 0 10px;font-size:16.5px;line-height:1.85;color:var(--fg,#1f2937)}
.art-body h2{font-size:23px;margin:38px 0 14px;line-height:1.4}
.art-body h3{font-size:19px;margin:30px 0 12px;line-height:1.45}
.art-body h4{font-size:17px;margin:24px 0 10px}
.art-body p{margin:0 0 18px}
.art-body ul,.art-body ol{margin:0 0 18px;padding-left:22px}
.art-body li{margin:6px 0}
.art-body a{color:#2563EB;text-decoration:none;border-bottom:1px solid rgba(37,99,235,.28)}
.art-body a:hover{border-bottom-color:#2563EB}
.art-body code{background:rgba(15,23,42,.06);padding:2px 6px;border-radius:5px;font-size:14.5px;font-family:ui-monospace,Consolas,monospace}
.art-body pre{background:#0f172a;color:#e2e8f0;padding:16px 18px;border-radius:12px;overflow:auto;margin:0 0 20px;line-height:1.65}
.art-body pre code{background:none;color:inherit;padding:0;font-size:13.5px}
.art-body blockquote{margin:0 0 20px;padding:12px 18px;border-left:3px solid #2563EB;background:rgba(37,99,235,.05);border-radius:0 10px 10px 0;color:#334155}
.art-body blockquote p:last-child{margin:0}
.art-body hr{border:0;border-top:1px solid var(--line,#e5e7eb);margin:32px 0}
.art-body img{max-width:100%;height:auto;border-radius:12px;margin:8px 0 20px}
.md-table{overflow-x:auto;margin:0 0 22px}
.md-table table{border-collapse:collapse;width:100%;font-size:14.5px}
.md-table th,.md-table td{border:1px solid var(--line,#e5e7eb);padding:9px 12px;text-align:left;vertical-align:top}
.md-table th{background:rgba(15,23,42,.04);font-weight:600;white-space:nowrap}
.art-foot{margin:34px 0 60px;padding:22px 0 0;border-top:1px solid var(--line,#e5e7eb);display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}
.art-foot .tip{font-size:13px;color:var(--muted,#6b7280)}
.list-grid{display:grid;gap:14px;padding:26px 0 60px}
.list-item{display:block;padding:20px 22px;border:1px solid var(--line,#e5e7eb);border-radius:14px;text-decoration:none;color:inherit;transition:border-color .18s,box-shadow .18s,transform .18s}
.list-item:hover{border-color:#2563EB;box-shadow:0 8px 24px rgba(37,99,235,.10);transform:translateY(-1px)}
.list-item h2{font-size:18px;margin:0 0 8px;line-height:1.45}
.list-item p{margin:0;font-size:14px;color:var(--muted,#6b7280);line-height:1.65}
.list-item .d{display:block;margin-top:10px;font-size:12.5px;color:#9ca3af}
.list-cat{font-size:13px;font-weight:600;color:#2563EB;margin:34px 0 0;letter-spacing:.02em}
.page-head{padding:34px 0 8px}
.page-head h1{font-size:clamp(26px,4.4vw,36px);margin:0 0 12px;line-height:1.3}
.page-head p{margin:0;color:var(--muted,#6b7280);font-size:15.5px;line-height:1.7}
.empty{padding:60px 0;text-align:center;color:var(--muted,#6b7280);font-size:14.5px}
@media(max-width:640px){
  .art-body{font-size:16px}
  .art-foot{flex-direction:column;align-items:flex-start}
}
</style>
CSS;
}

function site_nav(string $active = ''): string
{
    $items = [
        '/'         => '首页',
        '/#features' => '功能',
        '/blog/'    => '文章',
        '/#download' => '下载',
    ];
    $html = '';
    foreach ($items as $href => $label) {
        $cls = $active === $href ? ' class="on"' : '';
        $html .= '<a href="' . $href . '"' . $cls . '>' . $label . '</a>';
    }
    return $html;
}

function tpl_head(array $o): string
{
    $title = $o['title'] ?? setting('site_name');
    $desc  = $o['desc'] ?? setting('site_desc');
    $url   = $o['url'] ?? SITE_URL . '/';
    $robots = $o['robots'] ?? 'index,follow,max-image-preview:large,max-snippet:-1';
    $json  = $o['json'] ?? [];
    $ld = '';
    foreach ($json as $block) {
        $ld .= '<script type="application/ld+json">' . "\n"
             . json_encode($block, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
             . "\n" . '</script>' . "\n";
    }
    $t = h($title);
    $d = h($desc);
    $u = h($url);
    return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$t}</title>
<meta name="description" content="{$d}">
<meta name="author" content="Holin">
<meta name="robots" content="{$robots}">
<meta name="theme-color" content="#2563EB">
<link rel="canonical" href="{$u}">
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" href="/logo.png" type="image/png">
<link rel="apple-touch-icon" href="/apple-touch-icon.png" sizes="180x180">
<link rel="stylesheet" href="/style.css?v=1221f">
<meta property="og:site_name" content="在下 Zaixia">
<meta property="og:title" content="{$t}">
<meta property="og:description" content="{$d}">
<meta property="og:type" content="{$o['ogtype']}">
<meta property="og:url" content="{$u}">
<meta property="og:image" content="https://www.zaixia.org/main.jpg">
<meta property="og:image:width" content="1000">
<meta property="og:image:height" content="560">
<meta property="og:locale" content="zh_CN">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{$t}">
<meta name="twitter:description" content="{$d}">
<meta name="twitter:image" content="https://www.zaixia.org/main.jpg">
{$ld}{$o['css']}
</head>
<body>
<header id="top">
  <div class="wrap nav">
    <a class="brand" href="/">
      <img src="/logo.png" alt="在下" width="128" height="128">
      <span>在下</span>
    </a>
    <nav>{$o['nav']}</nav>
    <a class="nav-gh" href="https://github.com/zaixiaorg/zaixia" target="_blank" rel="noopener"><svg width="18" height="18" class="gh-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 .5C5.73.5.5 5.73.5 12c0 5.08 3.29 9.39 7.86 10.91.58.11.79-.25.79-.56 0-.28-.01-1.02-.02-2-3.2.7-3.88-1.54-3.88-1.54-.53-1.34-1.29-1.7-1.29-1.7-1.05-.72.08-.71.08-.71 1.16.08 1.77 1.19 1.77 1.19 1.03 1.77 2.7 1.26 3.36.96.1-.75.4-1.26.73-1.55-2.55-.29-5.23-1.28-5.23-5.69 0-1.26.45-2.29 1.19-3.1-.12-.29-.52-1.46.11-3.05 0 0 .97-.31 3.18 1.18a11 11 0 0 1 5.8 0c2.2-1.49 3.17-1.18 3.17-1.18.63 1.59.23 2.76.11 3.05.74.81 1.19 1.84 1.19 3.1 0 4.42-2.69 5.39-5.25 5.68.41.36.78 1.06.78 2.14 0 1.55-.01 2.8-.01 3.18 0 .31.21.68.8.56A11.5 11.5 0 0 0 23.5 12C23.5 5.73 18.27.5 12 .5z"/></svg>开源</a>
    <a class="btn btn-primary btn-sm" href="/#download">下载</a>
  </div>
</header>
HTML;
}

function tpl_foot(): string
{
    $y = date('Y');
    return <<<HTML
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
      <a href="/">首页</a>
      <a href="/blog/">文章</a>
      <a href="/#download">下载</a>
      <a href="/#faq">技术问答</a>
      <a href="https://github.com/zaixiaorg/zaixia" target="_blank" rel="noopener" class="foot-gh"><svg width="18" height="18" class="gh-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 .5C5.73.5.5 5.73.5 12c0 5.08 3.29 9.39 7.86 10.91.58.11.79-.25.79-.56 0-.28-.01-1.02-.02-2-3.2.7-3.88-1.54-3.88-1.54-.53-1.34-1.29-1.7-1.29-1.7-1.05-.72.08-.71.08-.71 1.16.08 1.77 1.19 1.77 1.19 1.03 1.77 2.7 1.26 3.36.96.1-.75.4-1.26.73-1.55-2.55-.29-5.23-1.28-5.23-5.69 0-1.26.45-2.29 1.19-3.1-.12-.29-.52-1.46.11-3.05 0 0 .97-.31 3.18 1.18a11 11 0 0 1 5.8 0c2.2-1.49 3.17-1.18 3.17-1.18.63 1.59.23 2.76.11 3.05.74.81 1.19 1.84 1.19 3.1 0 4.42-2.69 5.39-5.25 5.68.41.36.78 1.06.78 2.14 0 1.55-.01 2.8-.01 3.18 0 .31.21.68.8.56A11.5 11.5 0 0 0 23.5 12C23.5 5.73 18.27.5 12 .5z"/></svg>GitHub</a>
      <span class="foot-sep">·</span>
      <span>作者 Holin</span>
      <span>© {$y} 在下</span>
    </div>
  </div>
</footer>
</body>
</html>
HTML;
}

/** 生成单篇文章静态页 */
function build_article(array $p): bool
{
    blog_ensure();
    $dir = BLOG_DIR . '/' . $p['slug'];
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $url   = post_url($p);
    $pub   = $p['published'] ?: ($p['created'] ?: now());
    $mod   = $p['updated'] ?: $pub;
    $ex    = excerpt_of($p, 130);
    $title = $p['seo_title'] !== '' ? $p['seo_title'] : ($p['title'] . ' · ' . setting('blog_title') . ' · 在下 Zaixia');
    $desc  = $p['seo_desc'] !== '' ? $p['seo_desc'] : $ex;

    $ld = [[
        '@context'         => 'https://schema.org',
        '@type'            => 'Article',
        'headline'         => $p['title'],
        'description'      => $desc,
        'inLanguage'       => 'zh-CN',
        'datePublished'    => str_replace(' ', 'T', $pub) . '+08:00',
        'dateModified'     => str_replace(' ', 'T', $mod) . '+08:00',
        'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $url],
        'author'           => ['@id' => SITE_URL . '/#author'],
        'publisher'        => ['@id' => SITE_URL . '/#publisher'],
        'image'            => SITE_URL . '/main.jpg',
        'articleSection'   => $p['category'],
    ], [
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => '首页', 'item' => SITE_URL . '/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => setting('blog_title'), 'item' => SITE_URL . '/blog/'],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $p['title'], 'item' => $url],
        ],
    ]];

    $head = tpl_head([
        'title'  => $title,
        'desc'   => $desc,
        'url'    => $url,
        'ogtype' => 'article',
        'nav'    => site_nav(),
        'css'    => article_css(),
        'json'   => $ld,
    ]);

    $body = md_render((string)$p['content']);
    $cat  = h($p['category']);
    $h1   = h($p['title']);
    $pd   = date('Y-m-d', strtotime($pub));
    $md   = date('Y-m-d', strtotime($mod));
    $home = SITE_URL . '/';

    $html = $head . <<<HTML
<main class="art-wrap">
  <div class="crumb"><a href="/">首页</a><span>/</span><a href="/blog/">文章</a></div>
  <div class="art-head">
    <h1>{$h1}</h1>
    <div class="art-meta">
      <b>{$cat}</b>
      <span>发布 <time datetime="{$pd}">{$pd}</time></span>
      <span>更新 <time datetime="{$md}">{$md}</time></span>
      <span>作者 Holin</span>
    </div>
  </div>
  <article class="art-body">
{$body}
  </article>
  <div class="art-foot">
    <span class="tip">内容与 <a href="/llms-full.txt">llms-full.txt</a> 同步，随版本更新。</span>
    <a class="btn btn-primary btn-sm" href="/#download">下载在下</a>
  </div>
</main>
HTML;

    return file_put_contents($dir . '/index.html', $html . "\n" . tpl_foot(), LOCK_EX) !== false;
}

/** 生成 /blog/ 列表页，按分类分组 */
function build_index(): bool
{
    blog_ensure();
    $posts = posts_all('published');
    $groups = [];
    foreach ($posts as $p) {
        $groups[$p['category'] ?: '未分类'][] = $p;
    }
    $title = setting('blog_title') . ' · 在下 Zaixia';
    $desc  = setting('blog_desc');
    $url   = SITE_URL . '/blog/';

    $ld = [[
        '@context'        => 'https://schema.org',
        '@type'           => 'CollectionPage',
        'name'            => setting('blog_title'),
        'description'     => $desc,
        'url'             => $url,
        'inLanguage'      => 'zh-CN',
        'isPartOf'        => ['@id' => SITE_URL . '/#website'],
        'publisher'       => ['@id' => SITE_URL . '/#publisher'],
        'mainEntity'      => [
            '@type'           => 'ItemList',
            'numberOfItems'   => count($posts),
            'itemListElement' => array_map(
                fn($p, $i) => [
                    '@type'    => 'ListItem',
                    'position' => $i + 1,
                    'url'      => post_url($p),
                    'name'     => $p['title'],
                ],
                $posts,
                array_keys($posts)
            ),
        ],
    ]];

    $head = tpl_head([
        'title'  => $title,
        'desc'   => $desc,
        'url'    => $url,
        'ogtype' => 'website',
        'nav'    => site_nav('/blog/'),
        'css'    => article_css(),
        'json'   => $ld,
    ]);

    $cards = '';
    foreach ($groups as $cat => $list) {
        $cards .= '<div class="list-cat">' . h($cat) . ' · ' . count($list) . ' 篇</div>';
        $cards .= '<div class="list-grid">';
        foreach ($list as $p) {
            $u  = '/blog/' . rawurlencode($p['slug']) . '/';
            $d  = date('Y-m-d', strtotime($p['published'] ?: $p['created']));
            $cards .= '<a class="list-item" href="' . h($u) . '">'
                    . '<h2>' . h($p['title']) . '</h2>'
                    . '<p>' . h(excerpt_of($p, 96)) . '</p>'
                    . '<span class="d">更新 ' . $d . '</span>'
                    . '</a>';
        }
        $cards .= '</div>';
    }
    if ($cards === '') {
        $cards = '<div class="empty">暂无已发布内容。</div>';
    }
    $bt = h(setting('blog_title'));
    $bd = h($desc);

    $html = $head . <<<HTML
<main class="art-wrap">
  <div class="page-head">
    <h1>{$bt}</h1>
    <p>{$bd}</p>
  </div>
{$cards}
</main>
HTML;
    return file_put_contents(BLOG_DIR . '/index.html', $html . "\n" . tpl_foot(), LOCK_EX) !== false;
}

/** 重建 sitemap.xml：首页 + 帮助中心 + 所有已发布文章，保留原图片扩展 */
function build_sitemap(): bool
{
    $posts = posts_all('published');
    $today = date('Y-m-d');
    $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
       . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n"
       . '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
    $imgs = [
        ['main.jpg', '在下 Zaixia 主界面：BT 与 ED2K 任务同时下载'],
        ['float.png', '在下 桌面悬浮胶囊 196×54'],
        ['list.jpg', '在下 网盘分享链接文件树'],
    ];
    $x .= "  <url>\n    <loc>" . SITE_URL . "/</loc>\n    <lastmod>{$today}</lastmod>\n"
        . "    <changefreq>weekly</changefreq>\n    <priority>1.0</priority>\n";
    foreach ($imgs as [$f, $t]) {
        $x .= "    <image:image>\n      <image:loc>" . SITE_URL . '/' . $f . "</image:loc>\n"
            . '      <image:title>' . h($t) . "</image:title>\n    </image:image>\n";
    }
    $x .= "  </url>\n";
    $x .= "  <url>\n    <loc>" . SITE_URL . "/changelog/</loc>\n    <lastmod>{$today}</lastmod>\n"
        . "    <changefreq>monthly</changefreq>\n    <priority>0.6</priority>\n  </url>\n";

    if ($posts) {
        $x .= "  <url>\n    <loc>" . SITE_URL . "/blog/</loc>\n    <lastmod>{$today}</lastmod>\n"
            . "    <changefreq>weekly</changefreq>\n    <priority>0.8</priority>\n  </url>\n";
        foreach ($posts as $p) {
            $mod = date('Y-m-d', strtotime($p['updated'] ?: ($p['published'] ?: now())));
            $x .= "  <url>\n    <loc>" . h(post_url($p)) . "</loc>\n    <lastmod>{$mod}</lastmod>\n"
                . "    <changefreq>monthly</changefreq>\n    <priority>0.7</priority>\n  </url>\n";
        }
    }

    $x .= "  <url>\n    <loc>" . SITE_URL . "/feedback/</loc>\n    <lastmod>{$today}</lastmod>\n"
        . "    <changefreq>daily</changefreq>\n    <priority>0.5</priority>\n  </url>\n";
    $x .= "</urlset>\n";
    return file_put_contents(SITE_ROOT . 'sitemap.xml', $x, LOCK_EX) !== false;
}

/** 把文章索引写进 llms-full.txt，用标记包裹以便幂等替换 */
function build_llms_index(): bool
{
    $f = SITE_ROOT . 'llms-full.txt';
    if (!is_file($f)) {
        return false;
    }
    $txt = (string)file_get_contents($f);
    $posts = posts_all('published');

    $block = "<!-- articles:start -->\n## 文章索引\n\n";
    if ($posts) {
        foreach ($posts as $p) {
            $d = date('Y-m-d', strtotime($p['published'] ?: $p['created']));
            $block .= '- [' . $p['title'] . '](' . post_url($p) . ') · ' . $d . "\n";
        }
    } else {
        $block .= "- 暂无\n";
    }
    $block .= "<!-- articles:end -->\n";

    if (preg_match('/<!-- articles:start -->[\s\S]*?<!-- articles:end -->\n?/', $txt)) {
        $txt = preg_replace('/<!-- articles:start -->[\s\S]*?<!-- articles:end -->\n?/', $block, $txt, 1) ?? $txt;
    } else {
        $txt = rtrim($txt) . "\n\n" . $block;
    }
    return file_put_contents($f, $txt, LOCK_EX) !== false;
}

/** 全量重建：所有文章 + 列表页 + sitemap + llms 索引 */
function rebuild_all(): array
{
    $ok = 0;
    $fail = [];
    foreach (posts_all('published') as $p) {
        if (build_article($p)) {
            $ok++;
        } else {
            $fail[] = $p['slug'];
        }
    }
    build_index();
    build_sitemap();
    build_llms_index();
    return ['ok' => $ok, 'fail' => $fail];
}

/** 单篇发布/更新 */
function publish_one(int $id): bool
{
    $p = post_get($id);
    if (!$p || $p['status'] !== 'published') {
        return false;
    }
    $r = build_article($p);
    build_index();
    build_sitemap();
    build_llms_index();
    return $r;
}

/** 撤稿：删掉对应静态目录 */
function unpublish_one(int $id): void
{
    $p = post_get($id);
    if (!$p) {
        return;
    }
    $dir = BLOG_DIR . '/' . $p['slug'];
    if (is_dir($dir)) {
        @unlink($dir . '/index.html');
        @rmdir($dir);
    }
    build_index();
    build_sitemap();
    build_llms_index();
}
