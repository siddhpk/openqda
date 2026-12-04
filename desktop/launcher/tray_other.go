//go:build !windows && !(darwin && cgo)

package main

func startTray(_ string, _, _ func(), _ func(error)) (func(), error) {
	return func() {}, nil
}

// uiStarting shows that OpenQDA is starting (macOS menu bar only).
func uiStarting(_, _ string, _ func()) {}
