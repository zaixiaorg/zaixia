// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​‌​​​‌‌​​​​‌​‌‌‌​​‌‌​‌‌​‌​‌‌​‌‌​​‌‌​​‌‌​‌​​‌​‌‌‌‌​​​​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"encoding/json"
	"strings"
)

// sanitizeTaskList 清掉内核留下的伪错误。
//
// 同一个 infoHash 被重复建任务时，anacrolix 的 AddTorrentSpec 返回 added=false，
// bt 抓取器把 "torrent is already active" 直接写进任务的 error 字段，可任务
// 其实正在正常跑。前端只要看到 error 就会渲染失败样式、还会把计数算进"失败"，
// 于是"下载中"旁边挂着一条红字，看起来像下载状态坏了。这里在出口统一抹掉。
func sanitizeTaskList(body []byte) []byte {
	var envelope struct {
		Code int             `json:"code"`
		Msg  string          `json:"msg"`
		Data json.RawMessage `json:"data"`
	}
	if err := json.Unmarshal(body, &envelope); err != nil || len(envelope.Data) == 0 {
		return body
	}
	var tasks []map[string]any
	if err := json.Unmarshal(envelope.Data, &tasks); err != nil {
		return body
	}
	dirty := false
	for _, t := range tasks {
		if t["status"] != "running" {
			continue
		}
		errObj, _ := t["error"].(map[string]any)
		if errObj == nil {
			continue
		}
		detail, _ := errObj["detail"].(string)
		if strings.Contains(detail, "already active") {
			delete(t, "error")
			dirty = true
		}
	}
	if !dirty {
		return body
	}
	next, err := json.Marshal(map[string]any{
		"code": envelope.Code,
		"msg":  envelope.Msg,
		"data": tasks,
	})
	if err != nil {
		return body
	}
	return next
}
