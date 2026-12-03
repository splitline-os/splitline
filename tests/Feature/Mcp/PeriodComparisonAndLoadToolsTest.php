<?php

use App\Mcp\Servers\SplitlineServer;
use App\Mcp\Tools\ComparePeriodsTool;
use App\Mcp\Tools\GetHealthTrendsTool;
use App\Mcp\Tools\GetTrainingLoadTool;
use App\Models\Activity;
use App\Models\ActivityDerivedMetric;
use App\Models\ActivityWeather;
use App\Models\DailyMetric;
use App\Models\FitnessAgeRecord;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Models\Vo2MaxRecord;
use App\Models\WeightMeasurement;
use App\Services\Fitness\TrainingLoadService;
use App\Support\HealthSourceRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\Fluent\AssertableJson;

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'app.display_timezone' => 'UTC',
        'splitline_mcp.enabled' => true,
        'splitline_mcp.web_enabled' => true,
    ]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC'));
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

it('compares two periods with recovery, sleep efficiency, body comp, morning vs later split, combined EF basis, and confounders without writing to SQLite', function () {
    SleepRecord::factory()->create([
        'calendar_date' => '2026-04-05',
        'sleep_seconds' => 27000,
        'deep_seconds' => 5400,
        'rem_seconds' => 5400,
        'light_seconds' => 16200,
        'awake_seconds' => 3000, // 90.0%
        'sleep_score' => 80,
    ]);
    // Missing awake_seconds must NOT produce 100.0% sleep efficiency
    SleepRecord::factory()->create([
        'calendar_date' => '2026-04-06',
        'sleep_seconds' => 27000,
        'awake_seconds' => null,
        'sleep_score' => 80,
    ]);

    HrvRecord::factory()->create([
        'calendar_date' => '2026-04-05',
        'last_night_avg' => 60,
        'baseline_balanced_low' => 55,
        'baseline_balanced_upper' => 70,
        'status' => 'BALANCED',
    ]);

    DailyMetric::factory()->create([
        'calendar_date' => '2026-04-05',
        'day_duration_seconds' => 86400,
        'resting_hr' => 50,
        'seven_day_avg_rhr' => 51,
        'avg_stress' => 24,
        'body_battery_high' => 85,
        'body_battery_sleep' => 60,
        'steps' => 10000,
        'bmr_calories' => 1800,
        'active_calories' => 600,
        'total_calories' => 2400,
    ]);

    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-04-02',
        'weight_grams' => 75000,
        'body_fat_pct' => 16.0,
        'muscle_mass_grams' => 36000,
        'bmi' => 23.0,
        'body_water_pct' => 61.0,
    ]);

    $aMorning = Activity::factory()->create([
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'is_indoor' => false,
        'started_at_local' => '2026-04-05 07:30:00',
        'started_at_utc' => '2026-04-05 07:30:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3000.0,
        'elevation_gain' => 80.0,
        'avg_speed' => 3.333,
        'avg_hr' => 150,
        'avg_power' => 250.0,
        'tss' => 60.0,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $aMorning->id,
        'efficiency_factor' => 1.60,
        'decoupling_metric' => 'power',
        'decoupling_pct' => 3.0,
    ]);
    ActivityWeather::factory()->create(['activity_id' => $aMorning->id, 'temperature_c' => 12.0]);

    $aLater = Activity::factory()->create([
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'is_indoor' => false,
        'started_at_local' => '2026-04-10 17:00:00',
        'started_at_utc' => '2026-04-10 17:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3000.0,
        'elevation_gain' => 50.0,
        'avg_speed' => 3.333,
        'avg_hr' => 154,
        'avg_power' => null,
        'tss' => 60.0,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $aLater->id,
        'efficiency_factor' => 1.30,
        'decoupling_metric' => 'speed',
        'decoupling_pct' => 5.0,
    ]);
    ActivityWeather::factory()->create(['activity_id' => $aLater->id, 'temperature_c' => 14.0]);

    // Cycling activity in Period A must be excluded by sport='running'
    Activity::factory()->create([
        'sport_category' => 'biking',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-04-08 08:00:00',
        'started_at_utc' => '2026-04-08 08:00:00',
        'distance_meters' => 80000.0,
    ]);

    // Excluded running activity must be ignored by NotExcludedScope
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-04-11 08:00:00',
        'started_at_utc' => '2026-04-11 08:00:00',
        'distance_meters' => 50000.0,
        'excluded_at' => now(),
    ]);

    SleepRecord::factory()->create([
        'calendar_date' => '2026-05-05',
        'sleep_seconds' => 28800,
        'deep_seconds' => 5760,
        'rem_seconds' => 7200,
        'light_seconds' => 15840,
        'awake_seconds' => 1200, // 96.0%
        'sleep_score' => 90,
    ]);

    HrvRecord::factory()->create([
        'calendar_date' => '2026-05-05',
        'last_night_avg' => 75,
        'baseline_balanced_low' => 55,
        'baseline_balanced_upper' => 70,
        'status' => 'BALANCED',
    ]);

    // 30h travel day -> calories scaled by 0.8
    DailyMetric::factory()->create([
        'calendar_date' => '2026-05-05',
        'day_duration_seconds' => 108000,
        'resting_hr' => 46,
        'seven_day_avg_rhr' => 47,
        'avg_stress' => 20,
        'body_battery_high' => 95,
        'body_battery_sleep' => 70,
        'steps' => 12000,
        'bmr_calories' => 2250,
        'active_calories' => 1000,
        'total_calories' => 3250,
    ]);

    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-05-02',
        'weight_grams' => 74000,
        'body_fat_pct' => 15.0,
        'muscle_mass_grams' => 36500,
        'bmi' => 22.7,
        'body_water_pct' => 62.0,
    ]);
    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-05-12',
        'weight_grams' => 73000,
        'body_fat_pct' => 14.5,
        'muscle_mass_grams' => 36700,
        'bmi' => 22.4,
        'body_water_pct' => 62.5,
    ]);

    $bMorning = Activity::factory()->create([
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'is_indoor' => false,
        'started_at_local' => '2026-05-04 06:45:00',
        'started_at_utc' => '2026-05-04 06:45:00',
        'distance_meters' => 15000.0,
        'duration_seconds' => 4200.0,
        'elevation_gain' => 120.0,
        'avg_speed' => 3.571,
        'avg_hr' => 148,
        'avg_power' => 260.0,
        'tss' => 90.0,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $bMorning->id,
        'efficiency_factor' => 1.75,
        'decoupling_metric' => 'power',
        'decoupling_pct' => 2.0,
    ]);
    ActivityWeather::factory()->create(['activity_id' => $bMorning->id, 'temperature_c' => 22.0]);

    $bLater = Activity::factory()->create([
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'is_indoor' => true,
        'started_at_local' => '2026-05-09 18:15:00',
        'started_at_utc' => '2026-05-09 18:15:00',
        'distance_meters' => 15000.0,
        'duration_seconds' => 4200.0,
        'elevation_gain' => 0.0,
        'avg_speed' => 3.571,
        'avg_hr' => 152,
        'avg_power' => 265.0,
        'tss' => 90.0,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $bLater->id,
        'efficiency_factor' => 1.85,
        'decoupling_metric' => 'power',
        'decoupling_pct' => 4.0,
    ]);

    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $response = SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2026-04-01', 'to' => '2026-04-14'],
        'period_b' => ['from' => '2026-05-01', 'to' => '2026-05-14'],
        'sport' => 'running',
        'split_by_time_of_day' => true,
    ]);

    expect($writes)->toBe([]);

    $response->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('units', 'metric')
            ->where('periods.period_a.samples.activity_count', 2)
            ->where('periods.period_b.samples.activity_count', 2)
            ->where('recovery_and_sleep.resting_hr_bpm.period_a', 50)
            ->where('recovery_and_sleep.resting_hr_bpm.period_b', 46)
            ->where('recovery_and_sleep.resting_hr_bpm.delta', -4)
            // Missing awake_seconds night is excluded from sleep efficiency avg (stays 90.0, not 95.0)
            ->where('recovery_and_sleep.sleep_efficiency_pct.period_a', 90)
            ->where('recovery_and_sleep.sleep_efficiency_pct.period_b', 96)
            ->where('recovery_and_sleep.total_calories_per_day.period_a', 2400)
            ->where('recovery_and_sleep.total_calories_per_day.period_b', 2600)
            ->where('body_composition.weight_kg.period_b.delta', -1)
            ->where('training_and_performance.ef_basis', 'power')
            ->where('training_and_performance.ef_excluded_sessions.period_a', 1)
            ->where('training_and_performance.ef_excluded_sessions.period_b', 0)
            ->where('training_and_performance.avg_efficiency_factor.period_a', 1.6)
            ->where('training_and_performance.avg_efficiency_factor.period_b', 1.8)
            ->where('time_of_day_split.morning.avg_ef.period_a', 1.6)
            ->where('time_of_day_split.morning.avg_ef.period_b', 1.75)
            ->where('time_of_day_split.later.avg_ef.period_a', null)
            ->where('time_of_day_split.later.avg_ef.period_b', 1.85)
            ->where('confounders.travel_days.period_a', 0)
            ->where('confounders.travel_days.period_b', 1)
            ->where('confounders.ambient_temperature_c.delta', 9)
            ->where('confounders.indoor_ratio_pct.period_b', 50)
            ->etc());
});

