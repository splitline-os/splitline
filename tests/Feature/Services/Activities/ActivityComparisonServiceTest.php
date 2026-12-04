<?php

use App\Models\Activity;
use App\Models\ActivityDerivedMetric;
use App\Models\ActivityRouteFingerprint;
use App\Models\ActivityStream;
use App\Models\ActivityWeather;
use App\Models\BestEffort;
use App\Models\RouteCluster;
use App\Services\Activities\ActivityComparisonService;
use App\Support\AppSettings;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;

function makeDistanceSeries(float $totalDistance, float $speedMps, int $baseHr, ?float $basePower = null, float $startAlt = 10.0, float $grade = 0.01): array
{
    $points = [];
    $steps = 20;

    for ($i = 0; $i <= $steps; $i++) {
        $distance = ($totalDistance * $i) / $steps;
        $time = $distance / $speedMps;

        $points[] = [
            'time' => round($time, 2),
            'distance' => round($distance, 2),
            'speed' => $speedMps,
            'gap_speed' => round($speedMps * 1.02, 3),
            'hr' => $baseHr + $i,
            'power' => $basePower !== null ? $basePower + ($i * 2.0) : null,
            'altitude' => round($startAlt + ($distance * $grade), 1),
            'cadence' => 176.0,
        ];
    }

    return $points;
}

it('aligns distance-indexed telemetry and computes Ghost Pacer time deltas accurately', function () {
    $baseline = Activity::factory()->create([
        'name' => 'Baseline 10K',
        'sport_category' => 'running',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3000.0,
        'avg_speed' => 3.333,
        'avg_hr' => 155,
    ]);

    // Faster challenger (4.0 m/s -> 250s/km vs baseline 300s/km) over 8km
    $faster = Activity::factory()->create([
        'name' => 'Fast 8K',
        'sport_category' => 'running',
        'distance_meters' => 8000.0,
        'duration_seconds' => 2000.0,
        'avg_speed' => 4.0,
        'avg_hr' => 165,
    ]);

    // Slower challenger (2.5 m/s -> 400s/km) over 10km
    $slower = Activity::factory()->create([
        'name' => 'Easy 10K',
        'sport_category' => 'running',
        'distance_meters' => 10000.0,
        'duration_seconds' => 4000.0,
        'avg_speed' => 2.5,
        'avg_hr' => 140,
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $baseline->id,
        'series' => makeDistanceSeries(10000.0, 1000.0 / 300.0, 145),
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $faster->id,
        'series' => makeDistanceSeries(8000.0, 4.0, 155),
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $slower->id,
        'series' => makeDistanceSeries(10000.0, 2.5, 132),
    ]);

    $result = app(ActivityComparisonService::class)->compare(
        "{$baseline->id},{$faster->id},{$slower->id}",
        'distance',
    );

    expect($result['align'])->toBe('distance')
        ->and($result['fallback_reason'])->toBeNull()
        ->and($result['selected_ids'])->toBe([$baseline->id, $faster->id, $slower->id])
        ->and($result['aligned']['can_align_distance'])->toBeTrue()
        ->and($result['aligned']['axis_max'])->toBe(8000.0)
        ->and($result['aligned']['bins'])->toHaveCount(ActivityComparisonService::SAMPLE_BINS)
        ->and($result['aligned']['bins'][0])->toBe(0.0)
        ->and($result['aligned']['bins'][ActivityComparisonService::SAMPLE_BINS - 1])->toBe(8000.0)
        ->and($result['aligned']['has_speed'])->toBeTrue()
        ->and($result['aligned']['has_gap'])->toBeTrue()
        ->and($result['aligned']['has_hr'])->toBeTrue()
        ->and($result['aligned']['has_altitude'])->toBeTrue();

    $baselineSeries = $result['aligned']['series'][0];
    $fasterSeries = $result['aligned']['series'][1];
    $slowerSeries = $result['aligned']['series'][2];

    // At 8000m: baseline = 2400s, faster = 2000s (-400s ahead), slower = 3200s (+800s behind)
    $lastIdx = ActivityComparisonService::SAMPLE_BINS - 1;

    expect($baselineSeries['time_delta_seconds'][0])->toBe(0.0)
        ->and($baselineSeries['time_delta_seconds'][$lastIdx])->toBe(0.0)
        ->and($fasterSeries['time_delta_seconds'][0])->toBe(0.0)
        ->and($fasterSeries['time_delta_seconds'][$lastIdx])->toBe(-400.0)
        ->and($fasterSeries['summary']['final_time_delta_seconds'])->toBe(-400.0)
        ->and($slowerSeries['time_delta_seconds'][$lastIdx])->toBe(800.0)
        ->and($slowerSeries['summary']['final_time_delta_seconds'])->toBe(800.0);
});

