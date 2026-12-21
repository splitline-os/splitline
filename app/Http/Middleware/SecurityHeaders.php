<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * Baseline security headers for HTTP responses.
     *
     * Deliberately no HSTS or CSP: deployments run behind user-managed
     * domains, TLS, and reverse proxies.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];

        $frameOptions = $this->resolveFrameOptions();

        if ($frameOptions !== null) {
            $headers['X-Frame-Options'] = $frameOptions;
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    private function resolveFrameOptions(): ?string
    {
        $configured = config('app.security_frame_options', 'SAMEORIGIN');

        if ($configured === false) {
            return null;
        }

        if (! is_string($configured)) {
            return 'SAMEORIGIN';
        }

        $normalized = strtoupper(trim($configured));

        if ($normalized === '') {
            return 'SAMEORIGIN';
        }

        if (in_array($normalized, ['NONE', 'OFF', 'FALSE'], true)) {
            return null;
        }

        if (in_array($normalized, ['SAMEORIGIN', 'DENY'], true)) {
            return $normalized;
        }

        return 'SAMEORIGIN';
    }
}
