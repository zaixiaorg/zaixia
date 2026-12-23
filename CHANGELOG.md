# 更新日志 · Changelog

按版本倒序。每条写清楚**改了什么、为什么改、影响谁**，不写"优化体验"这类空话。
内核与客户端分开列，官网改动单独标 `site`。

---

## Win7 1.0.8 — 2026-12-24（同步网络档位分级）

包：`Zaixia-1.0.8-win7-x64.zip` · 14,437,111 B · `2d70cb9e270d105987133be97e1c085d` · 壳版本 1.0.8.0 · SHA256 `c652e4d4eeeaf2da32c8fc637b4c4e4b1e3175718736e809c960516fc36bd5f1`。

- `netadapt.go` 与桌面 / 安卓同一套定档规则：`cellular` 按 RTT 分级（≤50ms 标准档、≤120ms 保守档、>120ms 按 3G），`wifi` 在 `rtt ≤30ms 且 reachable == total` 时放开 `aggressive`（32 / 8）
- `linkKindOf`：`hint == "unknown"` 当无信息处理，修掉「同一条网络每次启动档位不同」
- 实测：本机 `--port 18940` 启动后 `/api/app/netprofile` 返回 `effective=aggressive, link=wifi, rttMs=16, reachable=3/3, httpConns=32, maxRunning=8`；旧版同网络只给标准档 16 / 5
- 内核改用 Go 1.20.14 编译并 `-s -w` 裁剪，exe 25,837,056 B（1.0.7 为 28,291,584 B），压缩包缩到 13.77 MB

## Android 1.3.12 — 2026-12-24（网络档位分级 + 首帧优化 + 剧集选集连播）

包：`Zaixia-1.3.12-arm64.apk` · 33,589,818 B · `6a0dbe3b2972eda3e7e93809c1fd2272` · versionCode 25 · 仅 arm64-v8a。

- `netadapt.go` `decideNetMode`：`cellular` 分支原来不看延迟一律 `conservative`（8 连接 / 并发 3），5G 上 RTT 15ms 也按 2G 用。改为按 RTT 分级：≤50ms → `standard`（16/5，5G / 优质 4G），≤120ms → `conservative`（4G），>120ms → `conservative`（3G / 弱信号）。依据：3G 握手 150–300ms、4G 40–100ms、5G 10–40ms
- `netadapt.go` `wifi` 分支：新增 `rtt ≤30ms 且 reachable == total` → `aggressive`（32 连接 / 并发 8），超 30ms 退回 `standard`，>100ms `conservative`
- `netadapt.go` `linkKindOf`：`hint == "unknown"` 不再当有效值，按接口名继续推断。修掉「启动几秒后自己降档」（首次 `unknown→standard`、随后上报 hint 变 `cellular→conservative`）
- `MainActivity.java`：四个页签改 `slots` 懒加载（`create(int)` / `downloadPage()` 工厂），`onCreate` 认领旋转与进程回收后返回的实例防重复 add，`show()` 补 `isAdded()` 分支。同设备实测 `Davey! duration` 3417ms → 868ms（-75%），`Skipped frames` 144 → 31，内核就绪 ~1000ms（原 ~6000ms）
- `util/Episodes.java`（新增）：集号识别 6 条正则按确定度排序（`SxxExx` → `第N集/N话` → `EP/E` → `[NN]` → `NN.名字` → `- NN -`），先用 `NOISE` 剔掉 2160p / 1080p / x265 / HEVC / WEB-DL / 10bit 等片段；`sorted()` 有号升序、无号排后
- `ui/PlayAdapter.java` / `ui/PlayFragment.java`：即播页从「一文件一行」改为「一任务一行」，多集显示「共 N 集（第 1 集起）」+「选集」弹窗（集号 / 文件名 / 大小）；接口 `onPlay → onOpen`
- `player/PlayerActivity.java` + `activity_player.xml`：新增 `startSeries()` / `playNext()` / `switchTo()`，`STATE_ENDED` 自动连播，`btnNext`（「下一集」，单片隐藏），标题输出「剧名 · 第 3 集（3/12）」
- 验证：`EpTest` 19 项用例全过（`S01E03→3`、`第05集→5`、`第12话→12`、`EP08→8`、`07.剧名→7`、`[03]→3`；`Show.1080p` / `Movie.2023.2160p.HDR.x265` / `Soundtrack.AC3.10bit.flac` 全部 `-1` 不误判）；模拟器 `wlt30` 用本地 3 集种子（infohash `aa8bc768513a56a03c1df5be153bd5da9cf5cc4d`）实测「共 3 集」+ 选集面板可用