it('falls back to time alignment when activities lack distance streams and computes distance deltas when available', function () {
    $a = Activity::factory()->indoor()->create([
        'name' => 'Indoor Trainer A',
        'sport_category' => 'biking',
        'distance_meters' => 0.0,
        'duration_seconds' => 1200.0,
    ]);

    $b = Activity::factory()->indoor()->create([
        'name' => 'Indoor Trainer B',
        'sport_category' => 'biking',
        'distance_meters' => 0.0,
        'duration_seconds' => 900.0,
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $a->id,
        'series' => [
            ['time' => 0, 'distance' => null, 'hr' => 130, 'power' => 200, 'speed' => null, 'altitude' => null, 'cadence' => 88],
            ['time' => 600, 'distance' => null, 'hr' => 148, 'power' => 230, 'speed' => null, 'altitude' => null, 'cadence' => 90],
            ['time' => 1200, 'distance' => null, 'hr' => 160, 'power' => 250, 'speed' => null, 'altitude' => null, 'cadence' => 92],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $b->id,
        'series' => [
            ['time' => 0, 'distance' => null, 'hr' => 128, 'power' => 210, 'speed' => null, 'altitude' => null, 'cadence' => 86],
            ['time' => 450, 'distance' => null, 'hr' => 152, 'power' => 245, 'speed' => null, 'altitude' => null, 'cadence' => 89],
            ['time' => 900, 'distance' => null, 'hr' => 166, 'power' => 265, 'speed' => null, 'altitude' => null, 'cadence' => 91],
        ],
    ]);

    $result = app(ActivityComparisonService::class)->compare([$a->id, $b->id], 'distance');

    expect($result['align'])->toBe('time')
        ->and($result['requested_align'])->toBe('distance')
        ->and($result['fallback_reason'])->toBe('missing_distance_stream')
        ->and($result['aligned']['can_align_distance'])->toBeFalse()
        ->and($result['aligned']['axis_max'])->toBe(900.0)
        ->and($result['aligned']['has_power'])->toBeTrue()
        ->and($result['aligned']['has_hr'])->toBeTrue();

    // At t = 900s (last bin), Activity A power interpolates between 600s (230W) and 1200s (250W) -> 240W
    $lastIdx = ActivityComparisonService::SAMPLE_BINS - 1;
    expect($result['aligned']['series'][0]['power'][$lastIdx])->toBe(240.0)
        ->and($result['aligned']['series'][1]['power'][$lastIdx])->toBe(265.0);
});

it('supports explicit time alignment with distance delta calculations', function () {
    $a = Activity::factory()->create(['distance_meters' => 5000.0, 'duration_seconds' => 1500.0]);
    $b = Activity::factory()->create(['distance_meters' => 6000.0, 'duration_seconds' => 1500.0]);

    ActivityStream::factory()->create([
        'activity_id' => $a->id,
        'series' => makeDistanceSeries(5000.0, 5000.0 / 1500.0, 145),
    ]);
    ActivityStream::factory()->create([
        'activity_id' => $b->id,
        'series' => makeDistanceSeries(6000.0, 6000.0 / 1500.0, 152),
    ]);

    $result = app(ActivityComparisonService::class)->compare([$a->id, $b->id], 'time');
    $lastIdx = ActivityComparisonService::SAMPLE_BINS - 1;

    expect($result['align'])->toBe('time')
        ->and($result['fallback_reason'])->toBeNull()
        ->and($result['aligned']['can_align_distance'])->toBeTrue()
        ->and($result['aligned']['axis_max'])->toBe(1500.0)
        ->and($result['aligned']['series'][1]['distance_delta_meters'][$lastIdx])->toBe(1000.0)
        ->and($result['aligned']['series'][1]['summary']['final_distance_delta_meters'])->toBe(1000.0);
});

it('builds aligned kilometer splits diff across activities with varying split counts', function () {
    $base = Activity::factory()->create(['name' => 'Base Run']);
    $other = Activity::factory()->create(['name' => 'Faster Run']);

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'km_splits' => [
            [
                'km' => 1,
                'distance_meters' => 1000.0,
                'duration_seconds' => 300.0,
                'avg_speed' => 3.333,
                'pace_seconds_per_km' => 300.0,
                'gap_seconds_per_km' => 295.0,
                'avg_hr' => 148,
                'avg_power' => null,
                'elevation_gain' => 12.0,
                'elevation_loss' => 4.0,
            ],
            [
                'km' => 2,
                'distance_meters' => 1000.0,
                'duration_seconds' => 310.0,
                'avg_speed' => 3.226,
                'pace_seconds_per_km' => 310.0,
                'gap_seconds_per_km' => 302.0,
                'avg_hr' => 155,
                'avg_power' => null,
                'elevation_gain' => 5.0,
                'elevation_loss' => 15.0,
            ],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $other->id,
        'km_splits' => [
            [
                'km' => 1,
                'distance_meters' => 1000.0,
                'duration_seconds' => 285.0,
                'avg_speed' => 3.509,
                'pace_seconds_per_km' => 285.0,
                'gap_seconds_per_km' => 282.0,
                'avg_hr' => 154,
                'avg_power' => null,
                'elevation_gain' => 10.0,
                'elevation_loss' => 4.0,
            ],
            [
                'km' => 2,
                'distance_meters' => 1000.0,
                'duration_seconds' => 318.0,
                'avg_speed' => 3.145,
                'pace_seconds_per_km' => 318.0,
                'gap_seconds_per_km' => 312.0,
                'avg_hr' => 160,
                'avg_power' => null,
                'elevation_gain' => 6.0,
                'elevation_loss' => 14.0,
            ],
            [
                'km' => 3,
                'distance_meters' => 420.0,
                'duration_seconds' => 126.0,
                'avg_speed' => 3.333,
                'pace_seconds_per_km' => 300.0,
                'gap_seconds_per_km' => null,
                'avg_hr' => 162,
                'avg_power' => null,
                'elevation_gain' => 2.0,
                'elevation_loss' => 1.0,
            ],
        ],
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $other->id]);

    expect($result['splits'])->toHaveCount(3)
        ->and($result['splits'][0]['split_index'])->toBe(1)
        ->and($result['splits'][0]['entries'][0]['elevation_delta'])->toBe(8.0)
        ->and($result['splits'][0]['entries'][0]['time_delta_seconds'])->toBeNull()
        ->and($result['splits'][0]['entries'][1]['time_delta_seconds'])->toBe(-15.0)
        ->and($result['splits'][0]['entries'][1]['hr_delta'])->toBe(6)
        ->and($result['splits'][1]['entries'][1]['time_delta_seconds'])->toBe(8.0)
        ->and($result['splits'][1]['entries'][0]['elevation_delta'])->toBe(-10.0)
        ->and($result['splits'][2]['entries'][0]['duration_seconds'])->toBeNull()
        ->and($result['splits'][2]['entries'][1]['is_partial'])->toBeTrue()
        ->and($result['splits'][2]['entries'][1]['time_delta_seconds'])->toBeNull();
});

it('computes headline KPI and weather diffs relative to baseline', function () {
    $base = Activity::factory()->roadBiking()->create([
        'name' => 'Cool Ride',
        'distance_meters' => 40000.0,
        'duration_seconds' => 4800.0,
        'avg_speed' => 8.333,
        'avg_hr' => 148,
        'avg_power' => 220.0,
        'normalized_power' => 235.0,
    ]);

    $challenger = Activity::factory()->roadBiking()->create([
        'name' => 'Hot Windy Ride',
        'distance_meters' => 40500.0,
        'duration_seconds' => 4620.0,
        'avg_speed' => 8.766,
        'avg_hr' => 156,
        'avg_power' => 238.5,
        'normalized_power' => 252.0,
    ]);

    ActivityWeather::factory()->create([
        'activity_id' => $base->id,
        'condition' => 'Clear',
        'temperature_c' => 14.0,
        'wind_speed_kmh' => 10.0,
        'headwind_pct' => 25.0,
        'tailwind_pct' => 45.0,
        'avg_effective_wind_kmh' => 3.2,
    ]);

    ActivityWeather::factory()->create([
        'activity_id' => $challenger->id,
        'condition' => 'Windy',
        'temperature_c' => 22.5,
        'wind_speed_kmh' => 24.5,
        'headwind_pct' => 60.0,
        'tailwind_pct' => 15.0,
        'avg_effective_wind_kmh' => -7.8,
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $challenger->id]);

    expect($result['activities'][0]['is_baseline'])->toBeTrue()
        ->and($result['activities'][0]['deltas'])->toBeNull()
        ->and($result['activities'][1]['is_baseline'])->toBeFalse()
        ->and($result['activities'][1]['deltas']['duration_delta_s'])->toBe(-180.0)
        ->and($result['activities'][1]['deltas']['distance_delta_m'])->toBe(500.0)
        ->and($result['activities'][1]['deltas']['speed_delta'])->toBe(0.433)
        ->and($result['activities'][1]['deltas']['hr_delta'])->toBe(8)
        ->and($result['activities'][1]['deltas']['power_delta'])->toBe(18.5)
        ->and($result['activities'][1]['deltas']['temp_delta_c'])->toBe(8.5)
        ->and($result['activities'][1]['deltas']['wind_delta_kmh'])->toBe(14.5)
        ->and($result['activities'][1]['deltas']['effective_wind_delta_kmh'])->toBe(-11.0);
});

