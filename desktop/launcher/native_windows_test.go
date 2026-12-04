//go:build windows

package main

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// Autostart writes the Run key through the registry API (no reg.exe).
func TestAutostartUsesTheRunKey(t *testing.T) {
	if os.Getenv("OPENQDA_TEST_REGISTRY") == "" {
		t.Skip("changes HKCU\\...\\Run; set OPENQDA_TEST_REGISTRY=1 to run")
	}
	if autostartCommand() != "" {
		t.Skip("an OpenQDA autostart entry exists on this computer; not touching it")
	}
	t.Cleanup(func() { _ = SetAutostart("", false) })
	exe := filepath.Join(t.TempDir(), "OpenQDA.exe")
	if err := SetAutostart(exe, true); err != nil {
		t.Fatal(err)
	}
	if got := autostartCommand(); !strings.Contains(got, exe) || !strings.HasSuffix(got, "--background") {
		t.Fatalf("unexpected autostart command %q", got)
	}
	if err := SetAutostart(exe, false); err != nil {
		t.Fatal(err)
	}
	if got := autostartCommand(); got != "" {
		t.Fatalf("autostart entry left behind: %q", got)
	}
	// removing a missing entry is not an error
	if err := SetAutostart(exe, false); err != nil {
		t.Fatal(err)
	}
}
