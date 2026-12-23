# 构建与打包

三端都可以独立构建。下面命令按目录给出，Windows 用 PowerShell、安卓用 bash 均可。

## 0. 环境清单

| 用途 | 依赖 | 版本 |
|---|---|---|
| 桌面壳 | .NET SDK | 8.0 |
| 桌面壳运行 | WebView2 Runtime | Win10/11 自带 |
| 安卓 | JDK | 17 |
| 安卓 | Android SDK | 35（build-tools 35.0.0） |
| 安卓 | Gradle | 8.7 |
| 内核 | Go | 1.22+ |
| 站点 | PHP | 8.0+（需 curl、pdo_sqlite、simplexml） |

## 1. Windows 桌面壳

```powershell
cd desktop
dotnet build -c Release
```

产物：`bin\Release\net8.0-windows\Zaixia.exe`

发布成单目录（不带 apphost 的裸文件夹，便于打包）：

```powershell
dotnet publish -c Release -r win-x64 --self-contained false -o ..\dist\win
```

壳需要的伴生文件：

```
dist\win\
├── Zaixia.exe
├── Zaixia.dll
├── zaixia-core.exe     # 内核，自行编译后放入
├── app.ico
└── web\               # 前端界面资源（site 里的前端产物）
```

调试参数（排查界面问题用，正式使用不需要）：

```powershell
# 截一张图后退出，不弹窗
.\Zaixia.exe --shot out.png

# 指定地址与视口（验收后台页面时用）
.\Zaixia.exe --shot out.png --url https://example.com --size 1920x1160
```

## 2. Android

```bash
cd android
./gradlew assembleRelease
```

产物：`app/build/outputs/apk/release/app-release.apk`

签名走环境变量，密钥文件不进仓库：

```bash
export ZX_KEYSTORE=/abs/path/keystore.jks
export ZX_STORE_PASS=******
export ZX_KEY_ALIAS=******
export ZX_KEY_PASS=******
./gradlew assembleRelease
```

只出 x86_64 测试包（模拟器验证）：

```bash
./gradlew assembleRelease -Pabis=x86_64
```

> 正式包只带 `arm64-v8a`。内核是一个 56MB 的 Go 可执行文件，多一个 ABI 安装包就翻倍。测试包用完记得把 `app/src/main/jniLibs/x86_64` 删掉，别混进正式包。

内核落位：`app/src/main/jniLibs/<abi>/libzaixia-core.so`（本质是可执行文件，靠 `useLegacyPackaging = true` 真实解压到 `nativeLibraryDir` 才能被 `ProcessBuilder` 拉起）。

## 3. 内核

```bash
git clone https://github.com/GopeedLab/gopeed.git
cd gopeed
# 按需加 tag，产物改名 zaixia-core
go build -o zaixia-core .
```

交叉编译安卓 arm64 —— **必须开 cgo，否则域名全查不到**：

```bash
NDK=$ANDROID_SDK_ROOT/ndk/27.0.12077973
LLVM=$NDK/toolchains/llvm/prebuilt/windows-x86_64   # macOS/Linux 换成 darwin-x86_64 / linux-x86_64
TGT="--target=aarch64-linux-android21 --sysroot=$LLVM/sysroot"

CGO_ENABLED=1 GOOS=android GOARCH=arm64 \
CC=$LLVM/bin/clang CXX=$LLVM/bin/clang++ \
CGO_CFLAGS="$TGT" CGO_CXXFLAGS="$TGT" CGO_CPPFLAGS="$TGT" \
CGO_LDFLAGS="$TGT -static-libstdc++" \
go build -buildmode=pie -ldflags "-s -w" -o libzaixia-core.so .
```

为什么不能再用 `CGO_ENABLED=0`：纯 Go 的解析器靠读 `/etc/resolv.conf` 拿 DNS，安卓系统没有这个文件，
会退回 `127.0.0.1:53 / [::1]:53` 并全部 connection refused。表现就是**除 IP 直连外，
所有 http/https/magnet/ed2k 订阅任务都卡在 0 B 且不报错**。开 cgo 后走 libc 的 `getaddrinfo`，
由 netd 解析，实测正常。`-static-libstdc++` 是必须的：uTP 那部分是 C++，
不静态链会缺 `libc++_shared.so`，进程直接 CANNOT LINK。

