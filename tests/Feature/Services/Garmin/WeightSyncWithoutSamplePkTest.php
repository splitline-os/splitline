<?php

use App\Models\WeightMeasurement;
use App\Services\Garmin\GarminSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function weightNoPkFakeJwt(): string
{
    $header = rtrim(strtr(base64_encode('{"alg":"RS256","typ":"JWT"}'), '+/', '-_'), '=');
    $payload = rtrim(strtr(base64_encode(json_encode(['exp' => CarbonImmutable::now()->addHours(24)->getTimestamp()], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

    return "{$header}.{$payload}.sig";
}

function weightNoPkConfigureGarmin(): void
{
    config([
        'services.garmin.key' => 'test-garmin-key',
        'services.garmin.base_url' => 'https://personal.connectapi.garmin.com',
        'services.garmin.rate_limit.max_requests_per_minute' => 0,
        'app.display_timezone' => 'Pacific/Auckland',
    ]);
}

function weightNoPkFakeWeightResponse(): void
{
    Http::fake(function (Request $request) {
        $url = $request->url();

        if (str_contains($url, '/personalapitoken-service/')) {
            return Http::response(weightNoPkFakeJwt(), 200);
        }

        if (str_contains($url, '/weight-service/weight/range/')) {
            return Http::response([
                'dailyWeightSummaries' => [
                    [
                        'summaryDate' => '2026-01-01',
                        'allWeightMetrics' => [
                            // No samplePk, no sourceType.
                            [
                                'date' => 1767265200000,
                                'calendarDate' => '2026-01-01',
                                'weight' => 75000,
                                'bmi' => 22.5,
                                'bodyFat' => 15.0,
                                'bodyWater' => 60.0,
                                'boneMass' => 3000,
                                'muscleMass' => 60000,
                                'timestampGMT' => 1767225600000,
                            ],
                            // Unusable: invalid weight.
                            ['calendarDate' => '2026-01-01', 'weight' => 0, 'timestampGMT' => 1767229200000],
                            // Unusable: no samplePk and no timestampGMT.
                            ['calendarDate' => '2026-01-01', 'weight' => 74900],
                        ],
                    ],
                ],
            ], 200);
        }

        return Http::response([], 200);
    });
}

it('persists a weigh-in without samplePk or sourceType through GarminSyncService', function () {
    Http::preventStrayRequests();
    weightNoPkConfigureGarmin();
    weightNoPkFakeWeightResponse();
    Log::spy();

    $synced = app(GarminSyncService::class)->syncWeightMeasurements('2026-01-01', '2026-01-01');

    expect($synced)->toBe(1);

    $row = WeightMeasurement::query()->sole();

    expect($row->calendar_date)->toBe('2026-01-01')
        ->and($row->weight_grams)->toBe(75000)
        ->and($row->external_id)->toBe('timestampGMT:1767225600000')
        ->and($row->garmin_sample_pk)->toBeNull()
        ->and($row->source_type)->toBeNull()
        ->and($row->measured_at->getTimestamp())->toBe(1767225600);

    Log::shouldHaveLogged('warning', 'Skipped weight measurement entries with invalid weight or no usable samplePk/timestampGMT.', ['skipped_count' => 2]);
});

it('adds no rows on a second sync of the same payload', function () {
    Http::preventStrayRequests();
    weightNoPkConfigureGarmin();
    weightNoPkFakeWeightResponse();

    $service = app(GarminSyncService::class);
    $service->syncWeightMeasurements('2026-01-01', '2026-01-01');
    $service->syncWeightMeasurements('2026-01-01', '2026-01-01');

    expect(WeightMeasurement::query()->count())->toBe(1);
});

it('does not duplicate an existing samplePk-keyed row for the same weigh-in', function () {
    Http::preventStrayRequests();
    weightNoPkConfigureGarmin();
    weightNoPkFakeWeightResponse();

    WeightMeasurement::factory()->create([
        'external_id' => '1767225699000',
        'garmin_sample_pk' => 1767225699000,
        'calendar_date' => '2026-01-01',
        'measured_at' => CarbonImmutable::createFromTimestampMsUTC(1767225600000),
        'weight_grams' => 74900,
        'source_type' => 'INDEX_SCALE',
    ]);

    app(GarminSyncService::class)->syncWeightMeasurements('2026-01-01', '2026-01-01');

    $row = WeightMeasurement::query()->sole();

    expect($row->external_id)->toBe('1767225699000')
        ->and($row->garmin_sample_pk)->toBe(1767225699000)
        ->and($row->source_type)->toBe('INDEX_SCALE')
        ->and($row->weight_grams)->toBe(75000);
});