it('handles in-progress and future periods in compare-periods without halving weekly volume or leaking today CTL', function () {
    // Today is 2026-06-15.
    // Period A: complete 14-day window (2026-05-01..2026-05-14) with 28 km (14 km/week)
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-05-05 08:00:00',
        'started_at_utc' => '2026-05-05 08:00:00',
        'distance_meters' => 28000.0,
        'duration_seconds' => 7200.0,
        'tss' => 140.0,
    ]);

    // Period B: 2026-06-02..2026-06-29 (28-day window, only 14 days elapsed through 2026-06-15) with 28 km -> still 14 km/week!
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-10 08:00:00',
        'started_at_utc' => '2026-06-10 08:00:00',
        'distance_meters' => 28000.0,
        'duration_seconds' => 7200.0,
        'tss' => 140.0,
    ]);

    SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2026-05-01', 'to' => '2026-05-14'],
        'period_b' => ['from' => '2026-06-02', 'to' => '2026-06-29'],
        'sport' => 'running',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('periods.period_b.days', 28)
            ->where('periods.period_b.elapsed_days', 14)
            ->where('training_and_performance.weekly_distance_km.period_a', 14)
            ->where('training_and_performance.weekly_distance_km.period_b', 14)
            ->where('training_and_performance.weekly_distance_km.delta', 0)
            ->where('confounders.training_volume_shift_pct.weekly_load_pct', 0)
            ->etc());

    // Entirely future period must return explicit nulls for weekly volume and CTL (never today's CTL)
    SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2026-05-01', 'to' => '2026-05-14'],
        'period_b' => ['from' => '2026-07-01', 'to' => '2026-07-14'],
        'sport' => 'running',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('periods.period_b.elapsed_days', 0)
            ->where('training_and_performance.weekly_distance_km.period_b', null)
            ->where('training_and_performance.avg_ctl.period_b', null)
            ->where('training_and_performance.peak_ctl.period_b', null)
            ->etc());
});

