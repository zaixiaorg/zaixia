#!/usr/bin/env python
# -*- coding: utf-8 -*-
"""
在下 Zaixia 官网 SEO / GEO 自动化工具

作者：Holin

四个子命令，互不依赖，可单独跑：

  python seo_auto.py audit        全站审计，给分 + 问题清单（只读，不改文件）
  python seo_auto.py sync         用 api/version.json 回填 llms.txt / llms-full.txt 里的
                                  版本与体积，消除手工维护导致的漂移
  python seo_auto.py gen          重生成 sitemap.xml（扫真实文件，mtime 作 lastmod）
  python seo_auto.py all          sync + gen + audit

设计原则：
1. 单一真源。版本号、体积、MD5 只认 api/version.json，其余地方一律由它回填。
2. 幂等。任何一步重复跑结果不变；已合规的标签不重复插入。
3. 不猜。审计只报能验证的事实（标签缺失、长度超限、sitemap 未覆盖），
   不输出「建议提升内容质量」这类无法判定的结论。
"""

import hashlib
import io
import json
import os
import re
import sys
import urllib.error
import urllib.request
import html as htmllib
from datetime import datetime

ROOT = r"F:\ai\projects\zaixia-site\deploy"
PKG_DIR = os.path.join(os.path.dirname(ROOT), "download")
BASE = "https://www.zaixia.org"
VERSION_JSON = os.path.join(ROOT, "api", "version.json")
SITEMAP = os.path.join(ROOT, "sitemap.xml")
LLMS = os.path.join(ROOT, "llms.txt")
LLMS_FULL = os.path.join(ROOT, "llms-full.txt")
ROBOTS = os.path.join(ROOT, "robots.txt")

# 生成式引擎必须放行的 UA（缺一个就少一份 AI 流量）
AI_BOTS = [
    "GPTBot", "OAI-SearchBot", "ChatGPT-User",
    "ClaudeBot", "Claude-Web", "anthropic-ai",
    "PerplexityBot", "Perplexity-User",
    "Google-Extended", "Applebot-Extended",
    "Bytespider", "CCBot", "Amazonbot", "cohere-ai",
    "meta-externalagent", "YouBot", "DuckAssistBot",
]


# ---------------------------------------------------------------- 基础工具

def read(path, default=""):
    try:
        return io.open(path, encoding="utf-8").read()
    except Exception:
        return default


def write_if_changed(path, text):
    old = read(path, None)
    if old == text:
        return False
    save(path, text)
    return True


def save(path, text):
    """按原文件的换行风格写回，避免整文件被 LF/CRLF 差异污染。"""
    try:
        raw = open(path, "rb").read(8192)
        eol = "\r\n" if b"\r\n" in raw else "\n"
    except Exception:
        eol = "\n"
    text = text.replace("\r\n", "\n")
    if eol == "\r\n":
        text = text.replace("\n", "\r\n")
    io.open(path, "w", encoding="utf-8", newline="").write(text)


def all_pages():
    """返回 [(磁盘路径, 站点 URL)]，排除 404 与 api 目录。"""
    out = []
    for dirpath, dirnames, filenames in os.walk(ROOT):
        dirnames[:] = [d for d in dirnames if d not in ("api", "icons")]
        for fn in filenames:
            if not fn.endswith(".html"):
                continue
            if fn == "404.html":
                continue
            full = os.path.join(dirpath, fn)
            rel = os.path.relpath(full, ROOT).replace("\\", "/")
            if rel == "index.html":
                url = BASE + "/"
            elif rel.endswith("/index.html"):
                url = BASE + "/" + rel[: -len("index.html")]
            else:
                url = BASE + "/" + rel
            out.append((full, url))
    out.sort(key=lambda x: x[1])
    return out


def tag(html, name, attr="name"):
    m = re.search(r'<%s[^>]*%s=["\']%s["\'][^>]*content=["\']([^"\']*)' % (
        "meta", attr, re.escape(name)), html, re.I)
    if m:
        return htmllib.unescape(m.group(1))
    m = re.search(r'<meta[^>]*content=["\']([^"\']*)["\'][^>]*%s=["\']%s["\']' % (
        attr, re.escape(name)), html, re.I)
    return htmllib.unescape(m.group(1)) if m else None


def title_of(html):
    m = re.search(r"<title[^>]*>(.*?)</title>", html, re.S | re.I)
    return htmllib.unescape(m.group(1).strip()) if m else None