## 桌面 1.1.7 — 2026-12-24（内核同步网络档位分级）

包：`Zaixia-1.1.7-win64.zip` · 30,973,243 B · `4cab386d8293294ea28bf1361b8c349e` · 壳版本 1.1.7.0。

- 内核与 Android 1.3.12 同一份：`decideNetMode` 按 RTT 分级，`wifi` 在 `rtt ≤30ms` 且三目标全通时放开到 `aggressive`（32 / 8）
- 保留 1.1.6 的 Range 降级（并发阶段被忽略 Range 时全停后单连接重下，每任务只降一次）
- 实测：本机 `/api/app/netprofile` 由 `effective=standard, httpConns=16, maxRunning=5` 变为 `effective=aggressive, httpConns=32, maxRunning=8, rttMs=14, reachable=3/3`

## 扩展 1.1.0 — 2026-12-24（磁力与 .torrent 页面嗅探，只发 ZIP）

包：`Zaixia-BrowserExt-1.1.0.zip` · 53,091 B · `be732fe711af7b70d67c751052bdbd1d` · MV3。

- `content.js` 扫页面磁力链与 `.torrent` 链接，命中角标提示，一键进在下下载
- 1.1.0 起只发 ZIP，不再发 CRX：签名私钥在早期清理中丢失，重建会让扩展 ID 变化导致已装用户重装；Chrome 官方版本也拒装商店外 CRX
- 安装：解压 → `chrome://extensions` 开开发者模式 → 加载已解压的扩展程序

## Win7 1.0.7 — 2026-12-24（补上 Range 降级，与桌面 1.1.6 对齐）

包：`Zaixia-1.0.7-win7-x64.zip` · 15,413,041 B · `40bbb01fb2d3481a33eeb97d82145860` · code 10007 · SHA256 `afef9fd584c7497fc451253b634d508004c4825c9254d0a7915bb5842c5b353e`。

- Win7 内核（gopeed v1.5.2 / Go 1.20）此前缺整代 HTTP 分块逻辑，并发阶段源站忽略 `Range` 回 `200` 全量时直接判 `server ignored HTTP range request` 失败
- `internal/protocol/http/fetcher.go`：新增 `ErrRangeIgnored`，带 Range 却收 200 时关闭 body 并上交该错误，不重试；单 chunk 覆盖全文件时改为顺序落盘兜底（源站永久忽略 Range 也能下完）
- `pkg/download/downloader.go`：`watch()` 接入降级；新增 `demoteTaskToSequential` / `resetTaskFetcherWithConnections` / `httpExtraWithConnections`，降级时删半成品、清断点、连接数钉 1、重建 fetcher 从头下，`atomic.Bool` 保证每任务只降一次
- 回归用例 `pkg/download/range_parallel_test.go`：8 MB payload、首个 Range 给 206 其余回 200、4 连接建任务 → 断言状态 `done`、连接数降为 1、落盘逐字节一致
- 探针实测：触发日志 `origin ignored byte ranges while parallel, restarting sequentially`，落地 8,388,608 B，MD5 `0ffb66f31c801e87e3338b9e387d6cb0` 与源一致
- 外壳版本号修正：`Updater.cs` 的 `VER/CODE` 由 `1.0.6 / 10005` 改为 `1.0.7 / 10007`（上版与 version.json 的 10006 不一致，检查更新会误提示），csproj `Version/FileVersion` 同步

## site — 2026-12-23（首页示意图换成完整窗口 + 截图重拍）

