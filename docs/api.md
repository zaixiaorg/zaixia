# 接口

这一页只讲**能被外部调用的东西**：内核控制面、站点公开接口。内部函数调用不在文档范围，读源码更快。

所有接口都遵循两条原则：

1. **只在本机**。内核只监听 `127.0.0.1`，不做鉴权，因为外部根本连不上。要跨机器用，请自行套 SSH 隧道或反代并加认证。
2. **JSON 进、JSON 出**。除 `/fs/` 的文件流与 `/events` 的 WebSocket 外，请求与响应都是 `application/json`。

---

## 一、内核控制面

### 启动参数

| 参数 | 默认值 | 说明 |
|---|---|---|
| `-addr` | `127.0.0.1` | 监听地址，只写 IP，不要带端口 |
| `-port` | `18930` | 监听端口，整数 |
| `-storage` | 平台默认 | 任务持久化目录（`gopeed.db` 落在这里） |
| `-download-dir` | 系统下载目录 | 默认下载位置 |
| `-web-dir` | 内置 | 前端静态资源目录，壳通常指向自己的资源 |
| `-headless` | `false` | 无界面模式，不打开浏览器 |
| `-pf` | `windows` | 平台标识，取值 `windows` / `windows7` |
| `-ver` | 版本号 | 上报给站点的版本字符串 |
| `-vcode` | 版本码 | 整数版本码，用于增量更新比较 |

> 注意：`-addr` 只接受 IP。传 `127.0.0.1:8097` 会拼成非法地址，表现为监听失败、日志却提示端口被占用。

### 路由总览

内核在 `core/main.go` 注册了四组路由：

| 路径 | 类型 | 作用 |
|---|---|---|
| `/api/` | HTTP | 控制面主体：任务增删改查、应用设置、插件、限速 |
| `/events` | WebSocket | 服务端推送：任务进度、状态变化、全局事件 |
| `/fs/` | HTTP | 读取任务对应的本地文件（边下边播、预览） |
| `/` | HTTP | 前端静态资源 |

### 任务相关

任务接口沿用 Gopeed 的控制面语义（`/api/v1/...`），字段名在内核、桌面壳、安卓端三处保持一致，这是刻意设计的——三端共用一套数据结构，减少一次翻译就少一处 bug：

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | string | 任务 ID |
| `status` | string | `ready` / `running` / `pause` / `wait` / `error` / `done` |
| `progress` | object | 已完成字节、总字节、百分比 |
| `speed` | int | 当前速度（字节/秒） |
| `peers` | int | 连接的 Peer 数（BT 任务有值） |

任务的增、删、暂停、继续走 `/api/` 下的对应动作，具体报文请直接对照 `core/main.go` 的 `handleAPI` 分支——那里是唯一权威，文档不复述参数以免与代码漂移。

### 应用级接口

`/api/app/*` 是给桌面壳与安卓端用的应用层能力，和「任务」是两回事：

| 端点 | 作用 |
|---|---|
| `/api/app/overview` | 首页概览：任务统计、速度汇总、版本信息 |
| `/api/app/settings` | 读写客户端设置（下载目录、主题、更新通道等） |
| `/api/app/theme` | 主题切换（浅色 / 深色 / 跟随系统） |
| `/api/app/clipboard` | 读取剪贴板里的链接，用于「粘贴即建任务」 |
| `/api/app/autostart` | 开机自启开关 |
| `/api/app/notify` | 触发系统通知 |
| `/api/app/store` | 插件市场列表（服务端代理上游商店） |
| `/api/app/store/install` | 安装插件 |
| `/api/app/store/icon` | 插件图标代理 |
| `/api/app/ext/remove` | 卸载插件 |
| `/api/app/ext/test` | 插件连通性测试 |
| `/api/app/quark/peek` | 夸克分享链接预解析（拿文件名与大小） |
| `/api/app/peers` | BT 任务 Peer 明细 |
| `/api/app/ratelimit` | 全局 / 单任务限速设置 |
| `/api/app/tasks/pause-all` | 全部暂停 |
| `/api/app/tasks/resume-all` | 全部继续 |
| `/api/app/open` | 用系统默认程序打开文件 |
| `/api/app/reveal` | 在文件管理器中定位文件 |
| `/api/app/openurl` | 用系统浏览器打开链接 |
| `/api/app/track` | 埋点上报（可在设置里关闭） |
| `/api/app/notice` | 站内公告拉取 |
| `/api/app/close-mode` | 关闭按钮行为（最小化到托盘 / 退出） |
| `/api/app/ed2k/servers` | ED2K 服务器列表 |
| `/api/app/upnp` | UPnP 端口映射状态与开关 |
| `/api/app/shutdown` | 内核退出（壳退出前调用） |

