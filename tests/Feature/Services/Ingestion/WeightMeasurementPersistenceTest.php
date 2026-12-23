<?php

use App\Models\WeightMeasurement;
use App\Services\Ingestion\TelemetryPersistenceService;
use Carbon\CarbonImmutable;
use Splitline\Core\Data\WeightMeasurementData;

function weightMeasurementDto(
    string $externalId,
    ?CarbonImmutable $measuredAt,
    int $weightGrams = 75000,
    ?string $sourceType = null,
    string $provider = 'garmin_personal',
): WeightMeasurementData {
    return new WeightMeasurementData(
        provider: $provider,
        externalId: $externalId,
        calendarDate: '2026-01-01',
        weightGrams: $weightGrams,
        measuredAt: $measuredAt,
        bmi: 22.5,
        bodyFatPct: 15.0,
        bodyWaterPct: 60.0,
        boneMassGrams: 3000,
        muscleMassGrams: 60000,
        sourceType: $sourceType,
    );
}

it('persists a weight measurement without samplePk using the synthetic timestampGMT identity', function () {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);

    expect(app(TelemetryPersistenceService::class)->upsertWeightMeasurement(
        weightMeasurementDto('timestampGMT:1767225600000', $measuredAt),
    ))->toBeTrue();

    $row = WeightMeasurement::query()->sole();

    expect($row->external_id)->toBe('timestampGMT:1767225600000')
        ->and($row->garmin_sample_pk)->toBeNull()
        ->and($row->source_type)->toBeNull()
        ->and($row->weight_grams)->toBe(75000)
        ->and($row->measured_at->getTimestamp())->toBe($measuredAt->getTimestamp());
});

it('persists a weight measurement with samplePk using the real external id', function () {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);

    app(TelemetryPersistenceService::class)->upsertWeightMeasurement(
        weightMeasurementDto('1767225699000', $measuredAt, sourceType: 'INDEX_SCALE'),
    );

    $row = WeightMeasurement::query()->sole();

    expect($row->external_id)->toBe('1767225699000')
        ->and($row->garmin_sample_pk)->toBe(1767225699000)
        ->and($row->source_type)->toBe('INDEX_SCALE');
});

it('is idempotent when re-syncing the same synthetic identity', function () {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);
    $persistence = app(TelemetryPersistenceService::class);

    $persistence->upsertWeightMeasurement(weightMeasurementDto('timestampGMT:1767225600000', $measuredAt));
    $persistence->upsertWeightMeasurement(weightMeasurementDto('timestampGMT:1767225600000', $measuredAt, weightGrams: 75100));

    expect(WeightMeasurement::query()->count())->toBe(1)
        ->and(WeightMeasurement::query()->sole()->weight_grams)->toBe(75100);
});

it('does not duplicate an existing samplePk row when re-fetched without samplePk', function () {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);

    WeightMeasurement::factory()->create([
        'external_id' => '1767225699000',
        'garmin_sample_pk' => 1767225699000,
        'calendar_date' => '2026-01-01',
        'measured_at' => $measuredAt,
        'weight_grams' => 74900,
        'source_type' => 'INDEX_SCALE',
    ]);

    app(TelemetryPersistenceService::class)->upsertWeightMeasurement(
        weightMeasurementDto('timestampGMT:1767225600000', $measuredAt),
    );

    $row = WeightMeasurement::query()->sole();

    expect($row->external_id)->toBe('1767225699000')
        ->and($row->garmin_sample_pk)->toBe(1767225699000)
        ->and($row->source_type)->toBe('INDEX_SCALE')
        ->and($row->weight_grams)->toBe(75000);
});

it('upgrades a synthetic row to the real samplePk when it returns later', function () {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);

    WeightMeasurement::factory()->create([
        'external_id' => 'timestampGMT:1767225600000',
        'garmin_sample_pk' => null,
        'calendar_date' => '2026-01-01',
        'measured_at' => $measuredAt,
        'weight_grams' => 74900,
        'source_type' => null,
    ]);

    app(TelemetryPersistenceService::class)->upsertWeightMeasurement(
        weightMeasurementDto('1767225699000', $measuredAt, sourceType: 'INDEX_SCALE'),
    );

    $row = WeightMeasurement::query()->sole();

    expect($row->external_id)->toBe('1767225699000')
        ->and($row->garmin_sample_pk)->toBe(1767225699000)
        ->and($row->source_type)->toBe('INDEX_SCALE');
});

it('preserves the stored source type when a re-sync omits it', function () {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);
    $persistence = app(TelemetryPersistenceService::class);

    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('1767225699000', $measuredAt, sourceType: 'INDEX_SCALE'),
    );
    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('1767225699000', $measuredAt),
    );

    expect(WeightMeasurement::query()->sole()->source_type)->toBe('INDEX_SCALE');
});