it('preserves requested order, deduplicates, ignores invalid IDs, and caps at 3 activities', function () {
    $a = Activity::factory()->create(['name' => 'A']);
    $b = Activity::factory()->create(['name' => 'B']);
    $c = Activity::factory()->create(['name' => 'C']);
    $d = Activity::factory()->create(['name' => 'D']);

    $result = app(ActivityComparisonService::class)->compare(
        "abc, -5, {$c->id}, {$a->id}, {$c->id}, {$d->id}, {$b->id}",
    );

    expect($result['selected_ids'])->toBe([$c->id, $a->id, $d->id])
        ->and(array_column($result['activities'], 'name'))->toBe(['C', 'A', 'D']);
});

it('handles empty and single-activity states with sport-filtered candidates', function () {
    $run1 = Activity::factory()->create([
        'name' => 'Run 1',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-20 07:00:00'),
    ]);
    $run2 = Activity::factory()->create([
        'name' => 'Run 2',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-19 07:00:00'),
    ]);
    $bike = Activity::factory()->roadBiking()->create([
        'name' => 'Bike 1',
        'started_at_local' => CarbonImmutable::parse('2026-11-21 07:00:00'),
    ]);

    $service = app(ActivityComparisonService::class);

    // Empty state returns candidates across all sports
    $empty = $service->compare(null);
    expect($empty['activities'])->toBeEmpty()
        ->and($empty['aligned']['bins'])->toBeEmpty()
        ->and($empty['splits'])->toBeEmpty()
        ->and(array_column($empty['candidates'], 'id'))->toBe([$bike->id, $run1->id, $run2->id]);

    // Single activity state filters candidates to same sport_category and excludes selected
    $single = $service->compare((string) $run1->id);
    expect($single['selected_ids'])->toBe([$run1->id])
        ->and($single['activities'])->toHaveCount(1)
        ->and($single['activities'][0]['is_baseline'])->toBeTrue()
        ->and($single['aligned']['bins'])->toBeEmpty()
        ->and(array_column($single['candidates'], 'id'))->toBe([$run2->id]);
});

