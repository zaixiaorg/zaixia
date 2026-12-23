// 在下 Zaixia —— 高性能多协议下载器（自研外壳 + 自有界面）
//
// 说明：
//   - 下载内核基于 GopeedLab/gopeed 的 Go 引擎（纯 Go、无 CGO），本项目在其之上
//     自建 HTTP 服务层与前端，并针对内核缺陷做了修复与功能扩展。
//   - 数据、数据库、日志、临时文件全部落在可执行文件同级目录，不写系统盘。
//
// 作者：Holin
package main

import (
	"bytes"
	"embed"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"io/fs"
	"log"
	"net"
	"net/http"
	"os"
	"os/exec"
	"os/signal"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/GopeedLab/gopeed/pkg/api"
	"github.com/GopeedLab/gopeed/pkg/base"
	"github.com/GopeedLab/gopeed/pkg/download"
)

//go:embed all:dist
var distRoot embed.FS

// buildVer 由构建脚本用 -X main.buildVer=1.1.5 注入。
// 没有启动参数 -ver 时（直接双击内核、或某些自定义启动器）用它兜底，
// 保证 /api/v1/info 永远不会把 "dev" 抛给界面。
var buildVer = "dev"

const (
	appTitle = "在下"
)

// ---------------------------------------------------------------- 事件广播
//
// 内核的事件回调是"单监听器"设计（一个进程只能注册一个 listener），
// 这在桌面端多窗口/多标签下会互相抢占。这里在服务层做一次扇出：
// 内核 -> hub -> 所有 SSE 连接。
type eventHub struct {
	mu   sync.RWMutex
	subs map[chan string]struct{}
}

func newEventHub() *eventHub {
	return &eventHub{subs: make(map[chan string]struct{})}
}

func (h *eventHub) subscribe() chan string {
	ch := make(chan string, 128)
	h.mu.Lock()
	h.subs[ch] = struct{}{}
	h.mu.Unlock()
	return ch
}

func (h *eventHub) unsubscribe(ch chan string) {
	h.mu.Lock()
	if _, ok := h.subs[ch]; ok {
		delete(h.subs, ch)
		close(ch)
	}
	h.mu.Unlock()
}

// publish 永不阻塞：慢客户端丢事件，由前端定时对账兜底。
func (h *eventHub) publish(payload string) {
	h.mu.RLock()
	defer h.mu.RUnlock()
	for ch := range h.subs {
		select {
		case ch <- payload:
		default:
		}
	}
}

// ---------------------------------------------------------------- 应用
type app struct {
	dl        *download.Downloader
	svc       *api.Service
	hub       *eventHub
	webFS     fs.FS
	exeDir    string
	storage   string
	startedAt time.Time
	netProf   *netProfile
}

