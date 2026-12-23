//go:build !windows

package main

// 安卓的剪贴板要通过 Java 层读，内核进程直接读不到。
// 返回空串即可：前端「从剪贴板」读到空会正常提示，不会崩。
func clipboardText() string { return "" }