def jsonld_blocks(html):
    return re.findall(r'<script[^>]+application/ld\+json[^>]*>(.*?)</script>', html, re.S | re.I)


# ---------------------------------------------------------------- 审计

WEIGHT = {
    "title": 10, "desc": 10, "canonical": 8, "og": 8, "twitter": 4,
    "jsonld": 10, "h1": 8, "lang": 3, "viewport": 3, "img_alt": 6,
    "internal": 4, "sitemap": 8, "llms": 8, "robots": 10,
}


def check_page(path, url, sm_urls):
    html = read(path)
    issues = []
    score = 0

    def ok(key, cond, msg):
        nonlocal score
        if cond:
            score += WEIGHT[key]
        else:
            issues.append(msg)

    t = title_of(html)
    ok("title", bool(t) and 8 <= len(t) <= 45,
       "title %s" % ("缺失" if not t else "长度 %d（宜 8–45）: %s" % (len(t), t[:40])))

    d = tag(html, "description")
    ok("desc", bool(d) and 40 <= len(d) <= 170,
       "description %s" % ("缺失" if not d else "长度 %d（宜 40–170）" % len(d)))

    # canonical 必须指向自身，否则等于把权重送给别人
    can = re.search(r'<link[^>]+rel=["\']canonical["\'][^>]+href=["\']([^"\']+)', html, re.I)
    can = can.group(1) if can else None
    ok("canonical", can == url, "canonical %s" % ("缺失" if not can
                                                  else ("指向别处 " + can if can != url else "OK")))

    og_need = ["og:title", "og:description", "og:image", "og:url"]
    og_missing = [k for k in og_need if not tag(html, k, "property")]
    ok("og", not og_missing, "OG 缺 " + ", ".join(og_missing) if og_missing else "")

    ok("twitter", bool(tag(html, "twitter:card")), "twitter:card 缺失")

    blocks = jsonld_blocks(html)
    parsed = 0
    for b in blocks:
        try:
            json.loads(b.strip().replace("\n", " "))
            parsed += 1
        except Exception:
            issues.append("JSON-LD 有一段无法解析")
    ok("jsonld", parsed >= 1, "无结构化数据（JSON-LD）")

    h1s = re.findall(r"<h1[\s>]", html, re.I)
    ok("h1", len(h1s) == 1, "h1 数量 %d（应恰好 1 个）" % len(h1s))

    ok("lang", bool(re.search(r'<html[^>]+lang=["\']', html, re.I)), "html 缺 lang")

    ok("viewport", "viewport" in html.lower(), "缺 viewport")

    imgs = re.findall(r"<img\b[^>]*>", html, re.I)
    no_alt = [i for i in imgs if not re.search(r'\balt=["\']', i, re.I)]
    ok("img_alt", not no_alt, "%d 张图缺 alt" % len(no_alt))

    internal = len(re.findall(r'href=["\'](?:/|%s)[^"\']*["\']' % re.escape(BASE), html))
    ok("internal", internal >= 3, "站内链接仅 %d 条（宜 ≥3）" % internal)

    ok("sitemap", url in sm_urls, "未出现在 sitemap.xml")

    return score, issues


