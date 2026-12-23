# -*- coding: utf-8 -*-
"""官网静态页版本同步器。Holin 2026-12

背景：官网是纯静态页，版本号/文件名/体积/MD5 全手写在 HTML 里。
发版只改 version.json 的话，官网会给旧包——这已经害过一次（用户下到两代前的安装包）。

做法：以 deploy/api/version.json 为唯一真源，把站点页里"上一次的值"替换成"这一次的值"。
上一次的值记在 deploy/.ver_state.json，第一次没有 state 就只报告不替换（防误伤）。

用法：
    python site_ver.py             # 同步（有 state 才动）
    python site_ver.py --init      # 首次：按当前 version.json 建立 state，不替换
    python site_ver.py --check     # 只检查线上/本地页面有没有旧值残留
"""
import json
import re
import sys
from pathlib import Path

ROOT = Path(r'F:\ai\projects\zaixia-site\deploy')
VER = ROOT / 'api' / 'version.json'
STATE = ROOT / '.ver_state.json'
TARGETS = ['index.html', 'download/index.html', 'help/index.html', 'verify/index.html',
           'llms.txt', 'llms-full.txt', 'changelog/index.html']


def load_now():
    j = json.load(open(VER, encoding='utf-8'))
    w, a = j['platforms']['windows'], j['platforms']['android']
    return {
        'win_ver': w['version'], 'win_file': w['file'],
        'win_size': w['size'], 'win_md5': w['md5'], 'win_sha': w.get('sha256', ''),
        'apk_ver': a['version'], 'apk_file': a['file'],
        'apk_size': a['size'], 'apk_md5': a['md5'],
    }


def fmt_size(n):
    return '{:,}'.format(int(n))


if __name__ == '__main__':
    mode = sys.argv[1] if len(sys.argv) > 1 else ''
    now = load_now()

    if mode == '--init':
        json.dump(now, open(STATE, 'w', encoding='utf-8'), ensure_ascii=False, indent=2)
        print('已建立基线：', json.dumps(now, ensure_ascii=False))
        sys.exit(0)

    if not STATE.exists():
        print('没有基线文件。先跑 --init，或手工确认 PDF 里的旧值再改。')
        print('当前值：', json.dumps(now, ensure_ascii=False))
        sys.exit(1)

    old = json.load(open(STATE, encoding='utf-8'))

    # 只替换确实变化的字段，顺序先长后短（文件名 → 版本号）
    pairs = []
    if old.get('win_file') != now['win_file']:
        pairs.append((old['win_file'], now['win_file']))
    if old.get('apk_file') != now['apk_file']:
        pairs.append((old['apk_file'], now['apk_file']))
    if old.get('win_md5') != now['win_md5']:
        pairs.append((old['win_md5'], now['win_md5']))
    if old.get('apk_md5') != now['apk_md5']:
        pairs.append((old['apk_md5'], now['apk_md5']))
    if old.get('win_sha') and old['win_sha'] != now['win_sha']:
        pairs.append((old['win_sha'], now['win_sha']))
    if fmt_size(old['win_size']) != fmt_size(now['win_size']):
        pairs.append((fmt_size(old['win_size']), fmt_size(now['win_size'])))
    if fmt_size(old['apk_size']) != fmt_size(now['apk_size']):
        pairs.append((fmt_size(old['apk_size']), fmt_size(now['apk_size'])))
    if old.get('win_ver') != now['win_ver']:
        pairs.append((old['win_ver'], now['win_ver']))
    if old.get('apk_ver') != now['apk_ver']:
        pairs.append((old['apk_ver'], now['apk_ver']))

    if not pairs:
        print('版本没变，无需同步。')
        sys.exit(0)

    if mode == '--check':
        bad = 0
        for rel in TARGETS:
            t = (ROOT / rel).read_text(encoding='utf-8')
            hit = [o for o, _ in pairs if o in t]
            if hit:
                bad += 1
                print('  %-22s 残留 %s' % (rel, hit))
        print('检查完成：%d 个文件有旧值' % bad)
        sys.exit(0)

    total = 0
    for rel in TARGETS:
        p = ROOT / rel
        if not p.exists():
            continue
        t = p.read_text(encoding='utf-8')
        o = t
        n = 0
        for a, b in pairs:
            c = t.count(a)
            if c:
                t = t.replace(a, b)
                n += c
        if t != o:
            p.write_text(t, encoding='utf-8', newline='\n')
            total += n
            print('  %-22s %d 处' % (rel, n))
    json.dump(now, open(STATE, 'w', encoding='utf-8'), ensure_ascii=False, indent=2)
    print('合计 %d 处，基线已更新' % total)
    print('下一步：把改过的文件逐个 up_static.py 上传，然后跑收官核验。')
