//go:build windows

package main

import (
	"path/filepath"

	"golang.org/x/sys/windows"
)

// diskFree 返回给定路径所在卷的剩余可用字节数。
func diskFree(path string) int64 {
	if path == "" {
		return 0
	}
	abs, err := filepath.Abs(path)
	if err != nil {
		return 0
	}
	vol := filepath.VolumeName(abs)
	if vol == "" {
		return 0
	}
	p, err := windows.UTF16PtrFromString(vol + `\`)
	if err != nil {
		return 0
	}
	var freeAvailable, total, totalFree uint64
	if err := windows.GetDiskFreeSpaceEx(p, &freeAvailable, &total, &totalFree); err != nil {
		return 0
	}
	return int64(freeAvailable)
}
