# -*- coding: utf-8 -*-
"""创建/更新 GitHub Releases 并上传安装包资产。Holin 2026-12
用法: python gh_release.py
"""
import json
import os
import sys
import requests

PAT = open(r'F:\ai\_pack\gh_pat.txt', encoding='utf-8').read().strip()
API = 'https://api.github.com'
REPO = 'zaixiaorg/zaixia'
DL = r'F:\ai\projects\zaixia-site\download'
AND = r'F:\ai\projects\zaixia-android\out'
LZ = r'F:\ai\projects\zaixia-linux-pack\out'
H = {'Authorization': 'Bearer ' + PAT, 'Accept': 'application/vnd.github+json',
     'X-GitHub-Api-Version': '2022-11-28'}

REL = [
    ('v1.0.7', 'v1.0.7 · Win7 1.0.7', '''> 这是 **Windows 7 兼容分支** 的版本。桌面版最新是 [v1.1.6](https://github.com/zaixiaorg/zaixia/releases/tag/v1.1.6)，安卓最新 [v1.3.11](https://github.com/zaixiaorg/zaixia/releases/tag/v1.3.11)，Linux 最新 [v1.1.5](https://github.com/zaixiaorg/zaixia/releases/tag/v1.1.5-linux)。每个端一个独立 tag，GitHub 标的「Latest」只代表最近发布的那一端。

## 下载

| 端 | 文件 | 大小 | MD5 |
|---|---|---|---|
| Windows 7 SP1 x64 | `Zaixia-1.0.7-win7-x64.zip` | 15,412,437 B | `59d197e76d54e5b0517673e1bb999cff` |

code 10007，覆盖安装 1.0.6 即升级，任务记录保留。底座不变：.NET Framework 4.8 + WebView2 109（Win7 上微软最后支持的版本）。

## 这版补上 Range 降级

Win7 分支的内核停在 gopeed v1.5.2，比桌面版少了整整一代的 HTTP 分块逻辑。表现就是同一类源站，桌面下得动、Win7 直接判失败并提示 `server ignored HTTP range request`。

常见触发场景：部分 CDN 与对象存储单连接守规矩（回 206），一旦并发就忽略 `Range` 头、直接回完整 `200`。老代码把这份完整响应当成"某个分块"往文件中间写，字节全乱，最后整任务失败。

现在两条兜底：

1. **并发阶段识别 → 降级重下**：并行连接收到 `200` 全量时立刻停掉所有连接、删掉半成品、把连接数钉成 1 从头下。每个任务只降级一次，避免死循环。
2. **单连接顺序兜底**：源站永久忽略 `Range`（单连接也回 200）时，单连接直接把整份响应顺序落盘，不再一次失败就报错。

### 实测

本地探针源（单连接 206、并发 200，payload 8 MB），4 连接建任务：

- 触发降级日志 `origin ignored byte ranges while parallel, restarting sequentially`
- 连接数 4 → 1，任务状态 `done`
- 落地 8,388,608 B，MD5 `0ffb66f31c801e87e3338b9e387d6cb0` 与源逐字节一致
- 回归用例 `TestDownloader_ParallelRangeIgnoredRestartsSequentially` 已进工程，`go test ./pkg/download/` 通过

### 顺带修正外壳版本号

上一版壳自报 `1.0.6` / code `10005`，与 version.json 的 `10006` 不一致，客户端检查更新会误提示有新版。现在统一 `1.0.7` / `10007`。

## 安装

解压即用，不需要安装程序。覆盖安装保留任务与订阅。

## 校验

```
certutil -hashfile Zaixia-1.0.7-win7-x64.zip MD5
```

与上表一致即可。官网校验页：https://www.zaixia.org/verify/
''', ['Zaixia-1.0.7-win7-x64.zip']),
    ('v1.3.11', 'v1.3.11 · 安卓 1.3.11', '''## 下载

| 端 | 文件 | 大小 | MD5 |
|---|---|---|---|
| Android 7.0+ arm64 | `Zaixia-1.3.11-arm64.apk` | 33,585,586 B | `b3c761a7eebeb4b3369e5b9bbc4f7e3d` |

versionCode 24，覆盖安装 1.3.10 即升级，任务与观看记录保留。仅 arm64-v8a（Android 7.0+）。

## 这版跟进内核的 Range 降级

与桌面 1.1.6 同一份修复：部分 CDN 一并发就忽略 `Range` 直接回 `200` 全量，内核原来把这种回包判成整任务失败（同一链接时好时坏）；现在并行阶段识别到就全停、删半成品、连接数钉成 1，重新探测大小与断点后单连接续下，每个任务只降级一次。

### 真机级验证（Android 14 / x86_64 模拟器）

- 本地起「前两个 Range 请求回 206、之后一律回 200 全量」的源站，payload 8 MB
- App 里建任务：`http://10.0.2.2:19080/f.bin`（4 连接档）
- 结果：列表显示「已完成 · 8.0 MB」，落地 8,388,608 B，MD5 `ba5b4ec4f81c881879f2f7d68f01fb69` 与源逐字节一致
- 源站日志：3 个并行连接被忽略 Range 后全部中止 → 1 个单连接重下完成

### 历史失败样本也过了

同一台机器上，此前报 `server ignored HTTP range request: expected 206, got 200 OK` 且进度长期停在 0 B 的 `lr-108.tar.gz`，在 1.3.11 里完整下完（25,435,098 B）。

## 校验

```
certutil -hashfile Zaixia-1.3.11-arm64.apk MD5
```

官网校验页：https://www.zaixia.org/verify/
''', ['Zaixia-1.3.11-arm64.apk']),
    ('v1.1.5-linux', 'v1.1.5 · Linux 1.1.5', '''## 下载

| 端 | 文件 | 大小 | MD5 |
|---|---|---|---|
| Debian / Ubuntu | `zaixia_1.1.5_amd64.deb` | 22,314,926 B | `2f512363c403f4a5f0cd4549e452b0aa` |
| 通用 tar.gz | `zaixia-linux-amd64.tar.gz` | 25,435,098 B | `39e8bb6635942742bee26016c4de0f2e` |

## 这版跟进内核的 Range 降级

与桌面 1.1.6 同一份内核，版本号 1.1.5。并发阶段被忽略 Range 时改为「全停 → 单连接重下」，每个任务只降级一次。

### 顺带修的

- deb 内 `/opt/zaixia/zaixia` 启动脚本里的 `-ver 1.1.4 -vcode 10104` 同步为 `1.1.5 / 10105`，装完核对版本不会再对不上
- `install.sh` 的 EXPECT 校验值同步为新 tar.gz 的 MD5
- deb 属主 root:root，含 `/usr/local/bin/zaixia` 软链、菜单项、magnet 协议注册（postinst 处理）

### 实跑验证

Ubuntu 22.04 x86_64 解包直接拉起内核：

```
$ ./zaixia-linux-amd64 -addr 127.0.0.1 -port 19099
$ curl -s http://127.0.0.1:19099/api/v1/info
{"code":0,"msg":"","data":{"arch":"amd64","inDocker":false,"os":"linux","runtime":"go1.27.5","version":"1.1.5"}}
```

ED2K 服务器列表与 Kad 节点表正常加载（本地副本回退有效）。

## 安装

```bash
# 一键（Debian / Ubuntu / Deepin / UOS / Fedora / Arch）
curl -fsSL https://www.zaixia.org/download/install.sh | sudo bash

# 或 deb
sudo apt install ./zaixia_1.1.5_amd64.deb

# 或免 root，装到家目录
bash install.sh --user
```

## 校验

```
md5sum zaixia-linux-amd64.tar.gz zaixia_1.1.5_amd64.deb
```
''', ['zaixia_1.1.5_amd64.deb', 'zaixia-linux-amd64.tar.gz']),
    ('v1.1.6', 'v1.1.6 · 桌面 1.1.6', '''## 下载

| 端 | 文件 | 大小 | MD5 |
|---|---|---|---|
| Windows 10 / 11 x64 | `Zaixia-1.1.6-win64.zip` | 30,969,203 B | `a9749cd1908b1f2f5a1250d7da77693e` |

解压即用，覆盖安装保留任务与订阅。code 10106。

## 这版修的是「同一个链接，有时候能下、有时候直接失败」

### 现象

部分 CDN 与鉴权对象存储（网盘直链、企业对象存储常见）有一个特征：**单连接下载守规矩，一并发就忽略 Range 头**，直接返回 `200 OK` 与整个文件体，而不是 `206 Partial Content` 与请求的那一段。

内核原本对这种情况的判断是「失败」——`fallbackToSequentialDownload()` 里有一段守卫：

```go
if conn.ID != 0 || len(f.connections) != 1 {
    return errRangeRequestIgnored
}
```

守卫本身的意图是对的：多连接已经并行写入同一文件时，不能拿完整 200 的响应当成某一段拼进去，否则文件必然损坏。问题在于结论——把整任务判死。用户看到的就是「同一链接时好时坏」，重试永远不恢复，因为并发一起来就必然被忽略。

### 改法

不做「放宽守卫让 worker 自己转顺序写」。那会造成多连接并发写同一文件、truncate 与在写冲突、进度与断点元数据错乱，脏数据窗口很大。

改为**先全停、再单连接重下**：

1. `internal/protocol/http/fetcher.go` 新增导出 `ErrRangeIgnored`（语义不变：该连接立即放弃不重试，但让上层可识别）。
2. `pkg/download/downloader.go` 在 `watch()` 的 `f.Wait()` 错误分支里识别该错误，调用新的 `demoteTaskToSequential()`：持任务锁校验 fetcher 与状态 → 原子标记只降级一次 → 把连接数钉成 1 重建 fetcher（清半成品、清进度与断点桶、保留其余选项）→ 状态放回 Ready 后重新 Resolve + Start。
3. `pkg/download/model.go` 的 `taskLifetime` 加 `rangeDemoted atomic.Bool`，每个任务只降级一次，坏源不会来回重试空转。

### 验证

**真实进程级**（Windows 11 / amd64，内核 1.1.6，独立端口）：

- 本地起一个「前两个 Range 请求正常回 206、之后一律回 200 全量」的源站，payload 8 MB，任务以 `connections: 4` 发起
- 结果：任务 `status=done`（不是 error），落地 8,388,608 B，MD5 `ba5b4ec4f81c881879f2f7d68f01fb69` 与源逐字节一致
- 内核日志：`origin ignored byte ranges while parallel, restarting sequentially, task id: ...`
- 源站侧日志可见 5 个并行连接被忽略 Range 后全部中止，随后 1 个单连接重下完成
- 任务 `opts.extra.connections` 最终为 1（降级生效）

**回归用例**：新增 `pkg/download/range_parallel_test.go`（8 MB 慢速流、首 Range 206 后续 200、Connections 4），断言任务 Done、Range 被忽略确有发生、重试次数 ≥2、文件逐字节一致、连接数被钉成 1。0.48 s 通过。

`go build ./pkg/... ./internal/...` 通过。

## 校验

```
certutil -hashfile Zaixia-1.1.6-win64.zip MD5
```

与上表一致即可。官网校验页：https://www.zaixia.org/verify/
''', ['Zaixia-1.1.6-win64.zip']),
    ('v1.3.10', 'v1.3.10 · 安卓 1.3.10', '''## 下载

| 端 | 文件 | 大小 | MD5 |
|---|---|---|---|
| Android 7.0+ arm64 | `Zaixia-1.3.10-arm64.apk` | 33,584,986 B | `56ae2208f56291dca6fa37d955066a31` |

versionCode 23，覆盖安装 1.3.9 即升级，任务与观看记录保留。仅 arm64-v8a（Android 7.0+）。

## 这版修的是 1.3.9 装完起不来

### 现象

1.3.9 真机装完，「我的」页停在「内核启动中… Ns」不动，超过 20 秒变「未就绪」，下载与「搜索→建任务」全部无效。1.3.6 / 1.3.8 没有这个问题。

### 根因（不是内核逻辑，是打包方式）

把三个版本的 APK 解开，用 `llvm-readelf` 对比内核 ELF 头：

| 版本 | Entry point | PT_INTERP |
|---|---|---|
| 1.3.6 | `0xA1EB0` | `/system/bin/linker64` |
| 1.3.8 | `0x1D7E100` | `/system/bin/linker64` |
| 1.3.9 | `0x0` | **没有** |

1.3.9 的内核误用 `-buildmode=c-shared` 编成了共享库。共享库入口为 0、也没有动态链接器声明，`ProcessBuilder` exec 会被系统直接拒绝（ENOEXEC）；Java 侧只轮询本地端口、异常吞在 `Log.e` 里，界面就只能永远显示「启动中」。

### 改法

- 新增 `tools/build_core_android.ps1`：固定 `-buildmode=pie`，`GOOS=android` + NDK 27 的 `*-linux-android24-clang(++)`，编完立刻用 `llvm-readelf` 校验 `Entry != 0` 且存在 `PT_INTERP`，不满足直接抛错不出包。arm64 / x86_64 同一脚本换 `-Abi`。
- App 侧 `Core.java`：拉起前 `assertExecutable()` 读 ELF program header 自检；轮询期间监测子进程提前退出并立刻上报 `exit=N` 与最后几行输出；内核输出落 `files/core-boot.log`（追加，超 256 KB 重写），保留最近 40 行。
- App 侧 `MineFragment.java`：等待超时后状态行直接写失败原因（截断 30 字），点一下 toast 完整原因并重试。
- 以后编错包会被编译脚本拦下，不会再出现「装得上、起不来、界面还不说原因」。

### 验证（真实运行）

Android 14 / x86_64 模拟器干净安装：

- `ZaixiaCore: 内核就绪，用时约 1500ms`，`ps` 可见 `libzaixia-core.so` 子进程存活
- 真实 HTTP 任务：下载 `homepage.png` → 界面「已完成 · 477.4 KB」，`adb shell ls` 落地 488,883 字节，md5 与源站一致
- 链路判 `cellular`，档位自动落保守（HTTP 8 连接 / 3 并发），日志有完整决策行

arm64 正式包：`Entry 0x1D81160` + `linker64`，包内 so 已复验。

## 校验

```
certutil -hashfile Zaixia-1.3.10-arm64.apk MD5
```

官网校验页：https://www.zaixia.org/verify/
''', ['Zaixia-1.3.10-arm64.apk']),
    ('v1.1.5', 'v1.1.5 · 桌面 1.1.5 / Win7 1.0.6', '''## 下载

| 端 | 文件 | 大小 | MD5 |
|---|---|---|---|
| Windows 10 / 11 x64 | `Zaixia-1.1.5-win64.zip` | 30,968,236 B | `c5d393216912467671b7194ef6d6c93c` |
| Windows 7 SP1 x64 | `Zaixia-1.0.6-win7-x64.zip` | 14,433,119 B | `a492eeaa373ce1aab6ddee6ecf69c2f3` |
| Chrome / Edge 扩展 | `Zaixia-BrowserExt-1.0.0.crx` | 50,807 B | `505047d025a8da26f5d73d7170238d09` |

## 这版做了什么

### 新增：网络档位自适应

同一版本，宽带用户跑得动、手机热点用户连上一堆却不动——原因是 HTTP 连接数与并发写死一套值，那套值是照开发机（有线、低延迟）定的。

现在内核启动时探一次链路类型与 RTT，落进三档：保守 8 连接 3 并发、标准 16 / 5、激进 32 / 8。设置面板里能手动锁档，锁了就不随网络变化；用户手改过的连接数不会被自动定档覆盖。

### 修复：探测端口从 53 换成 443

原来探 TCP 53 判断连通性。实测三家运营商只通一家——53 被当作 DNS 滥用封掉，于是正常网络被判成「受限」，所有人一起降档。改成 443 的 DoH 端点（`120.53.53.53` / `223.5.5.5` / `1.12.12.12`），三目标至少两个可达才升档。

### 修复：`http.connections` 硬编码

`tuning.go` 里把 `http.connections` 一律提到 32 的那段删了，否则自适应刚算完就被提上去，等于没做。

### Win7 分支 1.0.6

Win7 用的内核更老（gopeed v1.5.2 / Go 1.20），之前没有自适应。这版补齐档位判断与手动锁档，底座仍是 .NET Framework 4.8 + WebView2 109。

## 安装

解压即用，不需要安装程序。覆盖安装保留任务与订阅。依赖 .NET 8 桌面运行时 + WebView2 Runtime（Win10/11 自带）。

## 校验

```
certutil -hashfile Zaixia-1.1.5-win64.zip MD5
```
与上表一致即可。官网校验页：https://www.zaixia.org/verify/
''', ['Zaixia-1.1.5-win64.zip', 'Zaixia-1.0.6-win7-x64.zip',
      'Zaixia-BrowserExt-1.0.0.crx', 'Zaixia-BrowserExt-1.0.0.zip']),
    ('v1.3.9', 'v1.3.9 · 安卓 1.3.9', '''## 下载

| 端 | 文件 | 大小 | MD5 |
|---|---|---|---|
| Android 7.0+ arm64 | `Zaixia-1.3.9-arm64.apk` | 33,596,962 B | `ea1ae2fa61b2afa5268b81e2d38a82cd` |

versionCode 22，覆盖安装即升级，任务与观看记录保留。

## 这版做了什么

### 修复：安卓上档位判断完全没生效

安卓给应用进程的权限读不到网卡名，内核 `linkKindOf()` 永远返回 `unknown`，桌面 1.1.5 那套自适应在手机上等于没做——移动网用户照样按宽带的连接数去连，表现是连上一堆却跑不动。

现在 App 用 `ConnectivityManager` 判定 Wi-Fi / 移动网 / 有线，回传内核再定档；`registerDefaultNetworkCallback` 监听切换，换网自动重报。

模拟器实测：修复前 `GET /api/app/netprofile` 返回 `"link":"unknown"`；修复后 `"link":"wifi","rttMs":15,"httpConns":16,"maxRunning":5`。切「保守」后 `httpConns=8, maxRunning=3`。

### 新增：「我的」页网络档位入口

右侧显示当前档位（自动 / 保守 / 标准 / 激进），点开是弹窗：说明 + 四个单选 + 取消/确定。说明行写明探测到的链路与延迟。

### 内核同步

与桌面 1.1.5 同一份内核，含删除任务即时返回、建任务参数大小写兼容、清理失败不复活任务。

## 校验

```
certutil -hashfile Zaixia-1.3.9-arm64.apk MD5
```
''', ['Zaixia-1.3.9-arm64.apk']),
    ('v1.1.4', 'v1.1.4 · Linux 1.1.4', '''## 下载

| 端 | 文件 | 大小 | MD5 |
|---|---|---|---|
| Debian / Ubuntu | `zaixia_1.1.4_amd64.deb` | 25,465,510 B | `0dda01239a5f9acf937e92e3a2a7c608` |
| 通用 tar.gz | `zaixia-linux-amd64.tar.gz` | 25,432,603 B | `fc64967e1b803ac9231bad5c46a38442` |

## 这版做了什么

### 修复：tar.gz 里没有 `start.sh`，README 却让执行它

包内 README 第一步写 `./start.sh`，但 1.1.3 及更早的 tar.gz 从来没有这个文件，手动解压的用户直接卡在第一步。现在带上了：读 `PORT` / `ADDR` 环境变量起内核，等 `/api/v1/info` 通再 `xdg-open` 开界面。

### 内核同步

与桌面 1.1.5 同源：网络档位自适应、删除流程后台收尾、建任务参数大小写兼容、清理失败不复活任务。服务器上只跑内核时可用环境变量覆盖连接数。

### deb

依赖只有 `ca-certificates`；`Installed-Size` 与 `md5sums` 按新内核重算。

## 安装

```bash
# 一键（Debian / Ubuntu / Deepin / UOS / Fedora / Arch）
curl -fsSL https://www.zaixia.org/download/install.sh | sudo bash

# 或 deb
sudo apt install ./zaixia_1.1.4_amd64.deb

# 或免 root，装到家目录
bash install.sh --user
```

## 校验

```
md5sum zaixia-linux-amd64.tar.gz
```
''', ['zaixia_1.1.4_amd64.deb', 'zaixia-linux-amd64.tar.gz']),
]