- 首页 hero 的客户端图（`main.jpg`）由 1200×600「窗口上半截」换成真实运行的 1.1.6 整窗截图 1500×765：标题栏、队列计数、存储统计、底部状态栏完整可见；`index.html` 的 `width/height` 与 `?v=106` 同步
- `.hero-shot` 由「顶部圆角 + 底部开口」改为四角 18px 圆角 + 完整描边 + 对称投影，窗口不再被页面下边界切掉
- 仓库与官网共用截图 `assets/screenshot/homepage.png` 重拍为 2880×1937（原 1800×1125 只到窗口一半、右侧还带白边），README 引用换 `?v=20261223b`
- 界面缺陷顺手修：顶栏速度曲线在速率平稳时面积被填满成一整块橙色（看着像空占位），改为波动 < 10% 只描线不填充，尺寸 132×34 → 120×28

## 安卓 1.3.11 — 2026-12-23（跟进 Range 降级）

包：`Zaixia-1.3.11-arm64.apk` · 33,585,586 B · `b3c761a7eebeb4b3369e5b9bbc4f7e3d` · versionCode 24。

- 内核与桌面 1.1.6 同源（`core/patches/zaixia-gopeed.patch`），版本号 1.3.11
- Android 14 / x86_64 模拟器验证：本地「前两个 Range 回 206、之后一律 200」源站，8 MB 任务 4 连接 → 「已完成 · 8.0 MB」，落地 MD5 `ba5b4ec4f81c881879f2f7d68f01fb69` 与源一致
- 历史失败样本 `lr-108.tar.gz`（此前报 ignored range、进度卡 0 B）在 1.3.11 里完整下完 25,435,098 B

## Linux 1.1.5 — 2026-12-23（跟进 Range 降级 + deb 版本参数修正）

包：`zaixia-linux-amd64.tar.gz` · 25,435,098 B · `39e8bb6635942742bee26016c4de0f2e`；`zaixia_1.1.5_amd64.deb` · 22,314,926 B · `2f512363c403f4a5f0cd4549e452b0aa`。

- 内核与桌面 1.1.6 同源，版本号 1.1.5
- deb 内 `/opt/zaixia/zaixia` 启动脚本 `-ver/-vcode` 同步为 `1.1.5 / 10105`
- `install.sh` 的 EXPECT 同步为新 tar.gz 的 MD5
- Ubuntu 22.04 x86_64 实跑：`/api/v1/info` → `{"os":"linux","arch":"amd64","version":"1.1.5"}`，ED2K 列表与 Kad 节点表正常加载

## 桌面 1.1.6 — 2026-12-23（同一链接时好时坏：并发阶段 Range 被忽略不再判死任务）

打包：`Zaixia-1.1.6-win64.zip` · 30,969,203 B · `a9749cd1908b1f2f5a1250d7da77693e` · code 10106 · 内核 `1.1.6`。

- 内核改动见下一条（已随本版发布，源码 `core/patches/zaixia-gopeed.patch`）
- 壳：`Updater.cs` 的 `VER` 与 `zaixia-shell.csproj` 的 `Version/FileVersion` 同步到 1.1.6
- 真实进程级验证：独立端口起内核 1.1.6 → 本地「前两个 Range 回 206、之后一律回 200 全量」源站 → 8 MB 任务 `connections: 4` → 任务 `done`，落地 8,388,608 B / MD5 `ba5b4ec4f81c881879f2f7d68f01fb69` 与源一致，最终 `opts.extra.connections=1`

## 内核 1.1.6 — 2026-12-23（源站在并行阶段忽略 Range 时不再判死任务）

### 现象

同一链接有时能下、有时报 `server ignored HTTP range request: expected 206, got 200 OK`，任务直接失败且继续重试也没用。真机复现样本：`lr-108.tar.gz`。

### 根因

`Internal/protocol/http/fetcher.go` 的 `fallbackToSequentialDownload()` 有一句守卫：

```go
if conn.ID != 0 || len(f.connections) != 1 {
    return errRangeRequestIgnored
}
```

它的本意是"已经并行在写了，这时收到完整 200 就不能拿来拼文件，否则文件损坏"。判断本身没错，但**结论错在判死整任务**：这类源站（部分 CDN、鉴权对象存储）的特征是"单连接守规矩、并发就忽略 Range"，所以永远不可能靠重试恢复。

### 改法（不动内核并行状态机）

