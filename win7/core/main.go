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

	"github.com/GopeedLab/gopeed/pkg/base"
	"github.com/GopeedLab/gopeed/pkg/download"
	"github.com/GopeedLab/gopeed/pkg/rest"
	restmodel "github.com/GopeedLab/gopeed/pkg/rest/model"
)

//go:embed all:dist
var distRoot embed.FS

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
	dl         *download.Downloader
	apiHandler http.Handler
	hub        *eventHub
	webFS      fs.FS
	exeDir     string
	storage    string
	startedAt  time.Time
	netProf    *netProfile
}

func main() {
	port := flag.Int("port", 18930, "HTTP 监听端口")
	addr := flag.String("addr", "127.0.0.1", "监听地址")
	storageDir := flag.String("storage", "", "数据目录（默认：程序目录/storage）")
	downloadDir := flag.String("download-dir", "", "默认下载目录（默认：程序目录/Downloads）")
	webDir := flag.String("web-dir", "", "外置界面目录（覆盖内嵌资源，改界面无需重编）")
	headless := flag.Bool("headless", false, "仅启动内核，不注册 Web 服务（调试用）")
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

	// 端口预占用检测：已有实例在跑就直接退出，交给外壳去激活旧窗口。
	ln, err := net.Listen("tcp", net.JoinHostPort(*addr, strconv.Itoa(*port)))
	if err != nil {
		log.Printf("端口 %d 已被占用，判定已有实例在运行", *port)
		os.Exit(2)
	}

	// ---- 内核初始化
	// Win7 分支用 v1.5.2 内核。它把 router 与 Downloader 一起建在 rest.BuildServer 里，
	// 因此这里借它的 router 挂到 /api/v1/，listener 建好立刻关掉，只留 Downloader。
	restSrv, restLn, rerr := rest.BuildServer(&restmodel.StartConfig{
		Network:         "tcp",
		Address:         "127.0.0.1:0",
		RefreshInterval: 400,
		Storage:         restmodel.StorageBolt,
		StorageDir:      *storageDir,
		ProductionMode:  false,
		WebEnable:       false,
	})
	if rerr != nil {
		fatal("初始化下载内核失败: %v", rerr)
	}
	_ = restLn.Close()
	a.dl = rest.Downloader
	a.apiHandler = restSrv.Handler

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
	// 网络参数调优：tracker 订阅换国内镜像、固定 BT/ED2K 监听端口
	tuneNetwork(store)
	// 网络档位：按链路类型 + RTT 定 HTTP 连接数与并发，用户可手动锁档
	a.netProf = applyNetProfile(store, *storageDir, "")
	if err := a.dl.PutConfig(store); err != nil {
		log.Printf("写入初始配置失败: %v", err)
	}
	if err := os.MkdirAll(*downloadDir, 0o755); err != nil {
		log.Printf("创建下载目录失败: %v", err)
	}
	// 全局限速：上次保存的值在每次启动时重新生效（内核本身不持久化这一项）
	a.applyStoredRateLimit()

	// 订阅全部任务事件，扇出给所有 SSE 连接。
	// v1.5.2（Win7 分支）的事件是回调式 Event 结构，没有 api.Service，
	// 这里自己转成前端认识的 task.* 报文，字段只保留 type 与 taskId。
	a.dl.Listener(func(ev *download.Event) {
		if ev == nil {
			return
		}
		var typ string
		switch ev.Key {
		case download.EventKeyStart:
			typ = "task.start"
		case download.EventKeyProgress:
			typ = "task.progress"
		case download.EventKeyDone:
			typ = "task.done"
		case download.EventKeyError:
			typ = "task.error"
		case download.EventKeyPause:
			typ = "task.pause"
		case download.EventKeyDelete:
			typ = "task.delete"
		default:
			return
		}
		id := ""
		if ev.Task != nil {
			id = ev.Task.ID
		}
		b, err := json.Marshal(map[string]any{"type": typ, "taskId": id})
		if err != nil {
			return
		}
		a.hub.publish(a.decorateEvent(string(b)))
	})

	// v1.5.2 的 Setup() 已按存储里的状态恢复任务，不需要单独的 ContinueOnStartup

	// 装载 <exeDir>/extensions 下的插件（网盘解析等能力都走这里）

	// UPnP 端口映射：给 BT 的监听端口在路由器上开洞，否则别人连不进来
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
	mux.Handle("/", a.staticHandler())

	srv := &http.Server{
		Handler:           recoverMW(mux),
		ReadHeaderTimeout: 15 * time.Second,
	}

	go func() {
		log.Printf("%s 已就绪：http://%s", appTitle, ln.Addr().String())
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
	fileServer := http.FileServer(http.FS(a.webFS))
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
		// v1.5.2 的 Task 没有 Name() 便捷方法，名字要从 meta 里取
		ev["name"] = taskDisplayName(task)
		if b, err := json.Marshal(ev); err == nil {
			return string(b)
		}
	}
	return payload
}

