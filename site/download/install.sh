#!/usr/bin/env bash
# 在下 Zaixia · Linux 一键安装（作者 Holin <https://www.zaixia.org>）
#
# 用法（推荐，装到 /opt，需要 sudo）：
#   curl -fsSL https://www.zaixia.org/download/install.sh | sudo bash
#
# 不想用 root（装到 ~/.local，不需要 sudo）：
#   curl -fsSL https://www.zaixia.org/download/install.sh | bash -s -- --user
#
# 卸载：zaixia-uninstall
set -euo pipefail

VER="1.1.4"
BASE="https://www.zaixia.org/download"
PKG="zaixia-linux-amd64.tar.gz"
IFS=$'\n\t'

MODE="system"
for a in "$@"; do
  case "$a" in
    --user) MODE="user" ;;
    --system) MODE="system" ;;
    -h|--help)
      printf '%s\n' \
        "在下 Zaixia Linux 安装脚本" \
        "  默认：装到 /opt/zaixia（需要 sudo）" \
        "  --user：装到 ~/.local/opt/zaixia，不需要 root" \
        "  卸载：zaixia-uninstall"
      exit 0
      ;;
  esac
done

if [ "$(id -u)" -eq 0 ] && [ "$MODE" = "user" ]; then
  echo "以 root 运行时不要加 --user"; exit 1
fi
if [ "$MODE" = "system" ] && [ "$(id -u)" -ne 0 ]; then
  echo "系统安装需要 root，请用：sudo bash，或改用 --user 安装到个人目录"
  exit 1
fi

case "$(uname -m)" in
  x86_64|amd64) ;;
  *) echo "当前只提供 x86_64（amd64）包，你的架构是 $(uname -m)"; exit 1 ;;
esac

if [ "$MODE" = "system" ]; then
  APP=/opt/zaixia
  BIN=/usr/local/bin
  DESK=/usr/share/applications
  ICON=/usr/share/icons/hicolor/128x128/apps
else
  APP="$HOME/.local/opt/zaixia"
  BIN="$HOME/.local/bin"
  DESK="$HOME/.local/share/applications"
  ICON="$HOME/.local/share/icons/hicolor/128x128/apps"
fi

TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

echo "==> 下载 $PKG（约 24 MB）"
if command -v curl >/dev/null 2>&1; then
  curl -fL --retry 3 -o "$TMP/$PKG" "$BASE/$PKG"
else
  wget -O "$TMP/$PKG" "$BASE/$PKG"
fi

echo "==> 校验完整性"
SUM="$(md5sum "$TMP/$PKG" | awk '{print $1}')"
EXPECT="fc64967e1b803ac9231bad5c46a38442"
if [ "$SUM" != "$EXPECT" ]; then
  echo "校验不一致，已中止。实际 $SUM，期望 $EXPECT"
  exit 1
fi

echo "==> 安装到 $APP"
mkdir -p "$APP"
tar xzf "$TMP/$PKG" -C "$TMP"
cp -f "$TMP/zaixia-linux-amd64/zaixia-linux-amd64" "$APP/"
cp -f "$TMP/zaixia-linux-amd64/README.md" "$APP/" 2>/dev/null || true
cp -f "$TMP/zaixia-linux-amd64/LICENSE" "$APP/" 2>/dev/null || true
chmod 755 "$APP/zaixia-linux-amd64"

# 启动器与桌面项
cat > "$APP/zaixia" <<'LAUNCH'
#!/usr/bin/env bash
# 在下 Zaixia · Linux 启动器（作者 Holin <https://www.zaixia.org>，GPL-3.0-or-later）
#
# 职责只有三件：内核没起就起、等到端口就绪、用独立窗口打开界面。
# 用 Chromium 系的 --app 模式是为了没有地址栏和标签页——看起来就是个桌面应用；
# 机器上只有 Firefox 时退回系统默认浏览器，功能一样，只是多一条地址栏。
#
# 用法：
#   zaixia                     打开界面
#   zaixia "magnet:?xt=urn:..." 建任务并打开界面
#   ZA_PORT=8080 zaixia        换端口
set -uo pipefail