1. `internal/protocol/http/fetcher.go`：新增导出 `ErrRangeIgnored = errRangeRequestIgnored`，语义不变（该连接立即放弃，不重试），但让上层能识别这类失败。
2. `pkg/download/downloader.go`：`Wait()` 收到该错误时不再走"任务失败"，而是
   - 全程只在旧 fetcher 已停止后动手，先 `resetTaskFetcherWithConnections(task, 1)`：删掉半成品文件、清进度与断点、连接数钉成 1；
   - 再 `doStart` 重新 Resolve + Start，由内核自己的顺序降级路径（单连接下守卫放行）接管；
   - 每个任务只降级一次（`taskLifetime.rangeDemoted`），避免坏源无限循环。
3. `pkg/download/range_parallel_test.go`（新增）：起一个"只让第一个 Range 请求拿到 206、之后一律 200"的本地服务器，`Connections: 4`，断言任务最终 `Done`、8 MB 文件逐字节一致、连接数被钉成 1。

### 验证

- 新用例：`go test ./pkg/download/ -run ParallelRangeIgnored -v` → PASS（日志 `origin ignored byte ranges while parallel, restarting sequentially`，0.48s，文件校验一致）。
- 回归：`./pkg/download` 与 `./internal/protocol/http` 全量跑过，失败项全部是 Windows 本地文件语义（`unlinkat ... being used by another process`、`Rel: can't make D:\Temp\... relative to F:\...`、扩展测试要连 GitHub）导致，与本次改动无关；Linux CI 语义下不成立。
- 三个客户端包还没重打，此条目前只在内核源码里。

---

## 1.3.10 — 2026-12-23（安卓：1.3.9 内核起不来的真正原因）

### 现象与根因

- 现象：真机装 1.3.9，「我的」页一直停在「内核启动中… Ns」，超过 20 秒变成「未就绪」，下载与搜索建任务全部无效。1.3.6 / 1.3.8 没有这个问题。
- 定位方法：把三个版本的 APK 解开，用 `llvm-readelf` 对比内核 ELF 头。
  - 1.3.6：`Entry point 0xA1EB0`，有 `PT_INTERP → /system/bin/linker64`
  - 1.3.8：`Entry point 0x1D7E100`，有 `PT_INTERP`
  - 1.3.9：`Entry point 0x0`，**没有 INTERP** —— 是 `-buildmode=c-shared` 编出来的共享库
- 根因：1.3.9 的内核误用 `-buildmode=c-shared` 编译。共享库入口为 0、也没有动态链接器声明，`ProcessBuilder` exec 会被内核直接拒绝（ENOEXEC），而 Java 侧只轮询本地端口、把异常吞在 `Log.e` 里，界面就只能永远显示"启动中"。这不是内核逻辑问题，是打包方式错。
- 为什么之前没发现：1.3.9 那次只做了编译与打包，没有真机/模拟器运行验证。1.3.7 曾在模拟器上做过 30 分钟挂机，但那时用的是 `-buildmode=pie` 的产物。

### 改法

- `tools/build_core_android.ps1`（新增）：固定 `-buildmode=pie`，`GOOS=android`，`CC/CXX` 指向 NDK 27 的 `*-linux-android24-clang(++)`，`CGO_LDFLAGS=-landroid -llog`，编完立刻用 `llvm-readelf` 校验 `Entry != 0` 且存在 `PT_INTERP`，不符合直接抛错不出包。arm64 / x86_64 同一脚本，只换 ABI。
- `android/.../core/Core.java`：
  - 拉起进程前 `assertExecutable()` 读 ELF program header，判定 `Entry != 0` 且有 `PT_INTERP`，否则报「内核是共享库不是可执行文件（Entry=0）」这类人话，而不是静默失败。
  - 轮询期间监测子进程是否提前退出，退出则立刻上报 `exit=N` 与最后几行输出，不再空转 60 秒。
  - 内核 stdout/stderr 落 `files/core-boot.log`（追加，超 256 KB 重写），保留最近 40 行在内存供界面展示。
  - 新增 `lastError()` / `tailText()` 供界面读取。
- `android/.../ui/MineFragment.java`：等待超时后状态行直接显示失败原因（截断 30 字），点一下 toast 完整原因并重试。

### 验证（真实运行，不只是编译）