it('compares pace instead of raw duration when final splits are partial', function () {
    $base = Activity::factory()->create();
    $other = Activity::factory()->create();

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'km_splits' => [
            ['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 300.0, 'avg_hr' => 150],
            ['km' => 2, 'distance_meters' => 1000.0, 'duration_seconds' => 300.0, 'avg_hr' => 152],
            ['km' => 3, 'distance_meters' => 300.0, 'duration_seconds' => 90.0, 'avg_hr' => 155],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $other->id,
        'km_splits' => [
            ['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 290.0, 'avg_hr' => 151],
            // Partial vs full baseline split: 500m at 280s/km pace
            ['km' => 2, 'distance_meters' => 500.0, 'duration_seconds' => 140.0, 'avg_hr' => 154],
            // Both partial: 800m at 290s/km vs baseline 300m at 300s/km
            ['km' => 3, 'distance_meters' => 800.0, 'duration_seconds' => 232.0, 'avg_hr' => 158],
        ],
    ]);

    $splits = app(ActivityComparisonService::class)->compare([$base->id, $other->id])['splits'];

    expect($splits[0]['entries'][1]['time_delta_seconds'])->toBe(-10.0)
        ->and($splits[0]['entries'][1]['time_delta_basis'])->toBe('duration')
        ->and($splits[1]['entries'][1]['time_delta_seconds'])->toBe(-20.0)
        ->and($splits[1]['entries'][1]['time_delta_basis'])->toBe('pace')
        ->and($splits[2]['entries'][0]['is_partial'])->toBeTrue()
        ->and($splits[2]['entries'][1]['is_partial'])->toBeTrue()
        ->and($splits[2]['entries'][1]['time_delta_seconds'])->toBe(-10.0)
        ->and($splits[2]['entries'][1]['time_delta_basis'])->toBe('pace')
        ->and($splits[2]['entries'][0]['time_delta_basis'])->toBeNull();
});

it('falls back to split position when stored km numbers are missing or duplicated', function () {
    $base = Activity::factory()->create();
    $other = Activity::factory()->create();

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'km_splits' => [
            ['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 300.0],
            ['distance_meters' => 1000.0, 'duration_seconds' => 310.0],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $other->id,
        'km_splits' => [
            ['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 295.0],
            ['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 305.0],
        ],
    ]);

    $splits = app(ActivityComparisonService::class)->compare([$base->id, $other->id])['splits'];

    expect($splits)->toHaveCount(2)
        ->and($splits[0]['entries'][1]['time_delta_seconds'])->toBe(-5.0)
        ->and($splits[1]['entries'][0]['duration_seconds'])->toBe(310.0)
        ->and($splits[1]['entries'][1]['time_delta_seconds'])->toBe(-5.0);
});

it('builds mile splits from distance streams for imperial users', function () {
    app(AppSettings::class)->set('unit_system', 'imperial');

    $base = Activity::factory()->create();
    $other = Activity::factory()->create();

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => makeDistanceSeries(3500.0, 4.0, 140),
        'km_splits' => [['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 250.0]],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $other->id,
        'series' => makeDistanceSeries(3400.0, 3.5, 140),
        'km_splits' => [['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 285.7]],
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $other->id]);
    $splits = $result['splits'];

    // Mile 1: 1609.344m at 4.0 m/s = 402.3s vs 3.5 m/s = 459.8s (+57.5s)
    // Mile 3 is partial for both (281m vs 181m), so the delta is per-mile pace: same +57.5s
    expect($result['split_unit'])->toBe('mi')
        ->and($splits)->toHaveCount(3)
        ->and($splits[0]['label'])->toBe('Mi 1')
        ->and($splits[0]['entries'][0]['distance_meters'])->toBe(1609.3)
        ->and($splits[0]['entries'][0]['duration_seconds'])->toEqualWithDelta(402.3, 0.2)
        ->and($splits[0]['entries'][0]['pace_seconds_per_km'])->toEqualWithDelta(250.0, 0.2)
        ->and($splits[0]['entries'][1]['time_delta_seconds'])->toEqualWithDelta(57.5, 0.2)
        ->and($splits[0]['entries'][1]['time_delta_basis'])->toBe('duration')
        ->and($splits[0]['entries'][0]['is_partial'])->toBeFalse()
        ->and($splits[2]['entries'][0]['is_partial'])->toBeTrue()
        ->and($splits[2]['entries'][0]['distance_meters'])->toEqualWithDelta(281.3, 0.2)
        ->and($splits[2]['entries'][1]['time_delta_basis'])->toBe('pace')
        ->and($splits[2]['entries'][1]['time_delta_seconds'])->toEqualWithDelta(57.5, 0.3);
});

it('keeps stored km splits for imperial users when an activity lacks a distance stream', function () {
    app(AppSettings::class)->set('unit_system', 'imperial');

    $base = Activity::factory()->create();
    $other = Activity::factory()->create();

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => makeDistanceSeries(3500.0, 4.0, 140),
        'km_splits' => [['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 250.0]],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $other->id,
        'series' => [],
        'km_splits' => [['km' => 1, 'distance_meters' => 1000.0, 'duration_seconds' => 260.0]],
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $other->id]);

    expect($result['split_unit'])->toBe('km')
        ->and($result['splits'])->toHaveCount(1)
        ->and($result['splits'][0]['label'])->toBe('Km 1')
        ->and($result['splits'][0]['entries'][1]['time_delta_seconds'])->toBe(10.0);
});

it('includes stopped time in the distance-aligned ghost gap and ignores backwards distance steps', function () {
    $base = Activity::factory()->create();
    $paused = Activity::factory()->create();

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => [
            ['time' => 0, 'distance' => 0],
            ['time' => 500, 'distance' => 2000],
            ['time' => 1000, 'distance' => 4000],
        ],
    ]);

    // Same 4 m/s pace, but a 120s stop at 2000m and a GPS glitch stepping back to 1995m
    ActivityStream::factory()->create([
        'activity_id' => $paused->id,
        'series' => [
            ['time' => 0, 'distance' => 0],
            ['time' => 487.5, 'distance' => 1950],
            ['time' => 500, 'distance' => 2000],
            ['time' => 560, 'distance' => 1995],
            ['time' => 620, 'distance' => 2000],
            ['time' => 1120, 'distance' => 4000],
        ],
    ]);

    $series = app(ActivityComparisonService::class)
        ->compare([$base->id, $paused->id], 'distance')['aligned']['series'][1];

    // Bin 39 sits at ~981m, before the stop
    expect($series['time_delta_seconds'][39])->toBe(0.0)
        ->and($series['time_delta_seconds'][ActivityComparisonService::SAMPLE_BINS - 1])->toBe(120.0)
        ->and($series['summary']['final_time_delta_seconds'])->toBe(120.0);
});

it('aligns from the first sample with distance when leading distance values are missing', function () {
    $base = Activity::factory()->create();
    $lateLock = Activity::factory()->create();

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => [
            ['time' => 0, 'distance' => 0],
            ['time' => 1000, 'distance' => 4000],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $lateLock->id,
        'series' => [
            ['time' => 0, 'distance' => null],
            ['time' => 10, 'distance' => null],
            ['time' => 20, 'distance' => 0],
            ['time' => 1020, 'distance' => 4000],
        ],
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $lateLock->id], 'distance');
    $series = $result['aligned']['series'][1];

    expect($result['aligned']['axis_max'])->toBe(4000.0)
        ->and($series['elapsed_seconds'][0])->toBe(20.0)
        ->and($series['time_delta_seconds'][0])->toBe(20.0)
        ->and($series['summary']['final_time_delta_seconds'])->toBe(20.0);
});

it('normalises columnar stream series', function () {
    $base = Activity::factory()->create();
    $columnar = Activity::factory()->create();

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => [
            ['time' => 0, 'distance' => 0, 'hr' => 140],
            ['time' => 1000, 'distance' => 4000, 'hr' => 160],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $columnar->id,
        'series' => [
            'time' => [0, 530, 1060],
            'distance' => [0, 2000, 4000],
            'hr' => [142, 152, 162],
        ],
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $columnar->id]);
    $series = $result['aligned']['series'][1];

    expect($result['activities'][1]['has_streams'])->toBeTrue()
        ->and($series['hr'][0])->toBe(142.0)
        ->and($series['summary']['final_time_delta_seconds'])->toBe(60.0);
});

it('rebases epoch timestamps to elapsed seconds', function () {
    $base = Activity::factory()->create();
    $epoch = Activity::factory()->create();
    $start = 1_763_000_000;

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => [
            ['time' => 0, 'distance' => 0],
            ['time' => 1000, 'distance' => 4000],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $epoch->id,
        'series' => [
            ['time' => $start, 'distance' => 0],
            ['time' => $start + 1060, 'distance' => 4000],
        ],
    ]);

    $series = app(ActivityComparisonService::class)
        ->compare([$base->id, $epoch->id])['aligned']['series'][1];

    expect($series['elapsed_seconds'][0])->toBe(0.0)
        ->and($series['summary']['final_time_delta_seconds'])->toBe(60.0);
});

it('keeps aligning the remaining activities when one of three has no stream', function () {
    $base = Activity::factory()->create();
    $noStream = Activity::factory()->create();
    $slower = Activity::factory()->create();

    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => makeDistanceSeries(5000.0, 4.0, 140),
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $slower->id,
        'series' => makeDistanceSeries(4000.0, 3.2, 140),
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $noStream->id, $slower->id]);
    $aligned = $result['aligned'];
    $lastIdx = ActivityComparisonService::SAMPLE_BINS - 1;

    // At 4000m: baseline 1000s vs slower 1250s
    expect($result['align'])->toBe('distance')
        ->and($result['activities'][1]['has_streams'])->toBeFalse()
        ->and($aligned['axis_max'])->toBe(4000.0)
        ->and($aligned['series'][1]['has_stream'])->toBeFalse()
        ->and($aligned['series'][1]['time_delta_seconds'])->each->toBeNull()
        ->and($aligned['series'][1]['summary']['final_time_delta_seconds'])->toBeNull()
        ->and($aligned['series'][2]['time_delta_seconds'][$lastIdx])->toBe(250.0);
});