def audit():
    sm = read(SITEMAP)
    sm_urls = set(re.findall(r"<loc>\s*([^<\s]+)\s*</loc>", sm))
    pages = all_pages()

    print("=" * 74)
    print("  SEO / GEO 审计  ·  %s  ·  %d 个页面" % (datetime.now().strftime("%Y-%m-%d %H:%M"), len(pages)))
    print("=" * 74)

    per_page_max = sum(WEIGHT[k] for k in WEIGHT if k not in ("llms", "robots"))
    total, worst = 0, []
    for path, url in pages:
        s, issues = check_page(path, url, sm_urls)
        pct = round(s * 100.0 / per_page_max)
        total += s
        flag = "OK " if pct >= 90 else ("!! " if pct < 70 else "~  ")
        print("\n%s%-46s %3d%%" % (flag, url.replace(BASE, "") or "/", pct))
        for i in issues:
            print("      - " + i)
            worst.append((url, i))

    # 全站级检查：llms.txt 与 version.json 是否一致
    global_score, global_max = 0, WEIGHT["llms"] + WEIGHT["robots"]
    vj = json.loads(read(VERSION_JSON) or "{}")
    plats = vj.get("platforms", {})
    llms = read(LLMS)
    drift = []
    for key, label in (("windows", "完整版"), ("android", "Android"), ("windows7", "Win7")):
        v = plats.get(key, {})
        if not v.get("version"):
            continue
        if v["version"] not in llms:
            drift.append("%s 版本 %s 未写进 llms.txt" % (label, v["version"]))
        if str(v.get("size", "")) and str(v.get("size")) not in llms.replace(",", "").replace(" ", ""):
            drift.append("%s 体积 %s 未写进 llms.txt" % (label, v.get("size")))
    if not drift:
        global_score += WEIGHT["llms"]
    else:
        print("\n[llms.txt 与 version.json 漂移]")
        for x in drift:
            print("      - " + x)

    robots = read(ROBOTS)
    missing_bots = [b for b in AI_BOTS if b not in robots]
    has_sitemap = "Sitemap:" in robots
    if not missing_bots and has_sitemap:
        global_score += WEIGHT["robots"]
    else:
        print("\n[robots.txt]")
        if missing_bots:
            print("      - 未放行的 AI 爬虫: " + ", ".join(missing_bots))
        if not has_sitemap:
            print("      - 缺 Sitemap 声明")

    sitemap_extra = sm_urls - set(u for _, u in pages)
    if sitemap_extra:
        print("\n[sitemap.xml 有 %d 条已不存在的 URL]" % len(sitemap_extra))
        for u in sorted(sitemap_extra)[:5]:
            print("      - " + u)

    pages_max = per_page_max * len(pages)
    overall = round((total + global_score) * 100.0 / (pages_max + global_max))
    print("\n" + "=" * 74)
    print("  总分 %d / 100   ·   页面级问题 %d 条   ·   llms 漂移 %d 条   ·   robots 缺口 %d 个"
          % (overall, len(worst), len(drift), len(missing_bots)))
    print("=" * 74)
    return overall


# ---------------------------------------------------------------- 同步