func main() {
	port := flag.Int("port", 18930, "HTTP 监听端口")
	addr := flag.String("addr", "127.0.0.1", "监听地址")
	storageDir := flag.String("storage", "", "数据目录（默认：程序目录/storage）")
	downloadDir := flag.String("download-dir", "", "默认下载目录（默认：程序目录/Downloads）")
	webDir := flag.String("web-dir", "", "外置界面目录（覆盖内嵌资源，改界面无需重编）")
	headless := flag.Bool("headless", false, "仅启动内核，不注册 Web 服务（调试用）")
	// 统计用的平台与版本号。外壳启动内核时会显式传入，独立跑内核时用默认值。
	pfFlag := flag.String("pf", "windows", "平台标识（统计用）：windows / windows7")
	verFlag := flag.String("ver", "1.0.8", "客户端版本号（统计用）")
	vcodeFlag := flag.Int("vcode", 10006, "客户端版本号-数字（统计用）")
	flag.Parse()

	log.SetFlags(log.Ltime | log.Lmsgprefix)
	log.SetPrefix("[在下] ")

	exe, err := os.Executable()
	if err != nil {
		fatal("无法定位程序路径: %v", err)
	}
	exeDir := filepath.Dir(exe)
	if p, err := filepath.EvalSymlinks(exeDir); err == nil {
		exeDir = p
	}

	if *storageDir == "" {
		*storageDir = filepath.Join(exeDir, "storage")
	}
	if err := os.MkdirAll(*storageDir, 0o755); err != nil {
		fatal("创建数据目录失败: %v", err)
	}
	// 日志同时落盘，界面上的「打开日志目录」才有的可看
	if lf, err := os.OpenFile(filepath.Join(*storageDir, "zaixia.log"), os.O_CREATE|os.O_APPEND|os.O_WRONLY, 0o644); err == nil {
		log.SetOutput(io.MultiWriter(os.Stderr, lf))
		defer lf.Close()
	}
	if *downloadDir == "" {
		*downloadDir = filepath.Join(exeDir, "Downloads")
	}

	a := &app{
		hub:       newEventHub(),
		exeDir:    exeDir,
		storage:   *storageDir,
		startedAt: time.Now(),
	}

	// 使用统计：随机设备号落 storage/device.id，与账号、硬件标识无关
	trk.init(*storageDir, *pfFlag, *verFlag, *vcodeFlag)
	// 版本号真源：优先用启动参数 -ver（壳、start.sh 都会传），
	// 没传时退回编译期注入的 buildVer，最后才落到内核默认的 "dev"。
	// 这样不管从哪条路启动，/api/v1/info 都不会把 dev 抛给界面。
	if v := strings.TrimSpace(*verFlag); v != "" && v != "1.0.8" {
		base.Version = v
	} else if v := strings.TrimSpace(buildVer); v != "" && v != "dev" {
		base.Version = v
	}
	defer func() {
		if v := recover(); v != nil {
			trk.crash(fmt.Sprintf("%v", v))
			panic(v)
		}
	}()

	// 端口预占用检测：已有实例在跑就直接退出，交给外壳去激活旧窗口。
	ln, err := net.Listen("tcp", net.JoinHostPort(*addr, strconv.Itoa(*port)))
	if err != nil {
		log.Printf("端口 %d 已被占用，判定已有实例在运行", *port)
		os.Exit(2)
	}

	// ---- 内核初始化
	dcfg := &download.DownloaderConfig{
		ProductionMode:  false,
		RefreshInterval: 400,
		Storage:         download.NewBoltStorage(*storageDir),
		StorageDir:      *storageDir,
		TempDir:         filepath.Join(*storageDir, "temp"),
	}
	a.dl = download.NewDownloader(dcfg)
	if err := a.dl.Setup(); err != nil {
		fatal("初始化下载内核失败: %v", err)
	}

	store, err := a.dl.GetConfig()
	if err != nil {
		fatal("读取配置失败: %v", err)
	}
	firstLoad := store.FirstLoad
	if firstLoad || store.DownloadDir == "" {
		store.DownloadDir = *downloadDir
	}
	if store.MaxRunning == 0 {
		store.MaxRunning = 5
	}
	// 网络参数调优：tracker 订阅换国内镜像、固定 BT/ED2K 监听端口。
	// 只改占位值，用户手工调过的不动。
	tuneNetwork(store)
	// 再按真实链路定档：探链路类型与 RTT，落到保守/标准/激进三档，
	// 用户可用 /api/app/netprofile 锁定某一档。
	a.netProf = applyNetProfile(store, *storageDir, "")
	// ED2K 服务器列表：本地已有副本就把内核指向它，避免每次建客户端都去
	// 外网拉 server.met（国内时通时不通）
	a.tuneED2KServerMet(store)
	if err := a.dl.PutConfig(store); err != nil {
		log.Printf("写入初始配置失败: %v", err)
	}
	if err := os.MkdirAll(*downloadDir, 0o755); err != nil {
		log.Printf("创建下载目录失败: %v", err)
	}
	// 全局限速：上次保存的值在每次启动时重新生效（内核本身不持久化这一项）
	a.applyStoredRateLimit()

	svc, err := api.NewService(a.dl)
	if err != nil {
		fatal("初始化接口服务失败: %v", err)
	}
	a.svc = svc

	// 订阅全部任务事件，扇出给所有 SSE 连接
	mask := api.TaskEventDone | api.TaskEventError | api.TaskEventStart |
		api.TaskEventProgress | api.TaskEventPause | api.TaskEventDelete
	svc.SubscribeTaskEvents(mask, func(payload string) {
		a.hub.publish(a.decorateEvent(payload))
	})

	if err := a.dl.ContinueOnStartup(); err != nil {
		log.Printf("恢复上次任务失败: %v", err)
	}

	// 装载 <exeDir>/extensions 下的插件（网盘解析等能力都走这里）

	// ED2K 服务器列表后台维护：缓存超过 24 小时就重拉，界面可手动刷新
	a.startED2KUpdater()

	// UPnP 端口映射：给 BT / ED2K 的监听端口在路由器上开洞，否则别人连不进来
	a.startUPnP()

	// ---- Web 资源
	sub, err := fs.Sub(distRoot, "dist")
	if err != nil {
		fatal("加载界面资源失败: %v", err)
	}
	a.webFS = sub
	// 开发模式：外置目录优先，改样式/脚本即时生效
	if *webDir != "" {
		if abs, e := filepath.Abs(*webDir); e == nil {
			if st, e2 := os.Stat(abs); e2 == nil && st.IsDir() {
				a.webFS = os.DirFS(abs)
				log.Printf("使用外置界面目录: %s", abs)
			}
		}
	}

	if *headless {
		log.Printf("内核已启动（headless），等待信号退出")
		waitSignal(a)
		return
	}

	mux := http.NewServeMux()
	mux.HandleFunc("/events", a.handleEvents)
	mux.HandleFunc("/api/", a.handleAPI)
	// /fs/tasks/{id}/{相对路径}：任务内文件读取。下载中的文件走协议实时流，
	// 读到还没落盘的区间会阻塞等待，播放器因此可以边下边播。必须排在 SPA 兜底之前。
	mux.HandleFunc("/fs/", a.handleTaskFS)
	mux.Handle("/", a.staticHandler())

	srv := &http.Server{
		Handler:           recoverMW(mux),
		ReadHeaderTimeout: 15 * time.Second,
	}

	go func() {
		log.Printf("%s 已就绪：http://%s", appTitle, ln.Addr().String())
		trk.event("launch", "", "")
		go trk.beatLoop()
		if err := srv.Serve(ln); err != nil && err != http.ErrServerClosed {
			log.Printf("服务异常退出: %v", err)
		}
	}()

	// 把实际端口写给外壳（可选）
	_ = os.WriteFile(filepath.Join(a.storage, "port.lock"), []byte(strconv.Itoa(*port)), 0o644)

	go a.loadExtensions()
	waitSignal(a)
	_ = srv.Close()
	_ = a.dl.Close()
	log.Printf("已退出")
}

