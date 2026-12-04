package main

import (
	"context"
	"errors"
	"fmt"
	"net/url"
	"os"
	"os/exec"
	"strings"
	"time"
)

// The operating-system specific parts (dialogs, opening the browser,
// autostart) are in native_windows.go and native_other.go.

// checkWebAddress accepts only http(s) addresses, so opening "a link" can
// never start a program or open a local file.
func checkWebAddress(address string) error {
	u, err := url.Parse(address)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" {
		return fmt.Errorf("not a web address: %q", address)
	}
	return nil
}

// autostartPathProblem refuses autostart for a copy macOS runs from a
// temporary place: straight from the disk image (/Volumes) or from a
// randomized "App Translocation" folder. The login item would point to a
// path that is gone at the next sign-in.
func autostartPathProblem(exe string) error {
	if strings.HasPrefix(exe, "/Volumes/") || strings.Contains(exe, "/AppTranslocation/") {
		return errors.New("move OpenQDA to the Applications folder first, then start it from there to turn on starting at sign-in")
	}
	return nil
}

func xmlEscape(s string) string {
	r := strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;", `"`, "&quot;")
	return r.Replace(s)
}

// tailscaleCLI mirrors the search in app/Services/Desktop/Tailscale.php.
func tailscaleCLI() string {
	for _, p := range []string{
		`C:\Program Files\Tailscale\tailscale.exe`,
		"/Applications/Tailscale.app/Contents/MacOS/Tailscale",
		"/opt/homebrew/bin/tailscale",
		"/usr/local/bin/tailscale",
		"/usr/bin/tailscale",
	} {
		if isFile(p) {
			return p
		}
	}
	if p, err := exec.LookPath("tailscale"); err == nil {
		return p
	}
	return ""
}

// StopFunnel turns the internet link off when OpenQDA quits while sharing.
func StopFunnel() {
	if err := stopFunnel(); err != nil {
		fmt.Fprintln(os.Stderr, "OpenQDA:", err)
	}
}

func stopFunnel() error {
	if cli := tailscaleCLI(); cli != "" {
		ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		cmd := exec.CommandContext(ctx, cli, "funnel", "--https=443", "off")
		hideWindow(cmd)
		if err := cmd.Run(); err != nil {
			return fmt.Errorf("stop Tailscale Funnel: %w", err)
		}
		return nil
	}
	return fmt.Errorf("stop Tailscale Funnel: Tailscale executable not found")
}
