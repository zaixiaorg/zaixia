package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"time"

	"github.com/GopeedLab/gopeed/pkg/base"
	ped2k "github.com/GopeedLab/gopeed/pkg/protocol/ed2k"
	serverproto "github.com/monkeyWie/goed2k/protocol/server"
)

// ED2K 服务器列表订阅。
//
// 内核默认把 serverMet 指到 upd.emule-security.org，每建一次 ED2K 客户端就去
// 外网拉一次 .met。国内这个域名时通时不通，拉不到就等于零服务器可用，只能靠
// Kad/DHT 找人，冷门资源几乎没速度。
//
// 这里的做法：由本进程按订阅源把 server.met 拉下来落地到 storage/ed2k/，
// 再把内核配置的 serverMet 指向本地 file:// 路径。好处是内核对文件的支持是
// 原生的（loadServerMet 认 file:// 与裸路径），既不用改内核，也不依赖外网
// 可达性——只要落地成功过一次，之后每次启动都能用最新那份。

// 订阅源按顺序尝试，第一个成功落地的就用它。
//
// 第一位是自家中转：国内网络对 emule-security / peerates 的可达性差异太大，
// 移动、校园网、公司网经常直接连不上，而这件事不该由用户所在网络决定。
// 中转由本站取一次、缓存 12 小时，客户端只认本站；下面两条原站留作兜底。
var ed2kMetSources = []string{
	"https://www.zaixia.org/api/relay.php?f=server_met",
	"https://upd.emule-security.org/server.met",
	"https://edk.peerates.net/server.met",
}

// Kad（nodes.dat）订阅源。
//
// 这是之前缺的一块：只有服务器、没有 Kad，热门资源还能靠服务器给的源，冷门资源
// 基本拿不到 peer。gopeed 上游默认把 nodesDat 指到外网，国内时通时不通，一旦拉
// 不到整个 Kad 就是空的。和 server.met 一样落地到本地，再让内核读本地文件。
var ed2kNodesSources = []string{
	"https://www.zaixia.org/api/relay.php?f=nodes_dat",
	"https://upd.emule-security.org/nodes.dat",
	"https://edk.peerates.net/nodes.dat",
}

// gopeed 上游内置的 ED2K 服务器直连地址（不依赖 .met 能否解析），多一层保险。
var ed2kDefaultServers = "45.82.80.155:5687,176.123.5.89:4725,85.121.5.137:4232," +
	"176.123.2.239:4232,145.239.2.134:4661,91.208.162.87:4232,37.15.61.236:4232"

const (
	ed2kRefreshInterval = 24 * time.Hour // 同一份列表超过这个时间就重拉
	ed2kRetryTick       = 6 * time.Hour  // 后台多久看一次是否该刷新
	ed2kFetchTimeout    = 12 * time.Second
)

type ed2kSubState struct {
	Count     int    `json:"count"`     // 服务器条数
	Source    string `json:"source"`    // 本次生效的订阅源
	Bytes     int    `json:"bytes"`     // server.met 字节数
	UpdatedAt int64  `json:"updatedAt"` // 落地时间（unix 秒）
	Error     string `json:"error"`     // 最近一次失败原因；成功后清空
	MetPath   string `json:"metPath"`   // 本地文件路径
	AgeSec    int64  `json:"ageSec"`    // 距今多少秒
}

var (
	ed2kSubMu sync.Mutex
	ed2kCfgMu sync.Mutex
	ed2kHTTP  = &http.Client{Timeout: ed2kFetchTimeout}
)

func (a *app) ed2kDir() string      { return filepath.Join(a.storage, "ed2k") }
func (a *app) ed2kMetPath() string  { return filepath.Join(a.ed2kDir(), "server.met") }
func (a *app) ed2kNodesPath() string { return filepath.Join(a.ed2kDir(), "nodes.dat") }
func (a *app) ed2kStatePath() string { return filepath.Join(a.ed2kDir(), "state.json") }

// metSourcePath 返回给内核配置用的 serverMet 值。
//
// 这里不能用 file:// URL：内核把 URL 的 Path 原样交给 os.ReadFile，而
// "file:///F:/x" 的 Path 是 "/F:/x"，Windows 上带前导斜杠读不到（实测报
// "filename syntax is incorrect"）；"file://F:/x" 的 Path 又变成 "/x"，
// 要靠当前工作目录的盘符碰运气。裸绝对路径最稳：url.Parse 把 "F:" 当成
// scheme，匹配不上 file/http/https 分支，会自然回落到按本地路径读取。
func metSourcePath(p string) string {
	if abs, err := filepath.Abs(p); err == nil {
		return abs
	}
	return p
}

