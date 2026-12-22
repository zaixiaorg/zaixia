// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​‌​‌​‌‌‌​​​​​‌‌​‌‌‌​​‌‌‌​​​​​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

// UPnP / IGD 端口映射：在内网路由器上给 BT 与 ED2K 监听端口开洞。
//
// 为什么要做：BT 与 ED2K 都是双向协议，能主动连出去只是半条命；别人连不进来
// 就没有上传、也换不到别人的下载配额，冷门资源几乎跑不动。家用宽带 99% 在
// NAT 后面，不开洞就只能连到「对方也开了公网」的那一小撮 peer。
//
// 做法：SSDP 发现 IGD，调 WANIPConnection1 / WANPPPConnection1 的 AddPortMapping。
// 全部尽力而为——发现不到网关、路由器不支持、映射被拒，都只记状态，不影响下载。

import (
	"context"
	"log"
	"net"
	"net/http"
	"strings"
	"sync"
	"time"

	"github.com/huin/goupnp/dcps/internetgateway2"
)

const (
	upnpDesc        = "Zaixia"
	upnpLease       = 3600 // 秒；路由器重启后表项会丢，靠定时续期补上
	upnpFirstDelay  = 4 * time.Second
	upnpRefreshTick = 25 * time.Minute
	upnpTimeout     = 40 * time.Second
)

// WANIPConnection1 与 WANPPPConnection1 的这几个方法签名一致，抽成接口统一调用。
type igdClient interface {
	AddPortMappingCtx(ctx context.Context, remoteHost string, extPort uint16, proto string,
		intPort uint16, internalClient string, enabled bool, desc string, lease uint32) error
	DeletePortMappingCtx(ctx context.Context, remoteHost string, extPort uint16, proto string) error
	GetExternalIPAddressCtx(ctx context.Context) (string, error)
}

type portResult struct {
	Proto string `json:"proto"`
	Port  int    `json:"port"`
	OK    bool   `json:"ok"`
	Err   string `json:"err,omitempty"`
}

type upnpState struct {
	Gateway    string       `json:"gateway"`
	ExternalIP string       `json:"externalIp"`
	Public     bool         `json:"public"`
	Mappings   []portResult `json:"mappings"`
	UpdatedAt  int64        `json:"updatedAt"`
	Error      string       `json:"error"`
}

var (
	upnpMu  sync.Mutex
	upnpCur upnpState
)

// outboundIP 走一次不发包的 UDP dial，拿真正对外的网卡地址。
// 不能用 InterfaceAddrs 的第一个私有地址：装了 VMware / Hyper-V / WSL 的机器上
// 很容易先拿到 192.168.71.1 这种虚拟网段，路由器侧会因为内网地址对不上而拒收映射。
func outboundIP() string {
	c, err := net.Dial("udp", "223.5.5.5:53")
	if err == nil {
		defer c.Close()
		if a, ok := c.LocalAddr().(*net.UDPAddr); ok && a.IP.To4() != nil {
			return a.IP.String()
		}
	}
	addrs, _ := net.InterfaceAddrs()
	for _, a := range addrs {
		ipn, ok := a.(*net.IPNet)
		if !ok || ipn.IP.IsLoopback() {
			continue
		}
		if ip4 := ipn.IP.To4(); ip4 != nil && !isPrivateIPv4(ip4) {
			return ip4.String()
		}
	}
	return ""
}

func isPrivateIPv4(ip net.IP) bool {
	if len(ip) != 4 {
		return false
	}
	switch {
	case ip[0] == 0, ip[0] == 10, ip[0] == 127:
		return true
	case ip[0] == 172 && ip[1] >= 16 && ip[1] <= 31:
		return true
	case ip[0] == 192 && ip[1] == 168:
		return true
	case ip[0] == 169 && ip[1] == 254:
		return true
	case ip[0] == 100 && ip[1] >= 64 && ip[1] <= 127: // 运营商级 NAT
		return true
	}
	return false
}

func isPublicIPv4(s string) bool {
	ip := net.ParseIP(s).To4()
	if ip == nil {
		return false
	}
	return !isPrivateIPv4(ip)
}

// currentPorts 从内核当前配置读监听端口，用户改过设置也能对上。
func (a *app) currentPorts() (bt, ed2kTCP, ed2kUDP uint16) {
	bt, ed2kTCP, ed2kUDP = defaultBTListenPort, defaultED2KTCPPort, defaultED2KUDPPort
	if a.dl == nil {
		return
	}
	cfg, err := a.dl.GetConfig()
	if err != nil || cfg == nil || cfg.ProtocolConfig == nil {
		return
	}
	if m, ok := cfg.ProtocolConfig["bt"].(map[string]any); ok {
		if v := asInt(m["listenPort"]); v > 0 && v < 65536 {
			bt = uint16(v)
		}
	}
	if m, ok := cfg.ProtocolConfig["ed2k"].(map[string]any); ok {
		if v := asInt(m["listenPort"]); v > 0 && v < 65536 {
			ed2kTCP = uint16(v)
		}
		if v := asInt(m["udpPort"]); v > 0 && v < 65536 {
			ed2kUDP = uint16(v)
		}
	}
	return
}