it('falls back to distance alignment when time alignment is impossible', function () {
    $a = Activity::factory()->create();
    $b = Activity::factory()->create();

    foreach ([$a, $b] as $activity) {
        ActivityStream::factory()->create([
            'activity_id' => $activity->id,
            'series' => [
                ['time' => 0, 'distance' => 0],
                ['time' => 0, 'distance' => 1000],
            ],
        ]);
    }

    $result = app(ActivityComparisonService::class)->compare([$a->id, $b->id], 'time');

    expect($result['align'])->toBe('distance')
        ->and($result['requested_align'])->toBe('time')
        ->and($result['fallback_reason'])->toBe('missing_time_stream')
        ->and($result['aligned']['axis_max'])->toBe(1000.0);
});

it('slices best-effort windows and rebases distance and time to zero even with warm-up offsets', function () {
    $base = Activity::factory()->create([
        'name' => 'Base 6K',
        'sport_category' => 'running',
        'distance_meters' => 6000.0,
        'duration_seconds' => 1920.0,
        'avg_speed' => 3.125,
        'avg_hr' => 154,
    ]);

    $pr = Activity::factory()->create([
        'name' => 'Warm-up + 5K PR',
        'sport_category' => 'running',
        'distance_meters' => 5600.0,
        'duration_seconds' => 1740.0,
        'avg_speed' => 3.218,
        'avg_hr' => 170,
    ]);

    // Baseline: steady 320s/km across 6000m (5K = 1600s from 0m to 5000m)
    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => makeDistanceSeries(6000.0, 1000.0 / 320.0, 145),
    ]);

    // Challenger: 600m slow warm-up (240s @ 2.5 m/s), then 5000m fast at 300s/km (1500s)
    $prPoints = [
        ['time' => 0.0, 'distance' => 0.0, 'speed' => 2.5, 'hr' => 130, 'altitude' => 10.0],
        ['time' => 240.0, 'distance' => 600.0, 'speed' => 1000.0 / 300.0, 'hr' => 162, 'altitude' => 10.0],
    ];
    for ($km = 1; $km <= 5; $km++) {
        $prPoints[] = [
            'time' => 240.0 + ($km * 300.0),
            'distance' => 600.0 + ($km * 1000.0),
            'speed' => 1000.0 / 300.0,
            'hr' => 165 + $km,
            'altitude' => 10.0 + ($km * 2.0),
        ];
    }

    ActivityStream::factory()->create([
        'activity_id' => $pr->id,
        'series' => $prPoints,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $base->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1600.0,
        'start_offset_seconds' => 0.0,
        'avg_hr' => 154,
        'start_distance_meters' => 0.0,
        'end_distance_meters' => 5000.0,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $pr->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1500.0,
        'start_offset_seconds' => 240.0,
        'avg_hr' => 170,
        'start_distance_meters' => 600.0,
        'end_distance_meters' => 5600.0,
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $pr->id], 'effort', '5k');
    $lastIdx = ActivityComparisonService::SAMPLE_BINS - 1;

    // Warm-up stripped: at 5000m, baseline took 1600s and PR took 1500s -> -100s ahead
    expect($result['align'])->toBe('effort')
        ->and($result['fallback_reason'])->toBeNull()
        ->and($result['aligned']['axis_max'])->toBe(5000.0)
        ->and($result['aligned']['series'][0]['elapsed_seconds'][0])->toBe(0.0)
        ->and($result['aligned']['series'][1]['elapsed_seconds'][0])->toBe(0.0)
        ->and($result['aligned']['series'][1]['time_delta_seconds'][$lastIdx])->toBe(-100.0)
        ->and($result['aligned']['series'][1]['summary']['final_time_delta_seconds'])->toBe(-100.0)
        ->and($result['splits'])->toHaveCount(5)
        ->and($result['splits'][0]['entries'][1]['time_delta_seconds'])->toBe(-20.0);
});

it('falls back to distance alignment when requested effort is not shared across activities', function () {
    $a = Activity::factory()->create(['distance_meters' => 5000.0]);
    $b = Activity::factory()->create(['distance_meters' => 3000.0]);

    ActivityStream::factory()->create(['activity_id' => $a->id, 'series' => makeDistanceSeries(5000.0, 3.5, 150)]);
    ActivityStream::factory()->create(['activity_id' => $b->id, 'series' => makeDistanceSeries(3000.0, 3.5, 150)]);

    BestEffort::factory()->create([
        'activity_id' => $a->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1428.0,
        'start_distance_meters' => 0.0,
        'end_distance_meters' => 5000.0,
    ]);

    $result = app(ActivityComparisonService::class)->compare([$a->id, $b->id], 'effort', '5k');

    expect($result['align'])->toBe('distance')
        ->and($result['fallback_reason'])->toBe('missing_shared_effort')
        ->and($result['active_effort'])->toBeNull()
        ->and($result['shared_efforts'])->toBe([]);
});

it('computes unified efficiency factor on a consistent basis and exposes decoupling deltas', function () {
    // 2026 run with wrist power vs 2021 run without power -> must use unified speed basis (m/min/bpm)
    $run2026 = Activity::factory()->create([
        'sport_category' => 'running',
        'avg_speed' => 3.0,
        'avg_hr' => 150,
        'avg_power' => 360.0,
        'normalized_power' => 365.0,
    ]);

    $run2021 = Activity::factory()->create([
        'sport_category' => 'running',
        'avg_speed' => 3.2,
        'avg_hr' => 170,
        'avg_power' => null,
        'normalized_power' => null,
    ]);

    ActivityDerivedMetric::factory()->create([
        'activity_id' => $run2026->id,
        'decoupling_pct' => 4.2,
        'decoupling_metric' => 'speed',
        'decoupling_rating' => 'well_coupled',
    ]);

    ActivityDerivedMetric::factory()->create([
        'activity_id' => $run2021->id,
        'decoupling_pct' => 12.6,
        'decoupling_metric' => 'speed',
        'decoupling_rating' => 'high_drift',
    ]);

    $runResult = app(ActivityComparisonService::class)->compare([$run2026->id, $run2021->id]);

    // 2026 EF = (3.0 * 60) / 150 = 1.200; 2021 EF = (3.2 * 60) / 170 = 1.129; delta = -0.071
    expect($runResult['activities'][0]['efficiency_basis'])->toBe('speed')
        ->and($runResult['activities'][0]['efficiency_factor'])->toBe(1.2)
        ->and($runResult['activities'][1]['efficiency_basis'])->toBe('speed')
        ->and($runResult['activities'][1]['efficiency_factor'])->toBe(1.129)
        ->and($runResult['activities'][1]['deltas']['efficiency_factor_delta'])->toBe(-0.071)
        ->and($runResult['activities'][0]['decoupling_pct'])->toBe(4.2)
        ->and($runResult['activities'][1]['decoupling_pct'])->toBe(12.6)
        ->and($runResult['activities'][1]['deltas']['decoupling_pct_delta'])->toBe(8.4);

    // Two cycling activities both with power -> power basis (W/bpm)
    $rideA = Activity::factory()->roadBiking()->create([
        'avg_speed' => 9.0,
        'avg_hr' => 150,
        'normalized_power' => 240.0,
    ]);
    $rideB = Activity::factory()->roadBiking()->create([
        'avg_speed' => 9.2,
        'avg_hr' => 160,
        'normalized_power' => 256.0,
    ]);

    $rideResult = app(ActivityComparisonService::class)->compare([$rideA->id, $rideB->id]);

    expect($rideResult['activities'][0]['efficiency_basis'])->toBe('power')
        ->and($rideResult['activities'][0]['efficiency_factor'])->toBe(1.6)
        ->and($rideResult['activities'][1]['efficiency_basis'])->toBe('power')
        ->and($rideResult['activities'][1]['efficiency_factor'])->toBe(1.6)
        ->and($rideResult['activities'][1]['deltas']['efficiency_factor_delta'])->toBe(0.0);
});

