//go:build darwin && cgo

// The macOS user interface of the OpenQDA launcher: an icon in the menu bar
// (Open, Show Data Folder, Quit) and a native window that shows OpenQDA in a
// WKWebView, like the WebView2 window on Windows. Closing the window leaves
// OpenQDA running in the menu bar; Quit (menu bar or Command-Q) stops it.
//
// WKWebView does less on its own than a browser, so this file provides what
// OpenQDA's pages use: windows opened by the page (the Tailscale sign-in),
// alert/confirm/prompt, choosing files to upload, downloads, and the Edit
// menu for copy and paste. Pages from elsewhere open in the default browser.

#import <Cocoa/Cocoa.h>
#import <WebKit/WebKit.h>

#include "macapp_darwin.h"

// implemented in Go (tray_darwin.go); they only hand the request on
extern void goOpenRequested(void);
extern void goQuitRequested(void);

@interface OQAppDelegate : NSObject <NSApplicationDelegate, NSWindowDelegate, WKUIDelegate, WKNavigationDelegate, WKDownloadDelegate>
@property(nonatomic, strong) NSStatusItem *statusItem;
@property(nonatomic, strong) NSMenuItem *statusLine;
@property(nonatomic, strong) NSMenuItem *openItem;
@property(nonatomic, copy) NSString *dataDir;
@property(nonatomic, strong) NSWindow *window;
@property(nonatomic, strong) WKWebView *webView;
@property(nonatomic, copy) NSString *localURL;
@property(nonatomic, strong) NSMutableArray<NSWindow *> *popups;
@property(nonatomic) BOOL running;
@property(nonatomic) BOOL finished;
@property(nonatomic) BOOL terminatePending;
@end

static OQAppDelegate *oqDelegate;

static NSString *oqString(const char *s) {
    NSString *value = s ? [NSString stringWithUTF8String:s] : nil;
    return value ?: @"";
}

// OpenQDA itself: the local listener on this computer.
static BOOL oqIsLocal(NSURL *url) {
    NSString *scheme = url.scheme.lowercaseString;
    if ([scheme isEqualToString:@"about"] || [scheme isEqualToString:@"blob"] || [scheme isEqualToString:@"data"]) {
        return YES;
    }
    NSString *host = url.host.lowercaseString;
    return ([scheme isEqualToString:@"http"] || [scheme isEqualToString:@"ws"])
        && ([host isEqualToString:@"127.0.0.1"] || [host isEqualToString:@"localhost"]);
}

static void oqOpenOutside(NSURL *url) {
    NSString *scheme = url.scheme.lowercaseString;
    if ([scheme isEqualToString:@"http"] || [scheme isEqualToString:@"https"] || [scheme isEqualToString:@"mailto"]) {
        [[NSWorkspace sharedWorkspace] openURL:url];
    }
}

@implementation OQAppDelegate

- (instancetype)init {
    if ((self = [super init])) {
        _popups = [NSMutableArray array];
    }
    return self;
}

// ---- application ------------------------------------------------------------

// Finder or the Dock opened OpenQDA again while it runs.
- (BOOL)applicationShouldHandleReopen:(NSApplication *)sender hasVisibleWindows:(BOOL)flag {
    if (self.running) {
        goOpenRequested();
    }
    return YES;
}

// Quit from the menu, Command-Q, or signing out: OpenQDA stops its server
// and collaboration first, then oqApp_finish lets macOS go on.
- (NSApplicationTerminateReply)applicationShouldTerminate:(NSApplication *)sender {
    if (self.finished) {
        return NSTerminateNow;
    }
    self.terminatePending = YES;
    if (self.statusLine) {
        self.statusLine.title = @"Stopping OpenQDA…";
    }
    goQuitRequested();
    return NSTerminateLater;
}

- (BOOL)applicationShouldTerminateAfterLastWindowClosed:(NSApplication *)sender {
    return NO;
}

- (void)openWindowItem:(id)sender {
    goOpenRequested();
}

- (void)showDataFolder:(id)sender {
    if (self.dataDir.length) {
        [[NSWorkspace sharedWorkspace] openURL:[NSURL fileURLWithPath:self.dataDir isDirectory:YES]];
    }
}

- (void)reloadPage:(id)sender {
    NSWindow *key = NSApp.keyWindow;
    WKWebView *view = [key.contentView isKindOfClass:WKWebView.class] ? (WKWebView *)key.contentView : self.webView;
    [view reload];
}

// ---- menus ------------------------------------------------------------------

static NSMenuItem *oqItem(NSString *title, SEL action, NSString *key) {
    return [[NSMenuItem alloc] initWithTitle:title action:action keyEquivalent:key];
}

