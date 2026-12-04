<?php

use App\Models\Activity;
use App\Models\HeartRateZone;
use App\Services\Activities\ActivityDerivedMetricsService;
use App\Services\Fitness\TrainingLoadService;
use App\Services\Mcp\ActivityAggregationService;
use App\Services\Sports\EnduranceHubService;
use App\Services\Sports\FamilyOverviewService;
use App\Services\Sports\GeneralSportHubService;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
use App\Support\TrainingZones;
use Carbon\CarbonImmutable;

beforeEach(function () {
    config(['app.display_timezone' => 'Pacific/Auckland']);
    $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00:00', 'Pacific/Auckland'));
});

it('resolves canonical default heart rate bounds with [190, 50] fallback, partial fallback, and provider scoping', function () {
    expect(HeartRateZone::defaultBounds())->toBe([190, 50]);

    HeartRateZone::factory()->create([
        'provider' => 'garmin_personal',
        'sport' => 'DEFAULT',
        'max_hr' => 186,
        'resting_hr' => 46,
    ]);

    HeartRateZone::factory()->create([
        'provider' => 'whoop',
        'sport' => 'DEFAULT',
        'max_hr' => 195,
        'resting_hr' => 42,
    ]);

    $registry = app(HealthSourceRegistry::class);
    $registry->flushMemo();

    expect(HeartRateZone::defaultBounds($registry))->toBe([186, 46]);

    // Partial fallback: valid max_hr with missing resting_hr
    HeartRateZone::query()
        ->where('provider', 'garmin_personal')
        ->update(['max_hr' => 186, 'resting_hr' => null]);

    expect(HeartRateZone::defaultBounds($registry))->toBe([186, 50]);

    // Partial fallback: non-positive max_hr with valid resting_hr
    HeartRateZone::query()
        ->where('provider', 'garmin_personal')
        ->update(['max_hr' => 0, 'resting_hr' => 46]);

    expect(HeartRateZone::defaultBounds($registry))->toBe([190, 46]);

    // Full fallback when both bounds are invalid
    HeartRateZone::query()
        ->where('provider', 'garmin_personal')
        ->update(['max_hr' => 0, 'resting_hr' => null]);

    expect(HeartRateZone::defaultBounds($registry))->toBe([190, 50]);
});

it('computes polarized HR split identically from raw zone scalars, buckets, and an Activity model', function () {
    $service = app(ActivityDerivedMetricsService::class);

    $activity = Activity::factory()->make([
        'hr_zone_1_seconds' => 300.0,
        'hr_zone_2_seconds' => 900.0,
        'hr_zone_3_seconds' => 400.0,
        'hr_zone_4_seconds' => 300.0,
        'hr_zone_5_seconds' => 100.0,
    ]);

    $fromModel = $service->polarizedHrSplit($activity);
    $fromZones = $service->polarizedHrSplitFromZones(300.0, 900.0, 400.0, 300.0, 100.0);
    $fromBuckets = $service->polarizedHrSplitFromBuckets(1200.0, 400.0, 400.0);

    expect($fromZones)->toBe($fromModel)
        ->and($fromBuckets)->toBe($fromModel)
        ->and($fromZones)->toBe([
            'hr_low_pct' => 60.0,
            'hr_moderate_pct' => 20.0,
            'hr_high_pct' => 20.0,
        ])
        ->and($service->polarizedHrSplitFromZones(null, 0.0, -5.0, null, null))->toBe([
            'hr_low_pct' => null,
            'hr_moderate_pct' => null,
            'hr_high_pct' => null,
        ]);
});

