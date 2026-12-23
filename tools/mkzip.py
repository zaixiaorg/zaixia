"""干净打包：zip 内顶层只有一个 Zaixia/ 目录，不带 staging 名。
用法：
  python mkzip.py win64 <输出zip>
  python mkzip.py win7  <输出zip>
"""
import os, sys, shutil, zipfile

BASE = r"F:\ai\_pack"
# 壳的托管产物以编译输出为准：运行目录里的 dll 可能被占用而停留在旧版本
BIN = r"F:\ai\projects\zaixia-shell\bin\Release\net8.0-windows"
SHELL_FILES = {"Zaixia.exe", "Zaixia.dll", "Zaixia.deps.json", "Zaixia.runtimeconfig.json"}

WIN64_WHITELIST = [
    "zaixia-core.exe", "Zaixia.exe", "Zaixia.dll", "Zaixia.deps.json", "Zaixia.runtimeconfig.json",
    "WebView2Loader.dll", "Microsoft.Web.WebView2.Core.dll",
    "Microsoft.Web.WebView2.WinForms.dll", "Microsoft.Web.WebView2.Wpf.dll",
    "logo.png", "zaixia.ico", "README.md", "browser-extension.zip",
]
WIN64_DIRS = ["extensions", "runtimes"]
# 发行包只带这 6 个官方插件。运行目录里常年堆着开发期试装的各种插件
# （huggingface / bilibili / seedmarket…），全打进去会让包从 30 MB 涨到 34 MB、
# 文件数从 102 涨到 327，用户装完还多一堆用不上的东西。
# 想要更多插件在「插件市场」里现装，不进安装包。
EXT_WHITELIST = [
    "github-accelerator",
    "gopeed-extension-baiduwp",
    "gopeed-extension-douyin",
    "gopeed-extension-github",
    "gopeed-extension-quark",
    "lanzou",
]

mode, outzip = sys.argv[1], sys.argv[2]
stage = os.path.join(BASE, mode, "Zaixia")
if os.path.isdir(os.path.join(BASE, mode)):
    shutil.rmtree(os.path.join(BASE, mode), ignore_errors=True)
os.makedirs(stage, exist_ok=True)

if mode == "win64":
    src = r"F:\ai\apps\zaixia"
    miss = [f for f in WIN64_WHITELIST if not os.path.exists(os.path.join(src, f))]
    if miss:
        print("! 白名单缺文件:", miss)
        sys.exit(1)
    for f in WIN64_WHITELIST:
        cand = os.path.join(BIN, f) if f in SHELL_FILES and os.path.exists(os.path.join(BIN, f)) \
            else os.path.join(src, f)
        shutil.copy2(cand, os.path.join(stage, f))
        if f in SHELL_FILES:
            print(f"  壳文件 {f} <- {os.path.dirname(cand)} ({os.path.getsize(cand):,} B)")
    for d in WIN64_DIRS:
        s = os.path.join(src, d)
        if not os.path.isdir(s):
            print("! 缺目录", d)
            continue
        if d == "extensions":
            os.makedirs(os.path.join(stage, d), exist_ok=True)
            for name in sorted(os.listdir(s)):
                sub = os.path.join(s, name)
                if not os.path.isdir(sub):
                    continue
                if name not in EXT_WHITELIST:
                    print(f"  跳过插件 {name}")
                    continue
                shutil.copytree(sub, os.path.join(stage, d, name))
            print(f"  插件 {len(EXT_WHITELIST)} 个已收录")
        else:
            shutil.copytree(s, os.path.join(stage, d))
else:
    src = r"F:\ai\apps\zaixia-win7"
    SKIP = {"storage", "Downloads", "webview-data"}
    for name in os.listdir(src):
        if name in SKIP:
            continue
        s = os.path.join(src, name)
        d = os.path.join(stage, name)
        if os.path.isdir(s):
            shutil.copytree(s, d)
        else:
            shutil.copy2(s, d)

# 压缩：根目录取 mode 目录，使 zip 内顶层为 Zaixia/
if os.path.exists(outzip):
    os.remove(outzip)
with zipfile.ZipFile(outzip, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as z:
    for root, dirs, files in os.walk(stage):
        for fn in files:
            full = os.path.join(root, fn)
            arc = os.path.relpath(full, os.path.join(BASE, mode)).replace("\\", "/")
            z.write(full, arc)

n = sum(1 for _ in zipfile.ZipFile(outzip).namelist())
size = os.path.getsize(outzip)
top = sorted({e.split("/")[0] for e in zipfile.ZipFile(outzip).namelist()})
print(f"OK {outzip} | {n} 项 | {size:,} B ({size/1048576:.2f} MB) | 顶层目录 {top}")
