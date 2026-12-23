package main

// 网络参数自适应（作者 Holin）
//
// 为什么有这个文件：
// 内核原来把 HTTP 连接数写死成 32、并发任务写死成 5，这套值是在开发机上拍的。
// 真实用户里有人挂着 4G 热点、有人是百兆老宽带、有人在公司代理后面，
// 32 连接打过去只会把链路压满、全员超时，看起来就是"下不动"。
//
// 所以启动时先探一次真实链路（链路类型 + 到公共 DNS 的握手 RTT + 可达性），
// 再按三档参数落地：保守 / 标准 / 激进。用户可以在设置里手动锁定某一档。

import (
	"encoding/json"
	"fmt"
	"log"
	"net"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"github.com/GopeedLab/gopeed/pkg/download"
)

const (
	netModeAuto = "auto"
	netModeCons = "conservative"
	netModeStd  = "standard"
	netModeAggr = "aggressive"

	netProbeTimeout = 1500 * time.Millisecond
)

// 三档参数。BT 的 peer 上限在 torrent 引擎内部，这里不动；
// 能动的是单任务 HTTP 连接数、并发任务数、以及监听端口。
var netProfileParams = map[string]struct {
	HTTPConns  int
	MaxRunning int
}{
	netModeCons: {8, 3},
	netModeStd:  {16, 5},
	netModeAggr: {32, 8},
}

// 探测目标：三家国内公共 DNS 的 DoH 端点，只建 TCP 握手不查询。
// 为什么不用 53 端口：实测运营商常封 TCP 53（本机 3 个目标里 2 个不通），
// 拿它当判据会把一整批正常网络误判成"受限"，等于把所有人降档。
// 443 放行率最高，握手耗时也最接近真实 HTTP 建连体验。
var netProbeTargets = []string{
	"120.53.53.53:443", // 腾讯 DoH
	"223.5.5.5:443",    // 阿里 DoH
	"1.12.12.12:443",   // 腾讯 DoH 备用
}

type netProfile struct {
	Mode       string `json:"mode"`      // 用户选择：auto / conservative / standard / aggressive
	Effective  string `json:"effective"` // 实际生效档位
	Link       string `json:"link"`      // ethernet / wifi / cellular / unknown
	RTTMs      int    `json:"rttMs"`     // 到最近探测目标的握手耗时
	Reachable  int    `json:"reachable"` // 三个目标通几个
	Targets    int    `json:"targets"`
	HTTPConns  int    `json:"httpConns"`
	MaxRunning int    `json:"maxRunning"`
	BTPort     int    `json:"btPort"`
	ED2KPort   int    `json:"ed2kPort"`
	Note       string `json:"note"` // 判定依据，界面上直接显示这句
	At         string `json:"at"`
}

// appliedState 记录上一次"由本程序写入"的参数，用来区分用户手改过的值。
type appliedState struct {
	HTTPConns  int `json:"httpConns"`
	MaxRunning int `json:"maxRunning"`
}

func netModePath(storage string) string   { return filepath.Join(storage, "net-mode.txt") }
func netAppliedPath(storage string) string { return filepath.Join(storage, "net-applied.json") }
func netLinkPath(storage string) string    { return filepath.Join(storage, "net-link.txt") }

// loadLinkHint 读壳层告诉我们的链路类型。
// 为什么需要它：安卓 app 进程读 net.Interfaces() 会被 SELinux 拦掉，
// 拿到的永远是 unknown，等于移动端判档失效。壳层用 ConnectivityManager 判得准，
// 启动和网络切换时把结论写进来，内核这边优先信它。
func loadLinkHint(storage string) string {
	b, err := os.ReadFile(netLinkPath(storage))
	if err != nil {
		return ""
	}
	s := strings.TrimSpace(string(b))
	switch s {
	case "wifi", "cellular", "ethernet":
		return s
	}
	return ""
}

func saveLinkHint(storage, kind string) error {
	switch kind {
	case "wifi", "cellular", "ethernet":
	default:
		return fmt.Errorf("未知链路: %s", kind)
	}
	if err := os.MkdirAll(storage, 0o755); err != nil {
		return err
	}
	return os.WriteFile(netLinkPath(storage), []byte(kind), 0o644)
}