- (void)buildMainMenu {
    NSMenu *bar = [NSMenu new];

    NSMenuItem *appItem = [NSMenuItem new];
    NSMenu *app = [[NSMenu alloc] initWithTitle:@"OpenQDA"];
    [app addItem:oqItem(@"About OpenQDA", @selector(orderFrontStandardAboutPanel:), @"")];
    [app addItem:[NSMenuItem separatorItem]];
    [app addItem:oqItem(@"Hide OpenQDA", @selector(hide:), @"h")];
    NSMenuItem *others = oqItem(@"Hide Others", @selector(hideOtherApplications:), @"h");
    others.keyEquivalentModifierMask = NSEventModifierFlagCommand | NSEventModifierFlagOption;
    [app addItem:others];
    [app addItem:oqItem(@"Show All", @selector(unhideAllApplications:), @"")];
    [app addItem:[NSMenuItem separatorItem]];
    [app addItem:oqItem(@"Quit OpenQDA", @selector(terminate:), @"q")];
    appItem.submenu = app;
    [bar addItem:appItem];

    // without an Edit menu, Command-C/V/X/A/Z do nothing in a web view
    NSMenuItem *editItem = [NSMenuItem new];
    NSMenu *edit = [[NSMenu alloc] initWithTitle:@"Edit"];
    [edit addItem:oqItem(@"Undo", @selector(undo:), @"z")];
    NSMenuItem *redo = oqItem(@"Redo", @selector(redo:), @"z");
    redo.keyEquivalentModifierMask = NSEventModifierFlagCommand | NSEventModifierFlagShift;
    [edit addItem:redo];
    [edit addItem:[NSMenuItem separatorItem]];
    [edit addItem:oqItem(@"Cut", @selector(cut:), @"x")];
    [edit addItem:oqItem(@"Copy", @selector(copy:), @"c")];
    [edit addItem:oqItem(@"Paste", @selector(paste:), @"v")];
    [edit addItem:oqItem(@"Select All", @selector(selectAll:), @"a")];
    editItem.submenu = edit;
    [bar addItem:editItem];

    NSMenuItem *viewItem = [NSMenuItem new];
    NSMenu *view = [[NSMenu alloc] initWithTitle:@"View"];
    NSMenuItem *reload = oqItem(@"Reload", @selector(reloadPage:), @"r");
    reload.target = self;
    [view addItem:reload];
    viewItem.submenu = view;
    [bar addItem:viewItem];

    NSMenuItem *windowItem = [NSMenuItem new];
    NSMenu *win = [[NSMenu alloc] initWithTitle:@"Window"];
    [win addItem:oqItem(@"Minimize", @selector(performMiniaturize:), @"m")];
    [win addItem:oqItem(@"Close", @selector(performClose:), @"w")];
    windowItem.submenu = win;
    [bar addItem:windowItem];
    NSApp.windowsMenu = win;

    NSApp.mainMenu = bar;
}

- (void)startStatus:(NSString *)iconPath dataDir:(NSString *)dataDir {
    self.dataDir = dataDir;
    if (self.statusItem) {
        return;
    }
    NSStatusItem *item = [[NSStatusBar systemStatusBar] statusItemWithLength:NSVariableStatusItemLength];
    NSImage *icon = [[NSFileManager defaultManager] fileExistsAtPath:iconPath] ? [[NSImage alloc] initWithContentsOfFile:iconPath] : nil;
    if (!icon) {
        icon = [NSImage imageWithSystemSymbolName:@"text.quote" accessibilityDescription:@"OpenQDA"];
    }
    icon.size = NSMakeSize(18, 18);
    icon.template = YES; // follows light and dark menu bars
    item.button.image = icon;
    item.button.toolTip = @"OpenQDA";

    NSMenu *menu = [NSMenu new];
    menu.autoenablesItems = NO;
    self.statusLine = oqItem(@"Starting OpenQDA…", NULL, @"");
    self.statusLine.enabled = NO;
    [menu addItem:self.statusLine];
    [menu addItem:[NSMenuItem separatorItem]];
    self.openItem = oqItem(@"Open OpenQDA", @selector(openWindowItem:), @"");
    self.openItem.target = self;
    self.openItem.enabled = NO;
    [menu addItem:self.openItem];
    NSMenuItem *folder = oqItem(@"Show Data Folder", @selector(showDataFolder:), @"");
    folder.target = self;
    [menu addItem:folder];
    [menu addItem:[NSMenuItem separatorItem]];
    [menu addItem:oqItem(@"Quit OpenQDA", @selector(terminate:), @"")];
    item.menu = menu;
    self.statusItem = item;
}

