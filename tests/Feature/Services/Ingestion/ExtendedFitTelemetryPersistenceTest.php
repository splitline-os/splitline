<?php

use App\Models\Activity;
use App\Models\ActivityDerivedMetric;
use App\Models\GearItem;
use App\Services\Gear\GearService;
use App\Services\Ingestion\TelemetryPersistenceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Splitline\Core\Data\ActivityStreamData;
use Splitline\Core\Data\NormalizedActivity;

beforeEach(function () {
    config([
        'services.open_meteo.auto_sync' => false,
        'services.nominatim.auto_sync' => false,
    ]);
});

it('persists extended FIT stream collections and sensor analytics', function () {
    $activity = Activity::factory()->roadBiking()->create([
        'is_indoor' => true,
    ]);

    $workoutIntervals = [
        ['index' => 1, 'type' => 'active', 'duration_seconds' => 300.0, 'distance_meters' => 2500.0],
    ];
    $surfaceSegments = [
        ['surface' => 'paved', 'distance_meters' => 8000.0],
        ['surface' => 'unpaved', 'distance_meters' => 2000.0],
    ];
    $trailSections = [
        ['index' => 1, 'difficulty_tier' => 3, 'distance_meters' => 1500.0, 'jump_count' => 0],
    ];
    $events = [
        ['time' => 600.0, 'type' => 'pause'],
    ];
    $devices = [
        ['device_index' => 0, 'device_role' => 'recorder', 'manufacturer_name' => 'Garmin', 'serial_number' => 1111111111],
    ];
    $weatherSnapshots = [
        ['time' => 0.0, 'temperature_c' => 18.5, 'humidity_pct' => 62],
    ];
    $sensorAnalytics = [
        'cycling' => [
            'pedaling_seconds' => 540.0,
            'pedaling_pct' => 90.0,
            'coasting_pct' => 10.0,
        ],
        'sensor_quality' => [
            'recovery_hr_events' => [
                ['time' => 600.0, 'hr' => 122, 'drop_from_stop' => 32],
            ],
        ],
    ];

    $dto = new ActivityStreamData(
        workoutIntervals: $workoutIntervals,
        surfaceSegments: $surfaceSegments,
        trailSections: $trailSections,
        events: $events,
        devices: $devices,
        weatherSnapshots: $weatherSnapshots,
        sensorAnalytics: $sensorAnalytics,
    );

    $stream = app(TelemetryPersistenceService::class)->upsertStream($activity, $dto);
    $stream->refresh();
    $derived = ActivityDerivedMetric::query()->where('activity_id', $activity->id)->first();

    expect($stream->workout_intervals)->toEqual($workoutIntervals)
        ->and($stream->surface_segments)->toEqual($surfaceSegments)
        ->and($stream->trail_sections)->toEqual($trailSections)
        ->and($stream->events)->toEqual($events)
        ->and($stream->devices)->toEqual($devices)
        ->and($stream->weather_snapshots)->toEqual($weatherSnapshots)
        ->and($stream->parser_version)->toBe(TelemetryPersistenceService::TELEMETRY_PARSER_VERSION)
        ->and($derived?->sensor_analytics)->toEqual($sensorAnalytics);
});

it('merges FIT summary fallbacks and top-level powerCurve without overwriting existing provider values', function () {
    $activity = Activity::factory()->roadBiking()->create([
        'is_indoor' => true,
        'power_curve' => null,
        'unpaved_pct' => null,
        'grit' => null,
        'avg_flow' => null,
        'jump_count' => null,
        'left_balance' => null,
        'normalized_power' => 265.0,
        'tss' => null,
        'intensity_factor' => null,
        'ftp' => null,
        'threshold_power' => 295.0,
    ]);

    $dto = new ActivityStreamData(
        sessionSummary: [
            'water_consumed_ml' => 750,
            'calories_consumed' => 240,
            'recovery_time_hours' => 18.5,
            'unpaved_pct' => 20.0,
            'grit' => 12.4,
            'avg_flow' => 1.8,
            'jump_count' => 3,
            'left_balance' => 49.6,
            'normalized_power' => 240.0,
            'tss' => 74.5,
            'intensity_factor' => 0.86,
            'ftp' => 305.0,
            'threshold_power' => 280.0,
        ],
        powerCurve: [1 => 920.0, 5 => 780.0, 60 => 420.0, 300 => 315.0],
    );

    app(TelemetryPersistenceService::class)->upsertStream($activity, $dto);
    $activity->refresh();

    expect($activity->water_consumed_ml)->toBe(750)
        ->and($activity->calories_consumed)->toBe(240)
        ->and($activity->recovery_time_hours)->toBe(18.5)
        ->and($activity->unpaved_pct)->toBe(20.0)
        ->and($activity->grit)->toBe(12.4)
        ->and($activity->avg_flow)->toBe(1.8)
        ->and($activity->jump_count)->toBe(3)
        ->and($activity->left_balance)->toBe(49.6)
        ->and($activity->normalized_power)->toBe(265.0)
        ->and($activity->tss)->toBe(74.5)
        ->and($activity->intensity_factor)->toBe(0.86)
        ->and($activity->ftp)->toBe(305.0)
        ->and($activity->threshold_power)->toBe(295.0)
        ->and($activity->power_curve)->toEqual(['1' => 920, '5' => 780, '60' => 420, '300' => 315]);
});

