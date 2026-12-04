package main

import (
	"fmt"
	"path/filepath"
	"strings"
)

// Caddyfile renders the FrankenPHP configuration.
//
// Listeners, each telling PHP which way a request came in
// (OPENQDA_CHANNEL, set here and never taken from the request):
//
//	local   127.0.0.1:<local>   the person at this computer; Host must be
//	                            127.0.0.1 or localhost (blocks DNS rebinding)
//	shared  127.0.0.1:<shared>  only reachable through Tailscale Funnel
//	lan     0.0.0.0:<lan>       only while "share on this network" is on
//	collab  127.0.0.1:<collab>  the node agent's storage API (laptop
//	                            collaboration); PHP serves nothing else there
//
// Visitors on shared/lan must enter the access code (app/Http/Middleware/DesktopGate).
// Every response carries nosniff, frame and referrer headers; files from
// storage/app/public are served sandboxed, so they can never act as a page.
// /_live is the browsers' WebSocket to the node agent; it needs a token
// that PHP issues only to sessions that passed the gate.
func Caddyfile(l Layout, cfg Config, lan bool) string {
	slash := func(p string) string { return filepath.ToSlash(p) }
	var b strings.Builder
	fmt.Fprintf(&b, `{
	admin 127.0.0.1:%d
	auto_https off
	persist_config off
	storage file_system "%s"
	frankenphp
	log {
		output file "%s" {
			roll_size 10MiB
			roll_keep 3
		}
		level WARN
	}
}

(openqda) {
	root * "%s"
	encode zstd br gzip
	header {
		-Server
		X-Content-Type-Options nosniff
		X-Frame-Options SAMEORIGIN
		Referrer-Policy same-origin
	}
	handle_path /storage/* {
		root * "%s"
		# public files are never run as a page of OpenQDA
		header Content-Security-Policy "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox"
		file_server
	}
	handle /_live {
		reverse_proxy 127.0.0.1:%d
	}
	handle {
		php_server {
			env OPENQDA_CHANNEL {args[0]}
		}
	}
}

http://127.0.0.1:%d, http://localhost:%d {
	bind 127.0.0.1
	import openqda local
}

http://:%d {
	bind 127.0.0.1
	import openqda shared
}

http://:%d {
	bind 127.0.0.1
	import openqda collab
}
`, cfg.AdminPort, slash(l.DataFile("caddy")), slash(l.DataFile("storage", "logs", "server.log")),
		slash(filepath.Join(l.App, "public")), slash(l.DataFile("storage", "app", "public")), cfg.LivePort,
		cfg.LocalPort, cfg.LocalPort, cfg.SharedPort, cfg.CollabPort)
	if lan {
		fmt.Fprintf(&b, `
http://:%d {
	bind 0.0.0.0
	import openqda lan
}
`, cfg.LanPort)
	}
	return b.String()
}
