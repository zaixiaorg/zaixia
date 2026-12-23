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
H = {'Authorization': 'Bearer ' + PAT, 'Accept': 'application/vnd.github+json',
     'X-GitHub-Api-Version': '2022-11-28'}

REL = [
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
    for d in (DL, AND):
        p = os.path.join(d, fn)
        if os.path.exists(p):
            return p
    return None


def main():
    for tag, name, body, assets in REL:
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