it('respects non-UTC display timezone for the 11:00 local morning cutoff and rejects invalid compare-periods inputs', function () {
    config(['app.display_timezone' => 'Pacific/Auckland']); // UTC+12 in June
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-15 23:00:00', 'UTC')); // 2026-06-16 in Auckland

    // Local 10:59 -> morning; Local 11:00 -> later
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-05 10:59:00',
        'started_at_utc' => '2026-06-04 22:59:00',
        'distance_meters' => 8000.0,
    ]);
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-06 11:00:00',
        'started_at_utc' => '2026-06-05 23:00:00',
        'distance_meters' => 10000.0,
    ]);

    SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2026-06-01', 'to' => '2026-06-07'],
        'period_b' => ['from' => '2026-06-08', 'to' => '2026-06-14'],
        'split_by_time_of_day' => true,
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('today', '2026-06-16')
            ->where('time_of_day_split.morning.count.period_a', 1)
            ->where('time_of_day_split.later.count.period_a', 1)
            ->etc());

    // Error paths: > 365 days, from > to, unknown sport typo
    SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2024-01-01', 'to' => '2025-12-31'],
        'period_b' => ['from' => '2026-05-01', 'to' => '2026-05-14'],
    ])->assertHasErrors(['cannot exceed 365 days']);

    SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2026-05-14', 'to' => '2026-05-01'],
        'period_b' => ['from' => '2026-05-01', 'to' => '2026-05-14'],
    ])->assertHasErrors();

    SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2026-05-01', 'to' => '2026-05-14'],
        'period_b' => ['from' => '2026-05-15', 'to' => '2026-05-28'],
        'sport' => 'runnin',
    ])->assertHasErrors(["Unknown sport 'runnin'"]);
});

