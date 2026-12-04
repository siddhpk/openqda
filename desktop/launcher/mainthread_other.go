//go:build !(darwin && cgo)

package main

// runUI runs OpenQDA. Only macOS needs the main thread for its user
// interface (mainthread_darwin.go); elsewhere this is a plain call.
func runUI(work func() error) error {
	return work()
}
