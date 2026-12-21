<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Mcp\Servers\SplitlineServer;
use App\Models\Activity;
use App\Models\AppSetting;
use App\Support\AppSettings;
use App\Support\HealthSourceRegistry;
use App\Support\McpSettings;
use App\Support\SportRegistry;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Registrar;
use Laravel\Mcp\Server\Transport\FakeTransporter;

beforeEach(function () {
    Http::preventStrayRequests();
});

function mcpInitializePayload(): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'capabilities' => [],
            'clientInfo' => [
                'name' => 'pest-client',
                'version' => '1.0.0',
            ],
        ],
    ];
}

it('fails closed with 401 and WWW-Authenticate header when no MCP bearer token is configured', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => null,
    ]);

    $this->postJson('/mcp', mcpInitializePayload())
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"')
        ->assertJsonPath('message', 'MCP bearer token is not configured. Set MCP_TOKEN or generate a token in Settings.');
});

it('rejects missing or wrong bearer tokens with 401 and WWW-Authenticate header', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-1234',
    ]);

    $this->postJson('/mcp', mcpInitializePayload())
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');

    $this->withToken('wrong-token')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');
});

it('accepts a valid MCP_TOKEN env token on POST /mcp without CSRF token', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-1234',
    ]);

    $this->withToken('env-secret-token-1234')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk()
        ->assertJsonPath('jsonrpc', '2.0')
        ->assertJsonPath('id', 1)
        ->assertJsonPath('result.serverInfo.name', 'Splitline')
        ->assertJsonPath('result.serverInfo.version', '1.0.0')
        ->assertJsonStructure([
            'result' => [
                'capabilities' => ['tools', 'resources', 'prompts', 'completions'],
                'serverInfo' => ['name', 'version'],
                'instructions',
            ],
        ]);
});

it('advertises that excluded activities are omitted by default and best-effort tools accept include_excluded', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-1234',
    ]);

    $response = $this->withToken('env-secret-token-1234')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk();

    expect($response->json('result.instructions'))
        ->toContain('Excluded activities are omitted by default')
        ->toContain('include_excluded');
});

it('returns 405 Allow: POST for authenticated GET and DELETE on /mcp while unauthenticated requests get 401 with WWW-Authenticate', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-1234',
    ]);

    $this->get('/mcp')
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');

    $this->delete('/mcp')
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token"');

    $this->withToken('env-secret-token-1234')
        ->get('/mcp')
        ->assertStatus(405)
        ->assertHeader('Allow', 'POST');

    $this->withToken('env-secret-token-1234')
        ->delete('/mcp')
        ->assertStatus(405)
        ->assertHeader('Allow', 'POST');
});

it('accepts a SHA-256 DB token on POST /mcp, queries app_settings at most once, and survives APP_KEY rotation', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => null,
    ]);

    $settings = app(McpSettings::class);
    $token = $settings->generateToken();

    expect($token)->toStartWith('spl_')
        ->and(strlen($token))->toBe(52);

    // Ensure plaintext token is never persisted in app_settings
    $storedHash = AppSetting::query()->find(McpSettings::KEY_TOKEN_HASH)?->value;
    $storedLast4 = AppSetting::query()->find(McpSettings::KEY_TOKEN_LAST4)?->value;

    expect($storedHash)->toBe(hash('sha256', $token))
        ->and($storedHash)->not->toBe($token)
        ->and($storedLast4)->toBe(substr($token, -4));

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->withToken($token)
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Splitline');

    $appSettingsQueries = collect(DB::getQueryLog())
        ->filter(static fn (array $entry): bool => str_contains(strtolower((string) $entry['query']), 'from "app_settings"')
            || str_contains(strtolower((string) $entry['query']), 'from `app_settings`'));

    DB::disableQueryLog();

    expect($appSettingsQueries)->toHaveCount(1);

    // Rotate APP_KEY and verify the SHA-256 DB token continues to work
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

    $this->withToken($token)
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk()
        ->assertJsonPath('result.serverInfo.name', 'Splitline');
});

