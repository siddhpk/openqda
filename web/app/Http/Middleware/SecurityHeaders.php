<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers for every page: no MIME sniffing, no framing by other
 * sites, no referrer to other sites, no camera, microphone or location. With
 * a Content-Security-Policy (config/security.php) only OpenQDA's own scripts
 * run: Vite's and Ziggy's tags carry this request's nonce.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $csp = $this->cspEnabled();
        if ($csp) {
            Vite::useCspNonce();
        }

        $response = $next($request);
        $headers = $response->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        if (! $headers->has('X-Frame-Options')) {
            $headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        $headers->set('Referrer-Policy', 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if ($csp && ! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', $this->policy($request));
        }

        return $response;
    }

    private function cspEnabled(): bool
    {
        $setting = config('security.csp');
        $on = $setting === null || $setting === ''
            ? (bool) config('desktop.enabled')
            : filter_var($setting, FILTER_VALIDATE_BOOLEAN);

        // the Vite dev server serves scripts from another origin
        return $on && ! Vite::isRunningHot();
    }

    private function policy(Request $request): string
    {
        $host = $request->getHttpHost();
        $connect = trim("'self' ws://{$host} wss://{$host} ".config('security.csp_connect', ''));

        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-".Vite::cspNonce()."'",
            // Quill and the editors set inline styles
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src {$connect}",
            "worker-src 'self' blob:",
            "media-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }
}
