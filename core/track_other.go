//go:build !windows

package main

import "runtime"

func screenSize() string { return "" }

func osName() string { return runtime.GOOS + " " + runtime.GOARCH }
