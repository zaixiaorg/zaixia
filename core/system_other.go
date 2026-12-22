// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​‌‌​‌‌‌‌​​‌​‌‌‌​​‌‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​‌​‌​‌‌‌‌‌​‌‌​‌‌‌‌​‌‌‌​‌​​​‌‌​‌​​​​‌‌​​‌​‌​‌‌‌​​‌​​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
//go:build !windows

package main

import "net/http"

// 安卓 / Linux 下没有注册表这一说，开机自启由系统或桌面环境管。
// 这里如实回报「不支持」，前端会把开关标成不可用，不画假开关。
func (a *app) autostartEnabled() bool { return false }

func (a *app) handleAutostart(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodPost {
		writeJSON(w, 200, map[string]any{"code": 1000, "msg": "当前平台不支持开机自启开关，安卓由系统后台策略管理"})
		return
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{"enable": false}})
}