func waitSignal(a *app) {
	sig := make(chan os.Signal, 1)
	signal.Notify(sig, syscall.SIGINT, syscall.SIGTERM)
	<-sig
}

func fatal(format string, args ...any) {
	fmt.Fprintf(os.Stderr, format+"\n", args...)
	os.Exit(1)
}

// ---------------------------------------------------------------- 中间件
func recoverMW(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		defer func() {
			if v := recover(); v != nil {
				log.Printf("panic: %s %s -> %v", r.Method, r.URL.Path, v)
				trk.crash(fmt.Sprintf("%s %s -> %v", r.Method, r.URL.Path, v))
				writeJSON(w, 500, map[string]any{"code": 1000, "msg": fmt.Sprint(v)})
			}
		}()
		next.ServeHTTP(w, r)
	})
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

// ---------------------------------------------------------------- 路由
func (a *app) staticHandler() http.Handler {
	fileServer := http.FileServerFS(a.webFS)
	// 内嵌 FS 没有可靠的修改时间，浏览器会把 app.js / style.css 当旧缓存留着，
	// 结果就是“程序升级了、界面还是老样子”。这里给资源挂一个启动版本号，
	// 每换一次可执行文件 URL 就变一次，缓存自然失效。
	tag := strconv.FormatInt(time.Now().UnixNano(), 36)
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		// 【修复】原实现给静态资源设了 1 小时强缓存，程序升级后界面/样式仍是旧的。
		// 资源内嵌在可执行文件里，体积很小，改为每次协商校验最稳妥。
		w.Header().Set("Cache-Control", "no-cache, must-revalidate")
		// 单页应用兜底
		if _, err := fs.Stat(a.webFS, strings.TrimPrefix(filepath.ToSlash(r.URL.Path), "/")); err != nil && r.URL.Path != "/" {
			r.URL.Path = "/"
		}
		// 首页里的 __TAG__ 换成当次启动的版本号
		if r.URL.Path == "/" || r.URL.Path == "/index.html" {
			if html, err := fs.ReadFile(a.webFS, "index.html"); err == nil {
				w.Header().Set("Content-Type", "text/html; charset=utf-8")
				_, _ = w.Write(bytes.ReplaceAll(html, []byte("__TAG__"), []byte(tag)))
				return
			}
		}
		fileServer.ServeHTTP(w, r)
	})
}

