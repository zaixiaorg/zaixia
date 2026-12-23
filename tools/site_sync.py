# -*- coding: utf-8 -*-
"""官网版本一致性同步器（v3，语义驱动、可重复执行）。Holin 2026-12

不依赖"上一次的值"状态文件，按语义锚点把页面里的 文件名 / 体积 / MD5 / 当前版本号
直接对齐 deploy/api/version.json。site_ver.py 那套 replace(旧值,新值) 漏跑一次页面
就永久停在旧值（1.1.3 就是这么留下的）。

changelog/index.html 不参与：里面是历史事实，新条目人工插入。

用法:
    python site_sync.py            # 同步
    python site_sync.py --check    # 只报告不一致
"""
import hashlib
import json
import os
import re
import sys
from datetime import datetime

ROOT = r'F:\ai\projects\zaixia-site\deploy'
DL = r'F:\ai\projects\zaixia-site\download'
VER = os.path.join(ROOT, 'api', 'version.json')

HTML_TARGETS = None  # 运行时递归收集（排除 changelog：历史条目不动）
TXT_TARGETS = ['llms.txt', 'llms-full.txt', 'sitemap.xml']
SKIP_HTML = {os.path.join('changelog', 'index.html')}


def html_targets():
    out = []
    for base, _dirs, files in os.walk(ROOT):
        for f in files:
            if not f.endswith('.html'):
                continue
            rel = os.path.relpath(os.path.join(base, f), ROOT).replace('\\', '/')
            if rel in SKIP_HTML or rel.startswith('api/'):
                continue
            out.append(rel)
    return sorted(out)


def mb(n):
    return '%.1f MB' % (n / 1048576.0)


def kb(n):
    return '%.0f KB' % (n / 1024.0)


def md5_of(p):
    h = hashlib.md5()
    with open(p, 'rb') as f:
        for c in iter(lambda: f.read(1 << 20), b''):
            h.update(c)
    return h.hexdigest()


def load():
    j = json.load(open(VER, encoding='utf-8'))
    p = j['platforms']
    w, w7, a, l, e = p['windows'], p['windows7'], p['android'], p['linux'], p['extension']
    pkgs = {}

    def add(fn, size, md5, label, kind='mb'):
        info = {'size': size, 'md5': md5, 'label': label, 'kind': kind}
        cand = [os.path.join(DL, fn), os.path.join(r'F:\ai\projects\zaixia-android\out', fn)]
        for c in cand:
            if os.path.exists(c):
                info['sha256'] = hashlib.sha256(open(c, 'rb').read()).hexdigest()
                break
        pkgs[fn] = info

    add(w['file'], w['size'], w['md5'], 'Windows 10 / 11')
    add(w7['file'], w7['size'], w7['md5'], 'Windows 7 SP1')
    add(a['file'], a['size'], a['md5'], 'Android 7.0+')
    add(l['file'], l['size'], l['md5'], 'Linux 内核包')
    add(l['deb']['file'], l['deb']['size'], l['deb']['md5'], 'Linux deb 包')
    add(e['file'], e['size'], e['md5'], '扩展', 'kb')
    extzip = e['file'].replace('.crx', '.zip')
    zp = os.path.join(DL, extzip)
    if os.path.exists(zp):
        add(extzip, os.path.getsize(zp), md5_of(zp), '开发者加载包', 'kb')

    ver = {'win': w['version'], 'win7': w7['version'], 'apk': a['version'], 'linux': l['version'],
           'ext': e['version'], 'win_size': w['size'], 'w7_size': w7['size'],
           'apk_size': a['size'], 'linux_size': l['size'], 'ext_size': e['size'],
           'deb_size': l['deb']['size']}
    return pkgs, ver


NAME_RULES = [
    (re.compile(r'Zaixia-\d+\.\d+\.\d+-win64\.zip'), 'win64'),
    (re.compile(r'Zaixia-\d+\.\d+\.\d+-win7-x64\.zip'), 'win7'),
    (re.compile(r'Zaixia-\d+\.\d+\.\d+(-[\w.]+)?-arm64\.apk'), 'apk'),
    (re.compile(r'zaixia_\d+\.\d+\.\d+_amd64\.deb'), 'deb'),
]


