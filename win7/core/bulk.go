// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​‌​​‌‌‌​‌​‌​‌‌​‌‌​​​‌‌​‌​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
package main

import (
	"encoding/json"
	"net/http"
	"os"
	"path/filepath"
	"strings"

	"github.com/GopeedLab/gopeed/pkg/base"
)

// handleTaskBulk 是悬浮窗 / 托盘上"一键暂停、一键继续"的后端。
//
// 只动真正在跑或在排队的任务：已完成、已失败的去暂停没有意义，
// 还会在内核里留下无谓的状态切换；继续同理，只捡暂停和出错的。
func (a *app) handleTaskBulk(w http.ResponseWriter, r *http.Request, action string) {
	ids := make([]string, 0, 8)
	for _, t := range a.dl.GetTasks() {
		switch action {
		case "pause":
			if t.Status == base.DownloadStatusRunning || t.Status == base.DownloadStatusWait ||
				t.Status == base.DownloadStatusReady {
				ids = append(ids, t.ID)
			}
		case "continue":
			if t.Status == base.DownloadStatusPause || t.Status == base.DownloadStatusError {
				ids = append(ids, t.ID)
			}
		}
	}
	if len(ids) == 0 {
		writeJSON(w, 200, map[string]any{"code": 0, "data": 0, "msg": "没有需要处理的任务"})
		return
	}

	// v1.5.2 的 Pause/Continue 只接受单个任务 id，这里逐个调用。
	// 单个失败不中断整批，最后把成功数和首个错误一起报回去。
	okCount := 0
	var firstErr error
	for _, id := range ids {
		var err error
		if action == "pause" {
			err = a.dl.Pause(id)
		} else {
			err = a.dl.Continue(id)
		}
		if err != nil {
			if firstErr == nil {
				firstErr = err
			}
			continue
		}
		okCount++
	}
	if okCount == 0 && firstErr != nil {
		writeJSON(w, 200, map[string]any{"code": 1000, "msg": firstErr.Error(), "data": 0})
		return
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": okCount})
}

// closeModeFile 与外壳 ShellForm.ReadCloseMode 读的是同一个文件，
// 值只有三种：float（收成悬浮小窗，默认）/ tray（只留托盘）/ exit（直接退出）。
// 放在 storage 下而不是注册表，删目录就干净卸载。
func (a *app) closeModeFile() string {
	return filepath.Join(a.storage, "close-mode.txt")
}

func (a *app) handleCloseMode(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodPost {
		var req struct {
			Mode string `json:"mode"`
		}
		_ = json.NewDecoder(r.Body).Decode(&req)
		mode := strings.ToLower(strings.TrimSpace(req.Mode))
		switch mode {
		case "float", "tray", "exit":
		default:
			mode = "float"
		}
		if err := os.WriteFile(a.closeModeFile(), []byte(mode), 0o644); err != nil {
			writeJSON(w, 200, map[string]any{"code": 1000, "msg": err.Error()})
			return
		}
		writeJSON(w, 200, map[string]any{"code": 0, "data": mode})
		return
	}

	b, _ := os.ReadFile(a.closeModeFile())
	v := strings.TrimSpace(string(b))
	switch v {
	case "float", "tray", "exit":
	default:
		v = "float"
	}
	writeJSON(w, 200, map[string]any{"code": 0, "data": v})
}
