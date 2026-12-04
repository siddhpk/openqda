//go:build !windows

package main

import (
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"strings"
)

// showMessage shows an error dialog (there is no console window).
func showMessage(text string) {
	fmt.Fprintln(os.Stderr, "OpenQDA:", text)
	var cmd *exec.Cmd
	switch runtime.GOOS {
	case "darwin":
		// the text travels in the environment, never inside the script
		cmd = exec.Command("/usr/bin/osascript", "-e", `display alert "OpenQDA" message (system attribute "OPENQDA_MESSAGE") as critical`)
	default:
		zenity, err := exec.LookPath("zenity")
		if err != nil {
			return
		}
		cmd = exec.Command(zenity, "--error", "--title=OpenQDA", "--no-markup", "--text="+text)
	}
	cmd.Env = append(os.Environ(), "OPENQDA_MESSAGE="+text)
	cmd.Stdout = io.Discard
	_ = cmd.Run()
}

// OpenBrowser opens an http(s) address in the default browser.
func OpenBrowser(url string) error {
	if err := checkWebAddress(url); err != nil {
		return err
	}
	var cmd *exec.Cmd
	if runtime.GOOS == "darwin" {
		cmd = exec.Command("/usr/bin/open", url)
	} else {
		cmd = exec.Command("xdg-open", url)
	}
	return cmd.Start()
}

// SetAutostart starts OpenQDA (in the background, no window or browser)
// when the user signs in. macOS: LaunchAgent; Linux: XDG autostart.
func SetAutostart(exe string, on bool) error {
	if runtime.GOOS == "darwin" {
		home, _ := os.UserHomeDir()
		plist := filepath.Join(home, "Library", "LaunchAgents", "org.openqda.desktop.plist")
		if !on {
			os.Remove(plist)
			return nil
		}
		if err := autostartPathProblem(exe); err != nil {
			return err
		}
		if err := os.MkdirAll(filepath.Dir(plist), 0o755); err != nil {
			return err
		}
		content := `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
	<key>Label</key><string>org.openqda.desktop</string>
	<key>ProgramArguments</key>
	<array><string>` + xmlEscape(exe) + `</string><string>--background</string></array>
	<key>RunAtLoad</key><true/>
	<key>ProcessType</key><string>Interactive</string>
</dict>
</plist>
`
		return os.WriteFile(plist, []byte(content), 0o644)
	}
	cfgHome := os.Getenv("XDG_CONFIG_HOME")
	if cfgHome == "" {
		home, _ := os.UserHomeDir()
		cfgHome = filepath.Join(home, ".config")
	}
	file := filepath.Join(cfgHome, "autostart", "openqda.desktop")
	if !on {
		os.Remove(file)
		return nil
	}
	if err := os.MkdirAll(filepath.Dir(file), 0o755); err != nil {
		return err
	}
	exec := strings.ReplaceAll(exe, `"`, `\"`)
	return os.WriteFile(file, []byte("[Desktop Entry]\nType=Application\nName=OpenQDA\nExec=\""+exec+"\" --background\nX-GNOME-Autostart-enabled=true\n"), 0o644)
}