it('auto-assigns device-matched gear on initial stream import and upgrades empty assignments on forced re-sync', function () {
    $matchedBike = GearItem::factory()->roadBike()->create([
        'name' => 'Canyon Aeroad',
        'sensor_serial' => '9001234567',
    ]);

    $retiredBike = GearItem::factory()->roadBike()->retired('2026-09-01')->create([
        'name' => 'Retired Road Bike',
        'sensor_serial' => '9999999999',
    ]);

    $activity = Activity::factory()->roadBiking()->create([
        'is_indoor' => true,
    ]);

    $dto = new ActivityStreamData(
        devices: [
            ['device_index' => 0, 'device_role' => 'recorder', 'manufacturer_name' => 'Garmin', 'serial_number' => 1111111111],
            ['device_index' => 1, 'device_role' => 'power_meter', 'manufacturer_name' => 'Favero', 'serial_number' => 9001234567],
            ['device_index' => 2, 'device_role' => 'speed', 'manufacturer_name' => 'Garmin', 'serial_number' => 9999999999],
        ],
    );

    $persistence = app(TelemetryPersistenceService::class);
    $persistence->upsertStream($activity, $dto);

    $attachedAfterImport = DB::table('activity_gear')
        ->where('activity_id', $activity->id)
        ->pluck('gear_item_id')
        ->all();

    expect($attachedAfterImport)->toBe([$matchedBike->id])
        ->and($attachedAfterImport)->not->toContain($retiredBike->id);

    // Clearing gear leaves the activity unassigned so forced stream re-sync can match sensors again
    app(GearService::class)->assignToActivity($activity, null);
    $persistence->upsertStream($activity, $dto);

    $attachedAfterResync = DB::table('activity_gear')
        ->where('activity_id', $activity->id)
        ->get(['gear_item_id', 'assignment_source']);

    expect($attachedAfterResync)->toHaveCount(1)
        ->and((int) $attachedAfterResync[0]->gear_item_id)->toBe($matchedBike->id)
        ->and($attachedAfterResync[0]->assignment_source)->toBe('sensor');
});

it('preserves FIT-populated fallback summary columns when Garmin upsertActivity re-syncs with nulls', function () {
    $persistence = app(TelemetryPersistenceService::class);
    $startedLocal = CarbonImmutable::parse('2026-11-20 07:30:00', 'Pacific/Auckland');
    $startedUtc = $startedLocal->setTimezone('UTC');

    $summaryDto = new NormalizedActivity(
        provider: 'garmin_personal',
        externalId: '9912345',
        name: 'Woodhill MTB Loop',
        activityTypeKey: 'mountain_biking',
        sportCategory: 'biking',
        sportDiscipline: 'mtb',
        isIndoor: true,
        startedAtLocal: $startedLocal,
        startedAtUtc: $startedUtc,
        distanceMeters: 24500.0,
        durationSeconds: 5100.0,
    );

    $activity = $persistence->upsertActivity($summaryDto, dispatchEnrichments: false);

    $streamDto = new ActivityStreamData(
        sessionSummary: [
            'grit' => 14.8,
            'avg_flow' => 2.1,
            'jump_count' => 5,
            'left_balance' => 48.9,
            'normalized_power' => 252.0,
            'tss' => 88.4,
            'intensity_factor' => 0.84,
            'ftp' => 300.0,
            'unpaved_pct' => 76.5,
        ],
    );

    $persistence->upsertStream($activity, $streamDto);

    // Re-sync Garmin activity summary where all fallback columns are null
    $resynced = $persistence->upsertActivity($summaryDto, dispatchEnrichments: false);

    expect($resynced->id)->toBe($activity->id)
        ->and($resynced->grit)->toBe(14.8)
        ->and($resynced->avg_flow)->toBe(2.1)
        ->and($resynced->jump_count)->toBe(5)
        ->and($resynced->left_balance)->toBe(48.9)
        ->and($resynced->normalized_power)->toBe(252.0)
        ->and($resynced->tss)->toBe(88.4)
        ->and($resynced->intensity_factor)->toBe(0.84)
        ->and($resynced->ftp)->toBe(300.0)
        ->and($resynced->unpaved_pct)->toBe(76.5);
});