it('anchors training-load projections at today including post-window training and suppresses WoW ramp on partial weeks', function () {
    // Today is Monday 2026-06-15.
    // Week 1 (2026-06-01..07): complete 7-day week -> 10 km, load 50
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-02 08:00:00',
        'started_at_utc' => '2026-06-02 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3600.0,
        'tss' => 50.0,
    ]);

    // Week 2 (2026-06-08..14): complete 7-day week -> 15 km (+50% WoW), load 75 (+50% WoW)
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-09 08:00:00',
        'started_at_utc' => '2026-06-09 08:00:00',
        'distance_meters' => 15000.0,
        'duration_seconds' => 5400.0,
        'tss' => 75.0,
    ]);

    // Training on TODAY (2026-06-15, AFTER a historical to=2026-06-14) with big load 140
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-15 07:00:00',
        'started_at_utc' => '2026-06-15 07:00:00',
        'distance_meters' => 20000.0,
        'duration_seconds' => 6000.0,
        'tss' => 140.0,
    ]);

    // Query historical window ending 2026-06-14 with target_date 2026-08-13:
    // Projection MUST anchor at today (2026-06-15) -> 59 days remaining (not 60!), reflecting today's 140 TSS!
    $response = SplitlineServer::tool(GetTrainingLoadTool::class, [
        'from' => '2026-06-01',
        'to' => '2026-06-14',
        'target_date' => '2026-08-13',
    ]);

    $response->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('granularity', 'daily')
            ->where('weekly_volume_and_load.0.is_partial', false)
            ->where('weekly_volume_and_load.0.wow_ramp_pct.distance', null)
            ->where('weekly_volume_and_load.1.is_partial', false)
            ->where('weekly_volume_and_load.1.wow_ramp_pct.distance', 50)
            ->where('weekly_volume_and_load.1.wow_ramp_pct.load', 50)
            ->where('target_projection.anchor_date', '2026-06-15')
            ->where('target_projection.days_remaining', 59)
            ->where('target_projection.projected_days', 59)
            ->where('target_projection.capped_at_max_days', false)
            ->where('target_projection.scenarios.rest.projected_at_horizon.date', '2026-08-13')
            // Rest-scenario CTL starts from today's PMC (including today's 140 TSS) and decays for 59 days -> ~1.39.
            // Anchoring on the historical to=2026-06-14 (ignoring today's session) would give ~0.58.
            ->where('target_projection.scenarios.rest.projected_at_horizon.ctl', fn (float $v): bool => abs($v - 1.39) < 0.05)
            ->where('target_projection.scenarios.rest.projected_at_horizon.atl', fn (float $v): bool => $v >= 0.0 && $v < 0.1)
            ->etc());

    // Partial leading week (from=Wednesday 2026-06-03) and partial current/future week (to=2026-06-28):
    // - Future weeks past today (2026-06-15) must NOT appear
    // - Partial weeks must have is_partial=true and wow_ramp_pct=null (no false spikes or -100% drops)
    $partialResponse = SplitlineServer::tool(GetTrainingLoadTool::class, [
        'from' => '2026-06-03',
        'to' => '2026-06-28',
    ]);

    $partialResponse->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('weekly_volume_and_load', 3) // June 1 (partial), June 8 (full), June 15 (partial 1-day)
            ->where('weekly_volume_and_load.0.is_partial', true)
            ->where('weekly_volume_and_load.0.covered_days', 5)
            ->where('weekly_volume_and_load.0.wow_ramp_pct.distance', null)
            // Week 2 follows a partial week 1 -> wow_ramp_pct MUST be null!
            ->where('weekly_volume_and_load.1.is_partial', false)
            ->where('weekly_volume_and_load.1.wow_ramp_pct.distance', null)
            // Week 3 is partial (only Monday 2026-06-15 elapsed) -> wow_ramp_pct MUST be null!
            ->where('weekly_volume_and_load.2.is_partial', true)
            ->where('weekly_volume_and_load.2.covered_days', 1)
            ->where('weekly_volume_and_load.2.wow_ramp_pct.distance', null)
            ->etc());

    // Range > 1825 days must be rejected cleanly
    SplitlineServer::tool(GetTrainingLoadTool::class, [
        'from' => '1900-01-01',
        'to' => '2026-06-15',
    ])->assertHasErrors(['cannot exceed 1825 days']);

    // > 90 days auto-switches to weekly PMC series & caps projection at 120 days
    SplitlineServer::tool(GetTrainingLoadTool::class, [
        'from' => '2026-01-01',
        'to' => '2026-06-15',
        'target_date' => '2026-12-01',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('granularity', 'weekly')
            ->has('pmc_series.0.week_start')
            ->has('pmc_series.0.end_ctl')
            ->where('target_projection.projected_days', 120)
            ->where('target_projection.capped_at_max_days', true)
            ->etc());
});