APP_DIR="$(cd "$(dirname "$(readlink -f "$0")")" && pwd)"
PORT="${ZA_PORT:-18930}"
ADDR="127.0.0.1"
DATA="${XDG_DATA_HOME:-$HOME/.local/share}/zaixia"
DL="${ZA_DOWNLOAD_DIR:-$HOME/Downloads}"
LOGDIR="$DATA/logs"
mkdir -p "$DATA/storage" "$LOGDIR" "$DL" 2>/dev/null || true
URL="http://$ADDR:$PORT"

core_up() { curl -fs --max-time 1 "$URL/api/v1/info" >/dev/null 2>&1; }

start_core() {
  if [ ! -x "$APP_DIR/zaixia-linux-amd64" ]; then
    echo "找不到内核：$APP_DIR/zaixia-linux-amd64" >&2
    return 1
  fi
  nohup "$APP_DIR/zaixia-linux-amd64" \
    -addr "$ADDR" -port "$PORT" -pf linux \
    -storage "$DATA/storage" -download-dir "$DL" \
    -ver 1.1.4 -vcode 10104 >> "$LOGDIR/core.log" 2>&1 &
  echo $! > "$DATA/core.pid" 2>/dev/null || true
  for _ in $(seq 1 80); do
    core_up && return 0
    sleep 0.25
  done
  echo "内核启动超时，日志：$LOGDIR/core.log" >&2
  return 1
}

open_ui() {
  local b
  for b in google-chrome google-chrome-stable chromium chromium-browser microsoft-edge brave-browser vivaldi opera; do
    if command -v "$b" >/dev/null 2>&1; then
      "$b" --app="$URL" --window-size=1180,820 --user-data-dir="$DATA/window" >/dev/null 2>&1 &
      return 0
    fi
  done
  if command -v xdg-open >/dev/null 2>&1; then
    xdg-open "$URL" >/dev/null 2>&1 &
    return 0
  fi
  echo "没有可用浏览器，请手动打开：$URL"
}

add_task() {
  local link="$1"
  core_up || start_core || return 1
  if command -v python3 >/dev/null 2>&1; then
    python3 - "$link" "$PORT" <<'PY' >/dev/null 2>&1 || true
import json, sys, urllib.request
url, port = sys.argv[1], sys.argv[2]
body = json.dumps({"req": {"url": url}, "opts": {}}).encode()
req = urllib.request.Request("http://127.0.0.1:%s/api/v1/tasks" % port, data=body,
                             headers={"Content-Type": "application/json"})
urllib.request.urlopen(req, timeout=10).read()
PY
    return 0
  fi
  local esc="${link//\\/\\\\}"
  esc="${esc//\"/\\\"}"
  curl -fs -X POST "$URL/api/v1/tasks" -H 'Content-Type: application/json' \
       --data-binary "{\"req\":{\"url\":\"$esc\"},\"opts\":{}}" >/dev/null 2>&1 || true
}

