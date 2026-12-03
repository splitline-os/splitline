<?php

$rawRateLimit = env('MCP_RATE_LIMIT');
$rateLimitPerMinute = is_numeric($rawRateLimit) && (int) $rawRateLimit > 0
    ? (int) $rawRateLimit
    : 120;

return [
    'enabled' => filter_var(env('MCP_ENABLED', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
    'web_enabled' => filter_var(env('MCP_WEB_ENABLED', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
    'token' => env('MCP_TOKEN'),
    'rate_limit_per_minute' => $rateLimitPerMinute,
];
