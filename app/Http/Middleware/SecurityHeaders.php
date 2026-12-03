<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * HTTP security headers on every response (pages, API, errors).
 *
 * The Content-Security-Policy tells the browser which scripts may run: the site's own files, and the inline
 * scripts that carry the random nonce of this response. An injected <script>, an inline handler (onerror=...)
 * or a script from another site has neither, so the browser refuses it. Vite, Livewire and @fonts read the
 * nonce from Vite::cspNonce(); Flux gets it in the layouts (@fluxAppearance / @fluxScripts).
 *
 * Two concessions, both needed by the libraries:
 *  - 'unsafe-eval' in script-src: Alpine (inside Livewire and Flux) turns the x-data / x-on attributes into
 *    functions. Its strict build (livewire.csp_safe) does not accept the expressions written in the views.
 *    Consequence: injected HTML that carries Alpine attributes (<div x-data x-init="...">) would still run.
 *    The policy is a second line of defence; the first one stays the escaping of every output ({{ }}).
 *  - 'unsafe-inline' in style-src: Flux and Alpine write style="" attributes. Styles cannot run code.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // before the page is rendered: every <script> and <style> written by Vite and Livewire gets this nonce
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        $headers = $response->headers;
        // PHP adds « X-Powered-By: PHP/8.x » by itself when expose_php is on: the exact version helps nobody but an attacker
        header_remove('X-Powered-By');
        // Laravel's debug page (error 500 with APP_DEBUG=true, local only) brings its own inline scripts, without the nonce:
        // the policy would leave it unusable, and it is never shown online.
        if (! (config('app.debug') && $response->getStatusCode() === 500)) {
            $headers->set(
                config('stagepilot.security_headers.csp_report_only') ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy',
                self::contentSecurityPolicy($nonce, $request->isSecure(), self::devServerSources(Vite::hotFile())),
            );
        }
        // no other site may show this one inside a frame (clickjacking); old browsers only read the first header
        $headers->set('X-Frame-Options', 'DENY');
        // a file is used as the type the server announces, never as what its content looks like
        $headers->set('X-Content-Type-Options', 'nosniff');
        // other sites learn the origin of a visitor, never the page (the reset link holds a token)
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // browser features the site never uses; passkeys (publickey-credentials-*) keep their default: this site only
        $headers->set('Permissions-Policy', 'accelerometer=(), camera=(), geolocation=(), gyroscope=(), magnetometer=(), microphone=(), payment=(), usb=()');
        // a page opened from this site, or one that loads its files, gets no handle on it
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        // HTTPS only: browsers ignore it over HTTP, and it must never stick to http://localhost
        $maxAge = (int) config('stagepilot.security_headers.hsts_max_age');
        if ($request->isSecure() && $maxAge > 0) {
            $headers->set('Strict-Transport-Security', 'max-age='.$maxAge);
        }

        return $response;
    }

    /**
     * @param  list<string>  $devServer  origins of the Vite development server, empty in production
     */
    public static function contentSecurityPolicy(string $nonce, bool $secure, array $devServer = []): string
    {
        $dev = $devServer ? ' '.implode(' ', $devServer) : '';

        $directives = [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}' 'unsafe-eval'".$dev,
            "style-src 'self' 'unsafe-inline'".$dev,
            // data: and blob: the icons written into the CSS, the QR code of the two-factor setup
            "img-src 'self' data: blob:",
            "font-src 'self' data:".$dev,
            // fetch() of the Vue module and of Livewire: this site only
            "connect-src 'self'".$dev,
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ];
        if ($secure) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }

    /**
     * While « npm run dev » runs, the pages load their scripts from the Vite server and keep a WebSocket open
     * to it (hot reload). Its address is in the "hot" file Vite writes; without that file, nothing is added.
     *
     * @return list<string>
     */
    public static function devServerSources(string $hotFile): array
    {
        if (! is_file($hotFile)) {
            return [];
        }
        $parts = parse_url(trim((string) file_get_contents($hotFile)));
        if (! isset($parts['scheme'], $parts['host']) || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return [];
        }
        $websocket = $parts['scheme'] === 'https' ? 'wss' : 'ws';
        // Vite often listens on the IPv6 address of localhost (http://[::1]:5173). A policy cannot name an IPv6
        // address: the whole scheme is allowed instead. Only while the hot file exists, so never online.
        if (str_contains($parts['host'], ':')) {
            return [$parts['scheme'].':', $websocket.':'];
        }
        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return [$parts['scheme'].'://'.$host, $websocket.'://'.$host];
    }
}