def sync():
    """把 version.json 的版本/体积/日期回填到 llms.txt、llms-full.txt。"""
    vj = json.loads(read(VERSION_JSON) or "{}")
    plats = vj.get("platforms", {})
    win = plats.get("windows", {})
    andr = plats.get("android", {})
    win7 = plats.get("windows7", {})
    today = datetime.now().strftime("%Y-%m-%d")

    changed = []

    def bump(path):
        txt = read(path, None)
        if txt is None:
            return
        orig = txt

        # 「当前版本：」整行
        if win.get("version"):
            line = "- 当前版本：v%s，%s 发布" % (win["version"], today)
            txt = re.sub(r"^- 当前版本：.*$", line, txt, flags=re.M)

        # 「体积：」整行
        parts = []
        if win.get("size"):
            parts.append("完整版压缩包 %.1f MB（%s 字节）" % (win["size"] / 1048576.0, format(win["size"], ",")))
        if win7.get("size"):
            parts.append("Win7 分支 %.1f MB（%s 字节）" % (win7["size"] / 1048576.0, format(win7["size"], ",")))
        if andr.get("size"):
            parts.append("Android APK %.1f MB（%s 字节）" % (andr["size"] / 1048576.0, format(andr["size"], ",")))
        if parts:
            txt = re.sub(r"^- 体积：.*$", "- 体积：" + "；".join(parts), txt, flags=re.M)

        # 平台版本号散落处（如「Windows 1.1.3」）
        if win.get("version"):
            txt = re.sub(r"Windows (\d+\.\d+\.\d+)", "Windows " + win["version"], txt)
        if andr.get("version"):
            txt = re.sub(r"Android (\d+\.\d+\.\d+)", "Android " + andr["version"], txt)

        # 包名、章节标题、体积文案、MD5 一次性对齐真源
        def mb(n):
            return "%.1f MB" % (n / 1048576.0)

        for pl, pat in ((win, r"Zaixia-\d+\.\d+\.\d+-win64\.zip"),
                        (andr, r"Zaixia-\d+\.\d+\.\d+-arm64\.apk"),
                        (win7, r"Zaixia-\d+\.\d+\.\d+-win7-x64\.zip")):
            if not pl.get("file"):
                continue
            fixed = re.escape(pl["file"])
            txt = re.sub(pat, lambda m, f=pl["file"]: f, txt)
            if pl.get("size"):
                txt = re.sub(r"(" + fixed + r"（)[0-9.]+ MB，[\d,]+ 字节",
                             lambda m, s=pl["size"]: m.group(1) + mb(s) + "，" + format(s, ",") + " 字节", txt)
                txt = re.sub(r"(" + fixed + r"（)[0-9.]+ MB",
                             lambda m, s=pl["size"]: m.group(1) + mb(s), txt)
            if pl.get("md5"):
                txt = re.sub(r"(" + fixed + r"[^\n]*?MD5：)[0-9a-fA-F]{32}",
                             lambda m, h=pl["md5"]: m.group(1) + h, txt)

        # 无包名的体积文案
        if andr.get("size"):
            txt = re.sub(r"(Android 版（)[0-9.]+ MB", lambda m, s=andr["size"]: m.group(1) + mb(s), txt)
        if win.get("size"):
            txt = re.sub(r"(Windows 安装包（)[0-9.]+ MB", lambda m, s=win["size"]: m.group(1) + mb(s), txt)

        # 章节标题与「现行版本」
        if andr.get("version"):
            txt = re.sub(r"## Android 版（v\d+\.\d+\.\d+，arm64）",
                         "## Android 版（v%s，arm64）" % andr["version"], txt)
        if win.get("version"):
            txt = re.sub(r"现行版本（v\d+\.\d+\.\d+）", "现行版本（v%s）" % win["version"], txt)

        # 段内单行「- MD5：」（紧跟在某端章节下、不带文件名的写法）
        for pl, head in ((andr, r"## Android 版（v[^）]*）"),
                         (win7, r"## Win7 兼容版（[^）]*）"),
                         (win, r"## Windows 版（[^）]*）")):
            if pl.get("md5"):
                txt = re.sub("(" + head + r"[\s\S]{0,700}?- MD5：)[0-9a-fA-F]{32}",
                             lambda m, h=pl["md5"]: m.group(1) + h, txt, count=1)

        # SHA256 空值：直接读包算，不留空（空着等于让 AI 引用一条残缺事实）
        for pl in (win, andr, win7):
            fn = pl.get("file")
            if not fn:
                continue
            src = os.path.join(PKG_DIR, fn)
            if not os.path.exists(src):
                continue
            pat_sha = r"(- " + re.escape(fn) + r" SHA256：)[ \t]*(?=\r?\n)"
            if re.search(pat_sha, txt):
                hh = hashlib.sha256(open(src, "rb").read()).hexdigest()
                txt = re.sub(pat_sha, lambda m, h=hh: m.group(1) + h, txt)

        if txt != orig:
            save(path, txt)
            changed.append(os.path.basename(path))

    bump(LLMS)
    bump(LLMS_FULL)

    if changed:
        print("  sync: 已更新 " + ", ".join(changed))
    else:
        print("  sync: 无需改动（llms.txt 与 version.json 已一致）")
    return changed


# ---------------------------------------------------------------- 生成 sitemap

CHANGEFREQ = {
    "/": ("daily", "1.0"),
    "/download/": ("weekly", "0.9"),
    "/features/": ("weekly", "0.8"),
    "/help/": ("weekly", "0.8"),
    "/changelog/": ("weekly", "0.7"),
    "/docs/": ("monthly", "0.7"),
    "/verify/": ("monthly", "0.5"),
}


def first_image(path):
    """找页面 og:image，没有就拿主图。"""
    html = read(path)
    m = re.search(r'property=["\']og:image["\'][^>]*content=["\']([^"\']+)', html)
    if not m:
        m = re.search(r'content=["\']([^"\']+\.(?:jpg|jpeg|png|webp))["\'][^>]*property=["\']og:image', html)
    return m.group(1) if m else None


def gen():
    pages = all_pages()
    rows = []
    for path, url in pages:
        key = url.replace(BASE, "") or "/"
        if not key.endswith("/") and not key.endswith(".html"):
            key += "/"
        cf, pr = CHANGEFREQ.get(key, ("monthly", "0.6"))
        mtime = datetime.fromtimestamp(os.path.getmtime(path)).strftime("%Y-%m-%d")
        img = first_image(path)
        block = ["  <url>",
                 "    <loc>%s</loc>" % url,
                 "    <lastmod>%s</lastmod>" % mtime,
                 "    <changefreq>%s</changefreq>" % cf,
                 "    <priority>%s</priority>" % pr]
        if img:
            if not img.startswith("http"):
                img = BASE + ("/" + img.lstrip("/"))
            block += ["    <image:image>",
                      "      <image:loc>%s</image:loc>" % img,
                      "    </image:image>"]
        block.append("  </url>")
        rows.append("\n".join(block))

    xml = ('<?xml version="1.0" encoding="UTF-8"?>\n'
           '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"\n'
           '        xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">\n'
           + "\n".join(rows) + "\n</urlset>\n")
    if write_if_changed(SITEMAP, xml):
        print("  gen: sitemap.xml 已重写，%d 条 URL，%d B" % (len(rows), len(xml.encode("utf-8"))))
    else:
        print("  gen: sitemap.xml 无变化（%d 条）" % len(rows))