def path_of(fn):
    # 顺序要紧：linux 的 tar.gz 在 DL 目录里可能残留旧版，LZ 才是构建产物真源
    for d in (LZ, AND, DL):
        p = os.path.join(d, fn)
        if os.path.exists(p):
            return p
    return None


def main():
    # 可选过滤：python gh_release.py v1.3.10 —— 只处理指定 tag，避免每次都重传历史资产
    only = set(a for a in sys.argv[1:] if a.startswith('v'))
    for tag, name, body, assets in REL:
        if only and tag not in only:
            continue
        r = requests.get('%s/repos/%s/releases/tags/%s' % (API, REPO, tag), headers=H, timeout=60)
        if r.status_code == 200:
            rel = r.json()
            print('[reuse]', tag, rel['id'])
        else:
            r = requests.post('%s/repos/%s/releases' % (API, REPO), headers=H, timeout=120,
                              json={'tag_name': tag, 'target_commitish': 'main',
                                    'name': name, 'body': body, 'draft': False, 'prerelease': False})
            if r.status_code not in (200, 201):
                print('[ERR]', tag, r.status_code, r.text[:300])
                continue
            rel = r.json()
            print('[new]', tag, rel['id'])

        have = {a['name']: a['id'] for a in rel.get('assets', [])}
        for fn in assets:
            p = path_of(fn)
            if not p:
                print('   [skip] 本地缺文件', fn)
                continue
            if fn in have:
                requests.delete('%s/repos/%s/releases/assets/%d' % (API, REPO, have[fn]), headers=H, timeout=60)
            url = ('https://uploads.github.com/repos/%s/releases/%d/assets?name=%s'
                   % (REPO, rel['id'], fn))
            hh = dict(H)
            hh['Content-Type'] = 'application/octet-stream'
            with open(p, 'rb') as f:
                up = requests.post(url, headers=hh, data=f, timeout=1800)
            ok = up.status_code in (200, 201)
            print('   %s %s %s %d B' % ('OK ' if ok else 'ERR', fn, up.status_code,
                                        up.json().get('size', -1) if ok else -1))
            if not ok:
                print('      ', up.text[:200])

        # 复核
        r = requests.get('%s/repos/%s/releases/tags/%s' % (API, REPO, tag), headers=H, timeout=60)
        rel = r.json()
        print('   资产清单:', [(a['name'], a['size']) for a in rel.get('assets', [])])


if __name__ == '__main__':
    main()
