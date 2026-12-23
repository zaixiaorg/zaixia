// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​‌​​​‌‌‌​‌​‌​‌‌​‌‌‌​​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​‌‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"log"
	"strings"

	"github.com/GopeedLab/gopeed/pkg/base"
)

// 国内实测可达的 tracker 订阅源：jsDelivr CDN 与 ghfast 反代。
// 上游 raw.githubusercontent.com 在国内常年拉不通，订阅更新失败就等于
// tracker 列表停在旧版本，BT 找 peer 只能靠 DHT，速度被削掉一大截。
var btTrackerMirrors = []string{
	"https://cdn.jsdelivr.net/gh/XIU2/TrackersListCollection@master/best.txt",
	"https://cdn.jsdelivr.net/gh/XIU2/TrackersListCollection@master/all.txt",
	"https://cdn.jsdelivr.net/gh/XIU2/TrackersListCollection@master/http.txt",
	"https://cdn.jsdelivr.net/gh/ngosang/trackerslist@master/trackers_best.txt",
	"https://cdn.jsdelivr.net/gh/ngosang/trackerslist@master/trackers_all_udp.txt",
	"https://cdn.jsdelivr.net/gh/ngosang/trackerslist@master/trackers_all_http.txt",
	"https://ghfast.top/https://raw.githubusercontent.com/XIU2/TrackersListCollection/master/best.txt",
}

const (
	defaultBTListenPort  = 6881
	defaultED2KTCPPort   = 4662
	defaultED2KUDPPort   = 4672
	defaultHTTPConns     = 32
	legacyHTTPDefaultDef = 16
)

// tuneNetwork 把几项"默认占位值"调到实际能跑满的水平。
// 只处理明显是占位/过小的值，用户手工调过的更大值不会被覆盖。
// 返回 true 表示配置有变化、需要写回。
func tuneNetwork(cfg *base.DownloaderStoreConfig) bool {
	if cfg == nil {
		return false
	}
	if cfg.ProtocolConfig == nil {
		cfg.ProtocolConfig = map[string]any{}
	}
	changed := false

	section := func(name string) map[string]any {
		m, ok := cfg.ProtocolConfig[name].(map[string]any)
		if !ok || m == nil {
			m = map[string]any{}
			cfg.ProtocolConfig[name] = m
		}
		return m
	}

	// ---- BT：订阅源换国内镜像 + 固定监听端口
	bt := section("bt")
	if migrateTrackerSources(bt) {
		changed = true
	}
	if asInt(bt["listenPort"]) <= 0 {
		bt["listenPort"] = defaultBTListenPort
		changed = true
	}

	// ---- ED2K：固定监听端口，否则每次随机、UPnP 映射跟着变，永远 Low ID
	ed2k := section("ed2k")
	if asInt(ed2k["listenPort"]) <= 0 {
		ed2k["listenPort"] = defaultED2KTCPPort
		changed = true
	}
	if asInt(ed2k["udpPort"]) <= 0 {
		ed2k["udpPort"] = defaultED2KUDPPort
		changed = true
	}

	// ---- HTTP：16 连接对多段直链/网盘回源偏保守，提到 32
	httpc := section("http")
	conns := asInt(httpc["connections"])
	if conns == 0 || conns == legacyHTTPDefaultDef {
		httpc["connections"] = defaultHTTPConns
		changed = true
	}

	// ---- .torrent 链接自动转 BT 任务
	// 上游 Gopeed 有这个能力（http/ftp 段 autoTorrent），但默认关着：
	// 结果是把 .torrent 当成普通文件下回来，任务结束在 61 KB，看起来"下载成功"，
	// 实际上一个字节的种子内容都没下。默认打开，并保留 .torrent 文件方便复用。
	for _, name := range []string{"http", "ftp"} {
		s := section(name)
		cur, ok := s["autoTorrent"].(bool)
		if !ok || !cur {
			s["autoTorrent"] = true
			changed = true
		}
	}

	// ---- 启动续传：Gopeed 默认是自动续（autoStartTasks=true），
	// 之前这里被留成 false，导致关掉软件再开、任务全变"已暂停"，
	// 看起来像下载状态坏了。按上游默认恢复。
	if !cfg.AutoStartTasks {
		cfg.AutoStartTasks = true
		changed = true
	}

	if changed {
		log.Printf("网络参数已调优：bt.port=%v ed2k=%v/%v http.conns=%v",
			bt["listenPort"], ed2k["listenPort"], ed2k["udpPort"], httpc["connections"])
	}
	return changed
}

// migrateTrackerSources 把全部指向 raw.githubusercontent.com 的订阅换成镜像。
// 只要还有一条非 GitHub 直连的源，就认为用户自己配过，不再动。
func migrateTrackerSources(bt map[string]any) bool {
	raw := bt["trackerSubscribeUrls"]
	list := toStringSlice(raw)
	if len(list) == 0 {
		return false
	}
	allGH := true
	for _, u := range list {
		if !strings.Contains(u, "raw.githubusercontent.com") {
			allGH = false
			break
		}
	}
	if !allGH {
		return false
	}
	next := make([]any, 0, len(btTrackerMirrors))
	for _, u := range btTrackerMirrors {
		next = append(next, u)
	}
	bt["trackerSubscribeUrls"] = next
	return true
}

func asInt(v any) int {
	switch n := v.(type) {
	case int:
		return n
	case int32:
		return int(n)
	case int64:
		return int(n)
	case float64:
		return int(n)
	case float32:
		return int(n)
	}
	return 0
}

func toStringSlice(v any) []string {
	switch s := v.(type) {
	case []string:
		return s
	case []any:
		out := make([]string, 0, len(s))
		for _, it := range s {
			if str, ok := it.(string); ok {
				out = append(out, str)
			}
		}
		return out
	}
	return nil
}