it('builds contextual smart suggestions for single-activity selection including historic PRs, same route, and similar pace', function () {
    $cluster = RouteCluster::factory()->create(['name' => 'Hagley Park Loop', 'sport_category' => 'running']);

    $current = Activity::factory()->create([
        'name' => 'Base 6K',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-12-03 19:00:00'),
        'distance_meters' => 6000.0,
        'duration_seconds' => 2000.0,
        'avg_speed' => 3.0,
        'avg_hr' => 154,
    ]);

    $historicPr = Activity::factory()->create([
        'name' => '2021 5K PR',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2021-06-24 18:00:00'),
        'distance_meters' => 5650.0,
        'duration_seconds' => 1754.0,
        'avg_speed' => 3.22,
        'avg_hr' => 167,
    ]);

    $similarPace = Activity::factory()->create([
        'name' => 'High HR Similar Run',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-04 18:00:00'),
        'distance_meters' => 5500.0,
        'duration_seconds' => 1820.0,
        'avg_speed' => 3.02,
        'avg_hr' => 175,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $current->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1660.0,
        'avg_hr' => 153,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $historicPr->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1542.0,
        'avg_hr' => 162,
    ]);

    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $current->id,
        'route_cluster_id' => $cluster->id,
        'is_unlinked' => false,
    ]);

    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $similarPace->id,
        'route_cluster_id' => $cluster->id,
        'is_unlinked' => false,
    ]);

    $result = app(ActivityComparisonService::class)->compare([$current->id]);
    $groupsByKey = collect($result['suggestions'])->keyBy('key');

    expect($groupsByKey->has('best_effort_prs'))->toBeTrue()
        ->and($groupsByKey->get('best_effort_prs')['effort_key'])->toBe('5k')
        ->and($groupsByKey->get('best_effort_prs')['items'][0]['id'])->toBe($historicPr->id)
        ->and($groupsByKey->get('best_effort_prs')['items'][0]['suggestion_tag'])->toBe('#1 5K PR')
        ->and($groupsByKey->has('same_route'))->toBeTrue()
        ->and($groupsByKey->get('same_route')['items'][0]['id'])->toBe($similarPace->id)
        ->and($groupsByKey->has('similar_pace'))->toBeTrue()
        ->and($groupsByKey->get('similar_pace')['items'][0]['id'])->toBe($similarPace->id)
        ->and($groupsByKey->get('similar_pace')['items'][0]['suggestion_tag'])->toBe('+21 bpm')
        ->and($result['filter_options']['available_years'])->toBe([2026, 2021])
        ->and($result['filter_options']['total_matching_sport'])->toBe(3);
});

it('excludes post-finish stops from effort windows and rejects truncated streams while preserving saved effort summary', function () {
    $base = Activity::factory()->create([
        'name' => 'Clean 400m',
        'sport_category' => 'running',
        'distance_meters' => 1000.0,
        'duration_seconds' => 300.0,
    ]);

    $pausedAfterFinish = Activity::factory()->create([
        'name' => 'Stopped After 400m',
        'sport_category' => 'running',
        'distance_meters' => 400.0,
        'duration_seconds' => 130.0,
    ]);

    // Baseline: 400m in 120s
    ActivityStream::factory()->create([
        'activity_id' => $base->id,
        'series' => [
            ['time' => 0.0, 'distance' => 0.0, 'speed' => 3.333, 'hr' => 150],
            ['time' => 60.0, 'distance' => 200.0, 'speed' => 3.333, 'hr' => 155],
            ['time' => 120.0, 'distance' => 400.0, 'speed' => 3.333, 'hr' => 160],
        ],
    ]);

    // Challenger finishes 400m at t=100s then stands still for 30s at d=400m
    ActivityStream::factory()->create([
        'activity_id' => $pausedAfterFinish->id,
        'series' => [
            ['time' => 0.0, 'distance' => 0.0, 'speed' => 4.0, 'hr' => 155],
            ['time' => 50.0, 'distance' => 200.0, 'speed' => 4.0, 'hr' => 162],
            ['time' => 100.0, 'distance' => 400.0, 'speed' => 4.0, 'hr' => 170],
            ['time' => 130.0, 'distance' => 400.0, 'speed' => 0.0, 'hr' => 130],
        ],
    ]);

    BestEffort::factory()->create([
        'activity_id' => $base->id,
        'sport' => 'running',
        'distance_key' => '400m',
        'distance_meters' => 400.0,
        'elapsed_seconds' => 120.0,
        'start_offset_seconds' => 0.0,
        'avg_hr' => 155,
        'start_distance_meters' => 0.0,
        'end_distance_meters' => 400.0,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $pausedAfterFinish->id,
        'sport' => 'running',
        'distance_key' => '400m',
        'distance_meters' => 400.0,
        'elapsed_seconds' => 100.0,
        'start_offset_seconds' => 0.0,
        'avg_hr' => 165,
        'start_distance_meters' => 0.0,
        'end_distance_meters' => 400.0,
    ]);

    $result = app(ActivityComparisonService::class)->compare([$base->id, $pausedAfterFinish->id], 'effort', '400m');
    $lastIdx = ActivityComparisonService::SAMPLE_BINS - 1;

    // Must chart 100s (-20s ahead), NOT 130s (+10s behind)!
    expect($result['align'])->toBe('effort')
        ->and($result['aligned']['series'][1]['elapsed_seconds'][$lastIdx])->toBe(100.0)
        ->and($result['aligned']['series'][1]['summary']['final_time_delta_seconds'])->toBe(-20.0)
        ->and($result['active_effort']['entries'][0]['efficiency_factor'])->not->toBeNull()
        ->and($result['active_effort']['entries'][1]['efficiency_factor_delta'])->not->toBeNull();

    // Now test truncated stream (< 95% of 5K): falls back to distance for charts, but KEEPS active_effort summary
    $truncated = Activity::factory()->create(['sport_category' => 'running', 'distance_meters' => 5000.0]);
    ActivityStream::factory()->create([
        'activity_id' => $truncated->id,
        'series' => [
            ['time' => 0.0, 'distance' => 0.0, 'speed' => 3.5, 'hr' => 150],
            ['time' => 200.0, 'distance' => 700.0, 'speed' => 3.5, 'hr' => 155],
        ],
    ]);

    BestEffort::factory()->create([
        'activity_id' => $base->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1600.0,
        'avg_hr' => 152,
        'start_distance_meters' => 0.0,
        'end_distance_meters' => 5000.0,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $truncated->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1500.0,
        'override_seconds' => 1495.0,
        'avg_hr' => 165,
        'start_distance_meters' => 0.0,
        'end_distance_meters' => 5000.0,
    ]);

    $fallback = app(ActivityComparisonService::class)->compare([$base->id, $truncated->id], 'effort', '5k');

    expect($fallback['align'])->toBe('distance')
        ->and($fallback['fallback_reason'])->toBe('missing_effort_window')
        ->and($fallback['active_effort'])->not->toBeNull()
        ->and($fallback['active_effort']['can_align_streams'])->toBeFalse()
        ->and($fallback['active_effort']['entries'][1]['effective_seconds'])->toBe(1495.0)
        ->and($fallback['active_effort']['entries'][1]['has_override'])->toBeTrue();
});