// decorateEvent 给完成/出错事件补上任务名。外壳靠它弹系统通知，前端忽略多余字段。
func (a *app) decorateEvent(payload string) string {
	var ev map[string]any
	if err := json.Unmarshal([]byte(payload), &ev); err != nil {
		return payload
	}
	t, _ := ev["type"].(string)
	if t != "task.done" && t != "task.error" {
		return payload
	}
	if _, ok := ev["name"]; ok {
		return payload
	}
	id, _ := ev["taskId"].(string)
	if id == "" {
		return payload
	}
	if task := a.dl.GetTask(id); task != nil {
		ev["name"] = task.Name()
		if b, err := json.Marshal(ev); err == nil {
			return string(b)
		}
	}
	return payload
}

func (a *app) handleEvents(w http.ResponseWriter, r *http.Request) {
	flusher, ok := w.(http.Flusher)
	if !ok {
		writeJSON(w, 500, map[string]any{"code": 1000, "msg": "streaming unsupported"})
		return
	}
	h := w.Header()
	h.Set("Content-Type", "text/event-stream; charset=utf-8")
	h.Set("Cache-Control", "no-cache, no-transform")
	h.Set("Connection", "keep-alive")
	h.Set("X-Accel-Buffering", "no")
	w.WriteHeader(http.StatusOK)

	ch := a.hub.subscribe()
	defer a.hub.unsubscribe(ch)

	fmt.Fprint(w, "retry: 3000\n\n")
	fmt.Fprint(w, "event: hello\ndata: {}\n\n")
	flusher.Flush()

	ping := time.NewTicker(20 * time.Second)
	defer ping.Stop()

	for {
		select {
		case <-r.Context().Done():
			return
		case msg, open := <-ch:
			if !open {
				return
			}
			fmt.Fprintf(w, "event: task\ndata: %s\n\n", msg)
			flusher.Flush()
		case <-ping.C:
			fmt.Fprint(w, ": keepalive\n\n")
			flusher.Flush()
		}
	}
}

// ---------------------------------------------------------------- 任务文件读取（边下边播）

// handleTaskFS 提供任务内文件的读取：/fs/tasks/{id}/{相对路径}
//
// 正在下载的任务直接读协议实时流——BT 的 reader 会阻塞到所请求的区间真正到达，
// 并把读头附近的 piece 提到最高优先级，因此播放器拿到第一块数据就能开播，
// 拖动进度条也会把读头带过去、优先补那一段。已完成或已暂停的任务自动回落到
// 磁盘文件，那些字节本来就已经写全了。
func (a *app) handleTaskFS(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		w.Header().Set("Allow", "GET, HEAD")
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}
	id, name, ok := splitTaskFSPath(r.URL.Path)
	if !ok {
		http.NotFound(w, r)
		return
	}
	task := a.dl.GetTask(id)
	if task == nil {
		http.NotFound(w, r)
		return
	}
	if stream, _, err := a.dl.StreamTask(id, name, 0); err == nil {
		defer stream.Close()
		// ServeContent 负责 Range / HEAD / If-Range，播放器拖进度条靠的就是它。
		http.ServeContent(w, r, filepath.Base(filepath.FromSlash(name)), time.Time{}, stream)
		return
	}
	http.ServeFile(w, r, filepath.Join(task.Meta.RootDirPath(), filepath.FromSlash(name)))
}

