//go:build darwin && cgo

package main

/*
#cgo CFLAGS: -fobjc-arc -mmacosx-version-min=12.0
#cgo LDFLAGS: -framework Cocoa -framework WebKit -mmacosx-version-min=12.0
#include "macapp_darwin.h"
*/
import "C"

import "runtime"

// AppKit runs on the main thread only. The main goroutine stays on it (Go
// starts main there), runs the application, and OpenQDA itself runs in
// another goroutine.
func init() {
	runtime.LockOSThread()
}

// runUI runs work next to the macOS user interface and returns its result
// once it is done and the interface has closed.
func runUI(work func() error) error {
	C.oqApp_init()
	done := make(chan error, 1)
	go func() {
		done <- work()
		C.oqApp_finish()
	}()
	C.oqApp_run()
	return <-done
}
