# zaixia-core · 下载内核

「在下」的下载内核，Go 编写，编译产物就是桌面端同目录下的 `zaixia-core.exe`。
桌面壳（`../desktop/`）只负责窗口与更新，所有下载能力都在这里。

- 模块路径：`github.com/holin/zaixia-core`
- Go 版本：1.27+
- 作者：Holin
- 许可：GPL-3.0（与仓库根 LICENSE 一致）

## 它做什么

| 文件 | 职责 |
| --- | --- |
| `main.go` | 进程入口、HTTP/JSON 控制面（建任务、暂停、删除、限速）、与壳的双向通信 |
| `store.go` / `store_local.go` | 任务持久化（本地文件库），断点续传与重启恢复 |
| `bulk.go` | 批量建任务与队列调度 |
| `ratelimit.go` / `tuning.go` | 全局限速、连接数与分片调优（速度归因的落点） |
| `peers.go` / `upnp.go` | BT Peer 观测、UPnP 端口映射 |
| `ed2k_servers.go` | ED2K 服务器列表与连接 |
| `quark_peek.go` | 夸克分享页预解析（免登录取文件名与大小） |
| `ext_check.go` | 云盘直链有效性体检（百度系 token 刷新等） |
| `taskfix.go` | 任务异常态修复（卡住、误报完成、路径失效） |
| `clipboard_*.go` / `disk_*.go` / `system_*.go` | 各平台的剪贴板、磁盘空间、系统信息 |
| `track.go` / `track_win.go` / `track_other.go` | 使用统计（匿名、可关闭，见文件头注释） |
| `url_open.go` | 用系统浏览器打开检索页 |

## 编译

```bash
cd core
# 1) 准备依赖：本项目基于 GopeedLab/gopeed（GPL-3.0），本仓库不重复分发其源码
git clone https://github.com/GopeedLab/gopeed ../gopeed-src
git clone https://github.com/wlynxg/anet ../../third/anet

# 2) 编译（Windows 示例）
GOOS=windows GOARCH=amd64 go build -trimpath -ldflags "-s -w" -o zaixia-core.exe .
```

`go.mod` 末尾保留了本地 `replace`：

```
replace github.com/GopeedLab/gopeed => ../gopeed-src
replace github.com/wlynxg/anet v0.0.5 => ../../third/anet
```

这两条是为了指向本地 fork。如果你拉的是上游干净版本、且不需要本项目对上游的最小改动，可以把两行 `replace` 删掉，
改成正式版本号后 `go mod tidy` 即可；`anet` 在 Windows 下本就以系统 API 实现，删掉 replace 通常也能编译通过。

> 为什么不上游依赖直接写死版本：内核里有若干处针对 BT 分片调度与断点续传的修复，改动集中在 fork 中。
> 只发布 diff 会让复现变复杂，所以这里选择「主仓库留内核源码 + 依赖按 Gopeed 上游获取」，两边都是 GPL-3.0，兼容。

## 与客户端的契约

壳启动内核后通过本地 HTTP 交互，任务状态字段（`status`、`speed`、`progress`、`peers`）与安卓端 `Core.java`
保持同名同义，方便三端共用一套后台统计口径。
