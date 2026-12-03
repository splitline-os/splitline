<?php

namespace App\Http\Middleware;

use App\Support\McpSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpBearer
{
    public function __construct(
        private readonly McpSettings $settings,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return match ($this->settings->authenticateWebRequest($request->bearerToken())) {
            'disabled' => response()->json([
                'message' => 'Splitline MCP web endpoint is disabled.',
            ], 404),
            'unconfigured' => response()->json([
                'message' => 'MCP bearer token is not configured. Set MCP_TOKEN or generate a token in Settings.',
            ], 401),
            'unauthorized' => response()->json([
                'message' => 'Invalid or missing MCP bearer token.',
            ], 401),
            'ok' => $next($request),
        };
    }
}