it('keeps EnduranceHub fitnessSeries in element-by-element parity with TrainingLoadService across all tiers and zero-load sessions', function () {
    HeartRateZone::factory()->create([
        'provider' => 'garmin_personal',
        'sport' => 'DEFAULT',
        'max_hr' => 186,
        'resting_hr' => 46,
    ]);

    // Seed ride 200 days before the 180-day window start (inside 252-day warmup, outside old 42-day warmup)
    Activity::factory()->roadBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-01-15 07:00:00'),
        'avg_power' => 240.0,
        'tss' => 180.0,
        'training_load' => 150.0,
    ]);

    // Excluded zero-load session (no TSS, no Garmin load, no HR zones, no avg_hr)
    Activity::factory()->roadBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-22 07:00:00'),
        'avg_power' => 180.0,
        'tss' => 0.0,
        'training_load' => 0.0,
        'avg_hr' => null,
        'hr_zone_1_seconds' => null,
        'hr_zone_2_seconds' => null,
        'hr_zone_3_seconds' => null,
        'hr_zone_4_seconds' => null,
        'hr_zone_5_seconds' => null,
    ]);

    // Tier 4 Banister TRIMP ride (avg_hr + duration only)
    Activity::factory()->roadBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-23 07:00:00'),
        'avg_power' => 200.0,
        'duration_seconds' => 3600.0,
        'avg_hr' => 152,
        'tss' => null,
        'training_load' => null,
        'hr_zone_1_seconds' => null,
        'hr_zone_2_seconds' => null,
        'hr_zone_3_seconds' => null,
        'hr_zone_4_seconds' => null,
        'hr_zone_5_seconds' => null,
    ]);

    // Tier 3 HR-zone-only ride -> resolves via hrTSS fallback
    Activity::factory()->roadBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-24 07:00:00'),
        'avg_power' => 210.0,
        'tss' => null,
        'training_load' => null,
        'hr_zone_3_seconds' => 3600.0,
    ]);

    // Tier 1 TSS ride with conflicting Garmin load -> prefers TSS
    Activity::factory()->roadBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-25 07:00:00'),
        'avg_power' => 260.0,
        'tss' => 110.0,
        'training_load' => 80.0,
    ]);

    app(SportRegistry::class)->flushMemo();
    app(HealthSourceRegistry::class)->flushMemo();

    $pmc = app(TrainingLoadService::class)->build(sport: 'road_cycling', range: '180d');
    $hub = app(EnduranceHubService::class)->hub('road_cycling');

    $hubSeries = $hub['modules']['power']['fitnessSeries'];
    $pmcDaily = $pmc['daily'];

    expect($hubSeries)->toHaveCount(count($pmcDaily))
        ->and($hubSeries[0]['ctl'])->toBeGreaterThan(0.0);

    foreach ($pmcDaily as $index => $pmcPoint) {
        expect($hubSeries[$index])->toBe([
            'date' => $pmcPoint['date'],
            'tss' => $pmcPoint['load'],
            'ctl' => $pmcPoint['ctl'],
            'atl' => $pmcPoint['atl'],
            'tsb' => $pmcPoint['tsb'],
        ]);
    }
});

it('preserves exact day count and final day across midnight DST spring-forward transitions in America/Santiago', function () {
    config(['app.display_timezone' => 'America/Santiago']);
    // 2026-09-06 00:00 local jumps straight to 01:00 in America/Santiago.
    $this->travelTo(CarbonImmutable::parse('2026-09-10 12:00:00', 'America/Santiago'));

    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-09-05 08:00:00'),
        'tss' => 80.0,
    ]);

    Activity::factory()->create([
        'started_at_local' => CarbonImmutable::parse('2026-09-10 08:00:00'),
        'tss' => 100.0,
    ]);

    $service = app(TrainingLoadService::class);
    $start = CarbonImmutable::parse('2026-09-01', 'America/Santiago');
    $end = CarbonImmutable::parse('2026-09-10', 'America/Santiago');

    $pmc = $service->build(range: 'custom', from: '2026-09-01', to: '2026-09-10');
    $series = $service->computeSeriesForQuery(Activity::query(), $start, $end);

    expect($pmc['daily'])->toHaveCount(10)
        ->and($pmc['daily'][0]['date'])->toBe('2026-09-01')
        ->and($pmc['daily'][9]['date'])->toBe('2026-09-10')
        ->and($pmc['daily'][9]['load'])->toBe(100.0)
        ->and($series)->toHaveCount(10)
        ->and($series[9]['date'])->toBe('2026-09-10')
        ->and($series[9]['load'])->toBe(100.0)
        ->and($series[9]['ctl'])->toBe($pmc['daily'][9]['ctl'])
        ->and($series[9]['atl'])->toBe($pmc['daily'][9]['atl'])
        ->and($series[9]['tsb'])->toBe($pmc['daily'][9]['tsb']);

    // Reversed bounds return an empty list cleanly
    expect($service->computeSeriesForQuery(Activity::query(), $end, $start))->toBe([]);

    // Joined queries qualify Activity columns so started_at_local / id are never ambiguous
    $joinedQuery = Activity::query()
        ->leftJoin('activity_derived_metrics', 'activity_derived_metrics.activity_id', '=', 'activities.id');
    $joinedSeries = $service->computeSeriesForQuery($joinedQuery, $start, $end);

    expect($joinedSeries)->toBe($series);
});