func loadNetMode(storage string) string {
	b, err := os.ReadFile(netModePath(storage))
	if err != nil {
		return netModeAuto
	}
	switch m := string(b); m {
	case netModeCons, netModeStd, netModeAggr:
		return m
	case netModeAuto:
		return netModeAuto
	}
	return netModeAuto
}

func saveNetMode(storage, mode string) error {
	switch mode {
	case netModeAuto, netModeCons, netModeStd, netModeAggr:
	default:
		return fmt.Errorf("未知档位: %s", mode)
	}
	if err := os.MkdirAll(storage, 0o755); err != nil {
		return err
	}
	return os.WriteFile(netModePath(storage), []byte(mode), 0o644)
}

func loadApplied(storage string) appliedState {
	var s appliedState
	if b, err := os.ReadFile(netAppliedPath(storage)); err == nil {
		_ = json.Unmarshal(b, &s)
	}
	return s
}

func saveApplied(storage string, s appliedState) {
	if err := os.MkdirAll(storage, 0o755); err != nil {
		return
	}
	if b, err := json.Marshal(s); err == nil {
		_ = os.WriteFile(netAppliedPath(storage), b, 0o644)
	}
}

// linkKindOf 只看接口名，不碰 netlink 也不查注册表：
// Windows 的接口名是「以太网 / WLAN / Wi-Fi」，安卓是 wlan0 / rmnet*，Linux 是 wlp* / en*。
// hint 非空时直接采用（壳层用系统 API 判的结果更准，安卓上 netlink 读不到）。
func linkKindOf(hint string) string {
	if hint != "" {
		return hint
	}
	ifaces, err := net.Interfaces()
	if err != nil {
		return "unknown"
	}
	kind := "unknown"
	for _, it := range ifaces {
		if it.Flags&net.FlagUp == 0 || it.Flags&net.FlagLoopback != 0 {
			continue
		}
		addrs, _ := it.Addrs()
		hasV4 := false
		for _, a := range addrs {
			if ipn, ok := a.(*net.IPNet); ok && ipn.IP.To4() != nil {
				hasV4 = true
			}
		}
		if !hasV4 {
			continue
		}
		n := it.Name
		low := strings.ToLower(n)
		switch {
		case strings.Contains(low, "rmnet"), strings.Contains(low, "ccmni"), strings.Contains(low, "pdp"), strings.Contains(low, "cellular"):
			kind = "cellular"
		case strings.Contains(low, "wlan"), strings.HasPrefix(low, "wl"), strings.Contains(low, "wi-fi"), strings.Contains(low, "wifi"), strings.Contains(n, "无线"):
			if kind != "cellular" {
				kind = "wifi"
			}
		case strings.HasPrefix(low, "eth"), strings.HasPrefix(low, "en"), strings.Contains(n, "以太网"):
			if kind == "unknown" {
				kind = "ethernet"
			}
		}
	}
	return kind
}

// probeNet 并发握三个目标，返回最近一次 RTT 与可达数量。
func probeNet() (rtt time.Duration, reach int) {
	type res struct {
		d  time.Duration
		ok bool
	}
	ch := make(chan res, len(netProbeTargets))
	var wg sync.WaitGroup
	for _, t := range netProbeTargets {
		wg.Add(1)
		go func(target string) {
			defer wg.Done()
			s := time.Now()
			c, err := net.DialTimeout("tcp", target, netProbeTimeout)
			el := time.Since(s)
			if err == nil {
				_ = c.Close()
			}
			ch <- res{el, err == nil}
		}(t)
	}
	wg.Wait()
	close(ch)
	var best time.Duration
	for r := range ch {
		if !r.ok {
			continue
		}
		reach++
		if best == 0 || r.d < best {
			best = r.d
		}
	}
	return best, reach
}

