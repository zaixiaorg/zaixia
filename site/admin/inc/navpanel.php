<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​‌‌‌​​‌‌​​​​‌​‌‌‌​‌‌​​‌‌‌​​​​​‌‌​​​​‌​‌‌​‌‌‌​​‌‌​​‌​‌​‌‌​‌‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
/**
 * 在下 Zaixia · 检索资源库（后台管理页）
 * 作者：Holin
 *
 * 这里管的是「目录」：从公开导航站整理来的站点清单，客户端拿去当资源库。
 * 不做内容代理，不做盗链，点开是用户自己的浏览器。
 */

require_once dirname(dirname(__DIR__)) . '/api/nav_store.php';

function nav_tag_name(string $t): string
{
    return [
        'magnet' => '磁力', 'pan' => '网盘', 'video' => '影视', 'read' => '阅读',
        'music' => '音乐', 'tool' => '工具', 'other' => '其他',
    ][$t] ?? $t;
}

function nav_alive_badge(int $a, int $code): string
{
    if ($a === 1) return '<span class="tag ok">活</span>';
    if ($a === 0) return '<span class="tag err">' . ($code > 0 ? 'HTTP ' . $code : '连不上') . '</span>';
    return '<span class="tag">未测</span>';
}

function navpanel_actions(PDO $pdo): string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return '';
    $act = (string)($_POST['act'] ?? '');
    if ($act === '') return '';
    csrf_check();

    if ($act === 'sync') {
        [$add, $upd, $total] = navSync($pdo);
        if ($add < 0) {
            return '抓取失败：服务器连不上 btmayi.cc，可以在本地抓好 JSON 再上传';
        }
        navFlushCache();
        return "采集完成：新增 {$add}，更新 {$upd}，库内共 {$total} 条";
    }
    if ($act === 'check') {
        [$ok, $bad] = navCheck($pdo, 60);
        navFlushCache();
        return "探活完成：活 {$ok}，死 {$bad}（每点一次测 60 个，按上次检测时间轮转）";
    }
    if ($act === 'del') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('DELETE FROM nav WHERE id = ?')->execute([$id]);
        navFlushCache();
        return '已删除该站点';
    }
    if ($act === 'save') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE nav SET name=?, cat=?, tag=?, des=?, url=? WHERE id=?')->execute([
            mb_substr(trim((string)($_POST['name'] ?? '')), 0, 40),
            mb_substr(trim((string)($_POST['cat'] ?? '')), 0, 20),
            preg_replace('/[^a-z]/', '', (string)($_POST['tag'] ?? 'other')),
            mb_substr(trim((string)($_POST['des'] ?? '')), 0, 240),
            mb_substr(trim((string)($_POST['url'] ?? '')), 0, 200),
            $id,
        ]);
        navFlushCache();
        return '已保存';
    }
    if ($act === 'import') {
        $raw = (string)($_POST['json'] ?? '');
        $arr = json_decode($raw, true);
        if (!is_array($arr)) return 'JSON 解析失败，需要 [{name,url,des,cat,tag}] 数组';
        [$add, $upd, $total] = navImport($pdo, $arr);
        navFlushCache();
        return "导入完成：新增 {$add}，更新 {$upd}，库内共 {$total} 条";
    }
    if ($act === 'clear') {
        $pdo->exec('DELETE FROM nav');
        navFlushCache();
        return '库已清空';
    }
    return '';
}

function navFlushCache(): void
{
    foreach (glob(dirname(dirname(__DIR__)) . '/api/cache/nav_*.json') ?: [] as $f) {
        @unlink($f);
    }
}