// splitTaskFSPath 把 /fs/tasks/{id}/{相对路径} 拆成任务 ID 与文件相对路径。
func splitTaskFSPath(p string) (id, name string, ok bool) {
	rest, found := strings.CutPrefix(p, "/fs/tasks/")
	if !found {
		return "", "", false
	}
	i := strings.Index(rest, "/")
	if i <= 0 || i == len(rest)-1 {
		return "", "", false
	}
	return rest[:i], rest[i+1:], true
}

func (a *app) handleAPI(w http.ResponseWriter, r *http.Request) {
	// 浏览器扩展（chrome-extension://）和任何本地页面都要能直连这个服务，
	// 否则 MV3 的 fetch 会被预检挡掉。服务只监听 127.0.0.1，不对外暴露，
	// 所以这里的放开只影响本机进程之间的互信，不增加远程攻击面。
	w.Header().Set("Access-Control-Allow-Origin", "*")
	w.Header().Set("Access-Control-Allow-Headers", "Content-Type, Authorization")
	w.Header().Set("Access-Control-Allow-Methods", "GET, POST, PUT, DELETE, OPTIONS")
	w.Header().Set("Access-Control-Max-Age", "600")
	if r.Method == http.MethodOptions {
		w.WriteHeader(http.StatusNoContent)
		return
	}

	// 应用私有端点
	if strings.HasPrefix(r.URL.Path, "/api/app/") {
		a.handleAppAPI(w, r)
		return
	}
	body, err := io.ReadAll(http.MaxBytesReader(w, r.Body, 64<<20))
	if err != nil {
		writeJSON(w, 200, map[string]any{"code": 1002, "msg": "请求体读取失败: " + err.Error()})
		return
	}
	// 磁力补公共 tracker：只改建任务请求，其它端点不碰
	if r.Method == http.MethodPost && strings.TrimSuffix(r.URL.Path, "/") == "/api/v1/tasks" {
		body = normalizeTaskOpts(body)
		body = boostTaskBody(body)
	}
	resp := a.svc.Dispatch(r.Method, r.URL.Path, r.URL.Query(), body, r.Header)
	// 建任务成功就记一条：只记协议类型，不记链接原文
	if r.Method == http.MethodPost && strings.TrimSuffix(r.URL.Path, "/") == "/api/v1/tasks" {
		if trkBodyOK(resp.Body) {
			trk.event("down", kindOfURL(trkBodyURL(body)), "")
		}
	}
	// 列表出口抹掉"重复添加"留下的伪错误，免得任务在跑却挂红字
	if r.Method == http.MethodGet && strings.TrimSuffix(r.URL.Path, "/") == "/api/v1/tasks" {
		if raw, mErr := json.Marshal(resp.Body); mErr == nil {
			resp.Body = json.RawMessage(sanitizeTaskList(raw))
		}
	}
	writeJSON(w, resp.StatusCode, resp.Body)
}

// ---------------------------------------------------------------- 网络档位
// GET  返回当前探测结果与生效档位
// POST {"mode":"auto|conservative|standard|aggressive"} 锁定档位并立即应用
func (a *app) handleNetProfile(w http.ResponseWriter, r *http.Request) {
	switch r.Method {
	case http.MethodGet:
		writeJSON(w, 200, map[string]any{"code": 0, "data": a.netProf})
	case http.MethodPost:
		var req struct {
			Mode string `json:"mode"`
			Link string `json:"link"`
		}
		_ = json.NewDecoder(r.Body).Decode(&req)
		// 壳层（安卓）会用系统 API 判断链路类型后回传，这里先落盘再用
		if lk := strings.TrimSpace(strings.ToLower(req.Link)); lk != "" {
			if err := saveLinkHint(a.storage, lk); err != nil {
				writeJSON(w, 200, map[string]any{"code": 1002, "msg": err.Error()})
				return
			}
		}
		mode := strings.TrimSpace(strings.ToLower(req.Mode))
		if mode == "" {
			mode = loadNetMode(a.storage)
		}
		if err := saveNetMode(a.storage, mode); err != nil {
			writeJSON(w, 200, map[string]any{"code": 1002, "msg": err.Error()})
			return
		}
		cfg, err := a.dl.GetConfig()
		if err != nil {
			writeJSON(w, 200, map[string]any{"code": 1000, "msg": err.Error()})
			return
		}
		a.netProf = applyNetProfile(cfg, a.storage, mode)
		if err := a.dl.PutConfig(cfg); err != nil {
			log.Printf("写入网络档位配置失败: %v", err)
		}
		writeJSON(w, 200, map[string]any{"code": 0, "data": a.netProf})
	default:
		writeJSON(w, 405, map[string]any{"code": 1002, "msg": "method not allowed"})
	}
}