it('returns health trends with weekly bucketed averages > 90d, full body composition, sleep efficiency, and provider scoping', function () {
    SleepRecord::factory()->create([
        'provider' => 'garmin_personal',
        'calendar_date' => '2026-02-02', // Monday
        'sleep_seconds' => 25200, // 7.0h
        'awake_seconds' => 2800, // 90.0%
        'sleep_score' => 70,
    ]);
    SleepRecord::factory()->create([
        'provider' => 'garmin_personal',
        'calendar_date' => '2026-02-04', // Same ISO week (2026-02-02)
        'sleep_seconds' => 28800, // 8.0h
        'awake_seconds' => 1200, // 96.0%
        'sleep_score' => 90,
    ]);
    SleepRecord::factory()->create([
        'provider' => 'garmin_personal',
        'calendar_date' => '2026-05-15',
        'sleep_seconds' => 28800, // 8.0h
        'awake_seconds' => null, // missing awake -> null efficiency (not 100%)
        'sleep_score' => 88,
    ]);
    // Secondary provider excluded once garmin_personal is configured
    SleepRecord::factory()->create([
        'provider' => 'oura',
        'calendar_date' => '2026-05-15',
        'sleep_seconds' => 18000,
        'awake_seconds' => 3600,
        'sleep_score' => 40,
    ]);

    app(HealthSourceRegistry::class)->saveConfig(['sleep' => 'garmin_personal']);

    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-02-02',
        'weight_grams' => 76000,
        'bmi' => 23.4,
        'body_fat_pct' => 17.0,
        'muscle_mass_grams' => 35500,
        'body_water_pct' => 60.0,
        'bone_mass_grams' => 3200,
    ]);
    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-05-15',
        'weight_grams' => 74000,
        'bmi' => 22.8,
        'body_fat_pct' => 15.5,
        'muscle_mass_grams' => 36000,
        'body_water_pct' => 61.5,
        'bone_mass_grams' => 3200,
    ]);

    DailyMetric::factory()->create([
        'calendar_date' => '2026-05-15',
        'day_duration_seconds' => 86400,
        'resting_hr' => 48,
        'avg_stress' => 22,
        'steps' => 11500,
        'hydration_ml' => 2500,
    ]);

    Vo2MaxRecord::factory()->create([
        'calendar_date' => '2026-05-15',
        'sport' => 'running',
        'vo2_max_precise' => 56.4,
    ]);

    FitnessAgeRecord::factory()->create([
        'calendar_date' => '2026-05-15',
        'chronological_age' => 35.0,
        'fitness_age' => 28.5,
    ]);

    // > 90 days -> auto-switches to weekly and averages the 2 nights in week 2026-02-02
    SplitlineServer::tool(GetHealthTrendsTool::class, [
        'from' => '2026-02-01',
        'to' => '2026-05-20',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('units', 'metric')
            ->where('granularity', 'weekly')
            ->where('domains.sleep.record_count', 3)
            ->where('domains.sleep.series.0.week_start', '2026-02-02')
            ->where('domains.sleep.series.0.sample_days', 2)
            ->where('domains.sleep.series.0.sleep_hours', 7.5)
            ->where('domains.sleep.series.0.sleep_score', 80)
            ->where('domains.sleep.series.0.sleep_efficiency_pct', 93)
            ->where('domains.sleep.series.1.sleep_efficiency_pct', null)
            ->where('domains.sleep.summary.sleep_efficiency_pct.n', 2)
            ->where('domains.sleep.summary.sleep_efficiency_pct.first', 90)
            ->where('domains.sleep.summary.sleep_efficiency_pct.latest', 96)
            ->where('domains.sleep.summary.sleep_efficiency_pct.delta', 6)
            ->where('domains.weight.summary.weight_kg.delta', -2)
            ->where('domains.weight.summary.bone_mass_kg.latest', 3.2)
            ->where('domains.vo2_max.by_sport.running.summary.latest', 56.4)
            ->where('domains.fitness_age.summary.fitness_age.latest', 28.5)
            ->etc());
});

