// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​​​‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌‌​‌​​​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"encoding/json"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"

	"github.com/GopeedLab/gopeed/pkg/download"
)

// 全局限速：单位 字节/秒，0 表示不限。
// 数值存一份纯文本文件，进程重启后由 applyStoredRateLimit 重新灌进内核。
const rateLimitFile = "speed-limit.txt"

func (a *app) rateLimitPath() string {
	return filepath.Join(a.storage, rateLimitFile)
}

// loadStoredRateLimit 读取上次保存的限速值，读不到按不限处理。
func (a *app) loadStoredRateLimit() int64 {
	b, err := os.ReadFile(a.rateLimitPath())
	if err != nil {
		return 0
	}
	v, err := strconv.ParseInt(strings.TrimSpace(string(b)), 10, 64)
	if err != nil || v < 0 {
		return 0
	}
	return v
}

// applyStoredRateLimit 在启动时把持久化的限速灌进内核。
func (a *app) applyStoredRateLimit() {
	v := a.loadStoredRateLimit()
	download.SetGlobalSpeedLimit(v)
	if v > 0 {
		log.Printf("全局限速已生效: %d B/s", v)
	}
}

// handleRateLimit 读写全局限速。
//
//	GET  /api/app/ratelimit  -> {global}
//	POST /api/app/ratelimit  {"global": 1048576}
func (a *app) handleRateLimit(w http.ResponseWriter, r *http.Request) {
	switch r.Method {
	case http.MethodGet:
		writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{
			"global": download.GlobalSpeedLimit(),
		}})
	case http.MethodPost, http.MethodPut:
		var req struct {
			Global *int64 `json:"global"`
		}
		if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<16)).Decode(&req); err != nil {
			writeJSON(w, 200, map[string]any{"code": 1002, "msg": "参数解析失败: " + err.Error()})
			return
		}
		if req.Global == nil {
			writeJSON(w, 200, map[string]any{"code": 1002, "msg": "缺少 global 字段"})
			return
		}
		v := *req.Global
		if v < 0 {
			writeJSON(w, 200, map[string]any{"code": 1002, "msg": "global 不能为负数"})
			return
		}
		if v > 0 && v < 1024 {
			writeJSON(w, 200, map[string]any{"code": 1002, "msg": "限速太低，最小 1 KB/s"})
			return
		}
		download.SetGlobalSpeedLimit(v)
		if err := os.WriteFile(a.rateLimitPath(), []byte(strconv.FormatInt(v, 10)), 0o644); err != nil {
			writeJSON(w, 200, map[string]any{"code": 1000, "msg": "保存失败: " + err.Error()})
			return
		}
		writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{"global": v}})
	default:
		writeJSON(w, 405, map[string]any{"code": 1002, "msg": "method not allowed"})
	}
}
