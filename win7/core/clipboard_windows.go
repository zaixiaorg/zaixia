// SPDX-FileCopyrightText: 2026 Holin (ZaiXia) <https://www.zaixia.org>
// SPDX-License-Identifier: GPL-3.0-or-later
// 本文件由作者 Holin 原创编写。
// ​‌​​‌​​​​‌​​‌‌‌‌​‌​​‌‌​​​‌​​‌​​‌​‌​​‌‌‌​​‌‌‌‌‌​​​‌​‌‌​‌​​‌​​​​​‌​‌​​‌​​‌​‌​‌‌​​​​‌​​‌​​‌​‌​​​​​‌​‌‌‌‌‌​​​​‌‌​​‌​​​‌‌​​​​​​‌‌​​‌​​​‌‌​‌‌​​‌‌‌‌‌​​​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​​‌‌​‌‌‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌‌‌​‌‌‌​​‌​​‌‌​​‌​‌​​‌​‌‌‌‌​‌‌​​​‌‌​‌‌​‌‌​​​‌‌​‌​​‌​‌‌‌​​​​​‌‌​​​‌​​‌‌​‌‌‌‌​‌‌​​​​‌​‌‌‌​​‌​​‌‌​​‌​​​‌​‌‌‌‌‌​‌‌‌​‌‌‌​‌‌​‌​​‌​‌‌​‌‌‌​​‌‌​​‌​​​‌‌​‌‌‌‌​‌‌‌​‌‌‌​‌‌‌​​‌‌​​‌​‌‌‌​​‌‌​​‌‌‌​‌‌​‌‌‌‌‍
// 在下 Zaixia —— 剪贴板读取（Windows）
//
// 自动嗅探需要知道用户刚复制了什么。浏览器侧的 clipboard API 在
// WebView2 里受权限限制，且窗口不聚焦时读不到，所以直接走系统剪贴板。
//
// 作者：Holin
package main

import (
	"sync"
	"syscall"
	"unsafe"

	"golang.org/x/sys/windows"
)

const cfUnicodeText = 13

var (
	user32                   = syscall.NewLazyDLL("user32.dll")
	kernel32                 = syscall.NewLazyDLL("kernel32.dll")
	procOpenClipboard        = user32.NewProc("OpenClipboard")
	procCloseClipboard       = user32.NewProc("CloseClipboard")
	procGetClipboardData     = user32.NewProc("GetClipboardData")
	procIsClipboardAvailable = user32.NewProc("IsClipboardFormatAvailable")
	procGlobalLock           = kernel32.NewProc("GlobalLock")
	procGlobalUnlock         = kernel32.NewProc("GlobalUnlock")
)

var clipboardMu sync.Mutex

// clipboardText 读取系统剪贴板里的纯文本，失败返回空串。
// 剪贴板是全局独占资源，其它程序占用时 OpenClipboard 会失败，
// 这种情况直接返回空，下次轮询再试。
func clipboardText() string {
	clipboardMu.Lock()
	defer clipboardMu.Unlock()

	if ok, _, _ := procIsClipboardAvailable.Call(cfUnicodeText); ok == 0 {
		return ""
	}
	if r, _, _ := procOpenClipboard.Call(0); r == 0 {
		return ""
	}
	defer procCloseClipboard.Call()

	h, _, _ := procGetClipboardData.Call(cfUnicodeText)
	if h == 0 {
		return ""
	}
	p, _, _ := procGlobalLock.Call(h)
	if p == 0 {
		return ""
	}
	defer procGlobalUnlock.Call(h)

	// 剪贴板长度上限 1MB，足够放下任何链接
	const limit = 1 << 20
	buf := (*[limit]uint16)(unsafe.Pointer(p))
	n := 0
	for n < limit && buf[n] != 0 {
		n++
	}
	return windows.UTF16ToString(buf[:n])
}
