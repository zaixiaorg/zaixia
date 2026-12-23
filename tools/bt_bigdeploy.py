#!/usr/bin/env python
# -*- coding: utf-8 -*-
"""大文件部署（v2）：分片直传 download/ + 站点侧合并 + md5 校验 + 失败不毁原文件。
v1 的两个真缺陷：
  1) 面板 CreateDir 建的分片目录属主是 root(755)，php-fpm 的 www 写不进去，分片实际没落地，merge 拿到 0 片；
  2) merge 先 unlink 目标文件再写，分片缺失时把线上包直接清成 0 字节。
v2 改为：分片写进 download/（www 可写）→ 合并到 .new → md5 一致才 rename 覆盖。
用法: python bt_bigdeploy.py <本地文件> <远端目录> <远端文件名>
Holin 2026-12
"""
import hashlib
import io
import json
import os
import re
import sys
import time
import uuid

import requests
import urllib3

urllib3.disable_warnings()

ROOT = 'https://43.155.197.67:27835'
ENTRY = ROOT + '/5ab3081f'
SITE = 'https://www.zaixia.org'
WEBROOT = '/www/wwwroot/www.zaixia.org'
CHUNK = 8 * 1024 * 1024
KEY = 'zxmerge2026h7'

MERGE_PHP = '''<?php
header('Content-Type: application/json');
if ((isset($_GET['key']) ? $_GET['key'] : '') !== '%(key)s') { http_response_code(403); exit('{"err":"key"}'); }
$dir = __DIR__ . '/download/';
$out = $dir . '%(name)s';
$tmp = $out . '.new';
$exp = trim((string)@file_get_contents($dir . '_zp%(uid)s_EXPECT.txt'));
$fp = @fopen($tmp, 'wb');
if (!$fp) { echo json_encode(array('ok'=>false,'err'=>'open_failed','dir_w'=>is_writable($dir))); exit; }
$n = 0;
for ($i = 0; $i < 64; $i++) {
    $p = $dir . sprintf('_zp%(uid)s_%%02d', $i);
    if (!file_exists($p)) { break; }
    $in = @fopen($p, 'rb');
    if (!$in) { break; }
    stream_copy_to_stream($in, $fp);
    fclose($in);
    $n++;
}
fclose($fp);
clearstatcache();
$size = filesize($tmp);
$hash = md5_file($tmp);
$match = ($exp !== '' && $exp === $hash);
if ($match) {
    @chmod($tmp, 0644);
    if (!@rename($tmp, $out)) {
        echo json_encode(array('ok'=>false,'err'=>'rename_failed','parts'=>$n,'md5'=>$hash,'expect'=>$exp));
        exit;
    }
    for ($i = 0; $i < 64; $i++) { $p = $dir . sprintf('_zp%(uid)s_%%02d', $i); if (file_exists($p)) { @unlink($p); } }
    @unlink($dir . '_zp%(uid)s_EXPECT.txt');
    @unlink(__FILE__);
    clearstatcache();
    echo json_encode(array('ok'=>true,'parts'=>$n,'size'=>filesize($out),'md5'=>$hash,'match'=>true));
} else {
    @unlink($tmp);
    echo json_encode(array('ok'=>false,'parts'=>$n,'got'=>$size,'md5'=>$hash,'expect'=>$exp,'match'=>false));
}
'''


def load_session():
    with open(r'F:\ai\tools\bt_session.json', encoding='utf-8') as f:
        cookies = json.load(f)['cookies']
    s = requests.Session()
    s.verify = False
    s.headers.update({'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/131.0.0.0'})
    for k, v in cookies.items():
        s.cookies.set(k, v)
    return s


def upload_part(s, tok, part_dir, filename, data, tries=6):
    """单个分片上传，带重试。

    面板在 8 MB 分片上偶尔会 RST 连接（ConnectionResetError 10054），
    一次抖动就把整个 33 MB 的发版打断，前面传的全白费。这里退避重试。
    """
    last = None
    for i in range(tries):
        try:
            return s.post(ROOT + '/files', params={'action': 'UploadFile'},
                          data={'path': part_dir},
                          files={'zunfile': (filename, io.BytesIO(data))},
                          headers={'x-http-token': tok}, timeout=600)
        except Exception as e:  # noqa: BLE001 - 网络错误种类多，统一退避
            last = e
            wait = min(30, 2 * (i + 1))
            print('RETRY %s #%d %s (wait %ds)' % (filename, i + 1, type(e).__name__, wait))
            time.sleep(wait)
    raise last


def main():
    local, remote_dir, remote_name = sys.argv[1], sys.argv[2], sys.argv[3]
    uid = uuid.uuid4().hex[:10]
    s = load_session()
    html = s.get(ENTRY, timeout=25).text
    m = re.search(r'token\s*=\s*["\']([A-Za-z0-9_\-]{16,})["\']', html)
    if not m:
        print('NO_TOKEN')
        return 3
    tok = m.group(1)

    with open(local, 'rb') as f:
        blob = f.read()
    local_md5 = hashlib.md5(blob).hexdigest()
    print('LOCAL size=%d md5=%s' % (len(blob), local_md5))

    part_dir = WEBROOT + '/' + remote_dir.strip('/')
    idx = 0
    for off in range(0, len(blob), CHUNK):
        piece = blob[off:off + CHUNK]
        r = upload_part(s, tok, part_dir, '_zp%s_%02d' % (uid, idx), piece)
        print('PART %02d %8d -> %s %s' % (idx, len(piece), r.status_code, (r.text or '')[:100]))
        if r.status_code != 200:
            return 4
        idx += 1

    r = upload_part(s, tok, part_dir, '_zp%s_EXPECT.txt' % uid, local_md5.encode())
    print('EXPECT', r.status_code, (r.text or '')[:100])

    r = upload_part(s, tok, WEBROOT, 'merge_zx.php',
                    (MERGE_PHP % {'key': KEY, 'name': remote_name, 'uid': uid}).encode('utf-8'))
    print('MERGE_PHP', r.status_code, (r.text or '')[:100])

    r = requests.get(SITE + '/merge_zx.php', params={'key': KEY}, timeout=600, verify=False)
    print('MERGE %s %s' % (r.status_code, (r.text or '')[:260]))
    if r.status_code != 200 or local_md5 not in (r.text or ''):
        return 5

    h = requests.get(SITE + '/download/' + remote_name, stream=True, timeout=600, verify=False,
                     headers={'Cache-Control': 'no-cache'})
    got = hashlib.md5()
    total = 0
    for chunk in h.iter_content(1 << 20):
        got.update(chunk)
        total += len(chunk)
    ok = got.hexdigest() == local_md5
    print('ONLINE %s len=%d md5=%s match=%s' % (h.status_code, total, got.hexdigest(), ok))
    return 0 if ok else 6


if __name__ == '__main__':
    sys.exit(main())