function navpanel_page(string $csrf): string
{
    $pdo = navOpen();
    if (!$pdo) {
        return '<div class="card"><div class="alert err">nav 库打不开：/tmp/zaixia-data 不可写</div></div>';
    }
    $msg = navpanel_actions($pdo);
    $flash = $msg !== '' ? '<div class="alert ' . (strpos($msg, '失败') !== false ? 'err' : 'ok') . '">' . h($msg) . '</div>' : '';

    $total = (int)$pdo->query('SELECT COUNT(*) FROM nav')->fetchColumn();
    $alive = (int)$pdo->query('SELECT COUNT(*) FROM nav WHERE alive = 1')->fetchColumn();
    $dead = (int)$pdo->query('SELECT COUNT(*) FROM nav WHERE alive = 0')->fetchColumn();
    $untested = $total - $alive - $dead;
    $byTag = $pdo->query('SELECT tag, COUNT(*) n FROM nav GROUP BY tag ORDER BY n DESC')->fetchAll() ?: [];
    $byCat = $pdo->query('SELECT cat, COUNT(*) n FROM nav GROUP BY cat ORDER BY n DESC')->fetchAll() ?: [];

    $tag = preg_replace('/[^a-z]/', '', (string)($_GET['tag'] ?? ''));
    $cat = trim((string)($_GET['cat'] ?? ''));
    $kw = trim((string)($_GET['q'] ?? ''));

    $where = '1=1';
    $args = [];
    if ($tag !== '') { $where .= ' AND tag = ?'; $args[] = $tag; }
    if ($cat !== '') { $where .= ' AND cat = ?'; $args[] = $cat; }
    if ($kw !== '') {
        $where .= ' AND (name LIKE ? OR des LIKE ? OR url LIKE ?)';
        $like = '%' . $kw . '%';
        $args = array_merge($args, [$like, $like, $like]);
    }
    $st = $pdo->prepare('SELECT * FROM nav WHERE ' . $where . ' ORDER BY alive DESC, sort ASC, id ASC LIMIT 400');
    $st->execute($args);
    $rows = $st->fetchAll() ?: [];
    $editId = (int)($_GET['id'] ?? 0);
    $edit = null;
    if ($editId > 0) {
        $s2 = $pdo->prepare('SELECT * FROM nav WHERE id = ?');
        $s2->execute([$editId]);
        $edit = $s2->fetch() ?: null;
    }

    $h = $flash;

    // 概览
    $h .= '<div class="card"><h2 class="ct">检索资源库</h2>'
        . '<p class="sub" style="margin:-6px 0 14px">客户端「找资源 → 资源库」页签的内容源。这里维护，客户端只读。</p>'
        . '<div style="display:flex;gap:18px;flex-wrap:wrap;align-items:flex-end">'
        . '<div><div style="font-size:26px;font-weight:700">' . $total . '</div><div class="sub" style="margin:0">库内站点</div></div>'
        . '<div><div style="font-size:26px;font-weight:700;color:#15803D">' . $alive . '</div><div class="sub" style="margin:0">探活通过</div></div>'
        . '<div><div style="font-size:26px;font-weight:700;color:#B91C1C">' . $dead . '</div><div class="sub" style="margin:0">探活失败</div></div>'
        . '<div><div style="font-size:26px;font-weight:700;color:#66768A">' . $untested . '</div><div class="sub" style="margin:0">未测</div></div>'
        . '<div style="flex:1"></div>'
        . '<form method="post" style="display:inline"><input type="hidden" name="_t" value="' . h($csrf) . '">'
        . '<button class="btn btn-primary btn-sm" name="act" value="sync">从 btmayi 重新采集</button></form>'
        . '<form method="post" style="display:inline"><input type="hidden" name="_t" value="' . h($csrf) . '">'
        . '<button class="btn btn-ghost btn-sm" name="act" value="check">探活 60 个</button></form>'
        . '</div>'
        . '<p class="sub" style="margin:10px 0 0">采集来源是公开导航站 btmayi.cc 的目录，只存名称/地址/描述/分类，不代理页面内容。'
        . '客户端只拿探活通过的站点，死链自动隐藏；等不到探活结果时也照常显示。</p></div>';

    // 分类与标签
    $h .= '<div class="card"><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">'
        . '<span class="sub" style="margin:0">分类</span>'
        . '<a class="btn btn-ghost btn-sm' . ($cat === '' ? ' on' : '') . '" href="/admin/index.php?p=nav">全部</a>';
    foreach ($byCat as $c) {
        $h .= '<a class="btn btn-ghost btn-sm' . ($cat === $c['cat'] ? ' on' : '') . '" href="/admin/index.php?p=nav&cat='
            . rawurlencode((string)$c['cat']) . '">' . h($c['cat']) . ' <b>' . (int)$c['n'] . '</b></a>';
    }
    $h .= '</div><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:10px">'
        . '<span class="sub" style="margin:0">类型</span>'
        . '<a class="btn btn-ghost btn-sm' . ($tag === '' ? ' on' : '') . '" href="/admin/index.php?p=nav">全部</a>';
    foreach ($byTag as $t) {
        $h .= '<a class="btn btn-ghost btn-sm' . ($tag === $t['tag'] ? ' on' : '') . '" href="/admin/index.php?p=nav&tag='
            . rawurlencode((string)$t['tag']) . '">' . h(nav_tag_name((string)$t['tag'])) . ' <b>' . (int)$t['n'] . '</b></a>';
    }
    $h .= '<form method="get" action="/admin/index.php" style="margin-left:auto;display:flex;gap:6px">'
        . '<input type="hidden" name="p" value="nav"><input name="q" value="' . h($kw) . '" placeholder="搜名称/描述/域名" style="width:180px">'
        . '<button class="btn btn-ghost btn-sm">搜索</button></form></div></div>';

    // 编辑
    if ($edit) {
        $h .= '<div class="card"><h2 class="ct">编辑站点 #' . (int)$edit['id'] . '</h2>'
            . '<form method="post" class="form-grid"><input type="hidden" name="_t" value="' . h($csrf) . '">'
            . '<input type="hidden" name="act" value="save"><input type="hidden" name="id" value="' . (int)$edit['id'] . '">'
            . '<label>名称<input name="name" value="' . h($edit['name']) . '" required></label>'
            . '<label>分类<input name="cat" value="' . h($edit['cat']) . '"></label>'
            . '<label>类型<select name="tag">';
        foreach (['magnet', 'pan', 'video', 'read', 'music', 'tool', 'other'] as $t) {
            $h .= '<option value="' . $t . '"' . ($edit['tag'] === $t ? ' selected' : '') . '>' . nav_tag_name($t) . '</option>';
        }
        $h .= '</select></label>'
            . '<label>地址<input name="url" value="' . h($edit['url']) . '" required></label>'
            . '<label style="grid-column:1/-1">描述<textarea name="des" rows="2">' . h($edit['des']) . '</textarea></label>'
            . '<div style="grid-column:1/-1"><button class="btn btn-primary btn-sm">保存</button> '
            . '<a class="btn btn-ghost btn-sm" href="/admin/index.php?p=nav">取消</a></div></form></div>';
    }

    // 导入
    $h .= '<div class="card"><h2 class="ct">批量导入 JSON</h2>'
        . '<p class="sub">格式：[{"name":"站点","url":"https://x.com","des":"说明","cat":"分类","tag":"magnet"}]，按 url 去重。</p>'
        . '<form method="post"><input type="hidden" name="_t" value="' . h($csrf) . '"><input type="hidden" name="act" value="import">'
        . '<textarea name="json" rows="4" placeholder="粘贴 JSON 数组" style="width:100%;font-family:ui-monospace,Consolas,monospace;font-size:12px"></textarea>'
        . '<div style="margin-top:8px"><button class="btn btn-primary btn-sm">导入</button></div></form></div>';

    // 列表
    $h .= '<div class="card"><h2 class="ct">站点列表</h2><p class="sub">当前筛选 ' . count($rows) . ' 条；探活失败的客户端看不到，但这里保留可复查。</p>'
        . '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>站点</th><th>分类</th><th>类型</th><th>状态</th>'
        . '<th>延迟</th><th>检测</th><th>操作</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr>'
            . '<td><div style="font-weight:600">' . h($r['name']) . '</div>'
            . '<div class="sub" style="margin:0;word-break:break-all"><a href="' . h($r['url']) . '" target="_blank" rel="noopener nofollow">'
            . h($r['url']) . '</a></div>'
            . '<div class="sub" style="margin:0">' . h(mb_substr((string)$r['des'], 0, 60)) . '</div></td>'
            . '<td>' . h($r['cat']) . '</td>'
            . '<td>' . h(nav_tag_name((string)$r['tag'])) . '</td>'
            . '<td>' . nav_alive_badge((int)$r['alive'], (int)$r['code']) . '</td>'
            . '<td>' . ((int)$r['ms'] > 0 ? (int)$r['ms'] . ' ms' : '—') . '</td>'
            . '<td class="d">' . ((int)$r['check_ts'] > 0 ? date('m-d H:i', (int)$r['check_ts']) : '—') . '</td>'
            . '<td><a class="mini" href="/admin/index.php?p=nav&id=' . (int)$r['id'] . '">编辑</a>'
            . '<form method="post" style="display:inline" onsubmit="return confirm(\'删除这个站点？\')">'
            . '<input type="hidden" name="_t" value="' . h($csrf) . '"><input type="hidden" name="act" value="del">'
            . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
            . '<button class="mini danger">删除</button></form></td>'
            . '</tr>';
    }
    if (!$rows) {
        $h .= '<tr><td colspan="7" class="d">没有数据。点上面的「从 btmayi 重新采集」，或用下面的 JSON 导入。</td></tr>';
    }
    $h .= '</tbody></table></div></div>';

    // 危险区
    $h .= '<div class="card"><h2 class="ct">清空</h2><p class="sub">清掉整张 nav 表，客户端资源库会变空。一般只在换数据源时用。</p>'
        . '<form method="post" onsubmit="return confirm(\'确定清空整个资源库？\')">'
        . '<input type="hidden" name="_t" value="' . h($csrf) . '"><input type="hidden" name="act" value="clear">'
        . '<button class="btn btn-ghost btn-sm">清空资源库</button></form></div>';

    return $h;
}
