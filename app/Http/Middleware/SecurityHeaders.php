<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser security headers on every response (the app page and the API).
 */
class SecurityHeaders
{
    /**
     * Scripts only from this site. Inline styles are allowed (React style props, the QR scanner);
     * images may be data:/blob: (QR codes, PDF/CSV downloads); the camera stream uses blob:.
     */
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
        ."img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; media-src 'self' blob:; "
        ."worker-src 'self' blob:; frame-src 'self' blob:; object-src 'none'; base-uri 'self'; "
        ."form-action 'self'; frame-ancestors 'none'; upgrade-insecure-requests";

    /**
     * While `npm run dev` is running on this computer, the page loads its scripts from the
     * Vite dev server (with a small inline hot-reload script), so allow those locally only.
     */
    private function csp(): string
    {
        $hot = public_path('hot');
        if (! app()->environment('local') || ! is_file($hot)) {
            return self::CSP;
        }
        $dev = rtrim(trim((string) file_get_contents($hot)), '/');
        $ws = preg_replace('#^http#', 'ws', $dev);

        return str_replace(
            ["script-src 'self';", "style-src 'self'", "img-src 'self'", "font-src 'self'", "connect-src 'self';", "; upgrade-insecure-requests"],
            ["script-src 'self' 'unsafe-inline' {$dev};", "style-src 'self' {$dev}", "img-src 'self' {$dev}", "font-src 'self' {$dev}", "connect-src 'self' {$dev} {$ws};", ''],
            self::CSP
        );
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=(), payment=()',
            'Content-Security-Policy' => $this->csp(),
        ];
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }
        $response->headers->remove('X-Powered-By');
        if (function_exists('header_remove')) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