it('consistently prefers positive TSS over training_load across Endurance, General, and Family hubs including milestones', function () {
    Activity::factory()->roadBiking()->create([
        'name' => 'Power Tempo Ride',
        'started_at_local' => CarbonImmutable::parse('2026-11-24 07:00:00'),
        'avg_power' => 240.0,
        'tss' => 125.0,
        'training_load' => 90.0,
    ]);

    $garminLoadRide = Activity::factory()->roadBiking()->create([
        'name' => 'Big Garmin Load Ride',
        'started_at_local' => CarbonImmutable::parse('2026-11-25 07:00:00'),
        'avg_power' => 220.0,
        'tss' => 0.0,
        'training_load' => 180.0,
    ]);

    Activity::factory()->swimming()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-24 07:00:00'),
        'tss' => 80.0,
        'training_load' => 55.0,
    ]);

    app(SportRegistry::class)->flushMemo();

    $enduranceHub = app(EnduranceHubService::class)->hub('road_cycling');
    $enduranceCurrentWeek = $enduranceHub['weeklyVolume'][count($enduranceHub['weeklyVolume']) - 1];
    $enduranceCurrentTssWeek = $enduranceHub['modules']['power']['weeklyTss'][count($enduranceHub['modules']['power']['weeklyTss']) - 1];

    $swimHub = app(GeneralSportHubService::class)->hub('swimming');
    $swimCurrentWeek = $swimHub['weeklyVolume'][count($swimHub['weeklyVolume']) - 1];

    $cyclingFamily = app(FamilyOverviewService::class)->overview('cycling');
    $roadDiscipline = collect($cyclingFamily['disciplineSummaries'])->firstWhere('key', 'road_cycling');
    $familyCurrentWeek = $cyclingFamily['weeklyVolume'][count($cyclingFamily['weeklyVolume']) - 1];

    $recentGarminRow = collect($enduranceHub['recentActivities'])->firstWhere('id', $garminLoadRide->id);

    expect($enduranceHub['summary']['ytd_load'])->toBe(305.0)
        ->and($enduranceCurrentWeek['training_load'])->toBe(305.0)
        ->and($enduranceCurrentTssWeek['tss'])->toBe(305.0)
        ->and($enduranceHub['milestones']['highest_load'])->toMatchArray([
            'activity_id' => $garminLoadRide->id,
            'load' => 180.0,
            'load_source' => 'training_load',
            'tss' => null,
            'training_load' => 180.0,
        ])
        ->and($recentGarminRow)->toMatchArray([
            'id' => $garminLoadRide->id,
            'load' => 180.0,
            'load_source' => 'training_load',
            'tss' => null,
            'training_load' => 180.0,
        ])
        ->and($swimHub['summary']['ytd_load'])->toBe(80.0)
        ->and($swimCurrentWeek['training_load'])->toBe(80.0)
        ->and($roadDiscipline['ytd_load'])->toBe(305.0)
        ->and($familyCurrentWeek['total_load'])->toBe(305.0)
        ->and($familyCurrentWeek['by_discipline']['road_cycling']['load'])->toBe(305.0);
});