func (a *app) refreshUPnP() upnpState {
	ctx, cancel := context.WithTimeout(context.Background(), upnpTimeout)
	defer cancel()

	lan := outboundIP()
	// Win7 兼容版不含 ED2K，只映射 BT 的 TCP/UDP 两条。
	// 原来照抄完整版去申请 4662/4672，路由器上会留下两条指向本机却没人监听的条目，
	// 设置页还会报「4 条全通」——那是假的，用户以后排查连不上会被这条误导。
	bt, _, _ := a.currentPorts()
	rules := []portResult{
		{Proto: "TCP", Port: int(bt)},
		{Proto: "UDP", Port: int(bt)},
	}

	st := upnpState{UpdatedAt: time.Now().Unix()}

	var igd igdClient
	var gw string
	clients, _, err := internetgateway2.NewWANIPConnection1ClientsCtx(ctx)
	if len(clients) > 0 {
		igd = clients[0]
		if clients[0].RootDevice != nil {
			gw = clients[0].RootDevice.Device.FriendlyName
		}
		if gw == "" && clients[0].RootDevice != nil {
			gw = clients[0].RootDevice.Device.ModelName
		}
	}
	if igd == nil {
		pps, _, e2 := internetgateway2.NewWANPPPConnection1ClientsCtx(ctx)
		if len(pps) > 0 {
			igd = pps[0]
			if pps[0].RootDevice != nil {
				gw = pps[0].RootDevice.Device.FriendlyName
			}
		} else if err != nil {
			st.Error = "未发现 UPnP 网关：" + err.Error()
		} else if e2 != nil {
			st.Error = "未发现 UPnP 网关：" + e2.Error()
		} else {
			st.Error = "路由器未开启 UPnP，或当前网络不支持"
		}
	}

	if igd == nil {
		st.Mappings = rules
		upnpMu.Lock()
		upnpCur = st
		upnpMu.Unlock()
		log.Printf("UPnP 未启用：%s", st.Error)
		return st
	}

	if ext, e := igd.GetExternalIPAddressCtx(ctx); e == nil {
		st.ExternalIP = ext
		st.Public = isPublicIPv4(ext)
	}
	st.Gateway = gw
	if lan == "" {
		st.Error = "拿不到本机内网地址"
		st.Mappings = rules
		upnpMu.Lock()
		upnpCur = st
		upnpMu.Unlock()
		return st
	}

	okCount := 0
	for i := range rules {
		r := rules[i]
		// 华为 / TP-Link 这类家用 IGD 对连续 SOAP 很敏感，请求挨太近会直接 RST（EOF）。
		// 所以每条之间留间隔，失败再退避重试；只有 718（端口已被占用）才先删后加，
		// 无脑先删会把别的程序正常工作的映射一起端掉。
		var lastErr error
		for attempt := 0; attempt < 3; attempt++ {
			lastErr = igd.AddPortMappingCtx(ctx, "", uint16(r.Port), r.Proto,
				uint16(r.Port), lan, true, upnpDesc, upnpLease)
			if lastErr == nil {
				break
			}
			if strings.Contains(lastErr.Error(), "718") {
				_ = igd.DeletePortMappingCtx(ctx, "", uint16(r.Port), r.Proto)
			}
			time.Sleep(time.Duration(350+attempt*250) * time.Millisecond)
		}
		if lastErr != nil {
			r.Err = lastErr.Error()
		} else {
			r.OK = true
			okCount++
		}
		rules[i] = r
		time.Sleep(250 * time.Millisecond)
	}
	st.Mappings = rules

	switch {
	case okCount == 0:
		st.Error = "路由器拒绝了全部端口映射"
	case !st.Public && st.ExternalIP != "":
		st.Error = "映射成功，但外部地址 " + st.ExternalIP + " 仍在内网，上层还有一层 NAT，外网无法直连"
	}

	upnpMu.Lock()
	upnpCur = st
	upnpMu.Unlock()

	if okCount > 0 {
		log.Printf("UPnP 端口映射成功 %d/%d：网关 %q，内部 %s，外部 %s（公网=%v）",
			okCount, len(rules), gw, lan, st.ExternalIP, st.Public)
	} else {
		log.Printf("UPnP 端口映射全部失败：网关 %q，原因 %s", gw, rules[0].Err)
	}
	return st
}

func upnpSnapshot() upnpState {
	upnpMu.Lock()
	defer upnpMu.Unlock()
	return upnpCur
}

func (a *app) startUPnP() {
	go func() {
		time.Sleep(upnpFirstDelay)
		a.refreshUPnP()
		t := time.NewTicker(upnpRefreshTick)
		defer t.Stop()
		for range t.C {
			a.refreshUPnP()
		}
	}()
}

func (a *app) handleUPnP(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodPost {
		st := a.refreshUPnP()
		writeJSON(w, 200, map[string]any{"code": 0, "data": st})
		return
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": upnpSnapshot()})
}
