#!/usr/bin/env python
# -*- coding: utf-8 -*-
"""
生成 /api/version.json —— 三端自动更新唯一真源。
作者：Holin

用法：
  python gen_version.py            # 只生成，打印
  python gen_version.py --apply    # 生成并上传到站点

设计要点：
1. 体积与 MD5 全部从 download 目录真实文件读，不手写，杜绝「官网写的 MD5 和包不一致」。
2. 平台键固定：android / windows / windows7 / extension。客户端只认自己那一键。
3. code 字段是单调递增整数（Windows 用 build 号，安卓用 versionCode），
   客户端比对 code 而不是比字符串，避免 "1.10.0" < "1.9.0" 这种坑。
4. force=true 时客户端必须拦下使用、只给更新入口（用于协议破坏性变更）。
"""
import hashlib
import json
import os
import re
import subprocess
import sys
from datetime import datetime, timezone, timedelta

DL = r"F:\ai\projects\zaixia-site\download"
# 各端产物散在工程 out 目录，扫多个目录按 mtime 找最新，避免漏掉刚重打的包
SCAN_DIRS = [
    DL,
    r"F:\ai\projects\zaixia-android\out",
    r"F:\ai\projects\zaixia-linux-pack\out",
]
DEPLOY = r"F:\ai\projects\zaixia-site\deploy"
API_DIR = os.path.join(DEPLOY, "api")

# 更新内容单一来源：release_notes.json（平台 -> 版本 -> 条目数组）
NOTES_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "release_notes.json")


def notes_for(plat, ver):
    try:
        d = json.load(open(NOTES_FILE, encoding="utf-8"))
    except Exception:
        return []
    return d.get(plat, {}).get(str(ver), []) or []
SITE = "https://www.zaixia.org"
TZ = timezone(timedelta(hours=8))


def md5_of(path):
    h = hashlib.md5()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def pick(pattern):
    """按 mtime 取最新匹配文件，扫描站点 download 与各工程 out 目录。"""
    rx = re.compile(pattern)
    cands = []
    for d in SCAN_DIRS:
        if not os.path.isdir(d):
            continue
        for n in os.listdir(d):
            if rx.match(n):
                cands.append(os.path.join(d, n))
    if not cands:
        return None
    cands.sort(key=lambda p: os.path.getmtime(p), reverse=True)
    return cands[0]


def ver_tuple(name):
    m = re.search(r"(\d+(?:\.\d+)+)", name)
    return m.group(1) if m else "0.0.0"


def build_no(name):
    """Windows 的 code：把语义版本折成整数，1.0.3 -> 10003。"""
    v = ver_tuple(name).split(".")
    v += ["0"] * (3 - len(v))
    return int(v[0]) * 10000 + int(v[1]) * 100 + int(v[2])