it('persists two genuine weigh-ins on the same day', function () {
    $persistence = app(TelemetryPersistenceService::class);

    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('timestampGMT:1767225600000', CarbonImmutable::createFromTimestampMsUTC(1767225600000)),
    );
    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('timestampGMT:1767229200000', CarbonImmutable::createFromTimestampMsUTC(1767229200000), weightGrams: 74800),
    );

    expect(WeightMeasurement::query()->count())->toBe(2);
});

it('does not merge two real samplePk weigh-ins sharing the same measured_at second', function () {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);
    $persistence = app(TelemetryPersistenceService::class);

    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('1767225699000', $measuredAt, weightGrams: 74900, sourceType: 'INDEX_SCALE'),
    );
    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('1767225699999', $measuredAt, weightGrams: 75100, sourceType: 'INDEX_SCALE'),
    );

    expect(WeightMeasurement::query()->count())->toBe(2)
        ->and(WeightMeasurement::query()->where('external_id', '1767225699000')->sole()->weight_grams)->toBe(74900)
        ->and(WeightMeasurement::query()->where('external_id', '1767225699999')->sole()->weight_grams)->toBe(75100);
});

it('does not hit the unique constraint when both synthetic and real rows already exist', function (string $first) {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);
    $persistence = app(TelemetryPersistenceService::class);

    $rows = [
        'synthetic' => [
            'external_id' => 'timestampGMT:1767225600000',
            'garmin_sample_pk' => null,
            'calendar_date' => '2026-01-01',
            'measured_at' => $measuredAt,
            'weight_grams' => 74900,
            'source_type' => null,
        ],
        'real' => [
            'external_id' => '1767225699000',
            'garmin_sample_pk' => 1767225699000,
            'calendar_date' => '2026-01-01',
            'measured_at' => $measuredAt,
            'weight_grams' => 74910,
            'source_type' => 'INDEX_SCALE',
        ],
    ];

    WeightMeasurement::factory()->create($rows[$first]);
    WeightMeasurement::factory()->create($rows[$first === 'synthetic' ? 'real' : 'synthetic']);

    // Real samplePk re-sync: must update the real row, not upgrade the synthetic one.
    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('1767225699000', $measuredAt, weightGrams: 75000, sourceType: 'INDEX_SCALE'),
    );

    expect(WeightMeasurement::query()->count())->toBe(2)
        ->and(WeightMeasurement::query()->where('external_id', '1767225699000')->sole()->weight_grams)->toBe(75000)
        ->and(WeightMeasurement::query()->where('external_id', 'timestampGMT:1767225600000')->sole()->weight_grams)->toBe(74900);

    // Synthetic re-sync: must update the real row, not create a duplicate.
    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('timestampGMT:1767225600000', $measuredAt, weightGrams: 75050),
    );

    expect(WeightMeasurement::query()->count())->toBe(2)
        ->and(WeightMeasurement::query()->where('external_id', '1767225699000')->sole()->weight_grams)->toBe(75050)
        ->and(WeightMeasurement::query()->where('external_id', '1767225699000')->sole()->source_type)->toBe('INDEX_SCALE');
})->with([['synthetic'], ['real']]);

it('does not reconcile a numeric external ID from another provider at the same instant', function () {
    $measuredAt = CarbonImmutable::createFromTimestampMsUTC(1767225600000);
    $persistence = app(TelemetryPersistenceService::class);

    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('1767225699000', $measuredAt, weightGrams: 74900, sourceType: 'INDEX_SCALE'),
    );

    $persistence->upsertWeightMeasurement(
        weightMeasurementDto('1767225699000', $measuredAt, weightGrams: 75100, provider: 'fit_file_import'),
    );

    expect(WeightMeasurement::query()->count())->toBe(2)
        ->and(WeightMeasurement::query()->where('provider', 'garmin_personal')->sole()->weight_grams)->toBe(74900)
        ->and(WeightMeasurement::query()->where('provider', 'garmin_personal')->sole()->garmin_sample_pk)->toBe(1767225699000)
        ->and(WeightMeasurement::query()->where('provider', 'fit_file_import')->sole()->weight_grams)->toBe(75100)
        ->and(WeightMeasurement::query()->where('provider', 'fit_file_import')->sole()->garmin_sample_pk)->toBeNull();
});

it('rejects a weight measurement with an invalid weight', function () {
    expect(app(TelemetryPersistenceService::class)->upsertWeightMeasurement(
        weightMeasurementDto('timestampGMT:1767225600000', CarbonImmutable::createFromTimestampMsUTC(1767225600000), weightGrams: 0),
    ))->toBeFalse();

    expect(WeightMeasurement::query()->count())->toBe(0);
});