// taskDisplayName 取任务展示名：优先用户改名，其次资源名。
func taskDisplayName(t *download.Task) string {
	if t == nil || t.Meta == nil {
		return ""
	}
	if t.Meta.Opts != nil && t.Meta.Opts.Name != "" {
		return t.Meta.Opts.Name
	}
	if t.Meta.Res != nil {
		return t.Meta.Res.Name
	}
	return ""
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
	// 内核接口（/api/v1/*）整段交给 v1.5.2 的 router 处理。
	// 任务列表要抹掉"重复添加"留下的伪错误，所以这一个请求先缓冲再改写。
	if r.Method == http.MethodGet && strings.TrimSuffix(r.URL.Path, "/") == "/api/v1/tasks" {
		rec := newBufferedResponse()
		a.apiHandler.ServeHTTP(rec, r)
		out := sanitizeTaskList(rec.body.Bytes())
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		w.WriteHeader(rec.status)
		_, _ = w.Write(out)
		return
	}
	a.apiHandler.ServeHTTP(w, r)
}

// bufferedResponse 是只用于任务列表出口的最小缓冲实现。
type bufferedResponse struct {
	header http.Header
	status int
	body   bytes.Buffer
}

func newBufferedResponse() *bufferedResponse {
	return &bufferedResponse{header: http.Header{}, status: 200}
}

func (b *bufferedResponse) Header() http.Header { return b.header }
func (b *bufferedResponse) WriteHeader(code int) { b.status = code }
func (b *bufferedResponse) Write(p []byte) (int, error) { return b.body.Write(p) }

// handleNetProfile 网络档位：读当前判定结果，或按用户选择锁档。
// link 字段给壳层用：安卓/部分平台内核读不到接口名，由壳层告知链路类型。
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
func (a *app) handleAppAPI(w http.ResponseWriter, r *http.Request) {	switch r.URL.Path {
	case "/api/app/netprofile":
		a.handleNetProfile(w, r)
	case "/api/app/caps":
		// 版本能力表：前端靠它决定哪些功能渲染、哪些标成"该版本不支持"。
		// Win7 兼容版用 v1.5.2 内核，ED2K / 全局限速 / 上传统计三项确实没有，
		// 这里如实上报，绝不在界面上摆一个点了没反应的开关。
		writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{
			"win7":        true,
			"ed2k":        false,
			"ratelimit":   false,
			"uploadStats": false,
			"peerStats":   true,
			"kernel":      "v1.5.2",
		}})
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
	case "/api/app/close-mode":
		a.handleCloseMode(w, r)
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
	tasks := a.dl.GetTasks()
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
				// v1.5.2 的 Progress 没有上传速度字段，Win7 版这一项恒为 0。
				// 前端在 Win7 分支上不展示上传速度，这里就不再累加。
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
