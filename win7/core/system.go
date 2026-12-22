// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌‌​​‌​‌‌‌​​‌‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"encoding/json"
	"net/http"
	"os"
	"path/filepath"
	"strings"

	"golang.org/x/sys/windows/registry"
)

// 自启动写 HKCU\...\Run，不需要管理员权限，也不勾出 UAC 的弹窗。
const (
	autostartRunKey = `Software\Microsoft\Windows\CurrentVersion\Run`
	autostartValue  = "Zaixia"
)

// notifyFilePath 是桌面通知开关的落点。外壳每 1.5 秒读一次，和主题走同一套机制，
// 这样开关不需要在壳与后端之间额外开一条 IPC。
func (a *app) notifyFilePath() string { return filepath.Join(a.storage, "notify.txt") }

// autostartTarget 返回开机时要拉起的程序：优先外壳（带窗口与托盘），
// 没有外壳时退回自身进程（便携/调试场景）。
func (a *app) autostartTarget() string {
	shell := filepath.Join(a.exeDir, "Zaixia.exe")
	if st, err := os.Stat(shell); err == nil && !st.IsDir() {
		return shell
	}
	if exe, err := os.Executable(); err == nil {
		return exe
	}
	return ""
}

func (a *app) autostartEnabled() bool {
	k, err := registry.OpenKey(registry.CURRENT_USER, autostartRunKey, registry.QUERY_VALUE)
	if err != nil {
		return false
	}
	defer k.Close()
	v, _, err := k.GetStringValue(autostartValue)
	if err != nil {
		return false
	}
	return strings.TrimSpace(strings.Trim(v, `"`)) != ""
}

// handleAutostart GET 查状态，POST {enable:bool} 开关。失败一律回 code 1000，
// 前端会把 msg 直接显示出来，不吞错。
func (a *app) handleAutostart(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodPost {
		var req struct {
			Enable bool `json:"enable"`
		}
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			writeJSON(w, 200, map[string]any{"code": 1000, "msg": "请求格式错误"})
			return
		}
		k, err := registry.OpenKey(registry.CURRENT_USER, autostartRunKey, registry.SET_VALUE|registry.QUERY_VALUE)
		if err != nil {
			writeJSON(w, 200, map[string]any{"code": 1000, "msg": "打开注册表失败: " + err.Error()})
			return
		}
		defer k.Close()
		if req.Enable {
			target := a.autostartTarget()
			if target == "" {
				writeJSON(w, 200, map[string]any{"code": 1000, "msg": "定位程序路径失败"})
				return
			}
			if err := k.SetStringValue(autostartValue, `"`+target+`"`); err != nil {
				writeJSON(w, 200, map[string]any{"code": 1000, "msg": "写入启动项失败: " + err.Error()})
				return
			}
		} else {
			if err := k.DeleteValue(autostartValue); err != nil && err != registry.ErrNotExist {
				writeJSON(w, 200, map[string]any{"code": 1000, "msg": "删除启动项失败: " + err.Error()})
				return
			}
		}
		writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{"enable": a.autostartEnabled()}})
		return
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{"enable": a.autostartEnabled()}})
}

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