# ---------------------------------------------------------------- 自动修复

def _first_para(html):
    """取正文第一段纯文本，用于补过短的 description。不编造内容。"""
    body = re.sub(r"<script.*?</script>", "", html, flags=re.S | re.I)
    body = re.sub(r"<style.*?</style>", "", body, flags=re.S | re.I)
    body = re.sub(r"<(head|nav|header|footer)\b.*?</\1>", "", body, flags=re.S | re.I)
    for m in re.finditer(r"<p[^>]*>(.*?)</p>", body, re.S | re.I):
        txt = re.sub(r"<[^>]+>", "", m.group(1))
        txt = re.sub(r"\s+", "", htmllib.unescape(txt)).strip()
        if len(txt) < 30:
            continue
        # 跳过 ASCII 架构图/表格类段落：框线符号多、中文占比低的一律不要
        if re.search(r"[┌┐└┘├┤┬┴┼│─═║╔╗╚╝]", txt):
            continue
        zh = len(re.findall(r"[\u4e00-\u9fa5]", txt))
        if zh < len(txt) * 0.4:
            continue
        return txt
    return ""


def fix_pages():
    """补齐 canonical / OG / twitter / JSON-LD，并修正过短 description。幂等。"""
    changed = []
    for path, url in all_pages():
        html = read(path)
        orig = html
        t = title_of(html) or "在下 Zaixia"
        d = tag(html, "description")

        # 1. description 过短时用正文首段补（截断到 150 字，不硬凑）
        if (not d or len(d) < 40):
            p = _first_para(html)
            if p:
                nd = p[:148]
                if len(nd) > len(d or ""):
                    html = re.sub(r'<meta[^>]*name=["\']description["\'][^>]*>\s*', "", html, flags=re.I)
                    html = html.replace("</head>",
                                        '  <meta name="description" content="%s">\n</head>'
                                        % htmllib.escape(nd, quote=True), 1)
                    d = nd

        # 2. canonical：缺失或指向别处，一律改成自身
        can = re.search(r'<link[^>]+rel=["\']canonical["\'][^>]+href=["\']([^"\']+)', html, re.I)
        if not can or can.group(1) != url:
            html = re.sub(r'<link[^>]*rel=["\']canonical["\'][^>]*>\s*', "", html, flags=re.I)
            html = html.replace("</head>",
                                '  <link rel="canonical" href="%s">\n</head>' % url, 1)

        # 3. OG / twitter：只补缺的，已有的不动
        add = []
        if not tag(html, "og:title", "property"):
            add.append('<meta property="og:title" content="%s">' % htmllib.escape(t, quote=True))
        if not tag(html, "og:description", "property"):
            add.append('<meta property="og:description" content="%s">' % htmllib.escape((d or t)[:160], quote=True))
        if not tag(html, "og:url", "property"):
            add.append('<meta property="og:url" content="%s">' % url)
        if not tag(html, "og:image", "property"):
            add.append('<meta property="og:image" content="%s/og.jpg">' % BASE)
        if not tag(html, "twitter:card"):
            add.append('<meta name="twitter:card" content="summary_large_image">')
        if not tag(html, "twitter:title"):
            add.append('<meta name="twitter:title" content="%s">' % htmllib.escape(t, quote=True))
        if not tag(html, "twitter:image"):
            add.append('<meta name="twitter:image" content="%s/og.jpg">' % BASE)
        if add:
            html = html.replace("</head>", "\n".join("  " + x for x in add) + "\n</head>", 1)

        # 4. JSON-LD：docs 页给 TechArticle + BreadcrumbList
        if not jsonld_blocks(html):
            is_doc = "/docs/" in url
            parts = url.replace(BASE, "").strip("/").split("/")
            crumbs = [{"@type": "ListItem", "position": 1, "name": "首页", "item": BASE + "/"}]
            pos = 2
            acc = ""
            for seg in parts:
                if not seg or seg.endswith(".html") and seg == "index.html":
                    continue
                acc += "/" + re.sub(r"\.html$", "/", seg)
                crumbs.append({"@type": "ListItem", "position": pos,
                               "name": "文档" if seg == "docs" else re.sub(r"\.html$", "", seg),
                               "item": BASE + acc if acc.endswith("/") else BASE + acc + "/"})
                pos += 1
            graph = [{
                "@type": "TechArticle" if is_doc else "WebPage",
                "headline": t,
                "description": (d or t)[:200],
                "url": url,
                "inLanguage": "zh-CN",
                "author": {"@type": "Person", "name": "Holin"},
                "publisher": {"@type": "Organization", "name": "在下 Zaixia", "url": BASE + "/"},
            }, {"@type": "BreadcrumbList", "itemListElement": crumbs}]
            block = ('  <script type="application/ld+json">\n%s\n  </script>\n'
                     % json.dumps({"@context": "https://schema.org", "@graph": graph},
                                  ensure_ascii=False, indent=2))
            html = html.replace("</head>", block + "</head>", 1)

        if html != orig:
            save(path, html)
            changed.append(url.replace(BASE, "") or "/")

    print("  fix: 修改 %d 个页面%s" % (len(changed), "" if not changed else " — " + ", ".join(changed)))
    return changed