def sync_text(txt, pkgs, ver):
    names = {
        'win64': [k for k in pkgs if k.endswith('-win64.zip')][0],
        'win7': [k for k in pkgs if 'win7-x64' in k][0],
        'apk': [k for k in pkgs if k.endswith('-arm64.apk')][0],
        'deb': [k for k in pkgs if k.endswith('_amd64.deb')][0],
    }
    for rx, key in NAME_RULES:
        txt = rx.sub(names[key], txt)

    for fn, info in pkgs.items():
        e = re.escape(fn)
        v = kb(info['size']) if info['kind'] == 'kb' else mb(info['size'])
        # B 优先：带字节数的写法
        txt = re.sub(e + r'(</span>)?（[\d.]+ (?:MB|KB)，[\d,]+ 字节',
                     lambda m, v=v, i=info: fn + (m.group(1) or '') + '（' + v + '，' + format(i['size'], ',') + ' 字节', txt)
        # A：只有体积
        txt = re.sub(e + r'(</span>)?（[\d.]+ (?:MB|KB)）',
                     lambda m, v=v: fn + (m.group(1) or '') + '（' + v + '）', txt)
        # C：verify 页 <b>包名<i>说明 · 体积</i>
        txt = re.sub(r'(<b>' + e + r'<i>[^<]*?· )[\d.]+ (?:MB|KB)', lambda m, v=v: m.group(1) + v, txt)
        # D：下载按钮文字里的体积
        txt = re.sub(r'(href="[^"]*' + e + r'"[^>]*>[^<]*?)[\d.]+ (?:MB|KB)', lambda m, v=v: m.group(1) + v, txt)
        # E：download 页 MD5 表
        txt = re.sub(r'(<td>' + e + r'</td><td>)[\d,]+ B(</td><td[^>]*>)[0-9a-f]{32}',
                     lambda m, i=info: m.group(1) + format(i['size'], ',') + ' B' + m.group(2) + i['md5'], txt)
        # F：verify 页 md5
        txt = re.sub(r'(' + e + r'<i>[^<]*</i></b><code>)[0-9a-f]{32}', lambda m, i=info: m.group(1) + i['md5'], txt)
        # G：llms 里的 MD5 / SHA256 行
        txt = re.sub(r'(- ' + e + r'[^\n]*?MD5：)[0-9a-f]{32}', lambda m, i=info: m.group(1) + i['md5'], txt)
        if info.get('sha256'):
            txt = re.sub(r'(- ' + e + r'[^\n]*?SHA256：)[0-9a-f]{64}',
                         lambda m, s=info['sha256']: m.group(1) + s, txt)

    # meta / og 那句组合描述
    def desc(m):
        return ('Windows 10/11 完整版 ' + mb(ver['win_size']) +
                '、Win7 兼容版 ' + mb(ver['w7_size']) +
                '、Android ' + ('arm64 ' if m.group(1) else '') + mb(ver['apk_size']) +
                '、Linux x86_64 ' + mb(ver['linux_size']) +
                '、浏览器扩展 ' + kb(ver['ext_size']))
    txt = re.sub(r'Windows 10/11 完整版 [\d.]+ MB、Win7 兼容版 [\d.]+ MB、Android (arm64 )?[\d.]+ MB'
                 r'(?:、Linux x86_64 [\d.]+ MB)?、浏览器扩展 [\d.]+ KB', desc, txt)

    # 当前版本号
    txt = re.sub(r'("softwareVersion"\s*:\s*")[\d.]+(")', lambda m: m.group(1) + ver['win'] + m.group(2), txt)
    txt = re.sub(r'(- 当前版本：v)[\d.]+(，)(\d{4}-\d{2}-\d{2})',
                 lambda m: m.group(1) + ver['win'] + m.group(2) + datetime.now().strftime('%Y-%m-%d'), txt)
    # llms 的体积汇总行
    txt = re.sub(r'(完整版压缩包 )[\d.]+ MB（[\d,]+ 字节）',
                 lambda m: m.group(1) + mb(ver['win_size']) + '（' + format(ver['win_size'], ',') + ' 字节）', txt)
    txt = re.sub(r'(Win7 分支 )[\d.]+ MB（[\d,]+ 字节）',
                 lambda m: m.group(1) + mb(ver['w7_size']) + '（' + format(ver['w7_size'], ',') + ' 字节）', txt)
    txt = re.sub(r'(Android APK )[\d.]+ MB（[\d,]+ 字节）',
                 lambda m: m.group(1) + mb(ver['apk_size']) + '（' + format(ver['apk_size'], ',') + ' 字节）', txt)
    # llms 章节标题
    txt = re.sub(r'## Android 版（v[\d.]+，arm64）', '## Android 版（v%s，arm64）' % ver['apk'], txt)
    txt = re.sub(r'## Linux 版（v[\d.]+，x86_64）', '## Linux 版（v%s，x86_64）' % ver['linux'], txt)
    txt = re.sub(r'## Windows 版（v[\d.]+([^）]*)）',
                 lambda m: '## Windows 版（v%s%s）' % (ver['win'], m.group(1)), txt)
    txt = re.sub(r'## Win7 兼容版（v[\d.]+([^）]*)）',
                 lambda m: '## Win7 兼容版（v%s%s）' % (ver['win7'], m.group(1)), txt)
    txt = re.sub(r'现行版本（v[\d.]+）', '现行版本（v%s）' % ver['win'], txt)
    # 首页「按当前版本编写」统计行
    txt = re.sub(r'(按当前版本编写：Windows <b>)[\d.]+(</b>（Win7 分支 )[\d.]+(）· Android <b>)[\d.]+(</b> · Linux <b>)[\d.]+',
                 lambda m: m.group(1) + ver['win'] + m.group(2) + ver['win7'] +
                 m.group(3) + ver['apk'] + m.group(4) + ver['linux'], txt)
    # llms 问答里「vX 提供独立的 Win7 兼容版安装包（X.X MB）」
    txt = re.sub(r'(用吗？能。v)[\d.]+( 提供独立的 Win7 兼容版安装包（)[\d.]+ MB',
                 lambda m: m.group(1) + ver['win7'] + m.group(2) + mb(ver['w7_size']), txt)
    # 无包名的体积描述
    txt = re.sub(r'(Android 版（)[\d.]+ MB', lambda m: m.group(1) + mb(ver['apk_size']), txt)
    txt = re.sub(r'(Windows 安装包（)[\d.]+ MB', lambda m: m.group(1) + mb(ver['win_size']), txt)
    txt = re.sub(r'(Win7 兼容版（)[\d.]+ MB', lambda m: m.group(1) + mb(ver['w7_size']), txt)
    txt = re.sub(r'(独立 Win7 兼容版安装包（)[\d.]+ MB', lambda m: m.group(1) + mb(ver['w7_size']), txt)
    return txt


