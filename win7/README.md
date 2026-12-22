# Win7 分支（1.0.5 线）

给还在 Windows 7 / .NET Framework 4.8 环境跑的机器留的一条线，与主线代码分开维护。
主线用 .NET 8 + 新版 WebView2，Win7 用 .NET Framework 4.8 + 旧版 WebView2 Runtime，API 面有差异，所以壳单独一份。

| 目录 | 内容 |
| --- | --- |
| `core/` | Win7 内核源码（Go），比主线少了 ED2K 服务器探测与剪贴板监听等依赖较新系统 API 的模块 |
| `desktop/` | Win7 桌面壳（C# / WPF，.NET Framework 4.8） |

安装包：`Zaixia-1.0.5-win7-x64.zip`（GitHub Releases / 官网下载页均有）。

## 与主线的差异

1. 内核去掉了 `ed2k_servers.go`、`clipboard_*.go`、`track_*.go` 里的 Win10+ API 调用，改用兼容实现。
2. 壳的 `Updater.cs` 走独立的更新清单（`channel=win7`），避免 Win7 用户被推到主线包里跑不起来。
3. 悬浮窗、资源库窗口与主线保持同一套交互，只是少了圆角与亚克力这些系统级效果。

编译：

```bash
cd win7/core
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags "-s -w" -o zaixia-core.exe .
```

壳用 Visual Studio 2022 打开 `desktop/zaixia-shell-win7.csproj`（目标框架 .NET Framework 4.8）直接生成。