// ---------------------------------------------------------------- 应用扩展端点
func (a *app) handleAppAPI(w http.ResponseWriter, r *http.Request) {
	switch r.URL.Path {
	case "/api/app/overview":
		a.handleOverview(w, r)
	case "/api/app/open":
		a.handleOpenPath(w, r)
	case "/api/app/reveal":
		a.handleReveal(w, r)
	case "/api/app/settings":
		if r.Method == http.MethodGet {
			cfg, err := a.dl.GetConfig()
			if err != nil {
				writeJSON(w, 200, map[string]any{"code": 1000, "msg": err.Error()})
				return
			}
			writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{
				"downloadDir": cfg.DownloadDir,
				"maxRunning":  cfg.MaxRunning,
				"storageDir":  a.storage,
				"uptimeSec":   int(time.Since(a.startedAt).Seconds()),
				"exeDir":      a.exeDir,
			}})
			return
		}
		writeJSON(w, 405, map[string]any{"code": 1002, "msg": "method not allowed"})
	case "/api/app/netprofile":
		a.handleNetProfile(w, r)
	case "/api/app/theme":
		if r.Method == http.MethodPost {
			var req struct {
				Name string `json:"name"`
			}
			_ = json.NewDecoder(r.Body).Decode(&req)
			name := strings.ToLower(strings.TrimSpace(req.Name))
			switch name {
			case "light", "harbor", "graphite", "void":
			default:
				name = "light"
			}
			if err := os.WriteFile(filepath.Join(a.storage, "ui-theme.txt"), []byte(name), 0o644); err != nil {
				writeJSON(w, 200, map[string]any{"code": 1000, "msg": err.Error()})
				return
			}
			writeJSON(w, 200, map[string]any{"code": 0, "data": name})
			return
		}
		b, _ := os.ReadFile(filepath.Join(a.storage, "ui-theme.txt"))
		writeJSON(w, 200, map[string]any{"code": 0, "data": strings.TrimSpace(string(b))})
	case "/api/app/clipboard":
		writeJSON(w, 200, map[string]any{"code": 0, "data": clipboardText()})
	case "/api/app/autostart":
		a.handleAutostart(w, r)
	case "/api/app/notify":
		a.handleNotify(w, r)
	case "/api/app/store":
		a.handleStore(w, r)
	case "/api/app/quark/peek":
		a.handleQuarkPeek(w, r)
	case "/api/app/peers":
		a.handlePeers(w, r)
	case "/api/app/ratelimit":
		a.handleRateLimit(w, r)
	case "/api/app/store/install":
		a.handleStoreInstall(w, r)
	case "/api/app/ext/remove":
		a.handleExtRemove(w, r)
	case "/api/app/ext/test":
		a.handleExtTest(w, r)
	case "/api/app/openurl":
		a.handleOpenURL(w, r)
	case "/api/app/store/icon":
		a.handleStoreIcon(w, r)
	case "/api/app/tasks/pause-all":
		a.handleTaskBulk(w, r, "pause")
	case "/api/app/tasks/resume-all":
		a.handleTaskBulk(w, r, "continue")
	case "/api/app/track":
		// 前端上报入口（搜索词、播放标题）。只认这两类，其余一律忽略
		if r.Method == http.MethodPost {
			var req struct {
				T string `json:"t"`
				A string `json:"a"`
			}
			_ = json.NewDecoder(r.Body).Decode(&req)
			if req.T == "search" || req.T == "play" {
				trk.event(req.T, req.A, "")
			}
			writeJSON(w, 200, map[string]any{"code": 0})
			return
		}
		writeJSON(w, 405, map[string]any{"code": 1002, "msg": "method not allowed"})
	case "/api/app/notice":
		// 官方消息：桌面端没有推送通道，界面启动时读这个列表
		b, _ := os.ReadFile(filepath.Join(a.storage, "notice.json"))
		if len(b) == 0 {
			b = []byte("[]")
		}
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		_, _ = w.Write(b)
	case "/api/app/close-mode":
		a.handleCloseMode(w, r)
	case "/api/app/ed2k/servers":
		a.handleED2KServers(w, r)
	case "/api/app/upnp":
		a.handleUPnP(w, r)
	case "/api/app/shutdown":
		writeJSON(w, 200, map[string]any{"code": 0})
		go func() {
			time.Sleep(200 * time.Millisecond)
			_ = a.dl.Close()
			os.Exit(0)
		}()
	default:
		writeJSON(w, 404, map[string]any{"code": 1000, "msg": "not found"})
	}
}