it('suppresses cross-basis decoupling deltas, avoids mixing NP with avg power, and supports time-offset effort slicing', function () {
    // Cycling: ride A has NP + avg_power, ride B has only avg_power -> must use consistent 'avg' power basis
    $rideA = Activity::factory()->roadBiking()->create([
        'avg_hr' => 150,
        'normalized_power' => 270.0,
        'avg_power' => 240.0,
        'avg_speed' => 9.0,
    ]);
    $rideB = Activity::factory()->roadBiking()->create([
        'avg_hr' => 150,
        'normalized_power' => null,
        'avg_power' => 240.0,
        'avg_speed' => 9.0,
    ]);

    ActivityDerivedMetric::factory()->create([
        'activity_id' => $rideA->id,
        'decoupling_pct' => 3.5,
        'decoupling_metric' => 'power',
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $rideB->id,
        'decoupling_pct' => 8.0,
        'decoupling_metric' => 'speed',
    ]);

    $rideResult = app(ActivityComparisonService::class)->compare([$rideA->id, $rideB->id]);

    expect($rideResult['activities'][0]['efficiency_basis'])->toBe('power')
        ->and($rideResult['activities'][0]['power_ef_metric'])->toBe('avg')
        ->and($rideResult['activities'][0]['efficiency_factor'])->toBe(1.6)
        ->and($rideResult['activities'][1]['efficiency_factor'])->toBe(1.6)
        ->and($rideResult['activities'][1]['deltas']['efficiency_factor_delta'])->toBe(0.0)
        ->and($rideResult['activities'][1]['deltas']['decoupling_pct_delta'])->toBeNull();

    // Time-offset-only best effort (start_distance_meters = null) + imperial mile splits
    app(AppSettings::class)->set('unit_system', 'imperial');

    $runA = Activity::factory()->create(['sport_category' => 'running', 'distance_meters' => 5000.0]);
    $runB = Activity::factory()->create(['sport_category' => 'running', 'distance_meters' => 5000.0]);

    ActivityStream::factory()->create([
        'activity_id' => $runA->id,
        'series' => makeDistanceSeries(5000.0, 3.5, 150),
    ]);
    ActivityStream::factory()->create([
        'activity_id' => $runB->id,
        'series' => makeDistanceSeries(5000.0, 4.0, 160),
    ]);

    BestEffort::factory()->create([
        'activity_id' => $runA->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1428.57,
        'start_offset_seconds' => 0.0,
        'start_distance_meters' => null,
        'end_distance_meters' => null,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $runB->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1250.0,
        'start_offset_seconds' => 0.0,
        'start_distance_meters' => null,
        'end_distance_meters' => null,
    ]);

    $offsetResult = app(ActivityComparisonService::class)->compare([$runA->id, $runB->id], 'effort');

    expect($offsetResult['align'])->toBe('effort')
        ->and($offsetResult['split_unit'])->toBe('mi')
        ->and($offsetResult['splits'])->toHaveCount(4)
        ->and($offsetResult['splits'][3]['entries'][0]['is_partial'])->toBeTrue();
});

it('keeps effort alignment active for 3 activities when only the 3rd lacks stream coverage and accurately labels slower route peers', function () {
    $cluster = RouteCluster::factory()->create(['name' => 'Fast Track', 'sport_category' => 'running']);
    $fastBase = Activity::factory()->create([
        'name' => 'Fastest Base',
        'sport_category' => 'running',
        'distance_meters' => 5000.0,
        'duration_seconds' => 1400.0,
    ]);
    $slowerPeer = Activity::factory()->create([
        'name' => 'Slower Peer',
        'sport_category' => 'running',
        'distance_meters' => 5000.0,
        'duration_seconds' => 1600.0,
    ]);
    $noStreamPeer = Activity::factory()->create([
        'name' => 'No Stream Peer',
        'sport_category' => 'running',
        'distance_meters' => 5000.0,
        'duration_seconds' => 1550.0,
    ]);

    ActivityRouteFingerprint::factory()->create(['activity_id' => $fastBase->id, 'route_cluster_id' => $cluster->id, 'is_unlinked' => false]);
    ActivityRouteFingerprint::factory()->create(['activity_id' => $slowerPeer->id, 'route_cluster_id' => $cluster->id, 'is_unlinked' => false]);

    // Single-activity suggestions must NOT mislabel slowerPeer as 'Route PR' when baseline is faster
    $singleResult = app(ActivityComparisonService::class)->compare([$fastBase->id]);
    $sameRouteGroup = collect($singleResult['suggestions'])->firstWhere('key', 'same_route');
    expect($sameRouteGroup['items'][0]['suggestion_tag'])->toBe('Fastest Other');

    ActivityStream::factory()->create(['activity_id' => $fastBase->id, 'series' => makeDistanceSeries(5000.0, 3.57, 165)]);
    ActivityStream::factory()->create(['activity_id' => $slowerPeer->id, 'series' => makeDistanceSeries(5000.0, 3.125, 150)]);

    foreach ([$fastBase, $slowerPeer, $noStreamPeer] as $act) {
        BestEffort::factory()->create([
            'activity_id' => $act->id,
            'sport' => 'running',
            'distance_key' => '5k',
            'distance_meters' => 5000.0,
            'elapsed_seconds' => $act->duration_seconds,
            'start_offset_seconds' => 0.0,
            'start_distance_meters' => 0.0,
            'end_distance_meters' => 5000.0,
        ]);
    }

    $threeWay = app(ActivityComparisonService::class)->compare([$fastBase->id, $slowerPeer->id, $noStreamPeer->id], 'effort', '5k');

    expect($threeWay['align'])->toBe('effort')
        ->and($threeWay['fallback_reason'])->toBe('partial_effort_window')
        ->and($threeWay['aligned']['series'][1]['has_stream'])->toBeTrue()
        ->and($threeWay['aligned']['series'][2]['has_stream'])->toBeFalse();
});

