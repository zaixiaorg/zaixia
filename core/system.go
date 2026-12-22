// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌‌​​‌​‌‌‌​​‌‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"encoding/json"
	"net/http"
	"os"
	"path/filepath"
	"strings"
)

// notifyFilePath 是桌面通知开关的落点。外壳每 1.5 秒读一次，和主题走同一套机制，
// 这样开关不需要在壳与后端之间额外开一条 IPC。
func (a *app) notifyFilePath() string { return filepath.Join(a.storage, "notify.txt") }

// handleNotify 读写桌面通知开关；GET 多返回一个 logDir，前端「打开日志」直接用。
func (a *app) handleNotify(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodPost {
		var req struct {
			Enable bool `json:"enable"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeJSON(w, 200, map[string]any{"code": 1000, "msg": "请求格式错误"})
			return
		}
		v := "0"
		if req.Enable {
			v = "1"
		}
		if err := os.WriteFile(a.notifyFilePath(), []byte(v), 0o644); err != nil {
			writeJSON(w, 200, map[string]any{"code": 1000, "msg": err.Error()})
			return
		}
		writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{"enable": req.Enable, "logDir": a.storage}})
		return
	}
	enabled := true
	if b, err := os.ReadFile(a.notifyFilePath()); err == nil {
		enabled = strings.TrimSpace(string(b)) != "0"
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{"enable": enabled, "logDir": a.storage}})
}