it('enforces MCP_ENABLED=false and MCP_WEB_ENABLED=false hard ceilings on /mcp and cannot be loosened via Settings', function (string $configKey) {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-1234',
        $configKey => false,
    ]);

    $this->withToken('env-secret-token-1234')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertNotFound();

    $this->withToken('env-secret-token-1234')
        ->get('/mcp')
        ->assertNotFound();

    $this->withToken('env-secret-token-1234')
        ->delete('/mcp')
        ->assertNotFound();

    // Attempting to enable via /settings/mcp must fail validation and leave /mcp disabled
    $this->from(route('settings.index'))
        ->patch(route('settings.mcp.update'), ['web_enabled' => true])
        ->assertRedirect(route('settings.index'))
        ->assertSessionHasErrors('web_enabled');

    expect(app(McpSettings::class)->isWebEnabled())->toBeFalse();

    $this->withToken('env-secret-token-1234')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertNotFound();
})->with([
    'MCP_ENABLED=false' => ['splitline_mcp.enabled'],
    'MCP_WEB_ENABLED=false' => ['splitline_mcp.web_enabled'],
]);

it('fails closed on unrecognized or falsy string boolean values in config/splitline_mcp.php', function (
    string $enabledRaw,
    string $webEnabledRaw,
    bool $expectedEnabled,
    bool $expectedWebEnabled,
) {
    $repository = Env::getRepository();
    $previousEnabled = $repository->get('MCP_ENABLED');
    $previousWebEnabled = $repository->get('MCP_WEB_ENABLED');

    try {
        $repository->set('MCP_ENABLED', $enabledRaw);
        $repository->set('MCP_WEB_ENABLED', $webEnabledRaw);

        /** @var array{enabled: bool, web_enabled: bool} $loaded */
        $loaded = require config_path('splitline_mcp.php');

        expect($loaded['enabled'])->toBe($expectedEnabled)
            ->and($loaded['web_enabled'])->toBe($expectedWebEnabled);
    } finally {
        if ($previousEnabled === null) {
            $repository->clear('MCP_ENABLED');
        } else {
            $repository->set('MCP_ENABLED', $previousEnabled);
        }

        if ($previousWebEnabled === null) {
            $repository->clear('MCP_WEB_ENABLED');
        } else {
            $repository->set('MCP_WEB_ENABLED', $previousWebEnabled);
        }
    }
})->with([
    'off and no fail closed' => ['off', 'no', false, false],
    'unrecognized strings fail closed' => ['invalid', 'maybe', false, false],
    'false and 0 fail closed' => ['false', '0', false, false],
    'true and 1 evaluate to true' => ['true', '1', true, true],
]);

it('skips registering the local splitline stdio server in routes/ai.php when MCP_ENABLED is false', function () {
    $originalRegistrar = app(Registrar::class);

    try {
        $disabledRegistrar = new Registrar;
        Mcp::swap($disabledRegistrar);
        config(['splitline_mcp.enabled' => false]);

        require base_path('routes/ai.php');

        expect($disabledRegistrar->getLocalServer('splitline'))->toBeNull();

        $enabledRegistrar = new Registrar;
        Mcp::swap($enabledRegistrar);
        config(['splitline_mcp.enabled' => true]);

        require base_path('routes/ai.php');

        expect($enabledRegistrar->getLocalServer('splitline'))->toBeCallable();
    } finally {
        Mcp::swap($originalRegistrar);
    }
});