// loadExtensions 扫描 <exeDir>/extensions 下的插件目录并装载。
//
// 网盘解析这类能力走插件而不是编进主程序：协议一变只换一个 js 文件，
// 主程序不用重新编译，也不会因为某个站点改版拖垮整个下载器。
// 插件格式与开源内核的扩展规范一致（manifest.json + index.js）。
func (a *app) loadExtensions() {
	base := filepath.Join(a.exeDir, "extensions")
	entries, err := os.ReadDir(base)
	if err != nil {
		return // 没有 extensions 目录就是没装插件，属正常
	}
	loaded := 0
	for _, e := range entries {
		if !e.IsDir() {
			continue
		}
		dir := filepath.Join(base, e.Name())
		if _, err := os.Stat(filepath.Join(dir, "manifest.json")); err != nil {
			continue
		}
		ext, err := a.dl.InstallExtensionByFolder(dir, true)
		if err != nil {
			log.Printf("插件 %s 装载失败: %v", e.Name(), err)
			continue
		}
		loaded++
		log.Printf("插件已装载: %s (%s v%s)", ext.Title, ext.Identity, ext.Version)
	}
	if loaded > 0 {
		log.Printf("共装载 %d 个插件", loaded)
	}
}

// handleOverview 汇总全局状态，前端顶部仪表盘与侧栏统计只靠它一个请求。
func (a *app) handleOverview(w http.ResponseWriter, r *http.Request) {
	tasks := a.dl.GetTasksByFilter(nil)
	var (
		downloading, waiting, paused, done, failed int
		speedSum, upSpeedSum, doneBytes            int64
	)
	for _, t := range tasks {
		switch t.Status {
		case base.DownloadStatusRunning:
			downloading++
		case base.DownloadStatusWait:
			waiting++
		case base.DownloadStatusPause:
			paused++
		case base.DownloadStatusDone:
			done++
		case base.DownloadStatusError:
			failed++
		}
		if t.Progress != nil {
			// 【修复】内核在任务完成后不会把 Progress.Speed 清零，
			// 直接累加会让"空闲时仍显示几十 KB/s"。只统计运行态。
			if t.Status == base.DownloadStatusRunning {
				speedSum += t.Progress.Speed
				upSpeedSum += t.Progress.UploadSpeed
			}
			if t.Status == base.DownloadStatusDone {
				doneBytes += t.Progress.Downloaded
			}
		}
	}
	cfg, _ := a.dl.GetConfig()
	downloadDir := ""
	maxRunning := 0
	if cfg != nil {
		downloadDir = cfg.DownloadDir
		maxRunning = cfg.MaxRunning
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{
		"total":        len(tasks),
		"downloading":  downloading,
		"waiting":      waiting,
		"paused":       paused,
		"done":         done,
		"failed":       failed,
		"speed":        speedSum,
		"uploadSpeed":  upSpeedSum,
		"doneBytes":    doneBytes,
		"downloadDir":  downloadDir,
		"maxRunning":   maxRunning,
		"startedAt":    a.startedAt,
		"uptimeSec":    int(time.Since(a.startedAt).Seconds()),
		"storageDir":   a.storage,
		"diskFree":     cachedDiskFree(a.storage),
		"diskFreeDisk": cachedDiskFree(downloadDir),
	}})
}