if [ $# -gt 0 ] && [ -n "${1:-}" ]; then
  add_task "$1" || true
fi

core_up || start_core || exit 1
open_ui
LAUNCH
chmod 755 "$APP/zaixia"

mkdir -p "$BIN" "$DESK" "$ICON"
ln -sf "$APP/zaixia" "$BIN/zaixia"

if command -v curl >/dev/null 2>&1; then
  curl -fsL -o "$ICON/zaixia.png" "https://www.zaixia.org/logo.png" 2>/dev/null || true
fi
cat > "$DESK/zaixia.desktop" <<'DESKTOP'
[Desktop Entry]
Type=Application
Version=1.0
Name=在下 Zaixia
Name[zh_CN]=在下 Zaixia
Name[en]=Zaixia
GenericName=下载器
GenericName[en]=Downloader
Comment=开源免费不限速的多协议下载器（BT 磁力 / ED2K / HTTP / 网盘）
Comment[en]=Open-source downloader: BT, magnet, ED2K, HTTP
Exec=zaixia %u
Icon=zaixia
Terminal=false
Categories=Network;FileTransfer;P2P;
Keywords=download;downloader;bt;magnet;torrent;ed2k;zaixia;下载;磁力;
StartupNotify=true
MimeType=x-scheme-handler/magnet;
DESKTOP
chmod 644 "$DESK/zaixia.desktop"

# 注册 magnet 协议：浏览器点磁力链接能唤起
if command -v xdg-mime >/dev/null 2>&1; then
  xdg-mime default zaixia.desktop x-scheme-handler/magnet 2>/dev/null || true
fi
if command -v update-desktop-database >/dev/null 2>&1; then
  update-desktop-database "$DESK" >/dev/null 2>&1 || true
fi
if command -v gtk-update-icon-cache >/dev/null 2>&1; then
  gtk-update-icon-cache -f -t "$(dirname "$(dirname "$(dirname "$ICON")")")" >/dev/null 2>&1 || true
fi

# 卸载脚本
cat > "$BIN/zaixia-uninstall" <<UNINST
#!/usr/bin/env bash
# 卸载三步：停内核 → 等它真退出 → 删文件。
# 三个实测出来的坑（云主机上验出来的）：
#   ① pkill -x 用进程全名匹配不可靠，Linux 的 comm 只保留 15 字符（zaixia-linux-am），
#      永远匹配不上，必须按 cmdline 里的绝对路径匹配（pkill -f）；
#   ② pkill -f 不加行首锚定，会把「命令行里恰好含这个绝对路径」的父 shell 一起杀掉
#      （实测终端直接 exit 143 消失），所以要写成 pkill -f "^<内核绝对路径>"，
#      只匹配整条 cmdline 以该路径开头的进程；
#   ③ 正在运行的可执行文件被删除时，ext4 立刻回收，但 FUSE / NFS 上会先改名成
#      .fuse<ino> 占位、等句柄释放才真删，所以删完要复查重试，而不是甩一句 sudo。
set -u
DATA="\$HOME/.local/share/zaixia"
CORE="$APP/zaixia-linux-amd64"

stop_core() {
  if [ -f "\$DATA/core.pid" ]; then
    _p="\$(cat "\$DATA/core.pid" 2>/dev/null)"
    [ -n "\$_p" ] && kill "\$_p" 2>/dev/null || true
  fi
  pkill -f "^\$CORE" 2>/dev/null || true
  _i=0
  while [ "\$_i" -lt 20 ]; do
    pgrep -f "^\$CORE" >/dev/null 2>&1 || break
    sleep 0.3
    _i=\$((_i + 1))
  done
  if pgrep -f "^\$CORE" >/dev/null 2>&1; then
    pkill -9 -f "^\$CORE" 2>/dev/null || true
    sleep 1
  fi
}

stop_core

rm -f "$BIN/zaixia" "$BIN/zaixia-uninstall" 2>/dev/null || true
rm -f "$DESK/zaixia.desktop" 2>/dev/null || true
rm -f "$ICON/zaixia.png" 2>/dev/null || true

for _try in 1 2 3 4 5; do
  rm -rf "$APP" 2>/dev/null || true
  [ -d "$APP" ] || break
  sleep 1
done

if [ -d "$APP" ] || [ -e "$BIN/zaixia" ]; then
  echo "程序文件没删干净，多半是文件系统还没释放句柄（FUSE / NFS 会留 .fuse* 占位）："
  ls -la "$APP" 2>/dev/null | tail -n +2
  echo "等几秒再跑一次 zaixia-uninstall 即可，不用 sudo。"
  exit 1
fi
echo "已卸载程序。个人数据（任务记录、下载缓存）在 \$DATA，需要清就手动删。"
UNINST
chmod 755 "$BIN/zaixia-uninstall"

echo
echo "装好了。三种打开方式，任选："
echo "  · 应用菜单里找「在下 Zaixia」"
echo "  · 终端敲 zaixia"
echo "  · 浏览器点磁力链接会自动唤起"
echo
echo "任务记录：$HOME/.local/share/zaixia   下载目录：$HOME/Downloads"
echo "卸载：zaixia-uninstall"