it('allows toggling the MCP web endpoint off and back on via Settings when the env ceiling is open', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-1234',
    ]);

    $this->from(route('settings.index'))
        ->patch(route('settings.mcp.update'), ['web_enabled' => false])
        ->assertRedirect(route('settings.index'))
        ->assertSessionHas('status', 'MCP HTTP endpoint disabled.');

    expect(app(McpSettings::class)->isWebEnabled())->toBeFalse();

    $this->withToken('env-secret-token-1234')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertNotFound();

    $this->from(route('settings.index'))
        ->patch(route('settings.mcp.update'), ['web_enabled' => true])
        ->assertRedirect(route('settings.index'))
        ->assertSessionHas('status', 'MCP HTTP endpoint enabled.');

    expect(app(McpSettings::class)->isWebEnabled())->toBeTrue();

    $this->withToken('env-secret-token-1234')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk();
});

it('rejects disallowed Origin headers with 403 and honors MCP_ALLOWED_ORIGINS', function () {
    config([
        'app.url' => 'https://splitline.example.test',
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-1234',
        'mcp.allowed_origins' => ['https://inspector.lan.test'],
    ]);

    $this->withToken('env-secret-token-1234')
        ->withHeader('Origin', 'https://evil.example.com')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertForbidden();

    $this->withToken('env-secret-token-1234')
        ->withHeader('Origin', 'https://inspector.lan.test')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk();

    $this->withToken('env-secret-token-1234')
        ->withHeader('Origin', 'https://splitline.example.test')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk();
});

it('returns 429 Too Many Requests when exceeding the configured mcp rate limit', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-rate-limit-test-1234',
        'splitline_mcp.rate_limit_per_minute' => 12,
    ]);

    for ($i = 0; $i < 12; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
            ->withToken('env-secret-token-rate-limit-test-1234')
            ->postJson('/mcp', mcpInitializePayload())
            ->assertOk();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
        ->withToken('env-secret-token-rate-limit-test-1234')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertTooManyRequests();
});

it('enforces a floor of 1 request per minute and defaults empty or non-positive MCP_RATE_LIMIT to 120', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-floor-test-12345678',
        'splitline_mcp.rate_limit_per_minute' => 1,
    ]);

    expect(app(McpSettings::class)->rateLimitPerMinute())->toBe(1);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
        ->withToken('env-secret-token-floor-test-12345678')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
        ->withToken('env-secret-token-floor-test-12345678')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertTooManyRequests();

    config(['splitline_mcp.rate_limit_per_minute' => 0]);
    expect(app(McpSettings::class)->rateLimitPerMinute())->toBe(120);

    config(['splitline_mcp.rate_limit_per_minute' => -5]);
    expect(app(McpSettings::class)->rateLimitPerMinute())->toBe(120);

    $repository = Env::getRepository();
    $previousRateLimit = $repository->get('MCP_RATE_LIMIT');

    try {
        $repository->set('MCP_RATE_LIMIT', '');
        /** @var array{rate_limit_per_minute: int} $loadedEmpty */
        $loadedEmpty = require config_path('splitline_mcp.php');
        expect($loadedEmpty['rate_limit_per_minute'])->toBe(120);

        $repository->set('MCP_RATE_LIMIT', '0');
        /** @var array{rate_limit_per_minute: int} $loadedZero */
        $loadedZero = require config_path('splitline_mcp.php');
        expect($loadedZero['rate_limit_per_minute'])->toBe(120);

        $repository->set('MCP_RATE_LIMIT', '5');
        /** @var array{rate_limit_per_minute: int} $loadedValid */
        $loadedValid = require config_path('splitline_mcp.php');
        expect($loadedValid['rate_limit_per_minute'])->toBe(5);
    } finally {
        if ($previousRateLimit === null) {
            $repository->clear('MCP_RATE_LIMIT');
        } else {
            $repository->set('MCP_RATE_LIMIT', $previousRateLimit);
        }
    }
});

it('returns JSON rather than HTML for 429 throttle responses on POST /mcp with SSE Accept header', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-sse-429-test-123456',
        'splitline_mcp.rate_limit_per_minute' => 1,
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25'])
        ->withHeaders([
            'Accept' => 'text/event-stream, application/json',
            'Authorization' => 'Bearer env-secret-token-sse-429-test-123456',
        ])
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk();

    $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25'])
        ->withHeaders([
            'Accept' => 'text/event-stream, application/json',
            'Authorization' => 'Bearer env-secret-token-sse-429-test-123456',
        ])
        ->post('/mcp', mcpInitializePayload());

    $response->assertTooManyRequests()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonStructure(['message']);

    expect($response->getContent())->not->toContain('<html');
});