### 事件流

`/events` 是 WebSocket。连上后内核会推送状态变更，客户端按消息里的类型字段分发，不需要轮询。三端都用这一条连接刷新界面，这是「速度、进度、Peer 数」能做到秒级刷新的原因。

---

## 二、站点接口

站点接口是公开的，全部在 `site/api/` 下，返回 JSON。

| 端点 | 方法 | 说明 |
|---|---|---|
| `/api/version.json` | GET | 版本清单，客户端自动更新的唯一数据源 |
| `/api/hotwords.php` | GET | 搜索推荐词，参数 `n` 控制条数（4–20）；`raw=1` 返回各源原始榜单（后台大屏用）；`reset=1&k=<口令>` 强制刷新缓存 |
| `/api/search.php` | GET | 磁力聚合检索，服务端多源并行，结果去重后按健康度排序 |
| `/api/app_store.php` | GET | 插件市场数据，代理上游并补图标 |
| `/api/nav.php` | GET | 资源库条目 |
| `/api/vod.php` | GET | 在线即看解析 |
| `/api/track.php` | POST | 客户端埋点上报入口，写库前做字段校验与 IP 归属解析 |
| `/api/push.php` | GET | 定向推送拉取（按平台、版本、地域筛选） |

### version.json

自动更新的全部逻辑都建立在这一个文件上，结构如下（字段名为准，示例值仅示意）：

```json
{
  "schema": 1,
  "updated": 1797952866,
  "windows": { "ver": "1.1.3", "code": 10103, "size": 30945079, "md5": "…", "url": "…" },
  "windows7": { "ver": "1.0.5", "code": 10005, "size": 14397646, "md5": "…", "url": "…" },
  "android": { "ver": "1.3.6", "code": 19, "size": 32185382, "md5": "…", "url": "…" },
  "extension": { "ver": "1.0.0", "code": 10000, "size": 50807, "md5": "…", "url": "…" }
}
```

客户端比较 `code` 决定是否更新，下载后校验 `md5` 与 `size`，两项都对才替换。所以**发版时改代码不改这个文件，用户永远收不到更新**——这是最容易忘的一步，构建文档里的发版清单专门列了它。

### 热词接口

```bash
# 客户端推荐词，取 10 个
GET /api/hotwords.php?n=10

# 后台大屏要的各源原始榜单（微博 / 百度 / 知乎 / 豆瓣 / B站）
GET /api/hotwords.php?raw=1

# 手动强制刷新（换榜了想立刻生效时用）
GET /api/hotwords.php?reset=1&k=<后台生成的口令>
```

抓取结果落盘缓存 10 分钟，客户端推荐词与后台热榜共用同一次抓取、同一份缓存。任一源失败不影响其它源；全挂时返回内置兜底词表，保证客户端永远有词可点。

---

## 三、扩展点

| 想做的事 | 改哪里 |
|---|---|
| 加一种下载协议 | `core/` 下实现下载器接口并注册到 `main.go` |
| 加一个客户端设置项 | `core/main.go` 的 `/api/app/settings` + 前端设置页 |
| 加一个站点接口 | `site/api/` 新建 php，遵循上面的 JSON 约定 |
| 改搜索结果排序 | `site/api/search.php` 的聚合与打分段 |
| 加一个后台面板 | `site/admin/inc/` 新建面板文件 + `index.php` 加路由 |