def sha256_fill(txt):
    changed = False
    for fn in os.listdir(DL):
        p = os.path.join(DL, fn)
        if not os.path.isfile(p):
            continue
        pat = re.compile(r'(- ' + re.escape(fn) + r' SHA256：)[ \t]*(?=\r?\n)')
        if pat.search(txt):
            h = hashlib.sha256(open(p, 'rb').read()).hexdigest()
            txt, n = pat.subn(lambda m, hh=h: m.group(1) + hh, txt)
            changed = changed or n > 0
    return txt, changed


def leftovers(txt, pkgs, ver):
    """同步后复查：还有没有非当前版本的包名。"""
    cur = set(pkgs)
    bad = set()
    for m in re.finditer(r'Zaixia-[\d.]+[-\w.]*\.(?:zip|apk|crx)|zaixia_[\d.]+_amd64\.deb', txt):
        if m.group(0) not in cur and m.group(0) not in (
                'Zaixia-BrowserExt-1.0.0.zip', 'Zaixia-BrowserExt-1.0.0.crx'):
            bad.add(m.group(0))
    return bad


def main():
    check_only = '--check' in sys.argv
    pkgs, ver = load()
    total = 0
    for rel in html_targets() + TXT_TARGETS:
        p = os.path.join(ROOT, rel)
        if not os.path.exists(p):
            continue
        txt = open(p, encoding='utf-8').read()
        new = sync_text(txt, pkgs, ver)
        new, ch2 = sha256_fill(new)
        changed = (new != txt) or ch2
        bad = leftovers(new, pkgs, ver)
        if changed:
            if check_only:
                print('  %-24s 需同步' % rel)
            else:
                open(p, 'w', encoding='utf-8', newline='\n').write(new)
                print('  %-24s 已同步' % rel)
            total += 1
        else:
            print('  %-24s 一致' % rel)
        if bad:
            print('     残留旧包名: ' + ', '.join(sorted(bad)))
    print('合计 %d 个文件%s' % (total, '待同步' if check_only else '已更新'))


if __name__ == '__main__':
    main()