it('handles narrow CORS preflight and response headers on /mcp for allowed vs disallowed origins', function () {
    config([
        'app.url' => 'https://splitline.example.test',
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-cors-test-12345678',
        'mcp.allowed_origins' => ['https://inspector.lan.test'],
        'cors.allowed_origins' => ['https://splitline.example.test', 'https://inspector.lan.test'],
    ]);

    // Loopback preflight allowed via allowed_origins_patterns
    $loopbackPreflight = $this->withHeaders([
        'Origin' => 'http://localhost:6274',
        'Access-Control-Request-Method' => 'POST',
        'Access-Control-Request-Headers' => 'Authorization, Content-Type, MCP-Protocol-Version',
    ])->options('/mcp');

    $loopbackPreflight->assertStatus(204)
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:6274');
    expect((string) $loopbackPreflight->headers->get('Access-Control-Allow-Methods'))->toContain('POST');

    // Configured MCP_ALLOWED_ORIGINS preflight allowed
    $configuredPreflight = $this->withHeaders([
        'Origin' => 'https://inspector.lan.test',
        'Access-Control-Request-Method' => 'POST',
        'Access-Control-Request-Headers' => 'Authorization, Content-Type',
    ])->options('/mcp');

    $configuredPreflight->assertStatus(204)
        ->assertHeader('Access-Control-Allow-Origin', 'https://inspector.lan.test');

    // Disallowed origin preflight must NOT emit Access-Control-Allow-Origin
    $evilPreflight = $this->withHeaders([
        'Origin' => 'https://evil.example.com',
        'Access-Control-Request-Method' => 'POST',
        'Access-Control-Request-Headers' => 'Authorization, Content-Type',
    ])->options('/mcp');

    $evilPreflight->assertHeaderMissing('Access-Control-Allow-Origin');

    // Allowed origin on POST /mcp receives CORS headers and exposes MCP-Session-Id
    $allowedPost = $this->withToken('env-secret-token-cors-test-12345678')
        ->withHeader('Origin', 'http://localhost:6274')
        ->postJson('/mcp', mcpInitializePayload());

    $allowedPost->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:6274');
    expect((string) $allowedPost->headers->get('Access-Control-Expose-Headers'))->toContain('MCP-Session-Id');

    // Disallowed origin on POST /mcp is rejected with 403 and no CORS allow header
    $this->withToken('env-secret-token-cors-test-12345678')
        ->withHeader('Origin', 'https://evil.example.com')
        ->postJson('/mcp', mcpInitializePayload())
        ->assertForbidden()
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('serves tools/list, tools/call, and resources/read end-to-end over HTTP POST /mcp', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-secret-token-e2e-http-test-12345',
    ]);

    $activity = Activity::factory()->create([
        'name' => 'HTTP E2E Tempo Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-10 08:00:00',
        'started_at_utc' => '2026-06-10 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2700.0,
    ]);

    // tools/list returns all 12 tools in a single page with no nextCursor
    $this->withToken('env-secret-token-e2e-http-test-12345')
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => [],
        ])
        ->assertOk()
        ->assertJsonPath('jsonrpc', '2.0')
        ->assertJsonPath('id', 2)
        ->assertJsonCount(12, 'result.tools')
        ->assertJsonMissingPath('result.nextCursor');

    // tools/call executes a read tool over HTTP
    $this->withToken('env-secret-token-e2e-http-test-12345')
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'list-activities',
                'arguments' => [
                    'sport' => 'running',
                    'limit' => 5,
                ],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('jsonrpc', '2.0')
        ->assertJsonPath('id', 3)
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.total', 1)
        ->assertJsonPath('result.structuredContent.activities.0.id', $activity->id)
        ->assertJsonPath('result.structuredContent.activities.0.name', 'HTTP E2E Tempo Run');

    // resources/read reads a resource template (splitline://activities/{id}) over HTTP
    $resourceResponse = $this->withToken('env-secret-token-e2e-http-test-12345')
        ->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'resources/read',
            'params' => [
                'uri' => "splitline://activities/{$activity->id}",
            ],
        ]);

    $resourceResponse->assertOk()
        ->assertJsonPath('jsonrpc', '2.0')
        ->assertJsonPath('id', 4)
        ->assertJsonPath('result.contents.0.uri', "splitline://activities/{$activity->id}")
        ->assertJsonPath('result.contents.0.mimeType', 'application/json');

    /** @var array<string, mixed> $decodedActivity */
    $decodedActivity = json_decode((string) $resourceResponse->json('result.contents.0.text'), true, 512, JSON_THROW_ON_ERROR);
    expect($decodedActivity['activity']['id'] ?? null)->toBe($activity->id)
        ->and($decodedActivity['activity']['name'] ?? null)->toBe('HTTP E2E Tempo Run');
});