- Android 14 / x86_64 模拟器干净安装 1.3.10：`ZaixiaCore` 日志 `内核就绪，用时约 1500ms`，`ps` 可见 `libzaixia-core.so` 子进程存活，`/api/v1/info` 正常。
- 真实 HTTP 任务：建任务下载 `https://www.zaixia.org/assets/screenshot/homepage.png` → 界面「已完成 · 477.4 KB」，`adb shell ls` 落地 488,883 字节，与线上 md5 一致。
- 链路判定：模拟器上报 `cellular`，档位自动落保守（HTTP 8 连接 / 3 并发），日志有完整决策行。
- arm64 正式包：`Entry 0x1D81160` + `linker64`，APK 内解出的 so 已复验，线上包 md5 逐字节对齐。

### 影响包

- `Zaixia-1.3.10-arm64.apk` 33,584,986 字节 · MD5 `56ae2208f56291dca6fa37d955066a31` · code 23（仅 arm64，覆盖安装 1.3.9 保留任务）

## 1.1.5-热修 — 2026-12-23（内核版本号上报）

- 现象：装的是 1.1.5 / 1.3.9 / 1.1.4，但内核 `/api/v1/info` 的 `version` 字段回的是 `dev`。自动更新比对、问题排查、后台埋点里的版本号全都对不上号。
- 根因：编译时从来没有把版本注入到 `base.Version`，内核默认值就是 `dev`；此前只有壳拉起时带 `-ver` 参数才碰巧正确，直接跑内核、换启动器、Linux `start.sh` 之外的启动方式都会暴露 `dev`。
- 改法：`core/main.go` 加 `var buildVer = "dev"`，构建时 `-X main.buildVer=<版本>`；运行时优先用 `-ver`，没传则退回 `buildVer`。两条路都覆盖，不依赖某一种启动方式。
- 实测：Windows 包解压后不带任何参数启动，`/api/v1/info` → `1.1.5`；带壳参数同样 `1.1.5`。Linux tar.gz 实测 `1.1.4`；安卓 arm64 / x86_64 内核同源改动。
- 影响包：`Zaixia-1.1.5-win64.zip` 30,968,236 字节 · `Zaixia-1.3.9-arm64.apk` 33,596,962 字节 · `zaixia-linux-amd64.tar.gz` 25,432,603 字节 · `zaixia_1.1.4_amd64.deb` 25,465,510 字节。Win7 1.0.6 分支内核无该字段，界面版本读壳，不受影响。

## 1.1.5 — 2026-12-23（桌面）

### 新增：网络档位自适应（不按开发机定标）

- 现象：同一版本，宽带用户跑得动、手机热点用户连上一堆却不动。原因是 HTTP 连接数与并发是一套固定值，写死在 `tuning.go` 里，那套值是照开发机（有线、低延迟）拍的。
- 改法：新增 `core/netadapt.go`。启动时探一次链路类型（按网卡名判 ethernet / wifi / 蜂窝）与 RTT，落到三档——保守 8 连接 3 并发、标准 16 / 5、激进 32 / 8；不覆盖用户手改过的值，只覆盖占位值与上一次自动写入的值。存档在存储目录 `net-mode.txt`，REST 入口 `GET/POST /api/app/netprofile`。
- 探测目标换了端口：原来探 TCP 53，实测三家运营商只通一家——53 被当作 DNS 滥用封掉，正常网络会被判成受限、全员降档。改成 443 的 DoH 端点（`120.53.53.53` / `223.5.5.5` / `1.12.12.12`），三目标至少两个可达才升档。
- 界面：设置面板新增「网络档位」四个按钮，描述行写明当前档位、HTTP 连接数、并发数与探测结果。

### 修复：`http.connections` 硬编码

- `tuning.go` 里把 `http.connections` 一律提到 32 的那段删掉了，改由档位决定；否则自适应刚算完就被提上去，等于没做。

### 版本

- 安装包 30,968,236 字节，MD5 `c5d393216912467671b7194ef6d6c93c`，code 10105。

---

## 1.3.9 — 2026-12-23（安卓）

### 修复：安卓上链路类型永远是 unknown，档位判断失效