it('computes SleepRecord::efficiencyPct() accurately for zero-sleep, missing-awake, and zero-total nights', function () {
    $zeroSleepWithAwake = new SleepRecord([
        'sleep_seconds' => 0,
        'awake_seconds' => 3600,
    ]);
    expect($zeroSleepWithAwake->efficiencyPct())->toBe(0.0);

    $missingAwake = new SleepRecord([
        'sleep_seconds' => 28800,
        'awake_seconds' => null,
    ]);
    expect($missingAwake->efficiencyPct())->toBeNull();

    $zeroTotal = new SleepRecord([
        'sleep_seconds' => 0,
        'awake_seconds' => 0,
    ]);
    expect($zeroTotal->efficiencyPct())->toBeNull();

    $normalNight = new SleepRecord([
        'sleep_seconds' => 27000,
        'awake_seconds' => 3000,
    ]);
    expect($normalNight->efficiencyPct())->toBe(90.0);
});

it('excludes unrecognized EF basis, counts only valid sleep/hrv nights, exposes peak_tsb & peak_ramp_rate_7d, and matches Banister TRIMP parity in compare-periods', function () {
    // Period A: 1 valid sleep night + 1 zero/placeholder sleep night; 1 valid HRV + 1 zero HRV
    SleepRecord::factory()->create([
        'calendar_date' => '2026-04-05',
        'sleep_seconds' => 28800,
        'awake_seconds' => 1200,
        'sleep_score' => 84,
    ]);
    SleepRecord::factory()->create([
        'calendar_date' => '2026-04-06',
        'sleep_seconds' => 0,
        'awake_seconds' => 0,
        'sleep_score' => 0,
    ]);
    HrvRecord::factory()->create([
        'calendar_date' => '2026-04-05',
        'last_night_avg' => 62,
    ]);
    HrvRecord::factory()->create([
        'calendar_date' => '2026-04-06',
        'last_night_avg' => 0,
    ]);

    // Average-HR-only activity (no tss, no training_load, no HR zone seconds) with unrecognized EF basis
    $hrOnlyRunA = Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-04-05 08:00:00',
        'started_at_utc' => '2026-04-05 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3600.0,
        'avg_hr' => 155,
        'tss' => null,
        'training_load' => null,
        'hr_zone_1_seconds' => null,
        'hr_zone_2_seconds' => null,
        'hr_zone_3_seconds' => null,
        'hr_zone_4_seconds' => null,
        'hr_zone_5_seconds' => null,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $hrOnlyRunA->id,
        'efficiency_factor' => 1.50,
        'decoupling_metric' => 'unknown_basis',
    ]);

    $hrOnlyRunB = Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-05-05 08:00:00',
        'started_at_utc' => '2026-05-05 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3600.0,
        'avg_hr' => 160,
        'tss' => null,
        'training_load' => null,
        'hr_zone_1_seconds' => null,
        'hr_zone_2_seconds' => null,
        'hr_zone_3_seconds' => null,
        'hr_zone_4_seconds' => null,
        'hr_zone_5_seconds' => null,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $hrOnlyRunB->id,
        'efficiency_factor' => 1.65,
        'decoupling_metric' => null,
    ]);

    $expectedLoadA = app(TrainingLoadService::class)->resolveActivityLoad($hrOnlyRunA)['load'] ?? 0.0;
    $expectedLoadB = app(TrainingLoadService::class)->resolveActivityLoad($hrOnlyRunB)['load'] ?? 0.0;
    expect($expectedLoadA)->toBeGreaterThan(0.0)
        ->and($expectedLoadB)->toBeGreaterThan($expectedLoadA);

    SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2026-04-01', 'to' => '2026-04-07'],
        'period_b' => ['from' => '2026-05-01', 'to' => '2026-05-07'],
        'sport' => 'running',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('periods.period_a.samples.sleep_nights', 1)
            ->where('periods.period_a.samples.hrv_nights', 1)
            ->where('training_and_performance.ef_basis', null)
            ->where('training_and_performance.ef_excluded_sessions.period_a', 1)
            ->where('training_and_performance.ef_excluded_sessions.period_b', 1)
            ->where('training_and_performance.avg_efficiency_factor.period_a', null)
            ->where('training_and_performance.avg_efficiency_factor.period_b', null)
            // Single 7-day week => weekly_load equals the Banister TRIMP load of that session
            ->where('training_and_performance.weekly_load.period_a', fn (int|float $v): bool => abs((float) $v - round($expectedLoadA, 1)) < 0.001)
            ->where('training_and_performance.weekly_load.period_b', fn (int|float $v): bool => abs((float) $v - round($expectedLoadB, 1)) < 0.001)
            ->has('training_and_performance.peak_tsb.period_a')
            ->has('training_and_performance.peak_tsb.period_b')
            ->has('training_and_performance.peak_ramp_rate_7d.period_a')
            ->has('training_and_performance.peak_ramp_rate_7d.period_b')
            ->where('training_and_performance.peak_ramp_rate_7d.period_a', fn (mixed $v): bool => is_numeric($v) && (float) $v > 0.0)
            ->etc());
});

