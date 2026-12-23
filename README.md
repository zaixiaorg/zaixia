<div align="center">

<img src="https://www.zaixia.org/assets/screenshot/logo.png" width="96" alt="Zaixia">

**简体中文** · [繁體中文](README.zh-TW.md) · [English](README.en.md)

# 在下 · Zaixia

**把下载交给在下**

一个把「下载」这件事做完整的开源多协议下载器

Windows 桌面端 · Android 客户端 · Linux 内核版 · 浏览器扩展 · 官网与内容管理系统

[官网](https://www.zaixia.org) · [下载](https://www.zaixia.org/download/) · [更新日志](https://www.zaixia.org/changelog/) · [帮助中心](https://www.zaixia.org/help/)

<p>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-GPL--3.0-2563EB" alt="license"></a>
  <a href="https://github.com/zaixiaorg/zaixia/stargazers"><img src="https://img.shields.io/github/stars/zaixiaorg/zaixia?color=2563EB" alt="stars"></a>
  <img src="https://img.shields.io/badge/platform-Windows%20%7C%20Android%20%7C%20Linux%20%7C%20Chrome-2563EB" alt="platform">
</p>
</div>

---

## 最近更新

**Win7 1.0.8 · 2026-12-24（网络档位分级同步到 Win7 分支）**：Win7 用的 gopeed v1.5.2 老内核此前只有「有线 / Wi-Fi 二分」的粗定档，Wi-Fi 最高 16 连接。这版把桌面与安卓那套按往返延迟分级的规则搬了过来：Wi-Fi 在 RTT ≤30ms 且三个探测目标全通时放开到 32 连接 / 并发 8，移动网络按延迟分三档，壳层上报 `unknown` 不再被当成结论。实测本机 `effective=aggressive`、`rttMs=16`、`httpConns=32`、`maxRunning=8`。内核顺手用 `-s -w` 裁剪，包体从 14.7 MB 降到 13.8 MB。

**Android 1.3.12 · 2026-12-24（移动网络不再被当 2G + 首帧 -75% + 剧集选集连播）**：三件事一起做。① 内核网络档位原来只要判成「移动网络」就一律进保守档（8 连接 / 并发 3），完全不看延迟，5G 上 RTT 15ms 也按 2G 对待；现在按往返延迟分级：≤50ms 走标准档（16/5）、≤120ms 保守档、>120ms 才按 3G 处理，Wi-Fi 在 RTT ≤30ms 且探测全通时放开到 32 连接 / 并发 8。同时修掉「启动几秒后自己降档」——系统上报链路类型先是 `unknown` 时旧逻辑当成有效值直接判保守档。② 四个页签从一次性同步加载改成按需加载，同设备实测启动 3417ms → 868ms（-75%），丢帧 144 → 31，内核就绪约 1 秒（原约 6 秒）。③ 电视剧 / 多集番剧可以选集了：即播页一行一个任务，多集显示「共 N 集（第 1 集起）」并给「选集」按钮，播放页新增「下一集」且播完自动续播；集号识别覆盖 `S01E03` / `第05集` / `第12话` / `EP08` / `07.剧名` / `[03]` / `- 07 -`，会先剔掉分辨率与编码片段（19 项用例全过）。包 33,589,818 B，code 25，覆盖安装保留任务与记录。

**桌面 1.1.7 + 扩展 1.1.0 · 2026-12-24**：桌面吃到同一份网络档位分级内核，本机实测 `httpConns` 16 → 32、`maxRunning` 5 → 8。扩展 1.1.0 补齐页面里的磁力链与 `.torrent` 链接嗅探，并且从此只发 ZIP——签名私钥在早期清理中丢失，重建会让扩展 ID 变化逼已装用户重装，Chrome 官方版本本身也不接受商店外 CRX。

**官网首页示意与仓库截图重拍（2026-12-23，界面）**：首页那张客户端图原来只截到窗口上半截（1200×600 裁切），放大看像"没截完"。现在换成真实运行的 1.1.6 客户端整窗截图（1500×765，标题栏、队列、存储统计、状态栏都在），官网首页与仓库截图（`assets/screenshot/homepage.png`，2880×1937）同步换图，hero 容器也从"底部开口"改成四角圆角的完整窗口卡片。顺带修掉顶栏速度曲线在速率平稳时被填成一整块橙色的问题：波动小于 10% 时只描线不填充。

**1.0.7 · 2026-12-24（Win7）**：Win7 分支终于补上桌面 1.1.6 那一代的 Range 降级。此前同一类源站在 Win7 上直接判 `server ignored HTTP range request` 失败，现在并行阶段识别到就全停、删半成品、连接数钉成 1 从头重下；源站永久忽略 Range 时单连接顺序落盘兜底。探针实测：4 连接建 8 MB 任务 → 降级 → `done`，落地逐字节一致；回归用例 `TestDownloader_ParallelRangeIgnoredRestartsSequentially` 进工程。顺带修正外壳版本号（上版自报 1.0.6 / 10005，与 version.json 的 10006 不一致，检查更新会误提示）。

**三端同批（2026-12-23）**：桌面 `1.1.6`、安卓 `1.3.11`、Linux `1.1.5` 都吃到了同一个内核修复——「并发阶段源站忽略 Range 时不再判死任务」。安卓侧真机级验证：本地「前两个 Range 正常、之后一律 200」源站，8 MB 任务 4 连接发起 → 完成、MD5 与源逐字节一致；同一台机器上此前卡在 0 B 的 `lr-108.tar.gz` 这次完整下完（25,435,098 B）。Linux 侧在 Ubuntu 22.04 x86_64 实跑，`/api/v1/info` 回 `1.1.5`。

**1.1.6 · 2026-12-23（桌面）**：修「同一个链接，有时候能下、有时候直接失败」。部分 CDN 与鉴权对象存储单连接守规矩、一并发就忽略 `Range` 直接回 `200` 全量，内核原来的守卫把这种情况判成整任务失败，重试永远不恢复。现在并行阶段识别到 Range 被忽略，先整洁停掉全部连接、删半成品、把连接数钉成 1，重新探测大小与断点后单连接续下；降级每任务只做一次，坏源不会空转。已验证：本地「前两个 Range 正常、之后一律 200」的源站，8 MB 任务 4 连接发起，任务正常完成、落地 MD5 `ba5b4ec4…` 与源逐字节一致，日志有 `origin ignored byte ranges while parallel, restarting sequentially`；回归用例 `pkg/download/range_parallel_test.go` 覆盖同场景。

**1.1.5 · 2026-12-23（桌面）**：连接数与并发不再是一套固定值。启动探一次链路类型（有线 / Wi-Fi / 移动网）和延迟，落进保守 8 / 标准 16 / 激进 32 三档，设置里能手动锁；探测目标从 TCP 53 换成 443，53 端口被运营商封掉会把正常网络误判成受限；用户手改过的连接数不再被自动定档覆盖。同日热修：内置内核此前把 /api/v1/info 的版本报成 dev，改成编译期注入 + 启动参数双通道，壳拉起或直接双击内核都回 1.1.5。

**1.3.10 · 2026-12-23（安卓）**：修 1.3.9「内核启动中…」一直转圈。根因不在内核逻辑，在打包方式——那一版用 `-buildmode=c-shared` 编成了共享库（`Entry 0x0`、没有 `PT_INTERP`），安卓 exec 直接拒绝，Java 侧只轮询端口、把异常吞掉，界面就只能一直等。1.3.10 改回可执行 PIE（`Entry 0x1D81160` + `/system/bin/linker64`），并在 `tools/build_core_android.ps1` 里加了 ELF 校验，编错直接不出包；App 侧增加拉起前 ELF 自检、进程早退检测与失败原因回显（`Core.lastError()`），内核输出落 `files/core-boot.log`。已在 Android 14 / x86_64 干净安装实测：内核 1.5 秒就绪、真实 HTTP 任务下完并校验落地。

**1.3.9 · 2026-12-23（安卓）**：修掉一个真缺陷——安卓给应用进程的权限读不到网卡名，内核拿到的链路类型永远是 `unknown`，档位判断等于没生效。现在由 App 用系统接口判定链路后回传内核；「我的」页新增「网络档位」入口，换网自动重算。同日热修：内置内核不再报 dev，与 App 的 1.3.9 对齐。

**1.1.4 · 2026-12-23（Linux）**：tar.gz 补上 `start.sh`——README 一直让执行这个文件，包里以前没有。内核与桌面同源，档位自适应同样生效，deb 依赖只有 `ca-certificates`。同日热修：/api/v1/info 报 1.1.4，install.sh 里的校验值同步更新。

**1.0.6 · 2026-12-23（Win7）**：Win7 分支（内核 gopeed v1.5.2 / Go 1.20）补齐同一套档位逻辑与手动锁档。

**1.1.4 · 2026-12-23（桌面）**：删大任务不再卡十几秒（6.5 GB 电驴任务实测 29 ms 返回、2 秒内消失）；建任务选项写错 `opt` 时不再静默丢设置；文件清理失败不再让任务「复活」。

完整逐条记录见 [CHANGELOG.md](CHANGELOG.md)，内核改造见 [core/patches](core/patches/)。

---

## 这是什么

在下一开始只是「给自己用的下载器」，后来棱角磨平了就成了现在这样：**一个不设速度上限、不塞广告、不做会员的多协议下载工具**，配一套自己的官网和内容后台。

市面上不缺下载器，缺的是两个东西：**速度不被故意卡住**，以及**搜索资源时能一步到位**。在下的取舍就围绕这两点：

- 下载不做任何人为限速，能跑多快取决于你的带宽和种子的健康度；
- 找资源不用来回跳站点，磁力检索、在线即看、资源库三个入口就在搜索页里。

项目由四部分组成，全部在本仓库：

| 模块 | 技术栈 | 说明 |
|---|---|---|
| `desktop/` | C# / .NET 8 + WebView2 | Windows 桌面壳：窗口、悬浮小窗、托盘、自动更新 |
| `android/` | Java 17 + Media3 | Android 客户端：原生界面、边下边播、一键搜索 |
| `extension/` | Manifest V3 | 浏览器扩展：链接嗅探与下载接管 |
| `site/` | 静态 HTML + PHP 8 | 官网页面 + 内容后台（文章、数据大屏、素材库、推送） |

> 下载内核（BT/DHT/ED2K/HTTP 并发）源码已完整收录于 [`core/`](core/)，Windows 7 分支版本见 [`win7/`](win7/)，构建方式见各目录 README。内核源自 [Gopeed](https://github.com/GopeedLab/gopeed) 并做过大量针对性改造，因此**本仓库整体遵循 GPL-3.0**，详见 [LICENSE](LICENSE)。

## 功能

**下载**

- 多协议：HTTP / HTTPS、BitTorrent、磁力链接、云盘分享链接
- 多任务并发、分片下载、断点续传、失败自动重试
- 任务级限速开关（默认不限速）、做种管理、tracker 批量导入
- 下载完成可「边下边播」，安卓端直接拉起播放器看未下完的视频

**找资源**

- 一键搜索：磁力聚合检索（BitSearch / Knaben 多源聚合）
- 「磁力下载 / 在线即看 / 资源库」三个页签，同一份结果三种用法
- 站外直达：内置常用磁力站入口，点一下用系统浏览器打开，本站不代理别人的页面
- 资源库：入库资源带健康度（做种数、是否可播），失效自动标记
- 站内搜索热词：客户端搜索框的真实输入按近 7 天聚合（缓存 10 分钟），大屏热词榜与搜索推荐同一口径，不搬运外部榜单

**桌面体验**

- 悬浮小窗：右上角常驻，显示实时速度与进度
- 浏览器接管：点磁力/直链自动交给在下，不用复制粘贴
- 自动更新：增量校验 + 静默替换，更新完不再重复提示

**内容站点**

- 官网：产品页、下载页、帮助中心、更新日志、博客长尾文章
- 后台：文章管理、App 数据大屏（在线/地域/机型/版本/事件）、素材库（RSS 采集 + 相关性过滤）、定向推送、留言、友链

## 界面

官网首页只放结论——首屏定调、三条主卖点、下载入口、开源信任条；能力矩阵、规格、吞吐边界、界面、插件与技术问答在 [功能与规格](https://www.zaixia.org/features/) 页，首页只留导流入口。

| Windows 桌面端 | Android 客户端 |
|---|---|
| <img src="https://www.zaixia.org/assets/screenshot/desktop.png?v=20261223" width="420"> | <img src="https://www.zaixia.org/assets/screenshot/android.png?v=20261224" width="220"> |

Android 1.3.12 实拍（1080×2340，左起：搜索聚合、即播、我的）：

<img src="https://www.zaixia.org/assets/screenshot/android-flows.png?v=20261224" width="860">

番剧与多集剧集的选集：一个任务里按集切换，不必等下完再播（图上是一个 3 集任务的分集列表与单集体积）：

<img src="https://www.zaixia.org/assets/screenshot/android-series.png?v=20261224" width="300">

官网首页（改版后只放结论，能力矩阵与规格细节在 [功能与规格](https://www.zaixia.org/features/) 页）：

<img src="https://www.zaixia.org/assets/screenshot/homepage.png?v=20261223b" width="860">

后台数据大屏（设备、地域、事件、版本分布一屏看完）：

<img src="https://www.zaixia.org/assets/screenshot/admin-dashboard.png" width="860">

## 快速开始

不想编译，直接用现成安装包。两条下载通道任选，文件完全一致：

- **[GitHub Releases](https://github.com/zaixiaorg/zaixia/releases)**：海外与直链友好的首选。每个端一个独立 tag，GitHub 页面上标的「Latest」只代表最近发布的那一端，按下面表格里的文件名进对应 Release
- **[官网下载页](https://www.zaixia.org/download/)**：国内访问更快

| 端 | 文件 | GitHub 下载 | 官网下载 |
| --- | --- | --- | --- |
| Windows 10 / 11（x64） | Zaixia-1.1.7-win64.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.1.7/Zaixia-1.1.7-win64.zip) | [官网](https://www.zaixia.org/download/Zaixia-1.1.7-win64.zip) |
| Windows 7 SP1（x64） | Zaixia-1.0.8-win7-x64.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.0.8/Zaixia-1.0.8-win7-x64.zip) | [官网](https://www.zaixia.org/download/Zaixia-1.0.8-win7-x64.zip) |
| Android 7.0+（arm64） | Zaixia-1.3.12-arm64.apk | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.3.12/Zaixia-1.3.12-arm64.apk) | [官网](https://www.zaixia.org/download/Zaixia-1.3.12-arm64.apk) |
| Chrome / Edge 88+ 扩展 | Zaixia-BrowserExt-1.1.0.zip | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/ext-v1.1.0/Zaixia-BrowserExt-1.1.0.zip) | [官网](https://www.zaixia.org/download/Zaixia-BrowserExt-1.1.0.zip) |
| Linux x86_64（deb 包） | zaixia_1.1.5_amd64.deb | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.1.5-linux/zaixia_1.1.5_amd64.deb) | [官网](https://www.zaixia.org/download/zaixia_1.1.5_amd64.deb) |
| Linux x86_64（内核包） | zaixia-linux-amd64.tar.gz | [Releases](https://github.com/zaixiaorg/zaixia/releases/download/v1.1.5-linux/zaixia-linux-amd64.tar.gz) | [官网](https://www.zaixia.org/download/zaixia-linux-amd64.tar.gz) |

版本清单接口（客户端自动更新用）：`https://www.zaixia.org/api/version.json`

## 从源码构建

### Windows 桌面壳

需要 .NET 8 SDK、WebView2 Runtime（Win10/11 自带）。

```powershell
cd desktop
dotnet build -c Release
# 产物：bin\Release\net8.0-windows\Zaixia.exe
```

壳只负责窗口与更新，下载内核需要放在同目录的 `zaixia-core.exe`（见下方「内核」）。

### Android 客户端

需要 JDK 17、Android SDK 35、NDK 27、Gradle 8.7。

内核必须先编好并放进 `app/src/main/jniLibs/arm64-v8a/libzaixia-core.so`。**这里有一个踩过的坑**：内核是当可执行文件用 `ProcessBuilder` 拉起来的，不是 JNI 库，所以必须用 `-buildmode=pie` 编译：

```bash
# F:\ai\tools\build_core_android.ps1 做的就是这件事（arm64 / x86_64 换 -Abi 即可）
GOOS=android GOARCH=arm64 CGO_ENABLED=1 \
CC=$NDK/aarch64-linux-android24-clang CXX=$NDK/aarch64-linux-android24-clang++ \
CGO_LDFLAGS="-landroid -llog" \
go build -buildmode=pie -trimpath -ldflags "-s -w -X main.buildVer=1.3.10" \
  -o app/src/main/jniLibs/arm64-v8a/libzaixia-core.so .
```

编完必须校验，否则出来的包一定起不来：

```bash
llvm-readelf -h libzaixia-core.so | grep 'Entry point'   # 必须是 0x...，不能是 0x0
llvm-readelf -l libzaixia-core.so | grep interpreter     # 必须出现 /system/bin/linker64
```

`-buildmode=c-shared` 产出的是共享库（Entry=0、无 INTERP），安卓 exec 会 ENOEXEC，表现为界面一直「内核启动中…」。`extractNativeLibs` 与 `useLegacyPackaging` 也必须为 true，内核才会被真实解压到 `nativeLibraryDir` 并带上执行位。

```bash
cd android
./gradlew assembleRelease
# 产物：app/build/outputs/apk/release/app-release.apk
```

发布签名走环境变量，密钥文件不进仓库：

```bash
export ZX_KEYSTORE=/path/to/keystore.jks
export ZX_STORE_PASS=****** ZX_KEY_ALIAS=****** ZX_KEY_PASS=******
```

调试编译不需要签名配置；跑 x86_64 模拟器时加 `-Pabis=x86_64` 单独出一份测试包（正式包只发 arm64，内核 56MB，多一个 ABI 就翻倍）。

### 内核

内核源码就在本仓库 [`core/`](core/)，Go 编写，`go build` 出 `zaixia-core.exe` / `zaixia-core`。桌面端与安卓端共用同一个内核，
任务字段（`status` / `speed` / `progress` / `peers`）两端同名同义。

```bash
cd core
git clone https://github.com/GopeedLab/gopeed ../gopeed-src   # 依赖按上游获取，仓库不重复分发
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags "-s -w" -o zaixia-core.exe .
```

细节与 `replace` 处理见 [`core/README.md`](core/README.md)。

内核通过本地 HTTP + WebSocket 提供任务接口，壳与客户端都只连 `127.0.0.1`，不监听公网。

### Linux 版

和 Windows 版同一套内核、同一套界面。装法有四种，详细步骤见 [Linux 安装指南](https://www.zaixia.org/docs/install.html) 或 [`docs/install.md`](docs/install.md)：

```bash
# ① 一键脚本（Debian / Ubuntu / Deepin / UOS / Fedora / Arch 等）
curl -fsSL https://www.zaixia.org/download/install.sh | sudo bash

# ② deb 包
sudo apt install ./zaixia_1.1.4_amd64.deb

# ③ 没 sudo：装进 ~/.local
bash install.sh --user
```

装完从应用菜单打开「在下 Zaixia」就是一个独立窗口（借系统已有的 Chromium 系浏览器以应用模式打开，无地址栏），也可以敲 `zaixia`，或在浏览器点磁力链接直接唤起。卸载用 `zaixia-uninstall`。

自己编译内核（单文件静态二进制，不依赖桌面环境，适合服务器 / NAS）：

```bash
cd core
CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath \
  -ldflags "-s -w -X github.com/GopeedLab/gopeed/pkg/base.Version=1.1.5" \
  -o zaixia-linux-amd64 .
```

跑起来后浏览器打开 `http://127.0.0.1:18930`。发布包里附了 `start.sh`，可用 `PORT` / `ADDR` 环境变量改端口与监听地址。deb 的构造方式见 [`docs/build.md`](docs/build.md#4-linux-打包)。

### 站点与后台

纯静态页 + PHP 8，无框架、无 Composer 依赖，扔到任意支持 PHP 的虚拟主机即可：

```
site/                  # 站点根目录
├── features/          # 功能与规格（首页拆出的详情页）
├── index.html         # 首页（静态，友链由后台写入标记区）
├── help/ download/ changelog/ blog/   # 内容页
├── admin/             # 后台入口（部署后请改成你自己的随机目录名）
└── api/               # version.json、埋点上报、搜索聚合
```

- 后台首次访问按提示设置管理员账号，数据落在 SQLite（`/tmp/zaixia-data`，可改）。
- 采集与体检走 URL 触发的计划任务：`admin/cron.php?k=<后台生成的密钥>`，因为多数虚拟主机禁用了 `exec`。
- **部署前务必**把 `site/admin/` 改成随机目录名（例如 `zx-a1b2c3`），这是第一层防护，密码是第二层。

## 目录结构

```
zaixia/
├── core/                  # 下载内核（Go）★ 三端共用，源码在此
│   ├── main.go            # 入口 + HTTP/JSON 控制面
│   ├── store*.go          # 任务持久化、断点续传
│   ├── ratelimit.go       # 全局限速与调优
│   ├── peers.go upnp.go   # BT Peer 观测、端口映射
│   ├── quark_peek.go      # 夸克分享预解析
│   └── track*.go          # 使用统计（可关）
├── desktop/               # Windows 桌面壳（C# / WPF + WebView2）
│   ├── Program.cs         # 入口、单实例、命令行参数
│   ├── ShellForm.cs       # 主窗口、导航拦截、截图与调试参数
│   ├── FloatForm.cs       # 悬浮小窗
│   ├── LibWebForm.cs      # 资源库窗口
│   ├── Updater.cs         # 自动更新
│   └── Backend.cs         # 内核进程拉起与健康检查
├── android/               # Android 客户端（Java）
│   ├── app/src/main/java/com/holin/zaixia/
│   │   ├── core/          # 内核进程管理、任务、搜索聚合
│   │   ├── ui/            # 原生界面（下载、搜索、即播、我的）
│   │   ├── player/        # ExoPlayer 边下边播
│   │   └── util/          # 埋点、存储、网络
│   └── core/              # 内核二进制落位目录（构建时放入）
├── extension/             # 浏览器扩展（MV3）
├── win7/                  # Windows 7 分支（1.0.7 线，.NET Framework 4.8）
│   ├── core/              # Win7 内核源码
│   └── desktop/           # Win7 桌面壳
├── site/                  # 官网 + 后台
│   ├── admin/             # 后台（PHP，单文件路由 + inc/ 面板）
│   ├── api/               # 公开接口
│   └── assets/            # 样式、图标、地图数据
├── docs/                  # 架构、构建、部署文档
└── assets/screenshot/     # 截图
```

## 设计取舍

几个刻意的决定，写在前面省得被问：

1. **不做速度上限**。会员限速是行业惯例，但这个项目不靠它挣钱，所以不设。
2. **不碰隐私数据**。只采集设备型号、系统版本、匿名设备号、粗粒度地域（IP 库本地解析，不外发第三方），不采集通讯录、相册、位置、剪贴板。埋点可在客户端关闭。
3. **搜索结果不做导流**。「地址发布页」「收藏不迷路」这类条目在服务端就被过滤掉，不占结果位。
4. **后台用单文件路由 + 面板分离**。虚拟主机上没有 Composer、没有 `exec`，能跑起来的方案就是最简方案。
5. **安装包不进 Git**。二进制走 Releases 与官网直链，仓库只留源码。

## 参与

- 提 Issue 请写清楚：平台、版本号（设置页可复制）、复现步骤、期望结果。
- 提 PR 请一个 PR 只做一件事，涉及界面的附截图。
- 安全问题请勿公开提 Issue，发邮件到 `imholin@foxmail.com`。

## 协议与致谢

本项目采用 **双许可（Dual Licensing）**：

- **开源许可 · GPL-3.0-or-later**（见 [LICENSE](LICENSE)）
  个人使用、学习研究、企业内部自用、二次开发，全部免费。对外分发（含修改后再发布）必须同样以 GPL-3.0 开源，并保留原作者署名与版权声明。
- **商业许可**（见 [COMMERCIAL.md](COMMERCIAL.md)）
  把本项目代码（含片段）集成进**闭源商业产品、SaaS 服务、硬件固件**而不公开源代码的，必须另行取得商业授权。未经授权闭源商用即构成著作权侵权。

> 一句话：**个人随便用，企业闭源用要买授权，开源分发继续免费。**

- 内核基于 [Gopeed](https://github.com/GopeedLab/gopeed)（GPL-3.0）改造，感谢原作者。
- 地图数据来自 [ECharts](https://echarts.apache.org/) 官方 GeoJSON，地理库为纯真 IP 库（离线解析）。
- 图标与界面视觉：Holin。

## 免责声明

本项目仅提供下载传输能力，不存储、不索引、不分发任何受版权保护的内容。资源检索结果来自第三方公开索引，使用者应自行确保下载行为符合所在地法律法规与版权要求。因使用本软件产生的任何后果由使用者自行承担。

<div align="center">

**在下 · Zaixia** — 由 [Holin](https://github.com/zaixiaorg) 维护

</div>
