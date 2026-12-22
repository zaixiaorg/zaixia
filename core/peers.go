// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​​​​‌‌​​‌​‌​‌‌​​‌​‌​‌‌‌​​‌​​‌‌‌​​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"encoding/json"
	"net/http"
	"strings"
	"sync"
	"time"

	"github.com/GopeedLab/gopeed/pkg/base"
)

// peerCount 是给列表行显示的轻量信息：这个任务到底连上了几个源。
// BT / ED2K 的速度几乎只由"可用源数量"决定，把这个数字摆出来，
// 用户一眼就能分清"软件慢"和"种子没人做种"。
type peerCount struct {
	Total       int  `json:"total"`
	Active      int  `json:"active"`
	Seeders     int  `json:"seeders"`
	Downloading bool `json:"downloading"`
}

type peerCacheEntry struct {
	pc peerCount
	at time.Time
}

var (
	peerCacheMu sync.Mutex
	peerCache   = map[string]peerCacheEntry{}
)

const (
	peerCacheTTL = 5 * time.Second
	peerWait     = 2500 * time.Millisecond
)

// handlePeers 批量返回正在跑的 BT / ED2K 任务的源数量。
//
//	GET /api/app/peers -> {"<taskId>": {"total":42,"active":10,"seeders":8}}
//
// 取一次源数量要走协议层的 Stats，BT 要遍历连接、ED2K 要等服务器响应，
// 个别任务能卡到十秒。列表只是显示一个数字，所以这里做 5 秒缓存 +
// 单任务 2.5 秒超时，超时就跳过，绝不让轮询把界面拖住。
func (a *app) handlePeers(w http.ResponseWriter, r *http.Request) {
	out := map[string]peerCount{}
	now := time.Now()
	list := a.dl.GetTasks()
	for _, t := range list {
		if t == nil || t.Status != base.DownloadStatusRunning {
			continue
		}
		proto := strings.ToLower(t.Protocol)
		if proto != "bt" && proto != "magnet" && proto != "ed2k" {
			continue
		}

		peerCacheMu.Lock()
		if entry, ok := peerCache[t.ID]; ok && now.Sub(entry.at) < peerCacheTTL {
			out[t.ID] = entry.pc
			peerCacheMu.Unlock()
			continue
		}
		peerCacheMu.Unlock()

		var speed int64
		if t.Progress != nil {
			speed = t.Progress.Speed
		}
		if pc, ok := a.readPeerCount(t.ID, speed); ok {
			out[t.ID] = pc
			peerCacheMu.Lock()
			peerCache[t.ID] = peerCacheEntry{pc: pc, at: now}
			peerCacheMu.Unlock()
		}
	}
	writeJSON(w, http.StatusOK, map[string]any{"code": 0, "data": out})
}

// readPeerCount 带超时地取一次 runtime 计数；拿不到就返回 false 让调用方跳过。
func (a *app) readPeerCount(id string, speed int64) (peerCount, bool) {
	type result struct {
		pc peerCount
		ok bool
	}
	ch := make(chan result, 1)
	go func() {
		raw, err := a.dl.Stats(id)
		if err != nil || raw == nil {
			ch <- result{}
			return
		}
		b, err := json.Marshal(raw)
		if err != nil {
			ch <- result{}
			return
		}
		var parsed struct {
			Runtime struct {
				TotalPeers       int  `json:"totalPeers"`
				ActivePeers      int  `json:"activePeers"`
				ConnectedSeeders int  `json:"connectedSeeders"`
				DownloadRate     *int `json:"downloadRate"`
			} `json:"runtime"`
		}
		if json.Unmarshal(b, &parsed) != nil {
			ch <- result{}
			return
		}
		rt := parsed.Runtime
		pc := peerCount{Total: rt.TotalPeers, Active: rt.ActivePeers, Seeders: rt.ConnectedSeeders}
		if rt.DownloadRate != nil {
			pc.Downloading = *rt.DownloadRate > 0
		} else {
			pc.Downloading = speed > 0
		}
		ch <- result{pc: pc, ok: true}
	}()

	select {
	case r := <-ch:
		return r.pc, r.ok
	case <-time.After(peerWait):
		return peerCount{}, false
	}
}