it('generates a DB token and delivers mcp_new_token once on GET /settings via encrypted pending reveal with Cache-Control no-store', function () {
    config([
        'app.url' => 'http://localhost:8000',
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => null,
    ]);

    $this->from(route('settings.index'))
        ->post(route('settings.mcp.token.rotate'))
        ->assertRedirect(route('settings.index'))
        ->assertSessionHas('status', 'MCP bearer token generated.')
        ->assertInertiaFlashMissing('mcp_new_token');

    // GET /settings consumes the encrypted pending reveal, flashes mcp_new_token once, and emits Cache-Control: no-store
    $settingsResponse = $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Index')
            ->missing('mcp_new_token')
            ->hasFlash('mcp_new_token')
            ->missing('mcp.web_db_enabled')
            ->where('mcp.enabled', true)
            ->where('mcp.web_enabled', true)
            ->where('mcp.has_token', true)
            ->where('mcp.token_managed_by_env', false)
            ->where('mcp.token_is_weak', false)
            ->where('mcp.endpoint_url', 'http://localhost:8000/mcp')
            ->where('mcp.artisan_path', base_path('artisan')),
        );

    /** @var array{flash?: array<string, mixed>} $pageData */
    $pageData = $settingsResponse->viewData('page');
    $generatedToken = $pageData['flash']['mcp_new_token'] ?? null;

    expect((string) $settingsResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($generatedToken)->toBeString()->toStartWith('spl_');

    /** @var string $generatedToken */
    // Cleared on the next visit
    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Index')
            ->missing('mcp_new_token')
            ->missingFlash('mcp_new_token')
            ->where('mcp.token_preview', 'spl_••••'.substr($generatedToken, -4)),
        );

    // Generated token authenticates on /mcp
    $this->withToken($generatedToken)
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk();
});

it('encrypts pending token reveal in database sessions and delivers it only on GET /settings, never on /dashboard', function () {
    config([
        'session.driver' => 'database',
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => null,
    ]);

    $this->from(route('settings.index'))
        ->post(route('settings.mcp.token.rotate'))
        ->assertRedirect(route('settings.index'))
        ->assertInertiaFlashMissing('mcp_new_token');

    /** @var list<string> $storedPayloads */
    $storedPayloads = DB::table('sessions')->pluck('payload')->all();
    expect($storedPayloads)->not->toBeEmpty();

    // Navigating to /dashboard before /settings must NOT receive or consume mcp_new_token
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('mcp_new_token')
            ->missingFlash('mcp_new_token'),
        );

    // Now requesting /settings reveals the token once with Cache-Control: no-store
    $settingsResponse = $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Index')
            ->missing('mcp_new_token')
            ->hasFlash('mcp_new_token'),
        );

    /** @var array{flash?: array<string, mixed>} $pageData */
    $pageData = $settingsResponse->viewData('page');
    $revealedToken = $pageData['flash']['mcp_new_token'] ?? null;

    expect((string) $settingsResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($revealedToken)->toBeString()->toStartWith('spl_');

    /** @var string $revealedToken */
    // Neither raw nor base64-decoded database session payloads after POST contained the plaintext token
    foreach ($storedPayloads as $payload) {
        expect($payload)->not->toContain($revealedToken)
            ->and((string) base64_decode($payload, true))->not->toContain($revealedToken);
    }

    // A second /settings request no longer reveals the token
    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Index')
            ->missing('mcp_new_token')
            ->missingFlash('mcp_new_token'),
        );
});

