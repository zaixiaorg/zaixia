// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌‌​‌​​​‌‌‌​​‌​​‌‌​​​​‌​‌‌​​​‌‌​‌‌​‌​‌‌​‌​‌‌‌‌‌​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
//go:build windows

package main

import (
	"fmt"
	"runtime"
	"strings"
	"syscall"

	"golang.org/x/sys/windows/registry"
)

var procGetSystemMetrics = syscall.NewLazyDLL("user32.dll").NewProc("GetSystemMetrics")

// screenSize 主显示器分辨率，只用于统计"用户屏幕大概多大"
func screenSize() string {
	w, _, _ := procGetSystemMetrics.Call(0)
	h, _, _ := procGetSystemMetrics.Call(1)
	if w == 0 || h == 0 {
		return ""
	}
	return fmt.Sprintf("%dx%d", int32(w), int32(h))
}

// osName 例如 "Windows 10 Pro build 19045"，Win7 下是 "Windows 7 Professional build 7601"
func osName() string {
	k, err := registry.OpenKey(registry.LOCAL_MACHINE,
		`SOFTWARE\Microsoft\Windows NT\CurrentVersion`, registry.QUERY_VALUE)
	if err != nil {
		return "Windows " + runtime.GOARCH
	}
	defer k.Close()
	name, _, _ := k.GetStringValue("ProductName")
	build, _, _ := k.GetStringValue("CurrentBuild")
	name = strings.TrimSpace(name)
	build = strings.TrimSpace(build)
	if name == "" {
		return "Windows " + runtime.GOARCH
	}
	return name + " build " + build
}