def main():
    platforms = {}

    # ---- Windows 10/11 ----
    p = pick(r"^Zaixia-[\d.]+-win64\.zip$")
    if p:
        n = os.path.basename(p)
        platforms["windows"] = {
            "name": "在下 Windows",
            "version": ver_tuple(n),
            "code": build_no(n),
            "file": n,
            "url": f"{SITE}/download/{n}",
            "size": os.path.getsize(p),
            "md5": md5_of(p),
            "abi": "x64",
            "min_os": "Windows 10 / 11",
            "force": False,
            "notes": notes_for("windows", ver_tuple(n)),
        }

    # ---- Windows 7 ----
    p = pick(r"^Zaixia-[\d.]+-win7-x64\.zip$")
    if p:
        n = os.path.basename(p)
        platforms["windows7"] = {
            "name": "在下 Windows 7",
            "version": ver_tuple(n),
            "code": build_no(n),
            "file": n,
            "url": f"{SITE}/download/{n}",
            "size": os.path.getsize(p),
            "md5": md5_of(p),
            "abi": "x64",
            "min_os": "Windows 7 SP1",
            "force": False,
            "notes": notes_for("windows7", ver_tuple(n)),
        }

    # ---- Android ----
    p = pick(r"^Zaixia-[\d.]+(?:-[\w.]+)?-arm64\.apk$")
    if p:
        n = os.path.basename(p)
        # versionCode 从 gradle 读，避免和 version.json 脱节
        vc = None
        g = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "projects", "zaixia-android", "app", "build.gradle.kts")
        g = os.path.normpath(g)
        if os.path.exists(g):
            txt = open(g, encoding="utf-8").read()
            m = re.search(r"versionCode\s*=\s*(\d+)", txt)
            if m:
                vc = int(m.group(1))
        _m = re.search(r"Zaixia-(.+?)-arm64\.apk$", n)
        av = _m.group(1) if _m else ver_tuple(n)
        platforms["android"] = {
            "name": "在下 Android",
            # 安卓的版本串带 -beta 后缀，要和 App 内 BuildConfig.VERSION_NAME 完全一致
            "version": av,
            "code": vc if vc else 1,
            "file": n,
            "url": f"{SITE}/download/{n}",
            "size": os.path.getsize(p),
            "md5": md5_of(p),
            "abi": "arm64-v8a",
            "min_os": "Android 7.0",
            "min_sdk": 24,
            "force": False,
            "notes": notes_for("android", av),
        }

    # ---- Linux（tar.gz 是 install.sh 拉的主包，deb 一并给出）----
    tgz = pick(r"^zaixia-linux-amd64\.tar\.gz$")
    deb = pick(r"^zaixia_[\d.]+_amd64\.deb$")
    if tgz:
        n = os.path.basename(tgz)
        lver = ver_tuple(os.path.basename(deb)) if deb else "0.0.0"
        platforms["linux"] = {
            "name": "在下 Linux",
            "version": lver,
            "code": build_no("Zaixia-" + lver + "-linux.zip"),
            "file": n,
            "url": f"{SITE}/download/{n}",
            "size": os.path.getsize(tgz),
            "md5": md5_of(tgz),
            "abi": "x64",
            "min_os": "x86_64 / glibc 2.17+",
            "force": False,
            "notes": notes_for("linux", lver),
        }
        if deb:
            platforms["linux"]["deb"] = {
                "file": os.path.basename(deb),
                "url": f"{SITE}/download/{os.path.basename(deb)}",
                "size": os.path.getsize(deb),
                "md5": md5_of(deb),
            }

    # ---- 浏览器扩展 ----
    p = pick(r"^Zaixia-BrowserExt-[\d.]+\.crx$")
    if p:
        n = os.path.basename(p)
        platforms["extension"] = {
            "name": "在下 浏览器扩展",
            "version": ver_tuple(n),
            "code": build_no(n),
            "file": n,
            "url": f"{SITE}/download/{n}",
            "size": os.path.getsize(p),
            "md5": md5_of(p),
            "abi": "chromium",
            "min_os": "Chrome / Edge 88+",
            "force": False,
            "notes": notes_for("extension", ver_tuple(n)),
        }

    doc = {
        "schema": 1,
        "site": SITE,
        "generated": datetime.now(TZ).strftime("%Y-%m-%dT%H:%M:%S+08:00"),
        "author": "Holin",
        "note": "各端最新版本清单。客户端按 code 单调比对，不要按字符串比较版本号。",
        "platforms": platforms,
    }

    os.makedirs(API_DIR, exist_ok=True)
    out = os.path.join(API_DIR, "version.json")
    with open(out, "w", encoding="utf-8") as f:
        json.dump(doc, f, ensure_ascii=False, indent=2)
        f.write("\n")

    print(json.dumps(doc, ensure_ascii=False, indent=2))
    print("WRITE", out, os.path.getsize(out), "B")

    if "--apply" in sys.argv:
        py = sys.executable
        tool = os.path.normpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "bt_push.py"))
        r = subprocess.run([py, tool, out, "/www/wwwroot/www.zaixia.org/api"],
                           capture_output=True, text=True, encoding="utf-8", errors="replace")
        print("UPLOAD", r.stdout.strip(), r.stderr.strip())


if __name__ == "__main__":
    main()
