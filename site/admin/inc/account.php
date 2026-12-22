<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​​‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​‌​‌​‌‌​‌‌‌​​‌‌‌​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
/**
 * 后台 · 账号安全
 * Holin 2026-12
 *
 * 之前改密码只有一条路：手改 inc/data/store.php 里的口令哈希，非程序员没法操作。
 * 这里给一个表单，走 user_set_pass() 同一条写入路径，不另开分支。
 * 顺带把「初始口令还在用」这件事显出来——多数后台被撞库都是因为装完没改默认口令。
 */

declare(strict_types=1);

function account_page(): string
{
    $csrf = csrf_token();
    $uid  = (int)($_SESSION['uid'] ?? 0);
    $me   = user_by_id($uid);
    if (!$me) {
        return '<div class="card"><div class="alert err">登录状态异常，请退出后重新登录。</div></div>';
    }

    $ok  = (string)($_GET['ok'] ?? '');
    $err = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['act'] ?? '') === 'pass') {
        $old = (string)($_POST['old'] ?? '');
        $new = (string)($_POST['new'] ?? '');
        $rep = (string)($_POST['rep'] ?? '');

        if (!password_verify($old, (string)$me['pass'])) {
            $err = '当前密码不对';
        } elseif (mb_strlen($new, 'UTF-8') < 10) {
            $err = '新密码至少 10 位，建议字母加数字';
        } elseif (preg_match('/^[a-zA-Z]+$|^\d+$/', $new) === 1) {
            $err = '新密码不能是纯字母或纯数字';
        } elseif ($new !== $rep) {
            $err = '两次输入的新密码不一致';
        } elseif ($old === $new) {
            $err = '新密码和当前密码一样，等于没改';
        } else {
            user_set_pass($uid, $new);
            // 改过密码后初始口令文件失去意义，留着只是多一个泄露面
            init_pass_drop();
            redirect('/admin/index.php?p=account&ok=' . rawurlencode('密码已更新，下次登录请用新密码'));
        }
    }

    $flash = '';
    if ($ok !== '') {
        $flash .= '<div class="alert ok">' . h($ok) . '</div>';
    }
    if ($err !== '') {
        $flash .= '<div class="alert err">' . h($err) . '</div>';
    }

    $last  = (string)($me['last'] ?? '');
    $initOn = is_file(INIT_PASS);
    $warn  = $initOn
        ? '<div class="alert err" style="margin:0 0 14px">当前用的还是首次安装时生成的初始口令。'
          . '这串口令在服务器文件 <code>inc/data/init_pass.php</code> 里存着明文，'
          . '只要有人拿到服务器文件就能进后台。建议现在就在下面改掉，改完这个文件会被自动删除。</div>'
        : '';

    return $flash . '
<div class="card">
  <div class="list-head">
    <h2 class="ct" style="margin:0">账号安全</h2>
    <span class="hint">内容管理 v' . CMS_VER . '</span>
  </div>
  <table class="tbl lp-tbl" style="margin-top:6px">
    <tbody>
      <tr><td style="width:120px;color:#94a3b8">登录账号</td><td><b>' . h((string)$me['user']) . '</b></td></tr>
      <tr><td style="color:#94a3b8">上次登录</td><td>' . ($last !== '' ? h($last) : '—') . '</td></tr>
      <tr><td style="color:#94a3b8">登录保护</td><td>同一 IP 连续 5 次失败锁 10 分钟</td></tr>
    </tbody>
  </table>
</div>

<div class="card">
  <h2 class="ct" style="margin:0 0 6px">修改密码</h2>
  <p class="hint" style="margin:0 0 16px">至少 10 位，字母数字都要有。改完立即生效，旧密码作废。</p>
  ' . $warn . '
  <form method="post" action="/admin/index.php?p=account" class="acc-form">
    <input type="hidden" name="act" value="pass">
    <input type="hidden" name="_t" value="' . $csrf . '">
    <label>当前密码
      <input name="old" type="password" autocomplete="current-password" required>
    </label>
    <label>新密码
      <input name="new" type="password" autocomplete="new-password" minlength="10" required>
    </label>
    <label>再输一次新密码
      <input name="rep" type="password" autocomplete="new-password" minlength="10" required>
    </label>
    <button class="btn btn-primary" type="submit">保存新密码</button>
  </form>
</div>';
}