- (void)statusRunning {
    self.running = YES;
    self.statusLine.title = @"OpenQDA is running";
    self.openItem.enabled = YES;
}

- (void)stopStatus {
    if (self.statusItem) {
        [[NSStatusBar systemStatusBar] removeStatusItem:self.statusItem];
        self.statusItem = nil;
    }
}

// ---- the OpenQDA window -----------------------------------------------------

- (void)showWindowAt:(NSString *)url {
    self.localURL = url;
    if (!self.window) {
        NSRect frame = NSMakeRect(0, 0, 1200, 800);
        NSWindow *window = [[NSWindow alloc] initWithContentRect:frame
                                                       styleMask:NSWindowStyleMaskTitled | NSWindowStyleMaskClosable
                                                                 | NSWindowStyleMaskMiniaturizable | NSWindowStyleMaskResizable
                                                         backing:NSBackingStoreBuffered
                                                           defer:NO];
        window.title = @"OpenQDA";
        window.releasedWhenClosed = NO;
        window.delegate = self;
        window.minSize = NSMakeSize(640, 480);
        [window center];
        [window setFrameAutosaveName:@"OpenQDAMainWindow"];

        WKWebViewConfiguration *config = [WKWebViewConfiguration new];
        config.websiteDataStore = [WKWebsiteDataStore defaultDataStore]; // sign-ins persist
        WKWebView *view = [[WKWebView alloc] initWithFrame:frame configuration:config];
        view.UIDelegate = self;
        view.navigationDelegate = self;
        view.allowsBackForwardNavigationGestures = YES;
        window.contentView = view;
        self.window = window;
        self.webView = view;
        [view loadRequest:[NSURLRequest requestWithURL:[NSURL URLWithString:url]]];
    } else if (!self.webView.URL || !oqIsLocal(self.webView.URL)) {
        [self.webView loadRequest:[NSURLRequest requestWithURL:[NSURL URLWithString:url]]];
    }
    // a Dock icon and the app menu while the window is open
    [NSApp setActivationPolicy:NSApplicationActivationPolicyRegular];
    [self.window makeKeyAndOrderFront:nil];
    [NSApp activateIgnoringOtherApps:YES];
}

- (void)closeAllWindows {
    for (NSWindow *popup in [self.popups copy]) {
        [popup close];
    }
    [self.window close];
}

- (void)windowWillClose:(NSNotification *)note {
    NSWindow *closing = note.object;
    if ([self.popups containsObject:closing]) {
        // releasing the web view closes the page, so the opener sees window.closed
        closing.contentView = nil;
        [self.popups removeObject:closing];
        return;
    }
    if (closing == self.window) {
        for (NSWindow *popup in [self.popups copy]) {
            [popup close];
        }
        // back to the menu bar only; OpenQDA keeps running
        [NSApp setActivationPolicy:NSApplicationActivationPolicyAccessory];
    }
}

// ---- WKUIDelegate: what browsers do for a page ----------------------------------

// window.open() from the page, for example the Tailscale sign-in window
- (WKWebView *)webView:(WKWebView *)webView
    createWebViewWithConfiguration:(WKWebViewConfiguration *)configuration
               forNavigationAction:(WKNavigationAction *)action
                    windowFeatures:(WKWindowFeatures *)features {
    // a clicked link with target="_blank" that leaves OpenQDA: the default browser
    if (action.navigationType == WKNavigationTypeLinkActivated && !oqIsLocal(action.request.URL)) {
        oqOpenOutside(action.request.URL);
        return nil;
    }
    CGFloat width = features.width ? features.width.doubleValue : 560;
    CGFloat height = features.height ? features.height.doubleValue : 760;
    NSRect frame = NSMakeRect(0, 0, width, height);
    NSWindow *popup = [[NSWindow alloc] initWithContentRect:frame
                                                  styleMask:NSWindowStyleMaskTitled | NSWindowStyleMaskClosable
                                                            | NSWindowStyleMaskMiniaturizable | NSWindowStyleMaskResizable
                                                    backing:NSBackingStoreBuffered
                                                      defer:NO];
    popup.releasedWhenClosed = NO;
    popup.delegate = self;
    WKWebView *view = [[WKWebView alloc] initWithFrame:frame configuration:configuration];
    view.UIDelegate = self;
    view.navigationDelegate = self;
    popup.contentView = view;
    [self.popups addObject:popup];
    if (self.window) {
        NSRect parent = self.window.frame;
        [popup setFrameTopLeftPoint:NSMakePoint(NSMinX(parent) + 80, NSMaxY(parent) - 60)];
    } else {
        [popup center];
    }
    [popup makeKeyAndOrderFront:nil];
    return view;
}