it('filters Garmin sentinel values, supports metrics subset, exposes HRV, nap_hours, lowest_spo2, travel days, and weight sample_days vs sample_count in get-health-trends', function () {
    // Valid day (Monday 2026-06-01)
    SleepRecord::factory()->create([
        'calendar_date' => '2026-06-01',
        'sleep_seconds' => 27000, // 7.5h
        'awake_seconds' => 1800,
        'nap_seconds' => 1800, // 0.5h
        'sleep_score' => 84,
    ]);
    HrvRecord::factory()->create([
        'calendar_date' => '2026-06-01',
        'last_night_avg' => 68,
        'weekly_avg' => 66,
        'last_night_5min_high' => 92,
        'status' => 'BALANCED',
        'baseline_balanced_low' => 58,
        'baseline_balanced_upper' => 75,
    ]);
    // 30h travel day -> calories normalized by 24/30 = 0.8
    DailyMetric::factory()->create([
        'calendar_date' => '2026-06-01',
        'day_duration_seconds' => 108000,
        'resting_hr' => 48,
        'avg_stress' => 24,
        'avg_spo2' => 97.5,
        'lowest_spo2' => 91.0,
        'bmr_calories' => 2000,
        'active_calories' => 1000,
        'total_calories' => 3000,
    ]);

    // Sentinel day (Tuesday 2026-06-02) with Garmin sentinel values
    SleepRecord::factory()->create([
        'calendar_date' => '2026-06-02',
        'sleep_seconds' => 28800,
        'awake_seconds' => 1200,
        'nap_seconds' => 0,
        'sleep_score' => 0, // sentinel
    ]);
    HrvRecord::factory()->create([
        'calendar_date' => '2026-06-02',
        'last_night_avg' => 0, // sentinel
        'weekly_avg' => 0,
        'status' => 'LOW',
    ]);
    DailyMetric::factory()->create([
        'calendar_date' => '2026-06-02',
        'day_duration_seconds' => 86400,
        'resting_hr' => 0, // sentinel
        'avg_stress' => -1, // sentinel
        'avg_spo2' => 0.0, // sentinel
        'lowest_spo2' => 0.0, // sentinel
        'bmr_calories' => 1800,
        'active_calories' => 500,
        'total_calories' => 2300,
    ]);

    // Two weigh-ins on the same calendar_date (2026-06-01) -> sample_days=1, sample_count=2
    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-06-01',
        'measured_at' => '2026-06-01 07:00:00',
        'weight_grams' => 75000,
    ]);
    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-06-01',
        'measured_at' => '2026-06-01 20:00:00',
        'weight_grams' => 76000,
    ]);

    // Daily granularity checks
    SplitlineServer::tool(GetHealthTrendsTool::class, [
        'from' => '2026-06-01',
        'to' => '2026-06-07',
        'granularity' => 'daily',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('granularity', 'daily')
            // Sleep sentinels + nap_hours parity
            ->where('domains.sleep.series.0.nap_hours', 0.5)
            ->where('domains.sleep.series.0.sleep_score', 84)
            ->where('domains.sleep.series.1.sleep_score', null)
            ->where('domains.sleep.summary.sleep_score.n', 1)
            ->where('domains.sleep.summary.nap_hours.max', 0.5)
            // HRV domain & sentinel filtering
            ->where('domains.hrv.series.0.last_night_avg', 68)
            ->where('domains.hrv.series.0.status', 'BALANCED')
            ->where('domains.hrv.series.1.last_night_avg', null)
            ->where('domains.hrv.summary.last_night_avg.n', 1)
            ->where('domains.hrv.summary.last_night_avg.avg', 68)
            // Daily sentinels, lowest_spo2, and travel-day calorie normalization
            ->where('domains.daily.travel_days', 1)
            ->where('domains.daily.series.0.is_travel_day', true)
            ->where('domains.daily.series.0.calories_normalized', true)
            ->where('domains.daily.series.0.total_calories', 2400)
            ->where('domains.daily.series.0.lowest_spo2', 91)
            ->where('domains.daily.series.1.resting_hr', null)
            ->where('domains.daily.series.1.avg_stress', null)
            ->where('domains.daily.series.1.avg_spo2', null)
            ->where('domains.daily.series.1.lowest_spo2', null)
            ->where('domains.daily.summary.resting_hr.n', 1)
            ->where('domains.daily.summary.avg_stress.n', 1)
            ->where('domains.daily.summary.avg_spo2.n', 1)
            ->where('domains.daily.summary.lowest_spo2.n', 1)
            ->where('domains.daily.summary.lowest_spo2.min', 91)
            ->etc());

    // Weekly granularity checks: nap_hours, lowest_spo2, travel_days, and weight sample_days vs sample_count
    SplitlineServer::tool(GetHealthTrendsTool::class, [
        'from' => '2026-06-01',
        'to' => '2026-06-07',
        'granularity' => 'weekly',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('granularity', 'weekly')
            ->where('domains.sleep.series.0.nap_hours', 0.25)
            ->where('domains.daily.series.0.lowest_spo2', 91)
            ->where('domains.daily.series.0.travel_days', 1)
            ->where('domains.hrv.series.0.last_night_avg', 68)
            ->where('domains.hrv.series.0.status', 'LOW')
            ->where('domains.weight.series.0.sample_days', 1)
            ->where('domains.weight.series.0.sample_count', 2)
            ->where('domains.weight.series.0.weight_kg', 75.5)
            ->etc());

    // Metrics subset filtering returns only requested domains
    SplitlineServer::tool(GetHealthTrendsTool::class, [
        'from' => '2026-06-01',
        'to' => '2026-06-07',
        'metrics' => ['hrv', 'sleep'],
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('metrics', ['hrv', 'sleep'])
            ->has('domains.hrv')
            ->has('domains.sleep')
            ->missing('domains.daily')
            ->missing('domains.weight')
            ->missing('domains.vo2_max')
            ->missing('domains.fitness_age')
            ->etc());
});

it('exposes includes_today on Sunday, computes wow_ramp_pct from unrounded totals, rejects wholly-future ranges, and returns null scenarios when anchor has no data', function () {
    // Today is Sunday 2026-06-14: current week 2026-06-08..2026-06-14 has 7 covered days AND includes_today = true
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-14 12:00:00', 'UTC'));

    // First verify target_date when anchor has_data: false -> scenarios: null with explanatory note
    SplitlineServer::tool(GetTrainingLoadTool::class, [
        'from' => '2026-06-01',
        'to' => '2026-06-14',
        'target_date' => '2026-07-15',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('has_data', false)
            ->where('target_projection.scenarios', null)
            ->where('target_projection.note', fn (mixed $note): bool => is_string($note) && str_contains($note, 'No training load history'))
            ->etc());

    // Wholly-future from..to returns a tool error
    SplitlineServer::tool(GetTrainingLoadTool::class, [
        'from' => '2026-06-20',
        'to' => '2026-06-25',
    ])->assertHasErrors(['from cannot be in the future']);

    // Week 1 (2026-06-01..07): 1004 m (rounds to 1.00 km), 3614 s (rounds to 1.00 h)
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-02 08:00:00',
        'started_at_utc' => '2026-06-02 08:00:00',
        'distance_meters' => 1004.0,
        'duration_seconds' => 3614.0,
        'tss' => 50.0,
    ]);

    // Week 2 (2026-06-08..14, includes today Sunday): 1006 m (rounds to 1.01 km), 3622 s (rounds to 1.01 h)
    // Rounded WoW would be +1.0%, whereas unrounded WoW is (1006-1004)/1004 = +0.2% and (3622-3614)/3614 = +0.2%!
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-10 08:00:00',
        'started_at_utc' => '2026-06-10 08:00:00',
        'distance_meters' => 1006.0,
        'duration_seconds' => 3622.0,
        'tss' => 50.0,
    ]);

    SplitlineServer::tool(GetTrainingLoadTool::class, [
        'from' => '2026-06-01',
        'to' => '2026-06-14',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('weekly_volume_and_load.0.includes_today', false)
            ->where('weekly_volume_and_load.0.distance_km', 1)
            ->where('weekly_volume_and_load.0.duration_hours', 1)
            ->where('weekly_volume_and_load.1.is_partial', false)
            ->where('weekly_volume_and_load.1.includes_today', true)
            ->where('weekly_volume_and_load.1.distance_km', 1.01)
            ->where('weekly_volume_and_load.1.duration_hours', 1.01)
            ->where('weekly_volume_and_load.1.wow_ramp_pct.distance', 0.2)
            ->where('weekly_volume_and_load.1.wow_ramp_pct.duration', 0.2)
            ->etc());
});
