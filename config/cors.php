<?php

$normalizeOrigin = static function (string $origin): ?string {
    $trimmed = trim($origin);

    if ($trimmed === '') {
        return null;
    }

    if ($trimmed === '*') {
        return '*';
    }

    $parts = parse_url(strtolower($trimmed));

    if (
        ! is_array($parts)
        || ! isset($parts['scheme'], $parts['host'])
        || ! in_array($parts['scheme'], ['http', 'https'], true)
    ) {
        return null;
    }

    $port = $parts['port'] ?? null;

    if ($port === ($parts['scheme'] === 'https' ? 443 : 80)) {
        $port = null;
    }

    return $parts['scheme'].'://'.$parts['host'].($port === null ? '' : ':'.$port);
};

$rawAppUrl = env('APP_URL', 'http://localhost');
$rawAllowedOrigins = env('MCP_ALLOWED_ORIGINS', '');

$configuredOrigins = [
    ...(is_string($rawAppUrl) ? [$rawAppUrl] : []),
    ...(is_string($rawAllowedOrigins) ? explode(',', $rawAllowedOrigins) : []),
];

$allowedOrigins = array_values(array_unique(array_filter(
    array_map($normalizeOrigin, $configuredOrigins),
    static fn (?string $origin): bool => $origin !== null,
)));

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Narrow CORS configuration scoped exclusively to the /mcp Streamable HTTP
    | endpoint. Honors APP_URL, MCP_ALLOWED_ORIGINS, and localhost origins
    | without altering CORS behavior for the rest of the application.
    |
    */

    'paths' => ['mcp'],

    'allowed_methods' => ['POST', 'GET', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => [
        '#^https?://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?\z#i',
    ],

    'allowed_headers' => [
        'Authorization',
        'Content-Type',
        'Accept',
        'MCP-Protocol-Version',
        'MCP-Session-Id',
    ],

    'exposed_headers' => [
        'MCP-Session-Id',
    ],

    'max_age' => 0,

    'supports_credentials' => false,

];