func (a *app) readED2KState() ed2kSubState {
	var st ed2kSubState
	if b, err := os.ReadFile(a.ed2kStatePath()); err == nil {
		_ = json.Unmarshal(b, &st)
	}
	st.MetPath = a.ed2kMetPath()
	if st.UpdatedAt > 0 {
		st.AgeSec = int64(time.Since(time.Unix(st.UpdatedAt, 0)).Seconds())
	}
	return st
}

func (a *app) writeED2KState(st ed2kSubState) {
	st.MetPath = a.ed2kMetPath()
	st.AgeSec = 0
	b, err := json.MarshalIndent(st, "", "  ")
	if err != nil {
		return
	}
	_ = writeFileAtomic(a.ed2kStatePath(), b)
}

// refreshED2KServers 按订阅源拉一次 server.met。多源逐个试，全部失败时保留
// 上一次落地的文件（能用就别删），只把失败原因记进状态给界面看。
func (a *app) refreshED2KServers() ed2kSubState {
	ed2kSubMu.Lock()
	defer ed2kSubMu.Unlock()

	if err := os.MkdirAll(a.ed2kDir(), 0o755); err != nil {
		st := a.readED2KState()
		st.Error = "创建目录失败: " + err.Error()
		return st
	}

	old := a.readED2KState()
	var lastErr string
	for _, src := range ed2kMetSources {
		data, err := fetchBytes(src)
		if err != nil {
			lastErr = src + " 拉取失败: " + err.Error()
			continue
		}
		met, err := serverproto.ParseServerMet(data)
		if err != nil {
			lastErr = src + " 解析失败: " + err.Error()
			continue
		}
		addrs := met.Addresses()
		if len(addrs) == 0 {
			lastErr = src + " 解析出 0 个服务器"
			continue
		}
		if err := writeFileAtomic(a.ed2kMetPath(), data); err != nil {
			lastErr = "写入 server.met 失败: " + err.Error()
			continue
		}
		st := ed2kSubState{
			Count:     len(addrs),
			Source:    src,
			Bytes:     len(data),
			UpdatedAt: time.Now().Unix(),
		}
		a.writeED2KState(st)
		log.Printf("ED2K 服务器列表已更新：%d 个服务器，来自 %s", len(addrs), src)
		return st
	}

	old.Error = lastErr
	if old.Error == "" {
		old.Error = "订阅源全部不可用"
	}
	a.writeED2KState(old)
	log.Printf("ED2K 服务器列表更新失败：%s", old.Error)
	return old
}

// refreshED2KNodes 拉一次 Kad 节点表（nodes.dat）。
//
// 这份文件只有几 KB 到几十 KB，拿到就整份替换；拿不到就保留旧的——Kad 用旧节点
// 也能继续往外爬，比清空重来强。
func (a *app) refreshED2KNodes() (int, error) {
	ed2kSubMu.Lock()
	defer ed2kSubMu.Unlock()

	if err := os.MkdirAll(a.ed2kDir(), 0o755); err != nil {
		return 0, err
	}
	var lastErr error
	for _, src := range ed2kNodesSources {
		data, err := fetchBytes(src)
		if err != nil {
			lastErr = fmt.Errorf("%s: %w", src, err)
			continue
		}
		// 解析交给内核，这里只挡明显不是 nodes.dat 的东西
		if len(data) < 64 {
			lastErr = fmt.Errorf("%s: 内容过短（%d 字节）", src, len(data))
			continue
		}
		if err := writeFileAtomic(a.ed2kNodesPath(), data); err != nil {
			lastErr = fmt.Errorf("写入 nodes.dat 失败: %w", err)
			continue
		}
		log.Printf("ED2K Kad 节点表已更新：%d 字节，来自 %s", len(data), src)
		return len(data), nil
	}
	if lastErr == nil {
		lastErr = errors.New("nodes.dat 订阅源全部不可用")
	}
	log.Printf("ED2K Kad 节点表更新失败：%v", lastErr)
	return 0, lastErr
}

// nodesAge 返回本地 nodes.dat 的存在与大小。
func (a *app) nodesStat() (bool, int64) {
	st, err := os.Stat(a.ed2kNodesPath())
	if err != nil {
		return false, 0
	}
	return true, st.Size()
}