it('rotates an existing DB token and immediately invalidates the previous token', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => null,
    ]);

    $firstToken = app(McpSettings::class)->generateToken();

    $this->from(route('settings.index'))
        ->post(route('settings.mcp.token.rotate'))
        ->assertRedirect(route('settings.index'))
        ->assertSessionHas('status', 'MCP bearer token rotated.')
        ->assertInertiaFlashMissing('mcp_new_token');

    $settingsResponse = $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->hasFlash('mcp_new_token'));

    /** @var array{flash?: array<string, mixed>} $pageData */
    $pageData = $settingsResponse->viewData('page');
    $secondToken = $pageData['flash']['mcp_new_token'] ?? null;

    expect($secondToken)->toBeString()->toStartWith('spl_')
        ->and($secondToken)->not->toBe($firstToken);

    /** @var string $secondToken */
    $this->withToken($firstToken)
        ->postJson('/mcp', mcpInitializePayload())
        ->assertUnauthorized();

    $this->withToken($secondToken)
        ->postJson('/mcp', mcpInitializePayload())
        ->assertOk();
});

it('revokes a DB token, deletes stored app_settings rows, and rejects subsequent /mcp requests with 401', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => null,
    ]);

    $token = app(McpSettings::class)->generateToken();

    $this->from(route('settings.index'))
        ->delete(route('settings.mcp.token.revoke'))
        ->assertRedirect(route('settings.index'))
        ->assertSessionHas('status', 'MCP bearer token revoked.');

    expect(AppSetting::query()->find(McpSettings::KEY_TOKEN_HASH))->toBeNull()
        ->and(AppSetting::query()->find(McpSettings::KEY_TOKEN_LAST4))->toBeNull()
        ->and(AppSetting::query()->find(McpSettings::KEY_TOKEN_CREATED_AT))->toBeNull();

    $this->withToken($token)
        ->postJson('/mcp', mcpInitializePayload())
        ->assertUnauthorized();
});

it('does not leak mcp_new_token onto the dashboard page', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => null,
    ]);

    $this->from(route('settings.index'))
        ->post(route('settings.mcp.token.rotate'))
        ->assertRedirect(route('settings.index'));

    // Consume flash on settings
    $this->get(route('settings.index'))->assertOk();

    // Navigating to dashboard afterwards has neither prop nor flash
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('mcp_new_token')
            ->missingFlash('mcp_new_token'),
        );

    // A stray plain session value never leaks into dashboard props or flash
    $this->withSession(['mcp_new_token' => 'spl_should_not_leak'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('mcp_new_token')
            ->missingFlash('mcp_new_token'),
        );
});

it('flags short MCP_TOKEN values as weak, hides their last 4 characters, and marks tokens of at least 32 characters as strong', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'short-token-1234',
    ]);

    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Index')
            ->where('mcp.token_managed_by_env', true)
            ->where('mcp.token_is_weak', true)
            ->where('mcp.token_preview', '••••')
            ->where('mcp.artisan_path', base_path('artisan')),
        );

    config([
        'splitline_mcp.token' => str_repeat('a', 32),
    ]);

    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Index')
            ->where('mcp.token_managed_by_env', true)
            ->where('mcp.token_is_weak', false)
            ->where('mcp.token_preview', '••••aaaa'),
        );
});

