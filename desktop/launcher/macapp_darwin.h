// The macOS user interface of the OpenQDA launcher (macapp_darwin.m):
// a menu-bar icon and a native window with OpenQDA in a WKWebView.
//
// oqApp_init and oqApp_run belong to the main thread (the Go main goroutine,
// locked to it in mainthread_darwin.go). Every other function may be called
// from any goroutine: it copies its arguments and continues on the main
// queue.

#ifndef OPENQDA_MACAPP_DARWIN_H
#define OPENQDA_MACAPP_DARWIN_H

// NSApplication with the app, edit and window menus (main thread).
void oqApp_init(void);
// Runs the application until oqApp_finish (main thread).
void oqApp_run(void);
// OpenQDA has stopped: end the run loop, or let macOS finish quitting.
void oqApp_finish(void);

// The menu-bar icon, with "Starting OpenQDA…" until oqApp_statusRunning.
void oqApp_statusStart(const char *iconPath, const char *dataDir);
void oqApp_statusRunning(void);
void oqApp_statusStop(void);

// Shows the OpenQDA window (creating it on first use) at url.
void oqApp_showWindow(const char *url);
// Closes the OpenQDA window and its popup windows.
void oqApp_closeWindow(void);

#endif