// tuneED2KServerMet 在启动早期把 ED2K 的几项配置指向本地副本。
// 只在"当前值是默认外网源、为空、或已经是我们设的本地路径"时才接管，
// 用户自己填过别的地址就不动他。
//
// 除了 server.met，这里还补齐了三件之前漏掉的东西：
//  1. nodesDat → 本地 nodes.dat。没有它 Kad 就是空的，冷门资源一个源都找不到；
//  2. listenPort / udpPort 固定成 eMule 惯例的 4662 / 4672。端口随机的话
//     UPnP 每次映射到不同端口，永远拿不到 High ID，只能排在别人队列尾巴上；
//  3. serverAddr 兜上上游内置的直连服务器，server.met 解析不出东西时还能连。
func (a *app) tuneED2KServerMet(cfg *base.DownloaderStoreConfig) bool {
	if cfg == nil {
		return false
	}
	changed := false
	if cfg.ProtocolConfig == nil {
		cfg.ProtocolConfig = map[string]any{}
	}
	m, ok := cfg.ProtocolConfig["ed2k"].(map[string]any)
	if !ok || m == nil {
		m = map[string]any{}
		cfg.ProtocolConfig["ed2k"] = m
		changed = true
	}

	want := ""
	if _, err := os.Stat(a.ed2kMetPath()); err == nil {
		want = metSourcePath(a.ed2kMetPath())
	}
	if want != "" {
		cur := asString(m["serverMet"])
		// 认三种可以接管的旧值：空、内核默认外网源、以及本地路径（含早期写过的
		// file:// 形式，需要一并迁移成裸路径）。其余一律视为用户自定义。
		isLocal := strings.HasPrefix(cur, "file://") ||
			(len(cur) > 2 && cur[1] == ':' && (cur[2] == '\\' || cur[2] == '/'))
		if cur == "" || strings.Contains(cur, "emule-security") || isLocal {
			if cur != want {
				m["serverMet"] = want
				log.Printf("ED2K 服务器列表改用本地副本：%s", want)
				changed = true
			}
		}
	}

	// Kad 节点表
	if _, err := os.Stat(a.ed2kNodesPath()); err == nil {
		wantNodes := metSourcePath(a.ed2kNodesPath())
		cur := asString(m["nodesDat"])
		isLocalNodes := strings.HasPrefix(cur, "file://") ||
			(len(cur) > 2 && cur[1] == ':' && (cur[2] == '\\' || cur[2] == '/'))
		if cur == "" || strings.Contains(cur, "emule-security") || strings.Contains(cur, "peerates") || isLocalNodes {
			if cur != wantNodes {
				m["nodesDat"] = wantNodes
				log.Printf("ED2K Kad 节点表改用本地副本：%s", wantNodes)
				changed = true
			}
		}
	}

	// 端口固定：只有为空或 0 时才填，用户改过的不覆盖
	if asInt(m["listenPort"]) <= 0 {
		m["listenPort"] = 4662
		changed = true
	}
	if asInt(m["udpPort"]) <= 0 {
		m["udpPort"] = 4672
		changed = true
	}

	// 服务器直连地址：为空时兜上上游那组
	if strings.TrimSpace(asString(m["serverAddr"])) == "" {
		m["serverAddr"] = ed2kDefaultServers
		changed = true
		log.Printf("ED2K 服务器直连地址补齐：%d 个", len(strings.Split(ed2kDefaultServers, ",")))
	}

	return changed
}

// syncED2KConfig 在后台刷新成功后调用，让新落地的那份立刻被内核读到。
func (a *app) syncED2KConfig() {
	ed2kCfgMu.Lock()
	defer ed2kCfgMu.Unlock()
	cfg, err := a.dl.GetConfig()
	if err != nil {
		log.Printf("读取配置失败，跳过 ED2K 订阅同步: %v", err)
		return
	}
	if !a.tuneED2KServerMet(cfg) {
		return
	}
	if err := a.dl.PutConfig(cfg); err != nil {
		log.Printf("写回 ED2K 订阅配置失败: %v", err)
	}
}

// startED2KUpdater 后台维护服务器列表与 Kad 节点表：启动时按缓存新鲜度决定要不要拉，
// 之后每 6 小时看一次，server.met 超过 24 小时、nodes.dat 超过 7 天就重拉
// （nodes.dat 里的节点变动慢，不用天天换）。
func (a *app) startED2KUpdater() {
	go func() {
		st := a.readED2KState()
		stale := st.Count == 0 || st.UpdatedAt == 0 ||
			time.Since(time.Unix(st.UpdatedAt, 0)) > ed2kRefreshInterval
		if stale {
			a.refreshED2KServers()
			a.syncED2KConfig()
		} else {
			log.Printf("ED2K 服务器列表沿用本地副本：%d 个，%d 小时前更新",
				st.Count, int64(time.Since(time.Unix(st.UpdatedAt, 0)).Hours()))
		}
		a.ensureED2KNodes()
		a.syncED2KConfig()

		t := time.NewTicker(ed2kRetryTick)
		defer t.Stop()
		for range t.C {
			cur := a.readED2KState()
			if cur.Count > 0 && time.Since(time.Unix(cur.UpdatedAt, 0)) <= ed2kRefreshInterval {
				a.ensureED2KNodes()
				continue
			}
			a.refreshED2KServers()
			a.ensureED2KNodes()
			a.syncED2KConfig()
		}
	}()
}

