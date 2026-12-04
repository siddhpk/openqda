//go:build darwin && cgo

package main

// #include <stdlib.h>
// #include "macapp_darwin.h"
import "C"

import (
	"path/filepath"
	"sync"
	"unsafe"
)

// The menu-bar icon (macapp_darwin.m). Its Open and Quit, Command-Q and
// reopening OpenQDA from Finder or the Dock arrive in the two exported
// functions below.
var uiHooks struct {
	sync.Mutex
	open, quit  func()
	quitPending bool
}

func setQuitHook(quit func()) {
	uiHooks.Lock()
	uiHooks.quit = quit
	pending := uiHooks.quitPending
	uiHooks.quitPending = false
	uiHooks.Unlock()
	if pending && quit != nil {
		quit()
	}
}

// uiStarting shows the menu-bar icon while OpenQDA starts.
func uiStarting(root, data string, quit func()) {
	setQuitHook(quit)
	icon := C.CString(filepath.Join(root, "openqdaTemplate.png"))
	dir := C.CString(data)
	defer C.free(unsafe.Pointer(icon))
	defer C.free(unsafe.Pointer(dir))
	C.oqApp_statusStart(icon, dir)
}

func startTray(root string, open, exit func(), report func(error)) (func(), error) {
	uiHooks.Lock()
	uiHooks.open = open
	uiHooks.Unlock()
	setQuitHook(exit)
	C.oqApp_statusRunning()
	return func() { C.oqApp_statusStop() }, nil
}

//export goOpenRequested
func goOpenRequested() {
	uiHooks.Lock()
	open := uiHooks.open
	uiHooks.Unlock()
	if open != nil {
		go open() // never block the main thread
	}
}

//export goQuitRequested
func goQuitRequested() {
	uiHooks.Lock()
	quit := uiHooks.quit
	if quit == nil {
		uiHooks.quitPending = true
	}
	uiHooks.Unlock()
	if quit != nil {
		quit() // a non-blocking send (requestExit)
	}
}
