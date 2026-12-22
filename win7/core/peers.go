// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​​​​‌‌​​‌​‌​‌‌​​‌​‌​‌‌‌​​‌​​‌‌‌​​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"net/http"
	"strings"
	"sync"
	"time"

	"github.com/GopeedLab/gopeed/pkg/base"
	"github.com/GopeedLab/gopeed/pkg/download"
)

// peerCount 是给列表行显示的轻量信息：这个任务到底连上了几个源。
// BT 的速度几乎只由"可用源数量"决定，把这个数字摆出来，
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

const peerCacheTTL = 5 * time.Second

// handlePeers 批量返回正在跑的 BT / 磁力任务的源数量。
//
//	GET /api/app/peers -> {"<taskId>": {"total":42,"active":10,"seeders":8}}
//
// Win7 分支用的是 v1.5.2 内核，它没有 Stats 通道，源数量由本地补丁
// Downloader.PeerStats 直接读 anacrolix 的 torrent.Stats()，是内存读，
// 不需要超时保护；仍然保留 5 秒缓存，避免界面轮询把 CPU 拉高。
func (a *app) handlePeers(w http.ResponseWriter, r *http.Request) {
	out := map[string]peerCount{}
	now := time.Now()
	for _, t := range a.dl.GetTasks() {
		if t == nil || t.Status != base.DownloadStatusRunning || !isTorrentTask(t) {
			continue
		}

		peerCacheMu.Lock()
		if entry, ok := peerCache[t.ID]; ok && now.Sub(entry.at) < peerCacheTTL {
			out[t.ID] = entry.pc
			peerCacheMu.Unlock()
			continue
		}
		peerCacheMu.Unlock()

		snap, ok := a.dl.PeerStats(t.ID)
		if !ok {
			continue
		}
		var speed int64
		if t.Progress != nil {
			speed = t.Progress.Speed
		}
		pc := peerCount{
			Total:       snap.Total,
			Active:      snap.Active,
			Seeders:     snap.Seeders,
			Downloading: speed > 0,
		}
		out[t.ID] = pc
		peerCacheMu.Lock()
		peerCache[t.ID] = peerCacheEntry{pc: pc, at: now}
		peerCacheMu.Unlock()
	}
	writeJSON(w, http.StatusOK, map[string]any{"code": 0, "data": out})
}

// isTorrentTask 判断是不是种子/磁力任务。
// v1.5.2 的 Task 没有 Protocol 字段，只能看 meta 里记录的请求地址。
func isTorrentTask(t *download.Task) bool {
	if t.Meta == nil || t.Meta.Req == nil {
		return false
	}
	u := strings.ToLower(t.Meta.Req.URL)
	return strings.HasPrefix(u, "magnet:") || strings.Contains(u, ".torrent")
}