- 现象：内核在安卓 app 进程里调 `net.Interfaces()` 被系统拦，读不到网卡名，`linkKindOf()` 永远返回 unknown，等于 1.1.5 那套自适应在移动端完全没生效。
- 改法：新增 `android/.../core/NetInfo.java`，用 `ConnectivityManager` 判定 wifi / cellular / ethernet，通过 `POST /api/app/netprofile {"link":"wifi"}` 回传内核；内核侧加 `net-link.txt` 存档位，`linkKindOf(hint)` 有 hint 时直接用，不再依赖接口名。`registerDefaultNetworkCallback` 监听切换，换网自动重报。
- 验证（x86_64 模拟器）：修复前 `GET` 返回 `"link":"unknown"`；修复后 `"link":"wifi","rttMs":15,"httpConns":16,"maxRunning":5`。切「保守」后 `mode=conservative, httpConns=8, maxRunning=3`。

### 新增：「我的」页网络档位入口

- 右侧显示当前档位，点开是自定义弹窗（说明 + 四个单选 + 取消/确定）。用自定义 View 而不是 `setSingleChoiceItems`：后者与 `setMessage` 共存时列表会被顶掉不显示。

### 版本

- 安装包 33,504,982 字节，MD5 `ca70098e2077001542f88762dcd3201e`，仅 arm64，code 22。

---

## 1.1.4 — 2026-12-23（Linux）

### 修复：tar.gz 缺 `start.sh`，文档却让执行它

- 现象：包内 README 第一步写 `./start.sh`，但 1.1.3 及更早的 tar.gz 里从来没有这个文件，手动解压的用户直接卡住。
- 改法：打进 `start.sh`（0o755），读 `PORT` / `ADDR` 环境变量起内核，等 `/api/v1/info` 通再 `xdg-open` 开界面。

### 同步

- 内核与桌面 1.1.5 同源，含网络档位自适应、删除流程后台收尾、建任务参数大小写兼容。
- deb 依赖只有 `ca-certificates`，`Installed-Size` 与 `md5sums` 重算。

### 版本

- tar.gz 25,433,360 字节，MD5 `35ad66132633692390322053d6d714b5`；deb 25,466,302 字节，MD5 `279f90cecde1a75906dfa9be534a8aa0`。

---

## 1.0.6 — 2026-12-23（Win7）

### 同步

- Win7 分支（内核 gopeed v1.5.2 / Go 1.20）接入同一套网络档位逻辑与手动锁档，不再固定 32 连接。
- 底座不变：.NET Framework 4.8 + WebView2 109；ED2K、全局限速、上传速率统计仍不提供，界面标注。

### 版本

- 安装包 14,433,119 字节，MD5 `a492eeaa373ce1aab6ddee6ecf69c2f3`，code 10006。

---

## 1.3.8 — 2026-12-23（安卓）

内核与桌面端 1.1.4 同源，附带一个只有真机能暴露的启动缺陷。

### 修复：内核在部分机型上根本起不来（安装包缺 C++ 运行库）

- 现象：装上新包后界面一直转，没有任务列表，也不报错。
- 原因：内核的 BT 传输走 uTP，实现是 C++（`anacrolix/go-libutp`），链接时需要 `libc++_shared.so`。APK 里没带这个库，安卓的 `linker64` 只在 `/system/lib64` 等系统目录找依赖，找不到就 `CANNOT LINK EXECUTABLE`，`ProcessBuilder` 起进程直接失败。
- 改法两处：
  1. 包内带上 `lib/arm64-v8a/libc++_shared.so`（1.71 MB）；
  2. `Core.java` 启动内核时显式给 `LD_LIBRARY_PATH` 指向库目录。
- 实测：模拟器 x86_64 上，改前 `ZaixiaCore: CANNOT LINK EXECUTABLE ... libc++_shared.so not found`，改后「内核就绪，用时约 500ms」，ED2K 20 台服务器 + 5,520 字节节点表正常拉到。

### 同步桌面端 1.1.4 的内核修复

- 删除大任务不再同步等 fetcher 关闭：模拟器实测 6.5 GB ED2K 任务 DELETE **170 ms** 返回，3 秒内从列表消失。
- 删任务时文件清理失败不再让任务复活，只记日志。
- 选项字段 `opt` / `opts` 两种写法都认，实测单数写法下任务名与限速按设置生效。

### 体积

33,566,034 B（32.01 MB），仅 arm64，`versionCode 21`，覆盖安装即升级。

