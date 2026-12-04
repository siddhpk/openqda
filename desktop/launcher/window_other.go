//go:build !windows && !(darwin && cgo)

package main

import "errors"

// Without a native window (Linux, or a macOS build without cgo) OpenQDA
// opens in the default browser.

const (
	trayName = "status icon"
	exitHint = "Use Shut down OpenQDA on the Sharing page, or run OpenQDA --stop, to exit."
)

func startAppWindow(_ string, _ Layout, url string, _ bool, _ func(error)) error {
	return OpenBrowser(url)
}

// showExistingApp opens the session of an OpenQDA that already runs.
func showExistingApp(_ string, _ Layout, url string) error {
	return OpenBrowser(url)
}

func runAppWindow(_ string) error {
	return errors.New("the desktop window is not available in this build")
}

func closeAppWindow(_ string) error {
	return nil
}
