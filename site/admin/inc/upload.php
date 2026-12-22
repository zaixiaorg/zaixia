<?php
// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​​‌‌​‌‌​‌​​‌​‌‌‌​‌​​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​​‌‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌‌​​​​​‌‌​‌‌​​​‌‌​‌‌‌‌​‌‌​​​​‌​‌‌​​‌​​​​‌​‌‌‌​​‌‌‌​​​​​‌‌​‌​​​​‌‌‌​​​​‍
declare(strict_types=1);
require_once __DIR__ . '/boot.php';

/**
 * 图片上传
 *
 * 服务器没有 fileinfo 扩展，所以不能靠 mime_content_type 判类型。
 * 改用 GD 的 getimagesize 读文件头：把 shell.php 改名成 shell.jpg 传上来，
 * getimagesize 直接返回 false，写不进磁盘。这一层比后缀白名单可靠得多。
 * 白名单再叠一层，是为了连「合法图片 + 双后缀」这种畸形文件名都不给它落地机会。
 */

const UPLOAD_MAX = 5 * 1024 * 1024;   // 5 MB
const UPLOAD_URL_PREFIX = '/uploads';

function upload_base(): string
{
    return SITE_ROOT . 'uploads';
}

/** 按月分目录，顺手放一个空 index.html 挡目录列表 */
function upload_dir(): string
{
    $root = upload_base();
    if (!is_dir($root)) {
        @mkdir($root, 0755, true);
    }
    if (!is_file($root . '/index.html')) {
        @file_put_contents($root . '/index.html', '');
    }
    $d = $root . '/' . date('Ym');
    if (!is_dir($d)) {
        @mkdir($d, 0755, true);
    }
    return $d;
}

/**
 * @param array $f 单条 $_FILES 项
 * @return array{ok:bool,url?:string,w?:int,h?:int,msg?:string}
 */
function upload_save(array $f): array
{
    if (!isset($f['error']) || is_array($f['error'])) {
        return ['ok' => false, 'msg' => '没有收到文件'];
    }
    $err = (int)$f['error'];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'msg' => '文件超过服务器上限'];
    }
    if ($err === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'msg' => '没有选择文件'];
    }
    if ($err !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'msg' => '上传失败，错误码 ' . $err];
    }
    if (!is_uploaded_file((string)$f['tmp_name'])) {
        return ['ok' => false, 'msg' => '非法的上传请求'];
    }
    if ((int)$f['size'] > UPLOAD_MAX) {
        return ['ok' => false, 'msg' => '图片不能超过 5 MB，发之前先压一下'];
    }

    $info = @getimagesize((string)$f['tmp_name']);
    if ($info === false) {
        return ['ok' => false, 'msg' => '这不是有效的图片文件'];
    }

    $map = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];
    $type = (int)$info[2];
    if (!isset($map[$type])) {
        return ['ok' => false, 'msg' => '只支持 JPG / PNG / GIF / WebP'];
    }

    $ext  = $map[$type];
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dir  = upload_dir();
    $dst  = $dir . '/' . $name;

    if (!@move_uploaded_file((string)$f['tmp_name'], $dst)) {
        return ['ok' => false, 'msg' => '写入失败，检查 uploads 目录权限'];
    }
    @chmod($dst, 0644);

    return [
        'ok'  => true,
        'url' => UPLOAD_URL_PREFIX . '/' . date('Ym') . '/' . $name,
        'w'   => (int)$info[0],
        'h'   => (int)$info[1],
    ];
}

/** 列出已上传图片，最新的在前（后台侧栏用） */
function upload_recent(int $limit = 24): array
{
    $root = upload_base();
    if (!is_dir($root)) {
        return [];
    }
    $out = [];
    $dirs = @scandir($root) ?: [];
    rsort($dirs);
    foreach ($dirs as $m) {
        if ($m === '.' || $m === '..' || !preg_match('/^\d{6}$/', $m)) {
            continue;
        }
        $files = @scandir($root . '/' . $m) ?: [];
        rsort($files);
        foreach ($files as $fn) {
            if (!preg_match('/\.(jpe?g|png|gif|webp)$/i', $fn)) {
                continue;
            }
            $out[] = [
                'url' => UPLOAD_URL_PREFIX . '/' . $m . '/' . $fn,
                'name' => $fn,
                'size' => (int)@filesize($root . '/' . $m . '/' . $fn),
                'time' => (int)@filemtime($root . '/' . $m . '/' . $fn),
            ];
            if (count($out) >= $limit) {
                return $out;
            }
        }
    }
    return $out;
}