it('prevents DB token rotation and revocation cleanly when MCP_TOKEN is managed by environment', function () {
    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => 'env-managed-token-9999-strong-00',
    ]);

    expect(fn () => app(McpSettings::class)->generateToken())
        ->toThrow(RuntimeException::class);

    expect(fn () => app(McpSettings::class)->revokeToken())
        ->toThrow(RuntimeException::class);

    $this->from(route('settings.index'))
        ->post(route('settings.mcp.token.rotate'))
        ->assertRedirect(route('settings.index'))
        ->assertSessionHasErrors('mcp_token')
        ->assertInertiaFlashMissing('mcp_new_token');

    $this->from(route('settings.index'))
        ->delete(route('settings.mcp.token.revoke'))
        ->assertRedirect(route('settings.index'))
        ->assertSessionHasErrors('mcp_token');

    $this->get(route('settings.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Index')
            ->where('mcp.token_managed_by_env', true)
            ->where('mcp.token_is_weak', false)
            ->where('mcp.has_token', true)
            ->where('mcp.token_preview', '••••g-00')
            ->where('mcp.token_created_at', null),
        );
});

it('flushes memoized AppSettings, SportRegistry, and HealthSourceRegistry in SplitlineServer::createContext() in console mode', function () {
    $appSettings = app(AppSettings::class);
    $sportRegistry = app(SportRegistry::class);
    $healthSourceRegistry = app(HealthSourceRegistry::class);

    // Prime memoized caches
    expect($appSettings->unitSystem())->toBe('metric')
        ->and($sportRegistry->resolvedConfig()['mode'])->toBe('auto')
        ->and($healthSourceRegistry->configuredSelection('sleep'))->toBe(HealthSourceRegistry::MODE_AUTO);

    // Update underlying DB rows directly (simulating changes made from the web UI while mcp:start is running)
    AppSetting::query()->updateOrCreate(['key' => 'unit_system'], ['value' => 'imperial']);
    AppSetting::query()->updateOrCreate(['key' => SportRegistry::SETTINGS_KEY], ['value' => ['mode' => 'custom']]);
    AppSetting::query()->updateOrCreate(['key' => HealthSourceRegistry::SETTINGS_KEY], ['value' => ['sleep' => 'garmin_personal']]);

    // Still memoized before createContext()
    expect($appSettings->unitSystem())->toBe('metric')
        ->and($sportRegistry->resolvedConfig()['mode'])->toBe('auto')
        ->and($healthSourceRegistry->configuredSelection('sleep'))->toBe(HealthSourceRegistry::MODE_AUTO);

    $server = new SplitlineServer(new FakeTransporter);
    $server->start();
    $context = $server->createContext();

    // Fresh DB values are now observed immediately
    expect($context->implementation->name)->toBe('Splitline')
        ->and($context->defaultPaginationLength)->toBe(50)
        ->and(array_key_exists('completions', $context->serverCapabilities))->toBeTrue()
        ->and($appSettings->unitSystem())->toBe('imperial')
        ->and($sportRegistry->resolvedConfig()['mode'])->toBe('custom')
        ->and($healthSourceRegistry->configuredSelection('sleep'))->toBe('garmin_personal');
});

