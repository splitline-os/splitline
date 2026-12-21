<?php

use App\Console\Commands\ImportFitCommand;
use App\Http\Middleware\SecurityHeaders;
use App\Services\Ingestion\AutoImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

it('sets baseline security headers on web responses', function () {
    $this->get(route('exports.activities'))
        ->assertOk()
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

it('rate limits sync and scan POST routes with throttle:web-sync', function () {
    foreach (range(1, 10) as $attempt) {
        expect($this->post(route('segments.scan'))->getStatusCode())->not->toBe(429);
    }

    $this->post(route('segments.scan'))->assertTooManyRequests();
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

it('records oversized files as failed in AutoImportService without reading them into memory', function () {
    Storage::fake('local');

    $directory = sys_get_temp_dir().'/splitline-oversized-scan-'.uniqid('', true);
    mkdir($directory, 0777, true);
    $path = $directory.'/oversized.fit';
    $handle = fopen($path, 'wb');
    ftruncate($handle, AutoImportService::MAX_FILE_SIZE_BYTES + 1);
    fclose($handle);
    touch($path, now()->subMinutes(10)->getTimestamp());

    try {
        $result = app(AutoImportService::class)->scan($directory, 'keep', 0, requireStableAcrossScans: false);

        expect($result['created'])->toBe(0)
            ->and($result['failed'])->toBe(1)
            ->and($result['entries'])->toHaveCount(1)
            ->and($result['entries'][0]['status'])->toBe('failed')
            ->and($result['entries'][0]['message'])->toContain('exceeds the 50 MB maximum size');
    } finally {
        @unlink($path);
        @rmdir($directory);
    }
});