x86_64 模拟器同法，把 target 换成 `x86_64-linux-android21`、`GOARCH=amd64` 即可。

> 内核必须在设备/桌面端本地运行，只监听 `127.0.0.1`，不要改成 `0.0.0.0`。

## 4. Linux 打包

Linux 端没有独立壳：内核 + 启动器脚本 + 桌面项，就这三样。

```bash
cd core
GOOS=linux GOARCH=amd64 CGO_ENABLED=0 go build -trimpath -buildvcs=false \
  -ldflags "-s -w -X github.com/GopeedLab/gopeed/pkg/base.Version=1.1.3" \
  -o zaixia-linux-amd64 .
```

产物约 52 MB（54,587,552 字节）。打 tar.gz 时必须显式写执行位——Windows 上解包会丢 `+x`，用 `tar --mode` 或 Python 的 `tarfile` 手工构造 TarInfo：

```
zaixia-linux-amd64/          目录 755
├── zaixia-linux-amd64       内核 755
├── start.sh                 755
├── README.md                644
└── LICENSE                  644
```

### deb 包

deb 就是 ar 归档里套 `control.tar.gz` + `data.tar.gz`，规范公开，可以纯脚本构造：

```
control.tar.gz    ./control ./md5sums ./postinst(755) ./postrm
data.tar.gz       ./opt/zaixia/{内核,启动器,README,LICENSE}
                  ./usr/local/bin/zaixia            -> /opt/zaixia/zaixia（软链）
                  ./usr/share/applications/zaixia.desktop
                  ./usr/share/icons/hicolor/128x128/apps/zaixia.png
```

> 两个必踩的坑：①data.tar 里必须先写目录条目（`./opt/`、`./opt/zaixia/`…），少了会报 `unable to create ... No such file or directory`，dpkg 不替你补父目录；②`postrm` 要先 `pkill` 掉内核再删文件，进程还在写时删目录会留残渣。

装完自检：

```bash
dpkg-deb -I zaixia_1.1.3_amd64.deb
dpkg -c  zaixia_1.1.3_amd64.deb | grep '^d'
sudo dpkg -i zaixia_1.1.3_amd64.deb && zaixia
```

启动器要点：探活 `/api/v1/info`，端口没起就拉起内核并轮询 20 秒；窗口按 `google-chrome → chromium → microsoft-edge → brave → vivaldi → opera` 顺序找 Chromium 系浏览器，用 `--app=` 开无地址栏窗口，全无则回落 `xdg-open`。

## 5. 浏览器扩展

无需构建，Chrome/Edge 打开「扩展程序 → 开发者模式 → 加载已解压的扩展程序」，选 `extension/` 目录即可。打包 `.crx` 用浏览器内置打包功能。

## 6. 站点

静态页直接部署，PHP 部分只依赖扩展：

```
site/
├── index.html  style.css  app.js
├── help/ download/ changelog/ blog/ feedback/ verify/ icons/
├── api/        version.json、埋点上报
└── admin/      后台（部署后改成随机目录名）
```

检查 PHP 语法（部署前必跑）：

```bash
php -l site/admin/index.php
for f in site/admin/inc/*.php; do php -l "$f"; done
```

## 7. 发版检查清单

- [ ] 三端 `version` / `versionCode` 同步递增（`versionCode` 必须单调，客户端按它比对）
- [ ] `site/api/version.json` 的 `size` 与 `md5` 与实际安装包一致
- [ ] 官网首页与下载页的版本号串已更新
- [ ] 安卓 `versionCode` 大于上一版，否则装不上
- [ ] 安装包上传到官网 `download/` 与 GitHub Releases 两处
- [ ] Linux：tar.gz 与 deb 的 MD5 同步进下载页与 `install.sh` 里的校验值
- [ ] 老版本客户端能收到更新提示，且更新后不再重复提示