it('keeps AppSettings memo cache in sync when McpSettings mutates web toggle and tokens', function () {
    config(['splitline_mcp.token' => '']);

    $appSettings = app(AppSettings::class);
    $mcpSettings = app(McpSettings::class);

    // Prime AppSettings memo cache before McpSettings writes
    expect($appSettings->get(McpSettings::KEY_WEB_ENABLED))->toBeNull()
        ->and($appSettings->get(McpSettings::KEY_TOKEN_HASH))->toBeNull();

    $mcpSettings->setWebEnabled(false);

    expect($appSettings->get(McpSettings::KEY_WEB_ENABLED))->toBeFalse()
        ->and($mcpSettings->isWebEnabled())->toBeFalse();

    $token = $mcpSettings->generateToken();

    expect($appSettings->get(McpSettings::KEY_TOKEN_HASH))->toBe(hash('sha256', $token))
        ->and($appSettings->get(McpSettings::KEY_TOKEN_LAST4))->toBe(substr($token, -4))
        ->and($appSettings->get(McpSettings::KEY_TOKEN_CREATED_AT))->not->toBeNull()
        ->and($mcpSettings->verifyToken($token))->toBeTrue();

    $mcpSettings->revokeToken();

    expect($appSettings->get(McpSettings::KEY_TOKEN_HASH))->toBeNull()
        ->and($appSettings->get(McpSettings::KEY_TOKEN_LAST4))->toBeNull()
        ->and($appSettings->get(McpSettings::KEY_TOKEN_CREATED_AT))->toBeNull()
        ->and($mcpSettings->hasToken())->toBeFalse();
});

it('delivers both flash.mcp_new_token and flash.toast on the redirected settings Inertia visit and clears both afterward', function () {
    config(['splitline_mcp.token' => '']);

    $this->from(route('settings.index'))
        ->post(route('settings.mcp.token.rotate'))
        ->assertRedirect(route('settings.index'));

    $inertiaHeaders = [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];

    $firstVisit = $this->withHeaders($inertiaHeaders)
        ->get(route('settings.index'))
        ->assertOk();

    $newToken = $firstVisit->json('flash.mcp_new_token');
    expect($newToken)->toBeString()->toStartWith('spl_');

    $firstVisit->assertJsonPath('flash.toast', [
        'type' => 'success',
        'message' => 'MCP bearer token generated.',
    ]);

    $this->withHeaders($inertiaHeaders)
        ->get(route('settings.index'))
        ->assertOk()
        ->assertJsonMissingPath('flash.mcp_new_token')
        ->assertJsonMissingPath('flash.toast');
});

it('does not poison the AppSettings memo cache when an outer database transaction rolls back', function () {
    $appSettings = app(AppSettings::class);
    $appSettings->set('unit_system', AppSettings::UNIT_METRIC);
    $appSettings->set('rollback_probe', 'initial');

    // Prime memo cache outside transaction
    expect($appSettings->unitSystem())->toBe(AppSettings::UNIT_METRIC)
        ->and($appSettings->get('rollback_probe'))->toBe('initial');

    try {
        DB::transaction(function () use ($appSettings): void {
            $appSettings->set('unit_system', AppSettings::UNIT_IMPERIAL);
            $appSettings->setMany(['rollback_probe' => 'mutated', 'temp_key' => 'ephemeral']);

            // Uncommitted writes are still visible inside the active transaction
            expect($appSettings->unitSystem())->toBe(AppSettings::UNIT_IMPERIAL)
                ->and($appSettings->get('rollback_probe'))->toBe('mutated')
                ->and($appSettings->get('temp_key'))->toBe('ephemeral');

            $appSettings->forget('rollback_probe');
            expect($appSettings->get('rollback_probe'))->toBeNull();

            throw new RuntimeException('Force rollback');
        });
    } catch (RuntimeException) {
        // Expected rollback
    }

    // After rollback, pre-transaction values remain intact and memo is not poisoned
    expect($appSettings->unitSystem())->toBe(AppSettings::UNIT_METRIC)
        ->and($appSettings->get('rollback_probe'))->toBe('initial')
        ->and($appSettings->get('temp_key'))->toBeNull();

    // Committed outer transaction changes are observed after commit
    DB::transaction(function () use ($appSettings): void {
        $appSettings->set('unit_system', AppSettings::UNIT_IMPERIAL);
        $appSettings->forgetMany(['rollback_probe']);
    });

    expect($appSettings->unitSystem())->toBe(AppSettings::UNIT_IMPERIAL)
        ->and($appSettings->get('rollback_probe'))->toBeNull();
});