it('matches ActivityAggregationService SQL load totals with TrainingLoadService per tier, on rounding ties, negative zones, and non-default HR bounds', function () {
    HeartRateZone::factory()->create([
        'provider' => 'garmin_personal',
        'sport' => 'DEFAULT',
        'max_hr' => 186,
        'resting_hr' => 46,
    ]);

    app(HealthSourceRegistry::class)->flushMemo();

    $cases = [
        'tier1_tss' => [
            'started_at_local' => CarbonImmutable::parse('2026-11-01 07:00:00'),
            'tss' => 105.4,
            'training_load' => 92.0,
        ],
        'tier2_zero_tss_falls_back_to_training_load' => [
            'started_at_local' => CarbonImmutable::parse('2026-11-02 07:00:00'),
            'tss' => 0.0,
            'training_load' => 74.6,
        ],
        'tier3_zone1_90s_half_tie' => [
            'started_at_local' => CarbonImmutable::parse('2026-11-03 07:00:00'),
            'tss' => null,
            'training_load' => null,
            'hr_zone_1_seconds' => 90.0,
            'hr_zone_2_seconds' => 0.0,
            'hr_zone_3_seconds' => 0.0,
            'hr_zone_4_seconds' => 0.0,
            'hr_zone_5_seconds' => 0.0,
        ],
        'tier3_mixed_zones_half_tie' => [
            'started_at_local' => CarbonImmutable::parse('2026-11-04 07:00:00'),
            'tss' => null,
            'training_load' => null,
            'hr_zone_1_seconds' => 1477.0,
            'hr_zone_2_seconds' => 576.0,
            'hr_zone_3_seconds' => 834.0,
            'hr_zone_4_seconds' => 100.0,
            'hr_zone_5_seconds' => 158.0,
        ],
        'tier3_negative_zone_clamped' => [
            'started_at_local' => CarbonImmutable::parse('2026-11-05 07:00:00'),
            'tss' => null,
            'training_load' => null,
            'hr_zone_1_seconds' => -600.0,
            'hr_zone_2_seconds' => 1800.0,
            'hr_zone_3_seconds' => -120.0,
            'hr_zone_4_seconds' => 0.0,
            'hr_zone_5_seconds' => 0.0,
        ],
        'tier4_banister_non_default_bounds' => [
            'started_at_local' => CarbonImmutable::parse('2026-11-06 07:00:00'),
            'tss' => null,
            'training_load' => null,
            'hr_zone_1_seconds' => null,
            'hr_zone_2_seconds' => null,
            'hr_zone_3_seconds' => null,
            'hr_zone_4_seconds' => null,
            'hr_zone_5_seconds' => null,
            'avg_hr' => 155,
            'duration_seconds' => 3600.0,
        ],
        'tier4_all_negative_zones_fall_back_to_banister' => [
            'started_at_local' => CarbonImmutable::parse('2026-11-07 07:00:00'),
            'tss' => null,
            'training_load' => null,
            'hr_zone_1_seconds' => -300.0,
            'hr_zone_2_seconds' => -100.0,
            'hr_zone_3_seconds' => 0.0,
            'hr_zone_4_seconds' => 0.0,
            'hr_zone_5_seconds' => 0.0,
            'avg_hr' => 148,
            'duration_seconds' => 2700.0,
        ],
    ];

    $trainingLoad = app(TrainingLoadService::class);
    $aggregation = app(ActivityAggregationService::class);
    $expectedCombined = 0.0;

    foreach ($cases as $label => $attributes) {
        $activity = Activity::factory()->create($attributes);
        $date = $activity->started_at_local->format('Y-m-d');
        $resolved = $trainingLoad->resolveActivityLoad($activity, 186, 46);
        $expectedSingle = $resolved['load'] ?? 0.0;
        $expectedCombined += $expectedSingle;

        $singleAgg = $aggregation->aggregate([
            'group_by' => 'month',
            'from' => $date,
            'to' => $date,
        ]);

        expect($singleAgg['totals']['total_load'])
            ->toBe($expectedSingle, "Failed load parity for case [{$label}]");

        if ($label === 'tier3_zone1_90s_half_tie') {
            expect($expectedSingle)->toBe(1.0);
        }

        if ($label === 'tier3_mixed_zones_half_tie') {
            expect($expectedSingle)->toBe(48.1);
        }

        if ($label === 'tier3_negative_zone_clamped') {
            // Only positive Z2 (1800s * 53/3600 = 26.5) should count
            expect($expectedSingle)->toBe(26.5);
        }
    }

    $combinedAgg = $aggregation->aggregate([
        'group_by' => 'month',
        'from' => '2026-11-01',
        'to' => '2026-11-30',
    ]);

    expect($combinedAgg['totals']['total_load'])->toBe(round($expectedCombined, 1));
});