it('does not inject phantom boundary-point weight into the next split when a sample lands exactly on a split boundary', function () {
    $base = Activity::factory()->roadBiking()->create([
        'name' => 'Boundary Ride A',
        'distance_meters' => 2000.0,
        'duration_seconds' => 200.0,
    ]);
    $peer = Activity::factory()->roadBiking()->create([
        'name' => 'Boundary Ride B',
        'distance_meters' => 2000.0,
        'duration_seconds' => 200.0,
    ]);

    // Sample lands exactly on the 1000m split boundary at t=100s with hr=100, power=100.
    // Split 2 spans 1000m..2000m over 100s: 1s transition (midHr=145, midPower=200) + 99s steady (hr=190, power=300).
    // Exact weighted averages for Split 2: avg_hr = round((145 + 190*99)/100) = 190, avg_power = round((200 + 300*99)/100, 1) = 299.0.
    // A 1.0s phantom weight from the boundary point would pull them down to 189 bpm and 297.0 W.
    $boundarySeries = [
        ['time' => 0.0, 'distance' => 0.0, 'speed' => 10.0, 'hr' => 100, 'power' => 100.0, 'altitude' => 10.0],
        ['time' => 100.0, 'distance' => 1000.0, 'speed' => 10.0, 'hr' => 100, 'power' => 100.0, 'altitude' => 10.0],
        ['time' => 101.0, 'distance' => 1010.0, 'speed' => 10.0, 'hr' => 190, 'power' => 300.0, 'altitude' => 10.0],
        ['time' => 200.0, 'distance' => 2000.0, 'speed' => 10.0, 'hr' => 190, 'power' => 300.0, 'altitude' => 10.0],
    ];

    foreach ([$base, $peer] as $activity) {
        ActivityStream::factory()->create([
            'activity_id' => $activity->id,
            'series' => $boundarySeries,
        ]);

        BestEffort::factory()->create([
            'activity_id' => $activity->id,
            'sport' => 'road_biking',
            'distance_key' => '2k',
            'distance_meters' => 2000.0,
            'elapsed_seconds' => 200.0,
            'start_offset_seconds' => 0.0,
            'start_distance_meters' => 0.0,
            'end_distance_meters' => 2000.0,
        ]);
    }

    $result = app(ActivityComparisonService::class)->compare([$base->id, $peer->id], 'effort', '2k');

    expect($result['align'])->toBe('effort')
        ->and($result['splits'])->toHaveCount(2)
        ->and($result['splits'][0]['entries'][0]['avg_hr'])->toBe(100)
        ->and($result['splits'][0]['entries'][0]['avg_power'])->toBe(100.0)
        ->and($result['splits'][1]['entries'][0]['avg_hr'])->toBe(190)
        ->and($result['splits'][1]['entries'][0]['avg_power'])->toBe(299.0);
});

it('does not expose best-effort board keys, shared efforts, or effort suggestions for commute cycling or indoor activities', function () {
    $registry = app(SportRegistry::class);

    $commuteA = Activity::factory()->create([
        'name' => 'Commute Ride A',
        'sport_category' => 'biking',
        'sport_discipline' => 'commute',
        'is_indoor' => false,
        'distance_meters' => 12000.0,
        'duration_seconds' => 2400.0,
    ]);
    $commuteB = Activity::factory()->create([
        'name' => 'Commute Ride B',
        'sport_category' => 'biking',
        'sport_discipline' => 'commute',
        'is_indoor' => false,
        'distance_meters' => 12000.0,
        'duration_seconds' => 2300.0,
    ]);
    $indoorRunA = Activity::factory()->indoor()->create([
        'name' => 'Treadmill Run A',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'distance_meters' => 6000.0,
        'duration_seconds' => 1800.0,
    ]);
    $indoorRunB = Activity::factory()->indoor()->create([
        'name' => 'Treadmill Run B',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'distance_meters' => 6000.0,
        'duration_seconds' => 1750.0,
    ]);

    // Seed stale best-effort rows on commute cycling & indoor running activities
    foreach ([$commuteA, $commuteB] as $commute) {
        BestEffort::factory()->create([
            'activity_id' => $commute->id,
            'sport' => 'road_biking',
            'distance_key' => '10k',
            'distance_meters' => 10000.0,
            'elapsed_seconds' => 1800.0,
        ]);
    }
    foreach ([$indoorRunA, $indoorRunB] as $indoor) {
        BestEffort::factory()->create([
            'activity_id' => $indoor->id,
            'sport' => 'running',
            'distance_key' => '5k',
            'distance_meters' => 5000.0,
            'elapsed_seconds' => 1450.0,
        ]);
    }

    expect($registry->resolveBestEffortBoardKey($commuteA))->toBeNull()
        ->and($registry->resolveBestEffortBoardKey($indoorRunA))->toBeNull();

    $service = app(ActivityComparisonService::class);

    $commuteSingle = $service->compare([$commuteA->id]);
    $commutePair = $service->compare([$commuteA->id, $commuteB->id]);
    $indoorSingle = $service->compare([$indoorRunA->id]);
    $indoorPair = $service->compare([$indoorRunA->id, $indoorRunB->id]);

    expect($commuteSingle['filter_options']['available_efforts'])->toBe([])
        ->and($commuteSingle['filter_options']['baseline_effort_keys'])->toBe([])
        ->and(collect($commuteSingle['suggestions'])->pluck('key')->all())->not->toContain('best_effort_prs')
        ->and($commutePair['shared_efforts'])->toBe([])
        ->and($indoorSingle['filter_options']['available_efforts'])->toBe([])
        ->and($indoorSingle['filter_options']['baseline_effort_keys'])->toBe([])
        ->and(collect($indoorSingle['suggestions'])->pluck('key')->all())->not->toContain('best_effort_prs')
        ->and($indoorPair['shared_efforts'])->toBe([]);
});