// window.close() from the page
- (void)webViewDidClose:(WKWebView *)webView {
    if (webView.window && webView.window != self.window) {
        [webView.window close];
    }
}

static NSWindow *oqSheetWindow(WKWebView *webView) {
    return webView.window ?: NSApp.keyWindow;
}

static void oqRunAlert(NSAlert *alert, WKWebView *webView, void (^done)(NSModalResponse)) {
    NSWindow *window = oqSheetWindow(webView);
    if (window) {
        [alert beginSheetModalForWindow:window completionHandler:done];
    } else {
        done([alert runModal]);
    }
}

- (void)webView:(WKWebView *)webView
    runJavaScriptAlertPanelWithMessage:(NSString *)message
                      initiatedByFrame:(WKFrameInfo *)frame
                     completionHandler:(void (^)(void))completionHandler {
    NSAlert *alert = [NSAlert new];
    alert.messageText = message;
    [alert addButtonWithTitle:@"OK"];
    oqRunAlert(alert, webView, ^(NSModalResponse r) {
      completionHandler();
    });
}

- (void)webView:(WKWebView *)webView
    runJavaScriptConfirmPanelWithMessage:(NSString *)message
                        initiatedByFrame:(WKFrameInfo *)frame
                       completionHandler:(void (^)(BOOL))completionHandler {
    NSAlert *alert = [NSAlert new];
    alert.messageText = message;
    [alert addButtonWithTitle:@"OK"];
    [alert addButtonWithTitle:@"Cancel"];
    oqRunAlert(alert, webView, ^(NSModalResponse r) {
      completionHandler(r == NSAlertFirstButtonReturn);
    });
}

- (void)webView:(WKWebView *)webView
    runJavaScriptTextInputPanelWithPrompt:(NSString *)prompt
                              defaultText:(NSString *)defaultText
                         initiatedByFrame:(WKFrameInfo *)frame
                        completionHandler:(void (^)(NSString *))completionHandler {
    NSAlert *alert = [NSAlert new];
    alert.messageText = prompt;
    [alert addButtonWithTitle:@"OK"];
    [alert addButtonWithTitle:@"Cancel"];
    NSTextField *field = [[NSTextField alloc] initWithFrame:NSMakeRect(0, 0, 300, 24)];
    field.stringValue = defaultText ?: @"";
    alert.accessoryView = field;
    oqRunAlert(alert, webView, ^(NSModalResponse r) {
      completionHandler(r == NSAlertFirstButtonReturn ? field.stringValue : nil);
    });
}

// <input type="file">: uploading documents
- (void)webView:(WKWebView *)webView
    runOpenPanelWithParameters:(WKOpenPanelParameters *)parameters
              initiatedByFrame:(WKFrameInfo *)frame
             completionHandler:(void (^)(NSArray<NSURL *> *))completionHandler {
    NSOpenPanel *panel = [NSOpenPanel openPanel];
    panel.canChooseFiles = YES;
    panel.canChooseDirectories = parameters.allowsDirectories;
    panel.allowsMultipleSelection = parameters.allowsMultipleSelection;
    void (^done)(NSModalResponse) = ^(NSModalResponse r) {
      completionHandler(r == NSModalResponseOK ? panel.URLs : nil);
    };
    NSWindow *window = oqSheetWindow(webView);
    if (window) {
        [panel beginSheetModalForWindow:window completionHandler:done];
    } else {
        done([panel runModal]);
    }
}

// ---- WKNavigationDelegate: where pages may go, and downloads ------------------

- (void)webView:(WKWebView *)webView
    decidePolicyForNavigationAction:(WKNavigationAction *)action
                    decisionHandler:(void (^)(WKNavigationActionPolicy))decisionHandler {
    if (action.shouldPerformDownload) { // <a download>, also blob: and data: exports
        decisionHandler(WKNavigationActionPolicyDownload);
        return;
    }
    // the OpenQDA window shows OpenQDA; other pages open in the default browser
    if (webView == self.webView && action.targetFrame.isMainFrame && !oqIsLocal(action.request.URL)) {
        oqOpenOutside(action.request.URL);
        decisionHandler(WKNavigationActionPolicyCancel);
        return;
    }
    decisionHandler(WKNavigationActionPolicyAllow);
}