it('aggregates HR and power zones cleanly through TrainingZones with negative duration clamping and window scoping', function () {
    Activity::factory()->roadBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-10-01 07:00:00'),
        'hr_zone_1_seconds' => 600.0,
        'hr_zone_2_seconds' => 600.0,
        'hr_zone_3_seconds' => 0.0,
        'hr_zone_4_seconds' => 0.0,
        'hr_zone_5_seconds' => 0.0,
        'power_zone_1_seconds' => 300.0,
        'power_zone_2_seconds' => 0.0,
        'power_zone_3_seconds' => 0.0,
        'power_zone_4_seconds' => 0.0,
        'power_zone_5_seconds' => 0.0,
        'power_zone_6_seconds' => 0.0,
        'power_zone_7_seconds' => 0.0,
    ]);

    Activity::factory()->roadBiking()->create([
        'started_at_local' => CarbonImmutable::parse('2026-11-20 07:00:00'),
        'hr_zone_1_seconds' => -120.0,
        'hr_zone_2_seconds' => 600.0,
        'hr_zone_3_seconds' => 200.0,
        'hr_zone_4_seconds' => 150.0,
        'hr_zone_5_seconds' => 50.0,
        'power_zone_1_seconds' => -50.0,
        'power_zone_2_seconds' => 600.0,
        'power_zone_3_seconds' => 300.0,
        'power_zone_4_seconds' => 100.0,
        'power_zone_5_seconds' => 0.0,
        'power_zone_6_seconds' => 0.0,
        'power_zone_7_seconds' => 0.0,
    ]);

    $hr30d = TrainingZones::aggregateHrZones(Activity::query(), [
        'range' => '30d',
        'start' => '2026-10-28',
        'end' => '2026-11-26',
        'from' => null,
        'to' => null,
    ]);

    expect($hr30d['range'])->toBe('30d')
        ->and($hr30d['total_seconds'])->toBe(1000.0)
        ->and($hr30d['zones'][0])->toBe([
            'zone' => 1,
            'label' => 'Warm Up',
            'seconds' => 0.0,
            'pct' => 0.0,
        ])
        ->and($hr30d['zones'][1]['seconds'])->toBe(600.0)
        ->and($hr30d['polarization'])->toBe([
            'easy_pct' => 60.0,
            'moderate_pct' => 20.0,
            'hard_pct' => 20.0,
        ]);

    $hrAll = TrainingZones::aggregateHrZones(Activity::query(), [
        'range' => 'all',
        'start' => null,
        'end' => '2026-11-26',
        'from' => null,
        'to' => null,
    ]);

    expect($hrAll['total_seconds'])->toBe(2200.0);

    $power = TrainingZones::aggregatePowerZones(
        Activity::query()->where('started_at_local', '>=', '2026-11-01 00:00:00'),
    );

    expect($power)->toHaveCount(7)
        ->and($power[0]['seconds'])->toBe(0.0)
        ->and($power[1])->toBe([
            'zone' => 2,
            'label' => 'Endurance',
            'seconds' => 600.0,
            'pct' => 60.0,
        ])
        ->and($power[2]['pct'])->toBe(30.0)
        ->and($power[3]['pct'])->toBe(10.0);

    $emptyPower = TrainingZones::aggregatePowerZones(
        Activity::query()->where('id', -1),
    );

    expect($emptyPower)->toBe([]);
});