// decideNetMode 按链路类型 + 实测 RTT 定档。规则写在注释里，改参数前先看这里。
func decideNetMode(kind string, rtt time.Duration, reach, total int) (string, string) {
	ms := int(rtt / time.Millisecond)
	switch {
	case reach == 0:
		return netModeCons, "三个探测目标都连不上，网络可能受限，按保守档跑"
	case reach == 1:
		// 只通一个：可能被策略拦，不冒进也不摆烂
		return netModeStd, fmt.Sprintf("只有 %d/%d 个目标可达，按标准档", reach, total)
	}
	switch kind {
	case "cellular":
		// 移动网络共享带宽，多连接只会互相拖死
		return netModeCons, fmt.Sprintf("移动网络，RTT %dms，少连接保稳", ms)
	case "wifi":
		if ms <= 100 {
			return netModeStd, fmt.Sprintf("Wi-Fi，RTT %dms", ms)
		}
		return netModeCons, fmt.Sprintf("Wi-Fi 但往返偏慢（RTT %dms）", ms)
	case "ethernet":
		if ms <= 60 && reach == total {
			return netModeAggr, fmt.Sprintf("有线，RTT %dms，可放开连接", ms)
		}
		return netModeStd, fmt.Sprintf("有线但链路一般（RTT %dms）", ms)
	}
	return netModeStd, "没识别出链路类型，按标准档"
}

// applyNetProfile 探测 + 定档 + 写回配置。返回的结果给界面展示。
func applyNetProfile(cfg *download.DownloaderStoreConfig, storage, mode string) *netProfile {
	if cfg == nil {
		return nil
	}
	if mode == "" {
		mode = loadNetMode(storage)
	}
	kind := linkKindOf(loadLinkHint(storage))
	rtt, reach := probeNet()

	eff, note := mode, ""
	if mode == netModeAuto {
		eff, note = decideNetMode(kind, rtt, reach, len(netProbeTargets))
	} else {
		note = "手动锁定：" + mode
	}
	if _, ok := netProfileParams[eff]; !ok {
		eff, note = netModeStd, "档位异常，回落标准档"
	}
	p := netProfileParams[eff]
	prev := loadApplied(storage)

	if cfg.ProtocolConfig == nil {
		cfg.ProtocolConfig = map[string]any{}
	}
	section := func(name string) map[string]any {
		m, ok := cfg.ProtocolConfig[name].(map[string]any)
		if !ok || m == nil {
			m = map[string]any{}
			cfg.ProtocolConfig[name] = m
		}
		return m
	}

	// 只覆盖"没人动过"的值：0、上游老默认 16、或上次我们自己写进去的那个数。
	httpc := section("http")
	cur := asInt(httpc["connections"])
	if cur == 0 || cur == legacyHTTPDefaultDef || cur == prev.HTTPConns {
		httpc["connections"] = p.HTTPConns
	}
	curRun := cfg.MaxRunning
	if curRun == 0 || curRun == 5 || curRun == prev.MaxRunning {
		cfg.MaxRunning = p.MaxRunning
	}

	if cfg.MaxRunning != prev.MaxRunning || asInt(httpc["connections"]) != prev.HTTPConns {
		saveApplied(storage, appliedState{HTTPConns: asInt(httpc["connections"]), MaxRunning: cfg.MaxRunning})
	}

	bt := section("bt")
	ed2k := section("ed2k")

	prof := &netProfile{
		Mode:       mode,
		Effective:  eff,
		Link:       kind,
		RTTMs:      int(rtt / time.Millisecond),
		Reachable:  reach,
		Targets:    len(netProbeTargets),
		HTTPConns:  asInt(httpc["connections"]),
		MaxRunning: cfg.MaxRunning,
		BTPort:     asInt(bt["listenPort"]),
		ED2KPort:   asInt(ed2k["listenPort"]),
		Note:       note,
		At:         time.Now().Format("2006-01-02 15:04:05"),
	}
	log.Printf("网络档位：%s（链路 %s，RTT %dms，可达 %d/%d）→ HTTP 连接 %d、并发 %d —— %s",
		eff, kind, prof.RTTMs, reach, len(netProbeTargets), prof.HTTPConns, prof.MaxRunning, note)
	return prof
}
