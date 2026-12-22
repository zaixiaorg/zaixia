// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​​​‌​‌‌‌​‌​​​‌‌​​‌​‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌​‌‌​‌​‌‌​‌​​‌​‌‌‌​‌​​​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"net/http"
)

// 全局限速。
//
// Win7 兼容版用的是 v1.5.2 内核，它没有全局限速通道（SetGlobalSpeedLimit 是
// v1.6 才加的）。这里不做假开关：GET 明确告诉前端 supported=false，由前端把
// 这一项标成"该版本不支持"；POST 直接拒绝，避免用户以为设了就生效。
//
//	GET  /api/app/ratelimit -> {global:0, supported:false, reason:"..."}
//	POST /api/app/ratelimit -> {code:1003, msg:"..."}
func (a *app) handleRateLimit(w http.ResponseWriter, r *http.Request) {
	switch r.Method {
	case http.MethodGet:
		writeJSON(w, 200, map[string]any{"code": 0, "data": map[string]any{
			"global":    int64(0),
			"supported": false,
			"reason":    "Win7 兼容版内核不支持全局限速",
		}})
	case http.MethodPost, http.MethodPut:
		writeJSON(w, 200, map[string]any{
			"code":      1003,
			"msg":       "Win7 兼容版不支持全局限速",
			"supported": false,
		})
	default:
		writeJSON(w, 405, map[string]any{"code": 1002, "msg": "method not allowed"})
	}
}

// applyStoredRateLimit 在 v1.5.2 内核上是空操作，保留函数是为了让启动流程不用分支。
func (a *app) applyStoredRateLimit() {}