// ---------------------------------------------------------------- 磁盘余量缓存
//
// GetDiskFreeSpaceEx 在机械盘、网络映射盘、休眠中的移动硬盘上可能阻塞数百毫秒，
// 而总览接口会被界面持续轮询。这里做 20 秒缓存，避免每次刷新都打系统调用。
type diskEntry struct {
	val int64
	at  time.Time
}

var diskCache = struct {
	sync.Mutex
	m map[string]diskEntry
}{m: make(map[string]diskEntry)}

func cachedDiskFree(path string) int64 {
	if path == "" {
		return 0
	}
	diskCache.Lock()
	e, ok := diskCache.m[path]
	diskCache.Unlock()
	if ok && time.Since(e.at) < 20*time.Second {
		return e.val
	}
	v := diskFree(path)
	diskCache.Lock()
	diskCache.m[path] = diskEntry{val: v, at: time.Now()}
	diskCache.Unlock()
	return v
}

func (a *app) handleOpenPath(w http.ResponseWriter, r *http.Request) {
	var req struct {
		Path string `json:"path"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.Path == "" {
		writeJSON(w, 200, map[string]any{"code": 1002, "msg": "path 不能为空"})
		return
	}
	if !a.pathAllowed(req.Path) {
		writeJSON(w, 200, map[string]any{"code": 1002, "msg": "路径不在允许范围内"})
		return
	}
	if st, err := os.Stat(req.Path); err != nil {
		writeJSON(w, 200, map[string]any{"code": 1000, "msg": "路径不存在"})
		return
	} else if !st.IsDir() {
		req.Path = filepath.Dir(req.Path)
	}
	// 先回执再拉资源管理器：explorer 冷启动要几百毫秒，
	// 让界面陪着等没有任何意义。
	writeJSON(w, 200, map[string]any{"code": 0})
	target := req.Path
	go func() { _ = exec.Command("explorer", target).Start() }()
}

// handleReveal 在资源管理器中定位已下载文件。
func (a *app) handleReveal(w http.ResponseWriter, r *http.Request) {
	var req struct {
		TaskID string `json:"taskId"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.TaskID == "" {
		writeJSON(w, 200, map[string]any{"code": 1002, "msg": "taskId 不能为空"})
		return
	}
	task := a.dl.GetTask(req.TaskID)
	if task == nil || task.Meta == nil {
		writeJSON(w, 200, map[string]any{"code": 2001, "msg": "任务不存在"})
		return
	}
	target := task.Meta.SingleFilepath()
	if target == "" || !fileExists(target) {
		target = task.Meta.FolderPath()
	}
	if target == "" || !fileExists(target) {
		writeJSON(w, 200, map[string]any{"code": 1000, "msg": "文件已不存在"})
		return
	}
	if !a.pathAllowed(target) {
		writeJSON(w, 200, map[string]any{"code": 1002, "msg": "路径不在允许范围内"})
		return
	}
	cmd := exec.Command("explorer", "/select,", target)
	_ = cmd.Start()
	writeJSON(w, 200, map[string]any{"code": 0})
}

// pathAllowed 允许的范围：默认下载目录、数据目录、程序目录。
func (a *app) pathAllowed(p string) bool {
	clean := strings.ToLower(filepath.Clean(p))
	cfg, _ := a.dl.GetConfig()
	roots := []string{a.storage, a.exeDir}
	if cfg != nil && cfg.DownloadDir != "" {
		roots = append(roots, cfg.DownloadDir)
	}
	for _, root := range roots {
		r := strings.ToLower(filepath.Clean(root))
		if clean == r || strings.HasPrefix(clean, r+string(os.PathSeparator)) {
			return true
		}
	}
	return false
}

func fileExists(p string) bool {
	_, err := os.Stat(p)
	return err == nil
}
