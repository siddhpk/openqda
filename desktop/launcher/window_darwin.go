//go:build darwin && cgo

package main

// #include <stdlib.h>
// #include "macapp_darwin.h"
import "C"

import (
	"errors"
	"unsafe"
)

// The OpenQDA window on macOS lives in the launcher process itself (the
// menu bar needs it anyway). Closing it leaves OpenQDA in the menu bar.

const (
	trayName = "menu-bar icon"
	exitHint = "Use Shut down OpenQDA on the Sharing page to exit."
)

func startAppWindow(_ string, _ Layout, url string, _ bool, _ func(error)) error {
	if err := checkWebAddress(url); err != nil {
		return err
	}
	c := C.CString(url)
	defer C.free(unsafe.Pointer(c))
	C.oqApp_showWindow(c)
	return nil
}

// showExistingApp asks the OpenQDA that already runs to open its window (a
// start from Finder reaches it directly; this covers starts from elsewhere).
func showExistingApp(_ string, layout Layout, _ string) error {
	return RequestShowWindow(layout.DataFile("state.json"))
}

func runAppWindow(_ string) error {
	return errors.New("the --window option is not used on macOS")
}

func closeAppWindow(_ string) error {
	C.oqApp_closeWindow()
	return nil
}