// ensureED2KNodes 保证本地有可用的 nodes.dat：不存在就拉，太旧（默认 7 天）就换。
func (a *app) ensureED2KNodes() {
	const maxAge = 7 * 24 * time.Hour
	exist, size := a.nodesStat()
	if exist && size > 64 {
		if fi, err := os.Stat(a.ed2kNodesPath()); err == nil {
			if time.Since(fi.ModTime()) <= maxAge {
				log.Printf("ED2K Kad 节点表沿用本地副本：%d 字节，%d 小时前更新",
					size, int64(time.Since(fi.ModTime()).Hours()))
				return
			}
		}
	}
	a.refreshED2KNodes()
}

// ed2kRefreshing 标记是否已有一次手动刷新在跑，避免连点叠出多次拉取。
var ed2kRefreshing atomic.Bool

// handleED2KServers：GET 查状态，POST 立即刷新。
//
// POST 不再同步等网络：拉 server.met 加 nodes.dat 最坏要 2×12s，同步返回会让
// 界面转圈十几秒，看起来像卡死。已经有本地副本时先回旧状态（带 refreshing），
// 刷新在后台跑；只有全新安装、手上什么都没有时才同步等这一次。
func (a *app) handleED2KServers(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodPost {
		if st := a.readED2KState(); st.Count > 0 && st.UpdatedAt > 0 {
			a.startED2KRefreshAsync()
			writeJSON(w, 200, map[string]any{"code": 0, "data": a.ed2kPayload(st), "refreshing": true})
			return
		}
		st := a.refreshED2KServers()
		a.refreshED2KNodes()
		a.syncED2KConfig()
		st = a.readED2KState()
		writeJSON(w, 200, map[string]any{"code": 0, "data": a.ed2kPayload(st)})
		return
	}
	st := a.readED2KState()
	writeJSON(w, 200, map[string]any{"code": 0, "data": a.ed2kPayload(st), "refreshing": ed2kRefreshing.Load()})
}

// startED2KRefreshAsync 起一次后台刷新；已有刷新在跑时直接返回。
func (a *app) startED2KRefreshAsync() {
	if !ed2kRefreshing.CompareAndSwap(false, true) {
		return
	}
	go func() {
		defer ed2kRefreshing.Store(false)
		a.refreshED2KServers()
		a.refreshED2KNodes()
		a.syncED2KConfig()
	}()
}

// ed2kPayload 在服务器状态上补 Kad 与端口信息，前端一屏能看全。
func (a *app) ed2kPayload(st ed2kSubState) map[string]any {
	ok, size := a.nodesStat()
	var age int64
	if ok {
		if fi, err := os.Stat(a.ed2kNodesPath()); err == nil {
			age = int64(time.Since(fi.ModTime()).Seconds())
		}
	}
	// Kad 运行态由协议层导出：没建过 ED2K 任务时这里就是 nil，界面按「未启动」显示。
	// firewalled=true 表示本机是 Low ID，排队慢是网络环境造成的，不是下载器坏了。
	var kad map[string]any
	if ds := ped2k.CurrentDHTStatus(); ds != nil {
		kad = map[string]any{
			"bootstrapped": ds.Bootstrapped,
			"firewalled":   ds.Firewalled,
			"liveNodes":    ds.LiveNodes,
			"knownNodes":   ds.KnownNodes,
			"listenPort":   ds.ListenPort,
		}
	}
	return map[string]any{
		"count":       st.Count,
		"source":      st.Source,
		"bytes":       st.Bytes,
		"updatedAt":   st.UpdatedAt,
		"error":       st.Error,
		"metPath":     st.MetPath,
		"ageSec":      st.AgeSec,
		"nodesExist":  ok,
		"nodesSize":   size,
		"nodesAgeSec": age,
		"listenPort":  4662,
		"udpPort":     4672,
		"kad":         kad,
	}
}

func fetchBytes(src string) ([]byte, error) {
	req, err := http.NewRequest(http.MethodGet, src, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("User-Agent", "Zaixia/1.0 (+https://www.zaixia.org)")
	resp, err := ed2kHTTP.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if err != nil {
		return nil, err
	}
	if len(data) < 8 {
		return nil, fmt.Errorf("返回内容过短（%d 字节）", len(data))
	}
	return data, nil
}

// writeFileAtomic 先写临时文件再改名，避免刷新中途被杀进程留下半个 .met。
func writeFileAtomic(path string, data []byte) error {
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, data, 0o644); err != nil {
		return err
	}
	if err := os.Rename(tmp, path); err != nil {
		_ = os.Remove(tmp)
		return err
	}
	return nil
}

func asString(v any) string {
	if s, ok := v.(string); ok {
		return s
	}
	return ""
}

// asInt 兼容 json 数字解码出来的 float64 与手工写进去的 int。
// （tuning.go 里已有同名实现，这里只在缺失时保留说明以免重复定义）