- (void)webView:(WKWebView *)webView
    decidePolicyForNavigationResponse:(WKNavigationResponse *)response
                      decisionHandler:(void (^)(WKNavigationResponsePolicy))decisionHandler {
    NSString *disposition = nil;
    if ([response.response isKindOfClass:NSHTTPURLResponse.class]) {
        disposition = [(NSHTTPURLResponse *)response.response valueForHTTPHeaderField:@"Content-Disposition"];
    }
    if (!response.canShowMIMEType || [disposition.lowercaseString hasPrefix:@"attachment"]) {
        decisionHandler(WKNavigationResponsePolicyDownload);
        return;
    }
    decisionHandler(WKNavigationResponsePolicyAllow);
}

- (void)webView:(WKWebView *)webView navigationAction:(WKNavigationAction *)action didBecomeDownload:(WKDownload *)download {
    download.delegate = self;
}

- (void)webView:(WKWebView *)webView navigationResponse:(WKNavigationResponse *)response didBecomeDownload:(WKDownload *)download {
    download.delegate = self;
}

// ---- WKDownloadDelegate -----------------------------------------------------------

- (void)download:(WKDownload *)download
    decideDestinationUsingResponse:(NSURLResponse *)response
                 suggestedFilename:(NSString *)suggestedFilename
                 completionHandler:(void (^)(NSURL *))completionHandler {
    NSSavePanel *panel = [NSSavePanel savePanel];
    panel.nameFieldStringValue = suggestedFilename.length ? suggestedFilename : @"download";
    panel.directoryURL = [[NSFileManager defaultManager] URLsForDirectory:NSDownloadsDirectory inDomains:NSUserDomainMask].firstObject;
    void (^done)(NSModalResponse) = ^(NSModalResponse r) {
      if (r != NSModalResponseOK || !panel.URL) {
          completionHandler(nil); // cancels the download
          return;
      }
      // the save panel already asked about replacing; WKDownload refuses existing files
      [[NSFileManager defaultManager] removeItemAtURL:panel.URL error:nil];
      completionHandler(panel.URL);
    };
    NSWindow *window = self.window.isVisible ? self.window : NSApp.keyWindow;
    if (window) {
        [panel beginSheetModalForWindow:window completionHandler:done];
    } else {
        done([panel runModal]);
    }
}

- (void)download:(WKDownload *)download didFailWithError:(NSError *)error resumeData:(NSData *)resumeData {
    NSAlert *alert = [NSAlert new];
    alert.messageText = @"The download failed.";
    alert.informativeText = error.localizedDescription ?: @"";
    [alert runModal];
}

- (void)downloadDidFinish:(WKDownload *)download {
}

@end

// ---- C interface for Go -------------------------------------------------------------

void oqApp_init(void) {
    [NSApplication sharedApplication];
    oqDelegate = [OQAppDelegate new];
    NSApp.delegate = oqDelegate;
    // a menu-bar app until the window opens (also when run outside the bundle)
    [NSApp setActivationPolicy:NSApplicationActivationPolicyAccessory];
    [oqDelegate buildMainMenu];
}

void oqApp_run(void) {
    [NSApp run];
}

void oqApp_finish(void) {
    dispatch_async(dispatch_get_main_queue(), ^{
      oqDelegate.finished = YES;
      [oqDelegate stopStatus];
      if (oqDelegate.terminatePending) {
          [NSApp replyToApplicationShouldTerminate:YES];
          return;
      }
      [oqDelegate closeAllWindows];
      [NSApp stop:nil];
      // stop: takes effect after the next event
      NSEvent *wake = [NSEvent otherEventWithType:NSEventTypeApplicationDefined
                                         location:NSZeroPoint
                                    modifierFlags:0
                                        timestamp:0
                                     windowNumber:0
                                          context:nil
                                          subtype:0
                                            data1:0
                                            data2:0];
      [NSApp postEvent:wake atStart:YES];
    });
}

void oqApp_statusStart(const char *iconPath, const char *dataDir) {
    NSString *icon = oqString(iconPath);
    NSString *data = oqString(dataDir);
    dispatch_async(dispatch_get_main_queue(), ^{
      [oqDelegate startStatus:icon dataDir:data];
    });
}

void oqApp_statusRunning(void) {
    dispatch_async(dispatch_get_main_queue(), ^{
      [oqDelegate statusRunning];
    });
}

void oqApp_statusStop(void) {
    dispatch_async(dispatch_get_main_queue(), ^{
      [oqDelegate stopStatus];
    });
}

void oqApp_showWindow(const char *url) {
    NSString *address = oqString(url);
    dispatch_async(dispatch_get_main_queue(), ^{
      [oqDelegate showWindowAt:address];
    });
}

void oqApp_closeWindow(void) {
    dispatch_async(dispatch_get_main_queue(), ^{
      [oqDelegate closeAllWindows];
    });
}