---

## 1.1.4 — 2026-12-23

**只做内核，不发界面改动。**

### 修复：删除大任务时接口被拖住（`core` / 内核）

- 现象：删一个 6.5 GB 的电驴（ED2K）任务，`DELETE /api/v1/tasks/{id}?force=true` 会挂住十几秒才有返回，客户端看着像卡死；同一时间其它接口也跟着排队。
- 原因：删除流程里同步等待 fetcher 关闭。ED2K 的 `RemoveTransfer` 要和节点断开、等分片落盘、写状态文件，体量越大越慢。
- 改法：给关闭动作设 4 秒预算（`deleteFetcherCloseBudget`）。超时不算失败，关闭转到后台收尾，删除流程照常往下走，日志记一条 `fetcher close exceeded delete budget`。
- 实测：同一个 6.5 GB ED2K 任务，删前 >15 秒无响应；改后 29 ms 返回，任务 2 秒内从列表消失。

### 修复：文件清理失败会让任务"复活"（`core` / 内核）

- 现象：删任务时如果文件还被占用、删不掉，任务会重新出现在列表里（`delete task failed` 之后被 append 回 `d.tasks`），用户以为没删掉，重启才干净。
- 改法：任务记录已经从 storage 删除，残留文件只告警不阻断（`delete task left files behind`）。删任务的首要结果一定是"任务消失"，文件留给下次清理。

### 修复：建任务参数写错一个字母，全部设置静默失效（`core`）

- 现象：请求体里选项字段标准写法是 `opts`。写成 `opt` 时服务端不报错、任务照建、接口返回成功，但**限速、保存目录、文件名、自动分类全部失效**。第三方脚本和手写调用极易踩中，而且完全看不出问题。
- 改法：
  - 入口层 `normalizeTaskOpts` 把顶层 `opt` 改名为 `opts`（已有 `opts` 时以 `opts` 为准）。
  - `pkg/rest/model.CreateTask` 增加 `LegacyOpts` 别名与 `EffectiveOpts()`。
- 实测：用 `opt` 建任务并设 40 KB/s，任务名与限速均按设置生效。

### 已知未做

- 安卓 / Linux / Win7 三端包未随本版重打，内核改动等下一轮一起发。
- `POST /api/v1/tasks` 对完全未知的字段仍然静默忽略（只处理了 `opt` 这一种历史写法）。

---

## 1.1.3 — 2026-12-23

### 内核：订阅源改走自家中转（`core`）

- 公共 tracker 与节点表不再直连境外源。统一走 `/api/relay.php`，服务端缓存 12 小时。
- 节点表：20 台服务器 + 5,520 字节节点表下发；老配置文件自动迁移，不需要用户重装。
- 失败语义改了：单个源失败不再让整次订阅报红，只记该源失败。

### 安卓 1.3.7

- 内核改用 cgo 构建，修掉部分机型上域名解析直接失败（表现为所有链接都"连不上"）。
- 「我的」页加电驴网络体检：Kad 与服务器连通状态可自查。
- 磁力建任务后长时间停在 0 B 的问题修复（补 tracker 逻辑前置到建任务请求）。

### site 12-23 修订

- 静态资源加版本串（`style.css?v=`），解决改了 CSS 用户看不到的问题。
- 下载页顶部改成和首页一致的双列结构（左标题卖点、右 2×2 按钮），窄屏下左对齐对齐首页。
- 帮助中心新增「这一版改了什么」，写清订阅中转、桌面端、安卓端三块变化。
- 数据大屏默认按一屏缩放（`MIN_FIT = 0.62`），后台多了「全屏页」入口，打开即尝试全屏。
- 首页内核三卡文案去掉解释腔。

---

## 说明

- 版本号规则：桌面语义版本（1.1.4），Windows 更新 `code` 用 `主*10000+次*100+修`；安卓用 `versionCode` 单调递增。
- 客户端比 `code`，不比版本字符串，避免 `1.10.0 < 1.9.0` 这类坑。
- 内核改造以 patch 形式记录在 [`core/patches/zaixia-gopeed.patch`](core/patches/zaixia-gopeed.patch)，可直接套在对应上游版本上。

作者：Holin · imholin@foxmail.com
