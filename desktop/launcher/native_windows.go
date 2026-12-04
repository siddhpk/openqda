//go:build windows

package main

import (
	"errors"
	"fmt"
	"os"
	"strings"

	"golang.org/x/sys/windows"
	"golang.org/x/sys/windows/registry"
)

// Windows integration through the Windows API itself. Starting helper
// programs (PowerShell for a message box, rundll32 to open a link, reg.exe
// for autostart) looks like malware to antivirus software and SmartScreen,
// so the launcher never does that.

const (
	mbOK            = 0x00000000
	mbIconError     = 0x00000010
	mbSetForeground = 0x00010000
	mbTopMost       = 0x00040000
	swShowNormal    = 1
	runKey          = `Software\Microsoft\Windows\CurrentVersion\Run`
)

// showMessage shows an error dialog (there is no console window).
func showMessage(text string) {
	fmt.Fprintln(os.Stderr, "OpenQDA:", text)
	msg, err := windows.UTF16PtrFromString(strings.ReplaceAll(text, "\x00", ""))
	if err != nil {
		return
	}
	title, _ := windows.UTF16PtrFromString("OpenQDA")
	_, _ = windows.MessageBox(0, msg, title, mbOK|mbIconError|mbSetForeground|mbTopMost)
}

// OpenBrowser opens an http(s) address in the default browser.
func OpenBrowser(url string) error {
	if err := checkWebAddress(url); err != nil {
		return err
	}
	verb, _ := windows.UTF16PtrFromString("open")
	target, err := windows.UTF16PtrFromString(url)
	if err != nil {
		return err
	}
	return windows.ShellExecute(0, verb, target, nil, nil, swShowNormal)
}

// SetAutostart starts OpenQDA in the background (no window) when the user
// signs in, through the per-user Run key.
func SetAutostart(exe string, on bool) error {
	key, _, err := registry.CreateKey(registry.CURRENT_USER, runKey, registry.SET_VALUE)
	if err != nil {
		if on {
			return fmt.Errorf("open the autostart setting: %w", err)
		}
		return nil
	}
	defer key.Close()
	if on {
		return key.SetStringValue("OpenQDA", fmt.Sprintf(`"%s" --background`, exe))
	}
	if err := key.DeleteValue("OpenQDA"); err != nil && !errors.Is(err, registry.ErrNotExist) {
		return err
	}
	return nil
}

// autostartCommand returns the registered autostart command, or "" (tests).
func autostartCommand() string {
	key, err := registry.OpenKey(registry.CURRENT_USER, runKey, registry.QUERY_VALUE)
	if err != nil {
		return ""
	}
	defer key.Close()
	value, _, err := key.GetStringValue("OpenQDA")
	if err != nil {
		return ""
	}
	return value
}