it('upgrades default gear to sensor-matched gear during import and preserves manual overrides on forced stream re-sync', function () {
    $defaultBike = GearItem::factory()->roadBike()->defaultFor('road_biking')->create([
        'name' => 'Default Road Bike',
    ]);
    $sensorBike = GearItem::factory()->roadBike()->create([
        'name' => 'Power Meter Road Bike',
        'sensor_serial' => '9001234567',
    ]);
    $manualBike = GearItem::factory()->roadBike()->create([
        'name' => 'Manual Override Road Bike',
    ]);

    $persistence = app(TelemetryPersistenceService::class);
    $startedLocal = CarbonImmutable::parse('2026-11-21 06:45:00', 'Pacific/Auckland');
    $startedUtc = $startedLocal->setTimezone('UTC');

    $activity = $persistence->upsertActivity(new NormalizedActivity(
        provider: 'garmin_personal',
        externalId: '9912346',
        name: 'Tamaki Drive Intervals',
        activityTypeKey: 'road_biking',
        sportCategory: 'biking',
        sportDiscipline: 'road',
        isIndoor: true,
        startedAtLocal: $startedLocal,
        startedAtUtc: $startedUtc,
        distanceMeters: 42000.0,
        durationSeconds: 4500.0,
    ), dispatchEnrichments: false);

    expect(DB::table('activity_gear')->where('activity_id', $activity->id)->count())->toBe(1)
        ->and(DB::table('activity_gear')->where('activity_id', $activity->id)->value('gear_item_id'))->toBe($defaultBike->id)
        ->and(DB::table('activity_gear')->where('activity_id', $activity->id)->value('assignment_source'))->toBe('default');

    $streamDto = new ActivityStreamData(
        devices: [
            ['device_index' => 1, 'device_role' => 'power_meter', 'manufacturer_name' => 'Quarq', 'serial_number' => '9001234567'],
        ],
    );

    $persistence->upsertStream($activity, $streamDto);

    $afterStreamRows = DB::table('activity_gear')
        ->where('activity_id', $activity->id)
        ->get(['gear_item_id', 'assignment_source']);

    expect($afterStreamRows)->toHaveCount(1)
        ->and((int) $afterStreamRows[0]->gear_item_id)->toBe($sensorBike->id)
        ->and($afterStreamRows[0]->assignment_source)->toBe('sensor');

    // User manually overrides gear; forced stream re-sync must preserve the manual choice
    app(GearService::class)->assignToActivity($activity, $manualBike->id);
    $persistence->upsertStream($activity, $streamDto);

    $afterForcedResyncRows = DB::table('activity_gear')
        ->where('activity_id', $activity->id)
        ->get(['gear_item_id', 'assignment_source']);

    expect($afterForcedResyncRows)->toHaveCount(1)
        ->and((int) $afterForcedResyncRows[0]->gear_item_id)->toBe($manualBike->id)
        ->and($afterForcedResyncRows[0]->assignment_source)->toBe('manual');
});

it('stores null for empty extended stream arrays and preserves an existing activity power_curve', function () {
    $existingCurve = ['5' => 810, '60' => 450, '1200' => 295];

    $activity = Activity::factory()->roadBiking()->create([
        'is_indoor' => true,
        'power_curve' => $existingCurve,
    ]);

    $dto = new ActivityStreamData(
        powerCurve: [5 => 700.0, 60 => 390.0],
    );

    $stream = app(TelemetryPersistenceService::class)->upsertStream($activity, $dto);
    $stream->refresh();
    $activity->refresh();

    expect($stream->workout_intervals)->toBeNull()
        ->and($stream->surface_segments)->toBeNull()
        ->and($stream->trail_sections)->toBeNull()
        ->and($stream->events)->toBeNull()
        ->and($stream->devices)->toBeNull()
        ->and($stream->weather_snapshots)->toBeNull()
        ->and($activity->power_curve)->toEqual($existingCurve);
});
