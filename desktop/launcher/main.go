// Command OpenQDA is the launcher of the OpenQDA laptop edition.
//
// Double-click: start OpenQDA and open its window (Windows and macOS; a
// notification-area or menu-bar icon stays while it runs), or the default
// browser on Linux. Starting it again opens the existing session.
//
//	OpenQDA --background   start without opening a window (autostart)
//	OpenQDA --stop         shut a running OpenQDA down
//	OpenQDA --data DIR     use another data folder (default: per-user folder)
package main

import (
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"os/signal"
	"path/filepath"
	"syscall"
	"time"
)

var version = "dev"

func main() {
	background := flag.Bool("background", false, "start without opening the browser")
	stop := flag.Bool("stop", false, "shut down a running OpenQDA")
	window := flag.Bool("window", false, "open the desktop window for a running OpenQDA")
	dataDir := flag.String("data", "", "data folder")
	showVersion := flag.Bool("version", false, "print the version")
	flag.Parse()

	if *showVersion {
		fmt.Println("OpenQDA launcher", version)
		return
	}
	if *window {
		if err := runAppWindow(*dataDir); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *stop {
		if err := run(false, true, *dataDir); err != nil {
			showMessage("OpenQDA could not stop.\n\n" + err.Error())
			os.Exit(1)
		}
		return
	}
	// macOS: the menu bar and the window need the main thread, so OpenQDA
	// itself runs next to them (elsewhere runUI simply calls the function)
	if err := runUI(func() error { return run(*background, false, *dataDir) }); err != nil {
		ShowError(err.Error())
		os.Exit(1)
	}
}

func run(background, stop bool, dataDir string) error {
	exe, err := os.Executable()
	if err != nil {
		return err
	}
	if resolved, err := filepath.EvalSymlinks(exe); err == nil {
		exe = resolved
	}
	layout, err := ResolveLayout(exe, dataDir)
	if err != nil {
		return err
	}
	if err := layout.EnsureDataDirs(); err != nil {
		return fmt.Errorf("could not create the data folder %s: %w", layout.Data, err)
	}
	logFile := openLog(layout.DataFile("storage", "logs", "launcher.log"))
	defer logFile.Close()
	logf := func(format string, args ...any) {
		fmt.Fprintf(logFile, time.Now().Format("2006-01-02 15:04:05 ")+format+"\n", args...)
	}
	statePath := layout.DataFile("state.json")

	if stop {
		logf("stop requested from the command line")
		return RequestShutdown(statePath)
	}

	started := time.Now()
	initialShutdown := ReadAppState(statePath).Shutdown
	cfg, created, err := LoadOrCreateConfig(layout.DataFile("config.json"))
	if err != nil {
		return err
	}
	if AlreadyRunning(cfg) {
		logf("already running, opening OpenQDA")
		if !background {
			return showExistingApp(exe, layout, fmt.Sprintf("http://127.0.0.1:%d", cfg.LocalPort))
		}
		return nil
	}
	logf("starting OpenQDA %s (data: %s, first start: %v)", version, layout.Data, created)
	// exit requests (tray, menu bar, macOS Quit) wait here until OpenQDA runs
	trayExit := make(chan struct{}, 1)
	requestExit := func() {
		select {
		case trayExit <- struct{}{}:
		default:
		}
	}
	// the menu-bar icon (macOS) shows that OpenQDA is starting
	uiStarting(layout.Root, layout.Data, requestExit)
	initialShow := ReadAppState(statePath).ShowWindow

	env, warnings := AppEnv(layout, cfg)
	for _, w := range warnings {
		logf("warning: %s", w)
	}
	if err := os.WriteFile(layout.DataFile("php", "openqda.ini"), []byte(PHPIni(layout)), 0o600); err != nil {
		return err
	}
	if db := layout.DataFile("openqda.sqlite"); !isFile(db) {
		if err := os.WriteFile(db, nil, 0o600); err != nil {
			return err
		}
	}
	envList := EnvList(env)

	// creates the tables on first start and applies updates after an upgrade
	if err := Artisan(layout, envList, logFile, "migrate", "--force", "--no-interaction"); err != nil {
		return fmt.Errorf("setting up the database failed.\n\n%v", err)
	}

	state := ReadAppState(statePath)
	autostart := state.Autostart
	if err := SetAutostart(exe, autostart); err != nil {
		logf("warning: autostart: %v", err)
	}

	collab, err := newCollabRuntime(layout, cfg, logf)
	if err != nil {
		return err
	}
	server := &Server{Layout: layout, Config: cfg, Env: envList, Log: logFile}
	if err := server.Start(state.Sharing.Mode == "lan"); err != nil {
		collab.stop()
		return err
	}
	if err := server.WaitHealthy(60 * time.Second); err != nil {
		server.Stop()
		collab.stop()
		return err
	}
	logf("listening on %s", server.LocalURL())
	collab.start()

	trayWarning := func(err error) {
		logf("warning: system tray: %v", err)
		go showMessage("The OpenQDA " + trayName + " is unavailable. " + exitHint + "\n\n" + err.Error())
	}
	openWindow := func() {
		if err := startAppWindow(exe, layout, server.LocalURL(), false, func(err error) {
			logf("warning: could not open the window: %v", err)
			showMessage("OpenQDA could not open its window.\n\n" + err.Error())
		}); err != nil {
			logf("warning: could not open the window: %v", err)
			showMessage("OpenQDA could not open its window.\n\n" + err.Error())
		}
	}
	closeTray, err := startTray(layout.Root, openWindow, requestExit, trayWarning)
	if err != nil {
		trayWarning(err)
	}
	defer closeTray()
	if !background {
		if err := startAppWindow(exe, layout, server.LocalURL(), false, func(err error) {
			logf("could not open the window: %v", err)
			showMessage("OpenQDA could not open its window.\n\n" + err.Error())
			requestExit()
		}); err != nil {
			logf("could not open the window: %v", err)
			showMessage("OpenQDA could not open its window.\n\n" + err.Error())
			requestExit()
		}
	}

	err = supervise(server, layout, exe, statePath, autostart, started, initialShutdown, initialShow, trayExit, openWindow, logf)
	if err := closeAppWindow(layout.Data); err != nil {
		logf("warning: could not close the window: %v", err)
	}
	collab.stop()
	return err
}

func supervise(server *Server, layout Layout, exe, statePath string, autostart bool, started time.Time, initialShutdown, lastShow string,
	trayExit <-chan struct{}, openWindow func(), logf func(string, ...any)) error {
	signals := make(chan os.Signal, 1)
	signal.Notify(signals, os.Interrupt, syscall.SIGTERM)
	defer signal.Stop(signals)
	ticker := time.NewTicker(2 * time.Second)
	defer ticker.Stop()
	var crashes []time.Time

	shutdown := func(state AppState) {
		logf("shutdown requested")
		if state.Sharing.Mode == "internet" {
			if err := stopFunnel(); err != nil {
				logf("warning: %v", err)
			}
		}
		if err := StopSharingInState(statePath, "shutdown"); err != nil {
			logf("warning: could not update sharing state: %v", err)
		}
		server.Stop()
	}

	for {
		select {
		case sig := <-signals:
			// computer shutting down or Ctrl+C: leave the sharing settings as they are
			logf("received %v, stopping", sig)
			server.Stop()
			return nil

		case <-trayExit:
			shutdown(ReadAppState(statePath))
			return nil

		case err := <-server.Exited():
			logf("web server exited unexpectedly: %v", err)
			crashes = append(crashes, time.Now())
			if len(crashes) > 3 && time.Since(crashes[len(crashes)-4]) < 10*time.Minute {
				return fmt.Errorf("the web server keeps stopping; see %s", layout.DataFile("storage", "logs"))
			}
			if err := server.Start(server.LAN()); err != nil {
				return err
			}

		case <-ticker.C:
			state := ReadAppState(statePath)
			if state.isNewShutdownRequest(started, initialShutdown) {
				shutdown(state)
				return nil
			}
			// OpenQDA started a second time (macOS): open the window here
			if state.ShowWindow != "" && state.ShowWindow != lastShow {
				lastShow = state.ShowWindow
				go openWindow()
			}
			if wantLAN := state.Sharing.Mode == "lan"; wantLAN != server.LAN() {
				logf("sharing on this network: %v, restarting the web server", wantLAN)
				server.Stop()
				if err := server.Start(wantLAN); err != nil {
					return err
				}
				if err := server.WaitHealthy(30 * time.Second); err != nil {
					logf("warning: %v", err)
				}
			}
			if state.Autostart != autostart {
				autostart = state.Autostart
				if err := SetAutostart(exe, autostart); err != nil {
					logf("warning: autostart: %v", err)
				}
			}
		}
	}
}

// RequestShutdown asks a running launcher to stop (it checks every 2 s).
func RequestShutdown(path string) error {
	return stampState(path, "shutdown")
}

// RequestShowWindow asks a running launcher to open its window (it checks
// every 2 s). Used by a second start on macOS, where the window lives in the
// first process.
func RequestShowWindow(path string) error {
	return stampState(path, "show_window")
}

// stampState sets key in state.json to the current time, keeping the rest.
func stampState(path, key string) error {
	data := map[string]any{}
	raw, err := os.ReadFile(path)
	if err != nil && !os.IsNotExist(err) {
		return fmt.Errorf("read shutdown state: %w", err)
	}
	if err == nil {
		if err := json.Unmarshal(raw, &data); err != nil {
			return fmt.Errorf("read shutdown state: %w", err)
		}
		if data == nil {
			return fmt.Errorf("read shutdown state: expected a JSON object")
		}
	}
	data[key] = time.Now().UTC().Format(time.RFC3339Nano)
	out, err := json.MarshalIndent(data, "", "    ")
	if err != nil {
		return err
	}
	return writeFileAtomic(path, out, 0o600)
}

// ShowError tells the user what went wrong; there is no console window.
func ShowError(msg string) {
	showMessage("OpenQDA could not start.\n\n" + msg)
}