def fix_robots():
    """把缺的 AI 爬虫按现有格式补进 robots.txt。"""
    txt = read(ROBOTS)
    missing = [b for b in AI_BOTS if b not in txt]
    if not missing:
        print("  fix: robots.txt 已覆盖全部 %d 个 AI 爬虫" % len(AI_BOTS))
        return False
    block = []
    for b in missing:
        block += ["", "User-agent: " + b, "Allow: /",
                  "Disallow: /download/*.zip", "Disallow: /download/*.apk", "Disallow: /download/*.crx"]
    marker = "\nSitemap:"
    if marker in txt:
        txt = txt.replace(marker, "\n".join(block) + marker, 1)
    else:
        txt = txt.rstrip() + "\n" + "\n".join(block) + "\n"
    if "Sitemap: https://www.zaixia.org/llms.txt" not in txt:
        txt = txt.rstrip() + "\nSitemap: https://www.zaixia.org/llms.txt\n"
    save(ROBOTS, txt)
    print("  fix: robots.txt 补 %d 个 AI 爬虫 — %s" % (len(missing), ", ".join(missing)))
    return True


def ping_indexnow(urls=None):
    """把 sitemap 里的 URL 推给 IndexNow（Bing / Yandex / Naver / Seznam 共用）。
    无需账号，靠站点根目录的 <key>.txt 验签。百度不在 IndexNow 体系内。"""
    key = None
    for fn in os.listdir(ROOT):
        if re.fullmatch(r"[0-9a-f]{8,128}\.txt", fn):
            key = fn[:-4]
            break
    if not key:
        print("  ping: 根目录找不到 IndexNow key 文件，跳过")
        return False
    if urls is None:
        sm = read(SITEMAP)
        urls = re.findall(r"<loc>([^<]+)</loc>", sm)
    if not urls:
        print("  ping: sitemap 无 URL，跳过")
        return False
    body = json.dumps({
        "host": BASE.split("//")[1],
        "key": key,
        "keyLocation": "%s/%s.txt" % (BASE, key),
        "urlList": urls,
    }).encode("utf-8")
    req = urllib.request.Request("https://api.indexnow.org/indexnow", data=body,
                                 headers={"Content-Type": "application/json; charset=utf-8"})
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            print("  ping: IndexNow 提交 %d 条 URL，HTTP %s" % (len(urls), r.status))
            return True
    except urllib.error.HTTPError as e:
        print("  ping: IndexNow 返回 HTTP %s %s" % (e.code, (e.read() or b"")[:200]))
    except Exception as e:
        print("  ping: IndexNow 请求失败 %s" % e)
    return False


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else "audit"
    if cmd == "fix":
        sync()
        fix_pages()
        fix_robots()
        gen()
        print()
        audit()
    elif cmd == "ping":
        ping_indexnow()
    elif cmd == "audit":
        audit()
    elif cmd == "sync":
        sync()
    elif cmd == "gen":
        gen()
    elif cmd == "all":
        sync()
        gen()
        print()
        audit()
    else:
        print(__doc__)


if __name__ == "__main__":
    main()
