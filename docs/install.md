# Linux 安装指南

Linux 版和 Windows 版是同一套内核、同一套界面，差别只在「怎么装、怎么打开」。

## 四种装法

| 方式 | 适用 | 一条命令 |
| --- | --- | --- |
| 一键脚本（推荐） | Debian / Ubuntu / Deepin / UOS / Fedora / Arch 等绝大多数发行版 | `curl -fsSL https://www.zaixia.org/download/install.sh \| sudo bash` |
| deb 包 | Debian 系，习惯双击安装、用软件中心管 | `sudo apt install ./zaixia_1.1.3_amd64.deb` |
| 免 root | 公司电脑、共享主机、没 sudo 权限 | `bash install.sh --user` |
| 只要内核 | 服务器 / NAS / 无桌面环境 | 解压 tar.gz 后 `./start.sh` |

## 1. 一键脚本（系统安装）

```bash
curl -fsSL https://www.zaixia.org/download/install.sh | sudo bash
```

脚本做的事：

1. 核对架构，只放行 `x86_64`；
2. 下载 `zaixia-linux-amd64.tar.gz`（24.2 MB），校验 MD5，不一致立即中止；
3. 内核与启动器落到 `/opt/zaixia/`；
4. 建命令 `/usr/local/bin/zaixia`；
5. 装桌面项 `/usr/share/applications/zaixia.desktop` 与 128×128 图标；
6. 注册磁力链接处理程序，浏览器点 `magnet:` 会直接唤起在下并建任务。

## 2. deb 包（双击安装）

```bash
sudo apt install ./zaixia_1.1.3_amd64.deb
```

包信息：`zaixia 1.1.3` / amd64 / 25,446,108 字节 / MD5 `6285239441c7065f288fd3528ffc3cd3`。

卸载：`sudo apt remove zaixia`，任务记录与下载缓存不动。

> deb 只提供 amd64。ARM 设备需自行交叉编译，见 [构建与打包](build.md)。

## 3. 免 root 安装

```bash
curl -fsSL -o install.sh https://www.zaixia.org/download/install.sh
bash install.sh --user
```

落位：

```
~/.local/opt/zaixia/                        程序本体
~/.local/bin/zaixia                         启动命令（软链）
~/.local/bin/zaixia-uninstall               卸载命令
~/.local/share/applications/zaixia.desktop  菜单项
~/.local/share/icons/hicolor/128x128/apps/  图标
```

## 4. 只要内核（服务器 / NAS）

```bash
curl -fsSL -o zaixia.tar.gz https://www.zaixia.org/download/zaixia-linux-amd64.tar.gz
tar xzf zaixia.tar.gz && cd zaixia-linux-amd64
./start.sh
```

静态编译，不依赖 .NET、WebView2 与桌面环境。启动后浏览器打开 `http://127.0.0.1:18930`。

```bash
PORT=8080 ./start.sh        # 换端口
ADDR=0.0.0.0 ./start.sh     # 局域网 / 远程访问
```

## 5. 装完怎么打开

- **应用菜单**：搜「在下 Zaixia」，点开是独立窗口，没有地址栏、没有标签页；
- **命令行**：`zaixia`；
- **磁力链接**：浏览器点 `magnet:?xt=...`，系统交给在下并直接建任务。

窗口用系统里已有的 Chromium 系浏览器（Chrome / Chromium / Edge / Brave / Vivaldi / Opera）以应用模式打开，不需要额外运行时；一个都没有时退回系统默认浏览器。

## 6. 环境变量

| 变量 | 默认 | 作用 |
| --- | --- | --- |
| `ZA_PORT` | 18930 | 内核监听端口（桌面启动器） |
| `ZA_DOWNLOAD_DIR` | `~/Downloads` | 下载落盘目录 |
| `PORT` / `ADDR` | 18930 / 127.0.0.1 | tar.gz 里的 `start.sh` |

数据目录固定 `~/.local/share/zaixia`：`storage`、`logs`、`window`、`core.pid`。

## 7. 卸载

```bash
zaixia-uninstall          # 一键脚本 / --user 装的
sudo apt remove zaixia    # deb 装的
```

先停内核再删程序；`~/.local/share/zaixia` 里的任务记录与下载缓存保留。

## 8. 排障

| 现象 | 处理 |
| --- | --- |
| 菜单里搜不到 | `update-desktop-database ~/.local/share/applications`，注销重登 |
| 白屏 / 一直转圈 | 看 `~/.local/share/zaixia/logs/core.log`；端口被占就 `ZA_PORT=18931 zaixia` |
| 提示找不到浏览器 | 装一个 Chromium 系浏览器，或手动开 `http://127.0.0.1:18930` |
| 磁力点了没反应 | `xdg-mime default zaixia.desktop x-scheme-handler/magnet` |
| Wayland 下窗口位置不记 | Chromium 应用模式限制，切 X11 会话 |
| 卸载说「程序文件没删干净」 | 内核还在跑、句柄没释放（FUSE / NFS 会留 `.fuse*` 占位），等几秒再跑一次 `zaixia-uninstall`，不用 sudo |
| BT 没速度 | 路由器放行 TCP/UDP，见站内端口映射文章 |

## 9. 暂未提供的形态

AppImage、Snap、Flatpak 属于分发渠道，需要额外工具链与商店账号，暂未做；先保证 deb、一键脚本、免 root、内核包四条路可用。
