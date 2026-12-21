<?php

use App\Console\Commands\ImportFitCommand;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Services\Ingestion\AutoImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

it('sets baseline security headers globally on web, 404, and /mcp responses', function () {
    $this->get(route('exports.activities'))
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

    $this->get('/definitely-not-a-real-route-404')
        ->assertNotFound()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

    config([
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
        'splitline_mcp.token' => null,
    ]);

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []])
        ->assertUnauthorized()
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});

it('does not clobber security headers already set by a controller', function () {
    $middleware = new SecurityHeaders;

    $response = $middleware->handle(Request::create('/'), static function (): Response {
        return new Response('ok', 200, ['X-Frame-Options' => 'DENY']);
    });

    expect($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin');
});

it('honors SECURITY_FRAME_OPTIONS configuration and fails safe on blank or invalid values', function (
    mixed $configured,
    ?string $expectedHeader,
) {
    config(['app.security_frame_options' => $configured]);

    $response = $this->get(route('exports.activities'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

    if ($expectedHeader === null) {
        $response->assertHeaderMissing('X-Frame-Options');
    } else {
        $response->assertHeader('X-Frame-Options', $expectedHeader);
    }
})->with([
    'default SAMEORIGIN' => ['SAMEORIGIN', 'SAMEORIGIN'],
    'lowercase deny' => ['deny', 'DENY'],
    'none disables header for iframe embedding' => ['none', null],
    'off disables header' => ['off', null],
    'boolean false disables header' => [false, null],
    'empty string fails safe to SAMEORIGIN' => ['', 'SAMEORIGIN'],
    'null fails safe to SAMEORIGIN' => [null, 'SAMEORIGIN'],
    'unrecognized value fails safe to SAMEORIGIN' => ['ALLOW-FROM https://evil.test', 'SAMEORIGIN'],
]);

it('resolves SESSION_ENCRYPT and SESSION_SECURE_COOKIE safely across APP_URL and Docker env values', function (
    ?string $sessionEncrypt,
    ?string $sessionSecure,
    ?string $appUrl,
    bool $expectedEncrypt,
    ?bool $expectedSecure,
) {
    $repository = Env::getRepository();
    $previousEncrypt = $repository->get('SESSION_ENCRYPT');
    $previousSecure = $repository->get('SESSION_SECURE_COOKIE');
    $previousAppUrl = $repository->get('APP_URL');

    try {
        $sessionEncrypt === null ? $repository->clear('SESSION_ENCRYPT') : $repository->set('SESSION_ENCRYPT', $sessionEncrypt);
        $sessionSecure === null ? $repository->clear('SESSION_SECURE_COOKIE') : $repository->set('SESSION_SECURE_COOKIE', $sessionSecure);
        $appUrl === null ? $repository->clear('APP_URL') : $repository->set('APP_URL', $appUrl);

        /** @var array{encrypt: mixed, secure: ?bool} $loaded */
        $loaded = require config_path('session.php');

        expect((bool) $loaded['encrypt'])->toBe($expectedEncrypt)
            ->and($loaded['secure'])->toBe($expectedSecure);
    } finally {
        $previousEncrypt === null ? $repository->clear('SESSION_ENCRYPT') : $repository->set('SESSION_ENCRYPT', $previousEncrypt);
        $previousSecure === null ? $repository->clear('SESSION_SECURE_COOKIE') : $repository->set('SESSION_SECURE_COOKIE', $previousSecure);
        $previousAppUrl === null ? $repository->clear('APP_URL') : $repository->set('APP_URL', $previousAppUrl);
    }
})->with([
    'unset secure with https APP_URL defaults true' => [null, null, 'https://splitline.example.com', true, true],
    'uppercase HTTPS APP_URL defaults true' => [null, null, 'HTTPS://SPLITLINE.EXAMPLE.COM', true, true],
    'empty string secure (Docker default) with https APP_URL defaults true' => [null, '', 'https://splitline.example.com', true, true],
    'unset secure with http APP_URL preserves null auto-detection' => [null, null, 'http://localhost:8080', true, null],
    'empty string secure with http APP_URL preserves null auto-detection' => [null, '', 'http://localhost:8080', true, null],
    'explicit false overrides https APP_URL' => ['false', 'false', 'https://splitline.example.com', false, false],
    'explicit true overrides http APP_URL' => ['true', 'true', 'http://localhost:8080', true, true],
]);

it('attaches throttle:web-sync to all nine sync and scan POST routes', function (string $routeName) {
    $route = Route::getRoutes()->getByName($routeName);

    expect($route)->not->toBeNull()
        ->and($route->gatherMiddleware())->toContain('throttle:web-sync');
})->with([
    'activities.streams.sync',
    'activities.weather.sync',
    'heatmap.streams.sync',
    'routes.scan',
    'segments.scan',
    'sync.store',
    'sync.backfill',
    'sync.enrichments',
    'settings.auto-import.scan',
]);

it('rate limits browser sync/scan POSTs with a friendly flash redirect, shared per-IP bucket, and security headers', function () {
    $clientIp = '198.51.100.40';

    foreach (range(1, 5) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
            ->from(route('segments.index'))
            ->post(route('segments.scan'))
            ->assertRedirect(route('segments.index'));
    }

    foreach (range(1, 5) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
            ->from(route('routes.index'))
            ->post(route('routes.scan'))
            ->assertRedirect(route('routes.index'));
    }

    $throttled = $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
        ->from(route('segments.index'))
        ->post(route('segments.scan'))
        ->assertRedirect(route('segments.index'))
        ->assertSessionHas('status', 'Too many sync or scan requests. Please wait a moment and try again.')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($throttled->headers->has('Retry-After'))->toBeTrue();

    $inertiaHeaders = [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];

    $this->withHeaders($inertiaHeaders)
        ->get(route('segments.index'))
        ->assertOk()
        ->assertJsonPath('flash.toast', [
            'type' => 'warning',
            'message' => 'Too many sync or scan requests. Please wait a moment and try again.',
        ]);

    // A separate IP retains its own bucket
    $separateIp = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.41'])
        ->from(route('segments.index'))
        ->post(route('segments.scan'))
        ->assertRedirect(route('segments.index'))
        ->assertSessionHas('status', 'All outdoor streamed activities have already been scanned for climbs & segments.');

    expect($separateIp->headers->has('Retry-After'))->toBeFalse();
});

it('returns 429 JSON with security headers when JSON clients exceed throttle:web-sync', function () {
    config(['services.garmin.key' => null]);

    $clientIp = '198.51.100.42';

    foreach (range(1, 10) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
            ->postJson(route('sync.store'))
            ->assertStatus(422);
    }

    $throttled = $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
        ->postJson(route('sync.store'))
        ->assertTooManyRequests()
        ->assertJsonPath('message', 'Too many sync or scan requests. Please wait a moment and try again.')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($throttled->headers->has('Retry-After'))->toBeTrue();
});

it('rejects oversized files in ImportFitCommand without reading them into memory', function () {
    Storage::fake('local');

    $path = sys_get_temp_dir().'/splitline-oversized-'.uniqid('', true).'.fit';
    $handle = fopen($path, 'wb');
    ftruncate($handle, ImportFitCommand::MAX_FILE_SIZE_BYTES + 1);
    fclose($handle);

    try {
        $this->artisan('import:fit', ['paths' => [$path]])
            ->expectsOutputToContain('exceeds the 50 MB maximum size')
            ->assertFailed();
    } finally {
        @unlink($path);
    }
});

it('records oversized files once in AutoImportService keep mode and skips them on subsequent scans when unchanged', function () {
    Storage::fake('local');

    $directory = sys_get_temp_dir().'/splitline-oversized-scan-'.uniqid('', true);
    mkdir($directory, 0777, true);
    $path = $directory.'/oversized.fit';
    $handle = fopen($path, 'wb');
    ftruncate($handle, AutoImportService::MAX_FILE_SIZE_BYTES + 1);
    fclose($handle);
    touch($path, now()->subMinutes(10)->getTimestamp());

    try {
        $service = app(AutoImportService::class);

        $firstScan = $service->scan($directory, AutoImportService::MODE_KEEP, 0, requireStableAcrossScans: false);

        expect($firstScan['created'])->toBe(0)
            ->and($firstScan['skipped'])->toBe(0)
            ->and($firstScan['failed'])->toBe(1)
            ->and($firstScan['entries'])->toHaveCount(1)
            ->and($firstScan['entries'][0]['status'])->toBe('failed')
            ->and($firstScan['entries'][0]['message'])->toContain('exceeds the 50 MB maximum size');

        $secondScan = $service->scan($directory, AutoImportService::MODE_KEEP, 0, requireStableAcrossScans: false);

        expect($secondScan['created'])->toBe(0)
            ->and($secondScan['skipped'])->toBe(1)
            ->and($secondScan['failed'])->toBe(0)
            ->and($secondScan['entries'])->toHaveCount(1)
            ->and($secondScan['entries'][0]['status'])->toBe('skipped')
            ->and($secondScan['entries'][0]['message'])->toBe('skipped (previously failed)');
    } finally {
        @unlink($path);
        @rmdir($directory);
    }
});

it('defers unsettled oversized files in AutoImportService archive mode until settled before moving to failed', function () {
    Storage::fake('local');

    $directory = sys_get_temp_dir().'/splitline-oversized-archive-'.uniqid('', true);
    mkdir($directory, 0777, true);
    $path = $directory.'/copying.fit';
    $handle = fopen($path, 'wb');
    ftruncate($handle, AutoImportService::MAX_FILE_SIZE_BYTES + 1);
    fclose($handle);
    touch($path, now()->subMinutes(10)->getTimestamp());

    try {
        $service = app(AutoImportService::class);

        // First scan must defer while waiting for cross-scan stability rather than moving mid-copy
        $firstScan = $service->scan($directory, AutoImportService::MODE_ARCHIVE, 5, requireStableAcrossScans: true);

        expect($firstScan['deferred_recent'])->toBe(1)
            ->and($firstScan['failed'])->toBe(0)
            ->and(is_file($path))->toBeTrue()
            ->and(is_file($directory.'/failed/copying.fit'))->toBeFalse();

        // Second scan sees unchanged mtime/size, rejects as oversized, and archives to failed/
        $secondScan = $service->scan($directory, AutoImportService::MODE_ARCHIVE, 5, requireStableAcrossScans: true);

        expect($secondScan['deferred_recent'])->toBe(0)
            ->and($secondScan['failed'])->toBe(1)
            ->and($secondScan['entries'][0]['status'])->toBe('failed')
            ->and($secondScan['entries'][0]['message'])->toContain('exceeds the 50 MB maximum size')
            ->and(is_file($path))->toBeFalse()
            ->and(is_file($directory.'/failed/copying.fit'))->toBeTrue();
    } finally {
        @unlink($path);
        @unlink($directory.'/failed/copying.fit');
        @rmdir($directory.'/failed');
        @rmdir($directory);
    }
});
