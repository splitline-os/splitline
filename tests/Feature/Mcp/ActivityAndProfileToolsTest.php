<?php

use App\Mcp\Resources\ActivitySummaryResource;
use App\Mcp\Resources\AthleteProfileResource;
use App\Mcp\Resources\SplitlineGlossaryResource;
use App\Mcp\Resources\SplitlineOverviewResource;
use App\Mcp\Servers\SplitlineServer;
use App\Mcp\Tools\AggregateActivitiesTool;
use App\Mcp\Tools\AnalyzeCorrelationsTool;
use App\Mcp\Tools\CompareActivitiesTool;
use App\Mcp\Tools\ComparePeriodsTool;
use App\Mcp\Tools\GetActivityAnalysisTool;
use App\Mcp\Tools\GetActivityWindowTool;
use App\Mcp\Tools\GetAthleteStateTool;
use App\Mcp\Tools\GetBestEffortHistoryTool;
use App\Mcp\Tools\GetHealthTrendsTool;
use App\Mcp\Tools\GetRouteHistoryTool;
use App\Mcp\Tools\GetSegmentHistoryTool;
use App\Mcp\Tools\GetTrainingLoadTool;
use App\Mcp\Tools\ListActivitiesTool;
use App\Mcp\Tools\ListBestEffortsTool;
use App\Mcp\Tools\ListMatchedRoutesTool;
use App\Mcp\Tools\ListSegmentsTool;
use App\Models\Activity;
use App\Models\ActivityDerivedMetric;
use App\Models\ActivityRouteFingerprint;
use App\Models\ActivityStream;
use App\Models\AppSetting;
use App\Models\BestEffort;
use App\Models\DailyMetric;
use App\Models\FitnessAgeRecord;
use App\Models\HeartRateZone;
use App\Models\HrvRecord;
use App\Models\RouteCluster;
use App\Models\Segment;
use App\Models\SegmentEffort;
use App\Models\SleepRecord;
use App\Models\Vo2MaxRecord;
use App\Models\WeightGoal;
use App\Models\WeightMeasurement;
use App\Services\Fitness\TrainingLoadService;
use App\Support\AppSettings;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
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

it('registers all 16 read tools and 4 data resources when enabled and hides all of them when MCP_ENABLED=false', function () {
    $allTools = [
        GetAthleteStateTool::class,
        ComparePeriodsTool::class,
        GetTrainingLoadTool::class,
        GetHealthTrendsTool::class,
        AggregateActivitiesTool::class,
        ListActivitiesTool::class,
        GetActivityAnalysisTool::class,
        GetActivityWindowTool::class,
        CompareActivitiesTool::class,
        AnalyzeCorrelationsTool::class,
        ListBestEffortsTool::class,
        GetBestEffortHistoryTool::class,
        ListMatchedRoutesTool::class,
        GetRouteHistoryTool::class,
        ListSegmentsTool::class,
        GetSegmentHistoryTool::class,
    ];

    $staticResources = [
        SplitlineOverviewResource::class,
        AthleteProfileResource::class,
        SplitlineGlossaryResource::class,
    ];

    config(['splitline_mcp.enabled' => true]);

    SplitlineServer::tools()->assertRegistered($allTools);
    SplitlineServer::resources()->assertRegistered($staticResources);

    config(['splitline_mcp.enabled' => false]);

    SplitlineServer::tools()->assertNotRegistered($allTools);
    SplitlineServer::resources()->assertNotRegistered($staticResources);

    SplitlineServer::tool(GetAthleteStateTool::class)->assertNotRegistered();
    SplitlineServer::resource(SplitlineOverviewResource::class)->assertNotRegistered();
    SplitlineServer::resource(ActivitySummaryResource::class, ['activityId' => 1])
        ->assertHasErrors(['Resource [splitline://activities/1] not found.']);
});

it('returns athlete state with matching PMC and rolling HR-zone load, and profile with 180-day outdoor sweat rate', function () {
    AppSetting::query()->updateOrCreate(['key' => 'unit_system'], ['value' => 'imperial']);
    app(AppSettings::class)->flushMemo();

    HeartRateZone::factory()->create([
        'sport' => 'RUNNING',
        'max_hr' => 192,
        'resting_hr' => 46,
        'lactate_threshold_hr' => 174,
        'zone1_floor' => 115,
        'zone2_floor' => 132,
        'zone3_floor' => 148,
        'zone4_floor' => 164,
        'zone5_floor' => 178,
    ]);

    Vo2MaxRecord::factory()->create(['calendar_date' => '2026-06-10', 'sport' => 'running', 'vo2_max_precise' => 58.2]);
    WeightMeasurement::factory()->create(['calendar_date' => '2026-06-14', 'weight_grams' => 72500, 'body_fat_pct' => 13.8]);
    WeightGoal::factory()->create(['start_date' => '2026-06-01', 'goal_grams' => 71000]);
    FitnessAgeRecord::factory()->create(['calendar_date' => '2026-06-14', 'chronological_age' => 34.0, 'fitness_age' => 26.5]);
    DailyMetric::factory()->create(['calendar_date' => '2026-06-15', 'resting_hr' => 46, 'avg_stress' => 21, 'body_battery_high' => 92]);
    SleepRecord::factory()->create(['calendar_date' => '2026-06-15', 'sleep_seconds' => 28800, 'awake_seconds' => 1200, 'sleep_score' => 88]);
    HrvRecord::factory()->create(['calendar_date' => '2026-06-15', 'last_night_avg' => 68, 'weekly_avg' => 66, 'status' => 'BALANCED']);

    // Activity with tss=0 and training_load=null -> MUST fall back to HR-zone hrTSS (1h Z2 = 53.0) matching PMC!
    $outdoorRun = Activity::factory()->create([
        'name' => 'Easy Z2 Run',
        'sport_category' => 'running',
        'is_indoor' => false,
        'started_at_local' => '2026-06-14 07:00:00',
        'started_at_utc' => '2026-06-14 07:00:00',
        'distance_meters' => 12000.0,
        'duration_seconds' => 3600.0,
        'tss' => 0.0,
        'training_load' => null,
        'sweat_loss_ml' => 900,
        'hr_zone_1_seconds' => 0.0,
        'hr_zone_2_seconds' => 3600.0,
        'hr_zone_3_seconds' => 0.0,
        'hr_zone_4_seconds' => 0.0,
        'hr_zone_5_seconds' => 0.0,
    ]);

    // Old outdoor run (> 180 days ago) with huge sweat loss must NOT pollute recent sweat rate
    Activity::factory()->create([
        'sport_category' => 'running',
        'is_indoor' => false,
        'started_at_local' => '2024-06-01 07:00:00',
        'started_at_utc' => '2024-06-01 07:00:00',
        'duration_seconds' => 3600.0,
        'sweat_loss_ml' => 3000,
    ]);

    // Indoor run with sweat loss must NOT pollute outdoor sweat rate
    Activity::factory()->create([
        'sport_category' => 'running',
        'is_indoor' => true,
        'started_at_local' => '2026-06-13 07:00:00',
        'started_at_utc' => '2026-06-13 07:00:00',
        'duration_seconds' => 3600.0,
        'tss' => 0.0,
        'training_load' => 47.0, // tss=0 must NOT hide training_load=47.0
        'sweat_loss_ml' => 2500,
    ]);

    SplitlineServer::tool(GetAthleteStateTool::class, ['date' => '2026-06-15'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('units', 'metric')
            ->where('unit_system', 'imperial')
            // Both PMC load_7d and rolling_training.last_7d.load equal 53 + 47 = 100!
            ->where('pmc.load_7d', 100)
            ->where('rolling_training.last_7d.load', 100)
            ->where('day_health.sleep_efficiency_pct', 96)
            ->where('streaks.current_daily_streak', 2)
            ->where('streaks.longest_daily_streak', 2)
            ->where('streaks.current_weekly_streak', 1)
            ->where('streaks.longest_weekly_streak', 1)
            ->missing('goals')
            ->missing('gear')
            ->etc());

    SplitlineServer::resource(AthleteProfileResource::class)
        ->assertOk()
        ->assertSee([
            '"lactate_threshold_hr":174',
            '"vo2_max":58.2',
            '"weight_kg":72.5',
            '"goal_kg":71',
            '"fitness_age":26.5',
            '"avg_sweat_loss_ml_per_hour":900',
            '"lookback_days":180',
        ]);

    SplitlineServer::resource(SplitlineOverviewResource::class)
        ->assertOk()
        ->assertSee(['"unit_system":"imperial"', '"canonical_mcp_units":"metric"', '"activity_count":3']);

    SplitlineServer::resource(SplitlineGlossaryResource::class)
        ->assertOk()
        ->assertSee(['Efficiency Factor (EF)', 'well_coupled', 'Sleep onset latency']);
});

it('aggregates per-group EF bases without silencing minority sports, aligns load priority, and coerces is_indoor=0/1', function () {
    // 2 cycling sessions with power EF (cycling is overall majority)
    foreach ([1, 2] as $i) {
        $ride = Activity::factory()->create([
            'sport_category' => 'biking',
            'sport_discipline' => 'road',
            'is_indoor' => false,
            'started_at_local' => "2026-06-0{$i} 08:00:00",
            'started_at_utc' => "2026-06-0{$i} 08:00:00",
            'distance_meters' => 40000.0,
            'duration_seconds' => 3600.0,
            'tss' => 0.0, // tss=0 must fall through to training_load=80
            'training_load' => 80.0,
        ]);
        ActivityDerivedMetric::factory()->create([
            'activity_id' => $ride->id,
            'efficiency_factor' => 1.90,
            'decoupling_metric' => 'power',
            'decoupling_pct' => 2.5,
        ]);
    }

    // 1 running session with speed EF and HR-zone-only load (1h Z2 = 53.0)
    $run = Activity::factory()->create([
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'is_indoor' => true,
        'started_at_local' => '2026-06-03 08:00:00',
        'started_at_utc' => '2026-06-03 08:00:00',
        'distance_meters' => 12000.0,
        'duration_seconds' => 3600.0,
        'tss' => null,
        'training_load' => null,
        'hr_zone_1_seconds' => 0.0,
        'hr_zone_2_seconds' => 3600.0,
        'hr_zone_3_seconds' => 0.0,
        'hr_zone_4_seconds' => 0.0,
        'hr_zone_5_seconds' => 0.0,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $run->id,
        'efficiency_factor' => 1.45,
        'decoupling_metric' => 'speed',
        'decoupling_pct' => 3.5,
    ]);

    // Group by sport_category: biking gets power EF 1.9, running ALSO gets its own speed EF 1.45!
    SplitlineServer::tool(AggregateActivitiesTool::class, [
        'group_by' => 'sport_category',
        'from' => '2026-06-01',
        'to' => '2026-06-15',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('groups.0.group_key', 'biking')
            ->where('groups.0.ef_basis', 'power')
            ->where('groups.0.avg_efficiency_factor', 1.9)
            ->where('groups.0.total_load', 160)
            ->where('groups.1.group_key', 'running')
            ->where('groups.1.ef_basis', 'speed')
            ->where('groups.1.avg_efficiency_factor', 1.45)
            ->where('groups.1.total_load', 53)
            ->where('totals.total_load', 213)
            ->etc());

    // is_indoor=1 (integer boolean) filters to only the indoor run
    SplitlineServer::tool(AggregateActivitiesTool::class, [
        'group_by' => 'sport_category',
        'is_indoor' => 1,
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('totals.count', 1)
            ->where('groups.0.group_key', 'running')
            ->etc());

    // Removed gear grouping & filter are explicitly rejected instead of silently broadened
    SplitlineServer::tool(AggregateActivitiesTool::class, [
        'group_by' => 'gear',
    ])->assertHasErrors();

    SplitlineServer::tool(AggregateActivitiesTool::class, [
        'group_by' => 'week',
        'gear_item_id' => 1,
    ])->assertHasErrors(['gear_item_id']);

    // Unknown sport typo returns error instead of silently returning all sports
    SplitlineServer::tool(AggregateActivitiesTool::class, [
        'group_by' => 'week',
        'sport' => 'runnin',
    ])->assertHasErrors(["Unknown sport 'runnin'"]);

    SplitlineServer::tool(ListActivitiesTool::class, [
        'sport' => 'runnin',
    ])->assertHasErrors(["Unknown sport 'runnin'"]);
});

it('slices laps accurately across pauses using start_time/elapsed_seconds and supports time & distance window slicing', function () {
    $activity = Activity::factory()->create([
        'name' => 'Paused Interval Session',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-12 07:30:00',
        'started_at_utc' => '2026-06-12 07:30:00',
        'distance_meters' => 4800.0,
        'duration_seconds' => 900.0,
    ]);

    // 1Hz stream from 0..1200s where 300..599s is a 300s pause!
    $series = [];

    for ($t = 0; $t <= 1200; $t++) {
        $isLap1 = $t < 300;
        $isPause = $t >= 300 && $t < 600;
        $distance = $isLap1 ? ($t * 4.0) : ($isPause ? 1200.0 : (1200.0 + (($t - 600) * 4.0)));
        $series[] = [
            'time' => (float) $t,
            'distance' => $distance,
            'speed' => $isPause ? 0.0 : 4.0,
            'hr' => $isLap1 ? 140.0 : ($isPause ? 110.0 : 170.0),
        ];
    }

    ActivityStream::factory()->create([
        'activity_id' => $activity->id,
        'series' => $series,
        // FIT parser stores `start_time` + `elapsed_seconds` + `duration_seconds`
        'laps' => [
            ['start_time' => 0.0, 'duration_seconds' => 300.0, 'elapsed_seconds' => 600.0, 'distance_meters' => 1200.0],
            ['start_time' => 600.0, 'duration_seconds' => 600.0, 'elapsed_seconds' => 600.0, 'distance_meters' => 2400.0],
        ],
    ]);

    // Lap 2 MUST slice 600..1200s (HR=170), NOT 300..900s!
    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $activity->id,
        'lap_index' => 2,
        'max_points' => 50,
        'fields' => ['time_s', 'hr'],
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('slice.mode', 'lap')
            ->where('slice.start_seconds', 600)
            ->where('slice.end_seconds', 1200)
            ->where('returned_points', 50)
            ->where('points.0.hr', 170)
            ->where('points.49.hr', 170)
            ->etc());

    // Time slicing
    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $activity->id,
        'start_seconds' => 0,
        'end_seconds' => 100,
        'max_points' => 20,
        'fields' => ['time_s', 'hr'],
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('slice.mode', 'time')
            ->where('window_source_points', 101)
            ->where('returned_points', 20)
            ->where('points.0.hr', 140)
            ->etc());

    // Distance slicing
    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $activity->id,
        'start_distance_m' => 2000,
        'end_distance_m' => 3000,
        'max_points' => 25,
        'fields' => ['distance_m', 'hr'],
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('slice.mode', 'distance')
            ->where('returned_points', 25)
            ->where('points.0.hr', 170)
            ->etc());

    // Reject max_points > 300
    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $activity->id,
        'max_points' => 500,
    ])->assertHasErrors();
});

it('keeps all splits past 150km with time-weighted HR/power, isolates peers cleanly, uses pre-activity readiness, and supports stored derived metrics without loading series', function () {
    // Same-day morning race (08:00) with huge load (250): pre-activity readiness must NOT be pulled down by the race itself!
    SleepRecord::factory()->create(['calendar_date' => '2026-06-12', 'sleep_seconds' => 28800, 'awake_seconds' => 1200, 'sleep_score' => 92]);
    HrvRecord::factory()->create(['calendar_date' => '2026-06-12', 'last_night_avg' => 75, 'status' => 'BALANCED', 'baseline_balanced_low' => 60, 'baseline_balanced_upper' => 80]);
    DailyMetric::factory()->create(['calendar_date' => '2026-06-12', 'resting_hr' => 45, 'avg_stress' => 18]);

    $ride = Activity::factory()->create([
        'name' => '200km Gran Fondo',
        'sport_category' => 'biking',
        'sport_discipline' => 'road',
        'is_indoor' => false,
        'started_at_local' => '2026-06-12 08:00:00',
        'started_at_utc' => '2026-06-12 08:00:00',
        'distance_meters' => 200000.0,
        'duration_seconds' => 21600.0,
        'training_load' => 250.0,
        'anaerobic_te' => 3.5,
        'execution_score' => 95,
    ]);

    // Pre-stored derived metrics (the common path)
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $ride->id,
        'efficiency_factor' => 1.85,
        'decoupling_metric' => 'power',
        'decoupling_pct' => 3.2,
        'decoupling_rating' => 'well_coupled',
    ]);

    // 200 km splits where the first 6 splits are fast (100s, HR=140, power=200) and the 7th split is a long climb (600s, HR=180, power=300)
    // Time-weighted HR for block 1 (km 1-7): (6*100*140 + 600*180) / 1200 = 160 (simple avg would be 146!)
    $splits = [];

    for ($km = 1; $km <= 200; $km++) {
        $isClimb = $km === 7;
        $splits[] = [
            'km' => $km,
            'distance_meters' => 1000.0,
            'duration_seconds' => $isClimb ? 600.0 : 100.0,
            'avg_speed' => $isClimb ? 1.667 : 10.0,
            'avg_hr' => $isClimb ? 180 : 140,
            'avg_power' => $isClimb ? 300.0 : 200.0,
            'elevation_gain' => $isClimb ? 200.0 : 5.0,
            'elevation_loss' => 5.0,
        ];
    }

    ActivityStream::factory()->create([
        'activity_id' => $ride->id,
        'series' => [['time' => 0.0, 'hr' => 140.0, 'speed' => 10.0]],
        'km_splits' => $splits,
    ]);

    // Matching outdoor road peer
    $matchingPeer = Activity::factory()->create([
        'sport_category' => 'biking',
        'sport_discipline' => 'road',
        'is_indoor' => false,
        'started_at_local' => '2026-06-05 08:00:00',
        'started_at_utc' => '2026-06-05 08:00:00',
        'distance_meters' => 190000.0,
        'avg_hr' => 150,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $matchingPeer->id,
        'efficiency_factor' => 1.75,
        'decoupling_metric' => 'power',
    ]);

    // Indoor trainer ride at same distance must NOT be included as an outdoor peer!
    Activity::factory()->create([
        'sport_category' => 'biking',
        'sport_discipline' => 'road',
        'is_indoor' => true,
        'started_at_local' => '2026-06-06 08:00:00',
        'started_at_utc' => '2026-06-06 08:00:00',
        'distance_meters' => 195000.0,
        'avg_hr' => 190,
    ]);

    $writes = [];
    DB::listen(static function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $ride->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('derived_metrics.computed_on_the_fly', false)
            ->where('derived_metrics.efficiency_factor', 1.85)
            // Dynamic block size for 200km = ceil(200/30) = 7 km -> 29 rows ending at km 200 (zero dropped splits!)
            ->where('km_splits.grouped', true)
            ->where('km_splits.block_size_km', 7)
            ->where('km_splits.total_splits', 200)
            ->where('km_splits.rows.0.km_range', '1-7')
            ->where('km_splits.rows.0.avg_hr', 160) // time-weighted!
            ->where('km_splits.rows.0.avg_power_w', 250) // time-weighted!
            ->where('km_splits.rows.28.km_range', '197-200')
            // Pre-activity readiness: 0 recovery hours remaining before the 08:00 start (not pulled down by the 250-load race itself)
            ->where('same_day_health.readiness.recovery_hours', 0)
            ->where('same_day_health.readiness.score', fn (int $score): bool => $score >= 75)
            // Only the 1 outdoor road peer matched (indoor ride excluded)
            ->where('peer_comparison.peer_count', 1)
            ->where('peer_comparison.peer_avg_ef', 1.75)
            ->where('peer_comparison.deltas_vs_peers.ef', 0.1)
            ->missing('gear')
            ->etc());

    expect($writes)->toBe([]);
});

it('compares repeated route efforts within a multi-activity route cluster and ignores excluded members', function () {
    $cluster = RouteCluster::factory()->create([
        'name' => 'Park 10K Loop',
        'sport_category' => 'running',
        'distance_meters' => 10000.0,
        'activity_count' => 3,
    ]);

    // Slower elapsed time, but faster average speed: a coffee stop must not hide the faster run.
    $paused = Activity::factory()->create([
        'name' => 'Park 10K - paused',
        'sport_category' => 'running',
        'started_at_local' => '2026-05-01 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3600.0,
        'moving_duration_seconds' => 2700.0,
        'avg_speed' => 3.704,
    ]);
    $steady = Activity::factory()->create([
        'name' => 'Park 10K - steady',
        'sport_category' => 'running',
        'started_at_local' => '2026-05-10 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3000.0,
        'moving_duration_seconds' => 3000.0,
        'avg_speed' => 3.333,
    ]);
    $excluded = Activity::factory()->create([
        'name' => 'Park 10K - bad GPS',
        'sport_category' => 'running',
        'started_at_local' => '2026-05-12 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 1200.0,
        'avg_speed' => 8.333,
        'excluded_at' => now(),
    ]);

    foreach ([$paused, $steady, $excluded] as $member) {
        ActivityRouteFingerprint::factory()->create(['activity_id' => $member->id, 'route_cluster_id' => $cluster->id]);
    }

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, [
        'analysis' => 'route_comparison',
        'activity_id' => $steady->id,
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('match_method', 'route_cluster')
            ->where('route.name', 'Park 10K Loop')
            ->where('attempt_count', 2)
            ->where('fastest_attempt.activity_id', $paused->id)
            ->missing('attempts.0.mean_waypoint_offset_m')
            ->etc());
});

it('falls back to the route matcher thresholds for activities without a multi-activity cluster', function () {
    $geometry = static function (float $northOffsetMeters = 0.0, bool $reversed = false): array {
        $waypoints = [];

        for ($i = 0; $i < 20; $i++) {
            $angle = ($i / 19) * 2.0 * M_PI;
            $waypoints[] = [
                -36.85 + 0.008 * sin($angle) + ($northOffsetMeters / 111320.0),
                174.76 + 0.008 * cos($angle),
            ];
        }

        if ($reversed) {
            $waypoints = array_reverse($waypoints);
        }

        return [
            'route_cluster_id' => RouteCluster::factory()->create(['sport_category' => 'running', 'activity_count' => 1])->id,
            'start_lat' => $waypoints[0][0],
            'start_lng' => $waypoints[0][1],
            'end_lat' => $waypoints[19][0],
            'end_lng' => $waypoints[19][1],
            'distance_meters' => 10000.0,
            'waypoints' => $waypoints,
        ];
    };
    $run = static fn (string $name, string $date, float $avgSpeed = 3.0, array $attributes = []): Activity => Activity::factory()->create([
        'name' => $name,
        'sport_category' => 'running',
        'started_at_local' => "{$date} 08:00:00",
        'distance_meters' => 10000.0,
        'duration_seconds' => 10000.0 / $avgSpeed,
        'avg_speed' => $avgSpeed,
        ...$attributes,
    ]);

    $reference = $run('Reference loop', '2026-05-01');
    ActivityRouteFingerprint::factory()->create(['activity_id' => $reference->id, ...$geometry()]);

    $sameRoute = $run('Same loop, 20 m off', '2026-05-05', 3.5);
    ActivityRouteFingerprint::factory()->create(['activity_id' => $sameRoute->id, ...$geometry(20.0)]);

    // A mean waypoint offset of 200 m exceeds the matcher's 120 m limit for a 10 km route.
    $nearMiss = $run('Parallel street loop', '2026-05-06');
    ActivityRouteFingerprint::factory()->create(['activity_id' => $nearMiss->id, ...$geometry(200.0)]);

    // Same start/end point and bounding box, opposite direction.
    $reversed = $run('Loop run backwards', '2026-05-07');
    ActivityRouteFingerprint::factory()->create(['activity_id' => $reversed->id, ...$geometry(0.0, true)]);

    $excluded = $run('Excluded loop', '2026-05-08', 3.0, ['excluded_at' => now()]);
    ActivityRouteFingerprint::factory()->create(['activity_id' => $excluded->id, ...$geometry()]);

    $unlinked = $run('Manually unlinked loop', '2026-05-09');
    ActivityRouteFingerprint::factory()->create(['activity_id' => $unlinked->id, ...$geometry(), 'route_cluster_id' => null, 'is_unlinked' => true]);

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, [
        'analysis' => 'route_comparison',
        'activity_id' => $reference->id,
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('match_method', 'approximate_geometry')
            ->where('route', null)
            ->where('attempt_count', 2)
            ->where('attempts.0.activity_id', $reference->id)
            ->where('attempts.0.mean_waypoint_offset_m', 0)
            ->where('attempts.1.activity_id', $sameRoute->id)
            ->where('attempts.1.mean_waypoint_offset_m', fn (float $offset): bool => abs($offset - 20.0) < 0.5)
            ->where('fastest_attempt.activity_id', $sameRoute->id)
            ->etc());

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, [
        'analysis' => 'route_comparison',
        'activity_id' => $unlinked->id,
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('has_data', false)
            ->where('match_method', 'unlinked')
            ->etc());
});

it('keeps trail best efforts on their own board and history when trail PRs are tracked separately', function () {
    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'best_efforts' => ['trail_in_running_prs' => false, 'cycling_disciplines' => ['road']],
    ]);

    $roadRun = Activity::factory()->create(['sport_category' => 'running', 'sport_discipline' => 'road']);
    $trailRun = Activity::factory()->trailRunning()->create();
    $roadRide = Activity::factory()->roadBiking()->create();
    $gravelRide = Activity::factory()->gravelCycling()->create();

    BestEffort::factory()->create(['activity_id' => $trailRun->id, 'sport' => 'trail_running', 'distance_key' => '10k', 'distance_meters' => 10000.0, 'elapsed_seconds' => 2300.0, 'achieved_at' => '2026-04-01 08:00:00']);
    BestEffort::factory()->create(['activity_id' => $roadRun->id, 'sport' => 'running', 'distance_key' => '10k', 'distance_meters' => 10000.0, 'elapsed_seconds' => 2400.0, 'achieved_at' => '2026-05-01 08:00:00']);
    BestEffort::factory()->create(['activity_id' => $roadRide->id, 'sport' => 'road_biking', 'distance_key' => '10k', 'distance_meters' => 10000.0, 'elapsed_seconds' => 1000.0, 'achieved_at' => '2026-05-02 08:00:00']);
    // Left over from when gravel PRs were enabled; gravel is no longer a cycling PR discipline.
    BestEffort::factory()->create(['activity_id' => $gravelRide->id, 'sport' => 'gravel_cycling', 'distance_key' => '10k', 'distance_meters' => 10000.0, 'elapsed_seconds' => 900.0, 'achieved_at' => '2026-05-03 08:00:00']);

    SplitlineServer::tool(ListBestEffortsTool::class, ['distance_key' => '10k'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('count', 3)
            ->where('boards.running.best_effort_sports', ['running'])
            ->where('boards.running.count', 1)
            ->where('boards.running.efforts.0.effective_seconds', 2400)
            ->where('boards.trail_running.count', 1)
            ->where('boards.trail_running.efforts.0.effective_seconds', 2300)
            ->where('boards.cycling.best_effort_sports', ['road_biking', 'road_cycling'])
            ->where('boards.cycling.count', 1)
            ->where('boards.cycling.efforts.0.effective_seconds', 1000)
            ->etc());

    SplitlineServer::tool(GetBestEffortHistoryTool::class, ['sport' => 'running', 'distance_key' => '10k'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('breakthrough_count', 1)
            ->where('current_best.activity_id', $roadRun->id)
            ->etc());

    SplitlineServer::tool(GetBestEffortHistoryTool::class, ['sport' => 'trail_running', 'distance_key' => '10k'])
        ->assertOk()
        ->assertStructuredContentPath('current_best.activity_id', $trailRun->id);

    SplitlineServer::tool(GetBestEffortHistoryTool::class, ['sport' => 'cycling', 'distance_key' => '10k'])
        ->assertOk()
        ->assertStructuredContentPath('current_best.activity_id', $roadRide->id);

    SplitlineServer::tool(GetBestEffortHistoryTool::class, ['sport' => 'gravel_cycling', 'distance_key' => '10k'])
        ->assertHasErrors(["Best efforts are not tracked for sport 'gravel_cycling'"]);
});

it('merges trail and enabled cycling disciplines into one board when the sport settings combine them', function () {
    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'best_efforts' => ['trail_in_running_prs' => true, 'cycling_disciplines' => ['road', 'gravel']],
    ]);

    $roadRun = Activity::factory()->create(['sport_category' => 'running', 'sport_discipline' => 'road']);
    $trailRun = Activity::factory()->trailRunning()->create();
    $roadRide = Activity::factory()->roadBiking()->create();
    $gravelRide = Activity::factory()->gravelCycling()->create();

    BestEffort::factory()->create(['activity_id' => $trailRun->id, 'sport' => 'running', 'distance_key' => '10k', 'distance_meters' => 10000.0, 'elapsed_seconds' => 2300.0, 'achieved_at' => '2026-04-01 08:00:00']);
    BestEffort::factory()->create(['activity_id' => $roadRun->id, 'sport' => 'running', 'distance_key' => '10k', 'distance_meters' => 10000.0, 'elapsed_seconds' => 2400.0, 'achieved_at' => '2026-05-01 08:00:00']);
    BestEffort::factory()->create(['activity_id' => $roadRide->id, 'sport' => 'road_biking', 'distance_key' => '10k', 'distance_meters' => 10000.0, 'elapsed_seconds' => 1000.0, 'achieved_at' => '2026-05-02 08:00:00']);
    BestEffort::factory()->create(['activity_id' => $gravelRide->id, 'sport' => 'gravel_cycling', 'distance_key' => '10k', 'distance_meters' => 10000.0, 'elapsed_seconds' => 900.0, 'achieved_at' => '2026-05-03 08:00:00']);

    SplitlineServer::tool(ListBestEffortsTool::class, ['distance_key' => '10k'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->missing('boards.trail_running')
            ->where('boards.running.count', 2)
            ->where('boards.running.efforts.0.activity_id', $trailRun->id)
            ->where('boards.cycling.count', 2)
            ->where('boards.cycling.efforts.0.activity_id', $gravelRide->id)
            ->where('boards.cycling.efforts.1.activity_id', $roadRide->id)
            ->etc());

    SplitlineServer::tool(GetBestEffortHistoryTool::class, ['sport' => 'running', 'distance_key' => '10k'])
        ->assertOk()
        ->assertStructuredContentPath('current_best.activity_id', $trailRun->id);
});

it('returns compare-activities deltas against the baseline and never mixes EF bases', function () {
    $runA = Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-04-10 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3000.0,
        'avg_speed' => 3.333,
        'avg_hr' => 155,
    ]);
    ActivityDerivedMetric::factory()->create(['activity_id' => $runA->id, 'efficiency_factor' => 1.29, 'decoupling_metric' => 'speed', 'decoupling_pct' => 4.2]);

    $runB = Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-05-15 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2800.0,
        'avg_speed' => 3.571,
        'avg_hr' => 152,
    ]);
    ActivityDerivedMetric::factory()->create(['activity_id' => $runB->id, 'efficiency_factor' => 1.41, 'decoupling_metric' => 'speed', 'decoupling_pct' => 2.1]);

    $ride = Activity::factory()->roadBiking()->create(['started_at_local' => '2026-05-20 08:00:00']);
    ActivityDerivedMetric::factory()->create(['activity_id' => $ride->id, 'efficiency_factor' => 1.9, 'decoupling_metric' => 'power', 'decoupling_pct' => 3.0]);

    $excluded = Activity::factory()->create(['excluded_at' => now()]);

    SplitlineServer::tool(CompareActivitiesTool::class, [
        'activity_ids' => [$runA->id, $runB->id, $ride->id, $excluded->id],
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('baseline_activity_id', $runA->id)
            ->where('compared_count', 3)
            ->where('missing_or_excluded_ids', [$excluded->id])
            ->where('activities.1.deltas_vs_baseline.duration_delta_s', -200)
            ->where('activities.1.deltas_vs_baseline.hr_delta', -3)
            ->where('activities.1.deltas_vs_baseline.ef_delta', 0.12)
            ->where('activities.2.deltas_vs_baseline.ef_delta', null)
            ->etc());
});

it('aggregates weekly volume with longest sessions and time-weighted polarized HR split while hiding excluded activities', function () {
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-01 08:00:00', // Monday
        'distance_meters' => 10000.0,
        'duration_seconds' => 3600.0,
        'hr_zone_1_seconds' => 600.0,
        'hr_zone_2_seconds' => 2400.0,
        'hr_zone_3_seconds' => 300.0,
        'hr_zone_4_seconds' => 300.0,
        'hr_zone_5_seconds' => 0.0,
    ]);
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-07 08:00:00', // Sunday, same week
        'distance_meters' => 21100.0,
        'duration_seconds' => 7200.0,
        'hr_zone_1_seconds' => 0.0,
        'hr_zone_2_seconds' => 6000.0,
        'hr_zone_3_seconds' => 600.0,
        'hr_zone_4_seconds' => 600.0,
        'hr_zone_5_seconds' => 0.0,
    ]);
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-03 08:00:00',
        'distance_meters' => 50000.0,
        'duration_seconds' => 18000.0,
        'excluded_at' => now(),
    ]);
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-08 08:00:00', // next Monday
        'distance_meters' => 5000.0,
        'duration_seconds' => 1800.0,
    ]);

    SplitlineServer::tool(AggregateActivitiesTool::class, [
        'group_by' => 'week',
        'from' => '2026-06-01',
        'to' => '2026-06-14',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('groups', 2)
            ->where('groups.0.group_key', '2026-06-01')
            ->where('groups.0.count', 2)
            ->where('groups.0.longest_distance_km', 21.1)
            ->where('groups.0.longest_duration_hours', 2)
            ->where('groups.0.polarized_hr_split.hr_low_pct', 83.3)
            ->where('groups.0.polarized_hr_split.hr_moderate_pct', 8.3)
            ->where('groups.0.polarized_hr_split.hr_high_pct', 8.3)
            ->where('groups.1.group_key', '2026-06-08')
            ->where('totals.count', 3)
            ->where('totals.longest_distance_km', 21.1)
            ->etc());
});

it('runs correlations with an explicit sport default, without scatter arrays, and a single-basis aerobic efficiency trend', function () {
    foreach ([['2026-04-10', 1.29], ['2026-05-15', 1.41]] as [$date, $ef]) {
        $run = Activity::factory()->create(['sport_category' => 'running', 'started_at_local' => "{$date} 08:00:00"]);
        ActivityDerivedMetric::factory()->create(['activity_id' => $run->id, 'efficiency_factor' => $ef, 'decoupling_metric' => 'speed']);
    }

    $ride = Activity::factory()->roadBiking()->create(['started_at_local' => '2026-05-20 08:00:00']);
    ActivityDerivedMetric::factory()->create(['activity_id' => $ride->id, 'efficiency_factor' => 1.9, 'decoupling_metric' => 'power']);

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, ['analysis' => 'sleep_vs_performance'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('filters.sport', 'running')
            ->has('result')
            ->missing('result.scatter')
            ->etc());

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, ['analysis' => 'sleep_vs_performance', 'sport' => 'cycling'])
        ->assertOk()
        ->assertStructuredContentPath('filters.sport', 'cycling');

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, ['analysis' => 'aerobic_efficiency_trend', 'months' => 6])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('filters.sport', 'all')
            ->where('ef_basis', 'speed')
            ->where('ef_excluded_sessions', 1)
            ->where('trend.first_month_ef', 1.29)
            ->where('trend.latest_month_ef', 1.41)
            ->where('trend.ef_delta', 0.12)
            ->etc());
});

it('rejects sport keys that activity scoping cannot filter consistently', function (string $sport) {
    SplitlineServer::tool(AggregateActivitiesTool::class, ['group_by' => 'week', 'sport' => $sport])
        ->assertHasErrors(["Unknown sport '{$sport}'"]);

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, ['analysis' => 'sleep_vs_performance', 'sport' => $sport])
        ->assertHasErrors(["Unknown sport '{$sport}'"]);
})->with(['other', 'biking_other']);

it('executes zero SQL writes across all 13 MCP tools and 4 data resources and never loads raw streams in compare-activities', function () {
    $run1 = Activity::factory()->create([
        'name' => 'Morning Run 1',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-10 08:00:00',
        'started_at_utc' => '2026-06-10 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2700.0,
        'avg_speed' => 3.704,
        'avg_hr' => 155,
    ]);
    $run2 = Activity::factory()->create([
        'name' => 'Morning Run 2',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-12 08:00:00',
        'started_at_utc' => '2026-06-12 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2600.0,
        'avg_speed' => 3.846,
        'avg_hr' => 152,
    ]);
    ActivityStream::factory()->create([
        'activity_id' => $run1->id,
        'series' => [
            ['time' => 0.0, 'distance' => 0.0, 'speed' => 3.7, 'hr' => 150.0],
            ['time' => 1500.0, 'distance' => 5550.0, 'speed' => 3.7, 'hr' => 155.0],
        ],
    ]);

    $writes = [];
    $compareStreamQueries = [];
    $recordingCompare = false;

    DB::listen(static function (QueryExecuted $query) use (&$writes, &$compareStreamQueries, &$recordingCompare): void {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }

        if ($recordingCompare && str_contains(strtolower($query->sql), 'activity_streams')) {
            $compareStreamQueries[] = $query->sql;
        }
    });

    SplitlineServer::tool(GetAthleteStateTool::class)->assertOk();
    SplitlineServer::tool(ComparePeriodsTool::class, [
        'period_a' => ['from' => '2026-05-01', 'to' => '2026-05-31'],
        'period_b' => ['from' => '2026-06-01', 'to' => '2026-06-15'],
    ])->assertOk();
    SplitlineServer::tool(GetTrainingLoadTool::class, ['from' => '2026-06-01', 'to' => '2026-06-15'])->assertOk();
    SplitlineServer::tool(GetHealthTrendsTool::class, ['from' => '2026-06-01', 'to' => '2026-06-15'])->assertOk();
    SplitlineServer::tool(AggregateActivitiesTool::class, ['group_by' => 'week'])->assertOk();
    SplitlineServer::tool(ListActivitiesTool::class)->assertOk();
    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $run1->id])->assertOk();
    SplitlineServer::tool(GetActivityWindowTool::class, ['activity_id' => $run1->id])->assertOk();

    $recordingCompare = true;
    SplitlineServer::tool(CompareActivitiesTool::class, ['activity_ids' => [$run1->id, $run2->id]])->assertOk();
    $recordingCompare = false;

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, ['analysis' => 'sleep_vs_performance'])->assertOk();
    SplitlineServer::tool(ListBestEffortsTool::class)->assertOk();
    SplitlineServer::tool(GetBestEffortHistoryTool::class, ['sport' => 'running', 'distance_key' => '5k'])->assertOk();

    SplitlineServer::resource(SplitlineOverviewResource::class)->assertOk();
    SplitlineServer::resource(AthleteProfileResource::class)->assertOk();
    SplitlineServer::resource(SplitlineGlossaryResource::class)->assertOk();
    SplitlineServer::resource(ActivitySummaryResource::class, ['activityId' => $run1->id])->assertOk();

    expect($writes)->toBe([])
        ->and($compareStreamQueries)->toBe([]);
});

it('computes derived metrics on the fly with zero writes, isolates null-discipline and mixed-EF peers, and hides excluded activities across tools and resources', function () {
    $activity = Activity::factory()->create([
        'name' => 'Unstored Derived Run',
        'sport_category' => 'running',
        'sport_discipline' => null,
        'is_indoor' => false,
        'started_at_local' => '2026-06-12 07:30:00',
        'started_at_utc' => '2026-06-12 07:30:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2400.0,
        'avg_speed' => 4.167,
        'avg_hr' => 160,
    ]);

    // 1000-point 2s-interval stream (2000s >= 1200s decoupling threshold) with NO stored activity_derived_metrics
    $series = [];

    for ($i = 0; $i < 1000; $i++) {
        $t = $i * 2.0;
        $series[] = [
            'time' => $t,
            'distance' => $t * 4.0,
            'speed' => 4.0,
            'hr' => $i < 500 ? 150.0 : 156.0,
        ];
    }

    ActivityStream::factory()->create([
        'activity_id' => $activity->id,
        'series' => $series,
    ]);

    // Target activity with NO derived metrics and NO stream (to test peer dominant-EF separation + null discipline)
    $noDerivedTarget = Activity::factory()->create([
        'name' => 'No Stream Run',
        'sport_category' => 'running',
        'sport_discipline' => null,
        'is_indoor' => false,
        'started_at_local' => '2026-06-14 08:00:00',
        'started_at_utc' => '2026-06-14 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2700.0,
    ]);

    // 2 matching null-discipline outdoor peers with speed EF + 1 with power EF -> peer dominant basis = speed (power NOT pooled!)
    foreach ([['2026-06-01', 1.40, 'speed'], ['2026-06-02', 1.50, 'speed'], ['2026-06-03', 2.50, 'power']] as [$d, $ef, $metric]) {
        $peer = Activity::factory()->create([
            'sport_category' => 'running',
            'sport_discipline' => null,
            'is_indoor' => false,
            'started_at_local' => "{$d} 08:00:00",
            'started_at_utc' => "{$d} 08:00:00",
            'distance_meters' => 10000.0,
        ]);
        ActivityDerivedMetric::factory()->create([
            'activity_id' => $peer->id,
            'efficiency_factor' => $ef,
            'decoupling_metric' => $metric,
        ]);
    }

    // Trail run at same distance must NOT match a null-discipline target
    Activity::factory()->create([
        'sport_category' => 'running',
        'sport_discipline' => 'trail',
        'is_indoor' => false,
        'started_at_local' => '2026-06-04 08:00:00',
        'started_at_utc' => '2026-06-04 08:00:00',
        'distance_meters' => 10000.0,
    ]);

    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $activity->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('derived_metrics.computed_on_the_fly', true)
            ->where('derived_metrics.decoupling_metric', 'speed')
            ->etc());

    expect(ActivityDerivedMetric::query()->where('activity_id', $activity->id)->exists())->toBeFalse();

    // Peer comparison for target without EF basis picks dominant peer basis (speed) -> avg (1.40 + 1.50)/2 = 1.45, ignoring 2.50 power EF and excluding trail run!
    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $noDerivedTarget->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('peer_comparison.peer_count', 4) // 3 null-discipline peers + $activity (also null-discipline), trail excluded!
            ->where('peer_comparison.peer_ef_basis', 'speed')
            ->where('peer_comparison.peer_avg_ef', 1.45)
            ->where('peer_comparison.deltas_vs_peers.ef', null)
            ->etc());

    // Excluded activity is hidden everywhere
    $excluded = Activity::factory()->create([
        'name' => 'Hidden Excluded Run',
        'excluded_at' => now(),
    ]);
    BestEffort::factory()->create([
        'activity_id' => $excluded->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 600.0,
        'achieved_at' => '2026-06-14 08:00:00',
    ]);

    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $excluded->id])
        ->assertHasErrors(['Activity not found.']);
    SplitlineServer::tool(GetActivityWindowTool::class, ['activity_id' => $excluded->id])
        ->assertHasErrors(['Activity not found.']);
    SplitlineServer::resource(ActivitySummaryResource::class, ['activityId' => $excluded->id])
        ->assertHasErrors(['Activity not found.']);
    SplitlineServer::tool(ListBestEffortsTool::class, ['sport' => 'running', 'distance_key' => '5k'])
        ->assertOk()
        ->assertStructuredContentPath('count', 0);
    SplitlineServer::tool(GetBestEffortHistoryTool::class, ['sport' => 'running', 'distance_key' => '5k'])
        ->assertOk()
        ->assertStructuredContentPath('breakthrough_count', 0);
});

it('includes manually excluded best-effort rows only when include_excluded is true while keeping excluded activities hidden', function () {
    $visibleRun = Activity::factory()->create([
        'name' => 'Visible 5K Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-01 08:00:00',
        'started_at_utc' => '2026-06-01 08:00:00',
    ]);
    $visibleFlaggedRun = Activity::factory()->create([
        'name' => 'Visible Run With Excluded Effort',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-10 08:00:00',
        'started_at_utc' => '2026-06-10 08:00:00',
    ]);
    $excludedActivity = Activity::factory()->create([
        'name' => 'Excluded Activity Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-15 08:00:00',
        'started_at_utc' => '2026-06-15 08:00:00',
        'excluded_at' => now(),
    ]);

    BestEffort::factory()->create([
        'activity_id' => $visibleRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1200.0,
        'achieved_at' => '2026-06-01 08:20:00',
        'is_excluded' => false,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $visibleFlaggedRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1100.0,
        'achieved_at' => '2026-06-10 08:18:20',
        'is_excluded' => true,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $excludedActivity->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 900.0,
        'achieved_at' => '2026-06-15 08:15:00',
        'is_excluded' => false,
    ]);

    // Default (include_excluded omitted/false): only the non-excluded effort on the visible activity appears
    SplitlineServer::tool(ListBestEffortsTool::class, ['sport' => 'running', 'distance_key' => '5k'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('count', 1)
            ->where('boards.running.count', 1)
            ->where('boards.running.total', 1)
            ->where('boards.running.efforts.0.activity_id', $visibleRun->id)
            ->where('boards.running.efforts.0.is_excluded', false)
            ->etc());

    SplitlineServer::tool(GetBestEffortHistoryTool::class, ['sport' => 'running', 'distance_key' => '5k'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('breakthrough_count', 1)
            ->where('progression.0.activity_id', $visibleRun->id)
            ->etc());

    // include_excluded=true: admits the is_excluded effort on the visible activity, while excluded activities stay hidden
    SplitlineServer::tool(ListBestEffortsTool::class, [
        'sport' => 'running',
        'distance_key' => '5k',
        'include_excluded' => true,
    ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('count', 2)
            ->where('boards.running.count', 2)
            ->where('boards.running.total', 2)
            ->where('boards.running.efforts.0.activity_id', $visibleFlaggedRun->id)
            ->where('boards.running.efforts.0.is_excluded', true)
            ->where('boards.running.efforts.1.activity_id', $visibleRun->id)
            ->where('boards.running.efforts.1.is_excluded', false)
            ->etc());

    SplitlineServer::tool(GetBestEffortHistoryTool::class, [
        'sport' => 'running',
        'distance_key' => '5k',
        'include_excluded' => true,
    ])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('breakthrough_count', 2)
            ->where('progression.0.activity_id', $visibleRun->id)
            ->where('progression.1.activity_id', $visibleFlaggedRun->id)
            ->etc());
});

it('observes fresh DB settings across consecutive MCP calls in console/stdio mode via flushMemo()', function () {
    SplitlineServer::resource(SplitlineOverviewResource::class)
        ->assertOk()
        ->assertSee('"unit_system":"metric"');

    AppSetting::query()->updateOrCreate(['key' => 'unit_system'], ['value' => 'imperial']);
    AppSetting::query()->updateOrCreate(['key' => SportRegistry::SETTINGS_KEY], ['value' => ['mode' => 'custom']]);
    AppSetting::query()->updateOrCreate(['key' => HealthSourceRegistry::SETTINGS_KEY], ['value' => ['sleep' => 'garmin_personal']]);

    SplitlineServer::resource(SplitlineOverviewResource::class)
        ->assertOk()
        ->assertSee(['"unit_system":"imperial"', '"mode":"custom"']);

    expect(app(HealthSourceRegistry::class)->configuredSelection('sleep'))->toBe('garmin_personal');
});

it('normalizes stride length, exposes ef_basis, and enforces strict pre-activity readiness boundaries in get-activity-analysis', function () {
    // Sleep ended at 09:30 (AFTER the 08:00 activity start) -> must be excluded from pre-activity readiness
    SleepRecord::factory()->create([
        'calendar_date' => '2026-06-12',
        'sleep_start_local' => '2026-06-12 01:30:00',
        'sleep_end_local' => '2026-06-12 09:30:00',
        'sleep_seconds' => 28800,
        'awake_seconds' => 0,
        'sleep_score' => 95,
    ]);
    HrvRecord::factory()->create([
        'calendar_date' => '2026-06-12',
        'last_night_avg' => 70,
        'status' => 'BALANCED',
        'baseline_balanced_low' => 60,
        'baseline_balanced_upper' => 80,
    ]);
    // Same-day full-day high stress must be excluded from pre-activity readiness
    DailyMetric::factory()->create([
        'calendar_date' => '2026-06-12',
        'resting_hr' => 48,
        'avg_stress' => 92,
    ]);

    // Overlapping in-progress activity (07:30..09:30) with huge load must NOT count in 08:00 pre-activity recovery
    Activity::factory()->create([
        'name' => 'Overlapping Long Ride',
        'sport_category' => 'biking',
        'started_at_local' => '2026-06-12 07:30:00',
        'started_at_utc' => '2026-06-12 07:30:00',
        'duration_seconds' => 7200.0,
        'training_load' => 300.0,
    ]);

    // Legacy Garmin cm stride length (126.4 -> 1.264 m)
    $cmRun = Activity::factory()->create([
        'name' => 'Legacy CM Stride Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-12 08:00:00',
        'started_at_utc' => '2026-06-12 08:00:00',
        'duration_seconds' => 3600.0,
        'avg_stride_length' => 126.4,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $cmRun->id,
        'efficiency_factor' => 1.52,
        'decoupling_metric' => 'gap',
        'decoupling_pct' => 2.8,
    ]);

    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $cmRun->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('extended_fit_telemetry.biomechanics.avg_stride_length_m', 1.264)
            ->where('derived_metrics.ef_basis', 'speed')
            ->where('same_day_health.readiness.scope', 'pre_activity')
            ->where('same_day_health.readiness.evaluated_as_of', '2026-06-12 08:00:00')
            ->where('same_day_health.readiness.recovery_hours', 0)
            ->where('same_day_health.readiness.excluded_same_day_daily_stress', true)
            ->where('same_day_health.readiness.excluded_post_activity_sleep', true)
            ->where('same_day_health.sleep.scope', 'post_activity')
            ->where('same_day_health.hrv.scope', 'same_day_overnight')
            ->where('same_day_health.daily.scope', 'full_day_summary')
            ->etc());

    // Meters stride length preserved (1.264 -> 1.264)
    $meterRun = Activity::factory()->create([
        'name' => 'Meters Stride Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-12 10:00:00',
        'started_at_utc' => '2026-06-12 10:00:00',
        'duration_seconds' => 1800.0,
        'avg_stride_length' => 1.264,
    ]);

    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $meterRun->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('extended_fit_telemetry.biomechanics.avg_stride_length_m', 1.264)
            ->where('same_day_health.readiness.excluded_post_activity_sleep', false)
            ->where('same_day_health.sleep.scope', 'pre_activity')
            // Now the 07:30..09:30 ride HAS finished before 10:00 -> recovery hours > 0!
            ->where('same_day_health.readiness.recovery_hours', fn (int $h): bool => $h > 0)
            ->etc());

    // Non-positive stride length (<= 0) is rejected / omitted
    $zeroStrideRun = Activity::factory()->create([
        'name' => 'Zero Stride Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-12 11:00:00',
        'started_at_utc' => '2026-06-12 11:00:00',
        'avg_stride_length' => 0.0,
        'avg_vertical_oscillation' => null,
        'avg_vertical_ratio' => null,
        'avg_ground_contact_time' => null,
        'left_balance' => null,
        'avg_left_torque_effectiveness' => null,
        'avg_right_torque_effectiveness' => null,
        'avg_left_pedal_smoothness' => null,
        'avg_right_pedal_smoothness' => null,
        'grit' => null,
        'avg_flow' => null,
        'jump_count' => null,
        'unpaved_pct' => null,
    ]);

    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $zeroStrideRun->id])
        ->assertOk()
        ->assertStructuredContentPath('extended_fit_telemetry.biomechanics', null);
});

it('resolves recent_activities load consistently with PMC, nulls zero-gram profile columns, and rejects future dates in get-athlete-state', function () {
    // 1. tss=0.0 must fall through to training_load=47.0
    $garminLoadRun = Activity::factory()->create([
        'name' => 'Garmin Load Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-14 08:00:00',
        'started_at_utc' => '2026-06-14 08:00:00',
        'duration_seconds' => 3600.0,
        'tss' => 0.0,
        'training_load' => 47.0,
    ]);

    // 2. HR-zone fallback (1h Z2 = 53.0)
    $zoneRun = Activity::factory()->create([
        'name' => 'Zone Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-13 08:00:00',
        'started_at_utc' => '2026-06-13 08:00:00',
        'duration_seconds' => 3600.0,
        'tss' => 0.0,
        'training_load' => null,
        'hr_zone_1_seconds' => 0.0,
        'hr_zone_2_seconds' => 3600.0,
        'hr_zone_3_seconds' => 0.0,
        'hr_zone_4_seconds' => 0.0,
        'hr_zone_5_seconds' => 0.0,
    ]);

    // 3. Average-HR-only Banister TRIMP fallback
    $trimpRun = Activity::factory()->create([
        'name' => 'TRIMP Only Run',
        'sport_category' => 'running',
        'started_at_local' => '2026-06-12 08:00:00',
        'started_at_utc' => '2026-06-12 08:00:00',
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

    $expectedTrimpLoad = app(TrainingLoadService::class)->resolveActivityLoad($trimpRun)['load'] ?? 0.0;
    expect($expectedTrimpLoad)->toBeGreaterThan(0.0);

    SplitlineServer::tool(GetAthleteStateTool::class, ['date' => '2026-06-15'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('recent_activities.0.id', $garminLoadRun->id)
            ->where('recent_activities.0.load', 47)
            ->where('recent_activities.1.id', $zoneRun->id)
            ->where('recent_activities.1.load', 53)
            ->where('recent_activities.2.id', $trimpRun->id)
            ->where('recent_activities.2.load', fn (int|float $v): bool => abs((float) $v - $expectedTrimpLoad) < 0.001)
            ->where('pmc.load_7d', fn (int|float $v): bool => abs((float) $v - round(47.0 + 53.0 + $expectedTrimpLoad, 1)) < 0.001)
            ->where('rolling_training.last_7d.load', fn (int|float $v): bool => abs((float) $v - round(47.0 + 53.0 + $expectedTrimpLoad, 1)) < 0.001)
            ->etc());

    // Future date returns a tool error
    SplitlineServer::tool(GetAthleteStateTool::class, ['date' => '2026-06-16'])
        ->assertHasErrors(['date cannot be in the future.']);

    // Zero-gram weight/muscle/bone/goal columns return null in splitline://athlete/profile
    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-06-15',
        'weight_grams' => 0,
        'muscle_mass_grams' => 0,
        'bone_mass_grams' => 0,
        'bmi' => 22.0,
    ]);
    WeightGoal::factory()->create([
        'start_date' => '2026-06-01',
        'goal_grams' => 0,
    ]);

    SplitlineServer::resource(AthleteProfileResource::class)
        ->assertOk()
        ->assertSee([
            '"weight_kg":null',
            '"muscle_mass_kg":null',
            '"bone_mass_kg":null',
            '"goal_kg":null',
        ]);
});

it('avoids SELECT activities.* in list-activities, returns ef_basis, escapes LIKE wildcards, sorts by load preferring tss, supports filters/pagination, and allows empty from', function () {
    $a1 = Activity::factory()->create([
        'name' => '100%_test Tempo Run',
        'location_name' => 'Central Park',
        'sport_category' => 'running',
        'is_indoor' => false,
        'is_pr' => true,
        'is_favorite' => true,
        'started_at_local' => '2026-06-10 08:00:00',
        'distance_meters' => 10000.0,
        'tss' => 95.0,
        'training_load' => 40.0,
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $a1->id,
        'efficiency_factor' => 1.55,
        'decoupling_metric' => 'power',
    ]);

    $a2 = Activity::factory()->create([
        'name' => '1000Xtest Easy Run',
        'location_name' => 'Track',
        'sport_category' => 'running',
        'is_indoor' => true,
        'is_pr' => false,
        'is_favorite' => false,
        'started_at_local' => '2026-06-11 08:00:00',
        'distance_meters' => 6000.0,
        'tss' => 0.0,
        'training_load' => 80.0, // tss=0 falls back to training_load=80
    ]);
    ActivityDerivedMetric::factory()->create([
        'activity_id' => $a2->id,
        'efficiency_factor' => 1.35,
        'decoupling_metric' => 'speed',
    ]);

    $a3 = Activity::factory()->create([
        'name' => 'Recovery Jog',
        'sport_category' => 'running',
        'is_indoor' => false,
        'is_pr' => false,
        'is_favorite' => true,
        'started_at_local' => '2026-06-12 08:00:00',
        'distance_meters' => 15000.0,
        'tss' => 60.0,
        'training_load' => 120.0, // tss=60 preferred over training_load=120!
    ]);

    $selectStarSql = [];
    DB::listen(static function (QueryExecuted $query) use (&$selectStarSql): void {
        if (preg_match('/activities\.\*/i', $query->sql) === 1) {
            $selectStarSql[] = $query->sql;
        }
    });

    // sort=load desc: a1 (tss=95), a2 (tss=0 -> training_load=80), a3 (tss=60 preferred over training_load=120)
    SplitlineServer::tool(ListActivitiesTool::class, [
        'sort' => 'load',
        'dir' => 'desc',
        'limit' => 2,
        'offset' => 0,
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('total', 3)
            ->where('has_more', true)
            ->where('activities.0.id', $a1->id)
            ->where('activities.0.ef_basis', 'power')
            ->where('activities.1.id', $a2->id)
            ->where('activities.1.ef_basis', 'speed')
            ->etc());

    expect($selectStarSql)->toBe([]);

    // Offset pagination second page
    SplitlineServer::tool(ListActivitiesTool::class, [
        'sort' => 'load',
        'dir' => 'desc',
        'limit' => 2,
        'offset' => 2,
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('has_more', false)
            ->has('activities', 1)
            ->where('activities.0.id', $a3->id)
            ->where('activities.0.ef_basis', null)
            ->etc());

    // SQLite LIKE % and _ wildcard escaping: '100%_test' must match only $a1, NOT '1000Xtest' ($a2)
    SplitlineServer::tool(ListActivitiesTool::class, [
        'search' => '100%_test',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('total', 1)
            ->where('activities.0.id', $a1->id)
            ->etc());

    // Boolean and distance filters + empty string from with valid to
    SplitlineServer::tool(ListActivitiesTool::class, [
        'is_pr' => true,
        'is_favorite' => true,
        'is_indoor' => false,
        'min_distance_km' => 8,
        'max_distance_km' => 12,
        'from' => '',
        'to' => '2026-06-15',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('total', 1)
            ->where('activities.0.id', $a1->id)
            ->etc());
});

it('matches Banister TRIMP parity and allows empty from in aggregate-activities', function () {
    Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-05 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3600.0,
        'tss' => 50.0,
    ]);

    Activity::factory()->create([
        'sport_category' => 'biking',
        'started_at_local' => '2026-06-06 08:00:00',
        'distance_meters' => 5000.0,
        'duration_seconds' => 1800.0,
        'tss' => 30.0,
    ]);

    $trimpRun = Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-07 08:00:00',
        'distance_meters' => 8000.0,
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

    $expectedTrimp = app(TrainingLoadService::class)->resolveActivityLoad($trimpRun)['load'] ?? 0.0;
    expect($expectedTrimp)->toBeGreaterThan(0.0);

    SplitlineServer::tool(AggregateActivitiesTool::class, [
        'group_by' => 'sport_category',
        'from' => '',
        'to' => '2026-06-15',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('groups', 2)
            ->where('totals.count', 3)
            ->where('totals.total_distance_km', 23)
            ->where('totals.total_load', fn (int|float $v): bool => abs((float) $v - round(50.0 + 30.0 + $expectedTrimp, 1)) < 0.001)
            ->etc());

    // Direct Banister TRIMP parity check on the single average-HR-only activity
    SplitlineServer::tool(AggregateActivitiesTool::class, [
        'group_by' => 'sport_category',
        'from' => '2026-06-07',
        'to' => '2026-06-07',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('totals.total_load', fn (int|float $v): bool => abs((float) $v - $expectedTrimp) < 0.001)
            ->etc());
});

it('caps large streams at default 200 and max 300 points and rejects conflicting or reversed selectors even without a stream in get-activity-window', function () {
    $streamed = Activity::factory()->create(['name' => '600-point Stream Run']);
    $series = [];

    for ($i = 0; $i < 600; $i++) {
        $series[] = [
            'time' => (float) $i,
            'distance' => $i * 4.0,
            'speed' => 4.0,
            'hr' => 150.0,
        ];
    }

    ActivityStream::factory()->create([
        'activity_id' => $streamed->id,
        'series' => $series,
    ]);

    // Default cap = 200 points
    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $streamed->id,
        'fields' => ['time_s', 'hr'],
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('total_source_points', 600)
            ->where('returned_points', 200)
            ->where('downsampled', true)
            ->etc());

    // Explicit max_points = 300
    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $streamed->id,
        'max_points' => 300,
        'fields' => ['time_s', 'hr'],
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('returned_points', 300)
            ->where('downsampled', true)
            ->etc());

    // Streamless activity still rejects conflicting selectors and reversed ranges
    $streamless = Activity::factory()->create(['name' => 'No Stream Activity']);

    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $streamless->id,
        'lap_index' => 1,
        'start_seconds' => 10,
    ])->assertHasErrors(['Specify at most one slice selector mode']);

    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $streamless->id,
        'start_seconds' => 10,
        'start_distance_m' => 500,
    ])->assertHasErrors(['Specify at most one slice selector mode']);

    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $streamless->id,
        'start_seconds' => 200,
        'end_seconds' => 100,
    ])->assertHasErrors(['start_seconds must be less than or equal to end_seconds.']);

    SplitlineServer::tool(GetActivityWindowTool::class, [
        'activity_id' => $streamless->id,
        'start_distance_m' => 2000,
        'end_distance_m' => 1000,
    ])->assertHasErrors(['start_distance_m must be less than or equal to end_distance_m.']);
});

it('rejects missing/excluded baseline and duplicate IDs and returns hr_zones and power_zones in compare-activities', function () {
    $runA = Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-10 08:00:00',
        'hr_zone_1_seconds' => 600.0,
        'hr_zone_2_seconds' => 1800.0,
        'hr_zone_3_seconds' => 600.0,
        'hr_zone_4_seconds' => 0.0,
        'hr_zone_5_seconds' => 0.0,
        'power_zone_1_seconds' => 300.0,
        'power_zone_2_seconds' => 1500.0,
        'power_zone_3_seconds' => 1200.0,
        'power_zone_4_seconds' => 0.0,
        'power_zone_5_seconds' => 0.0,
    ]);
    $runB = Activity::factory()->create([
        'sport_category' => 'running',
        'started_at_local' => '2026-06-12 08:00:00',
    ]);
    $excluded = Activity::factory()->create(['excluded_at' => now()]);

    // Declared baseline missing
    SplitlineServer::tool(CompareActivitiesTool::class, [
        'activity_ids' => [999999, $runA->id, $runB->id],
    ])->assertHasErrors(['Baseline activity 999999 was not found or is excluded.']);

    // Declared baseline excluded
    SplitlineServer::tool(CompareActivitiesTool::class, [
        'activity_ids' => [$excluded->id, $runA->id, $runB->id],
    ])->assertHasErrors(["Baseline activity {$excluded->id} was not found or is excluded."]);

    // Duplicate IDs rejected
    SplitlineServer::tool(CompareActivitiesTool::class, [
        'activity_ids' => [$runA->id, $runA->id],
    ])->assertHasErrors(['duplicate']);

    // hr_zones & power_zones included alongside polarized_hr_split
    SplitlineServer::tool(CompareActivitiesTool::class, [
        'activity_ids' => [$runA->id, $runB->id],
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('activities.0.polarized_hr_split.hr_low_pct', 80)
            ->has('activities.0.hr_zones', 5)
            ->where('activities.0.hr_zones.1.zone', 2)
            ->where('activities.0.hr_zones.1.pct', 60)
            ->has('activities.0.power_zones', 5)
            ->where('activities.0.power_zones.1.zone', 2)
            ->where('activities.0.power_zones.1.pct', 50)
            ->etc());
});

it('tracks multi-breakthrough PR progression, overrides, trail-vs-running separation for legacy sport=running rows, and legacy road_cycling rows', function () {
    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'best_efforts' => ['trail_in_running_prs' => false, 'cycling_disciplines' => ['road']],
    ]);

    $run1 = Activity::factory()->create(['name' => 'First 5K', 'sport_category' => 'running', 'sport_discipline' => 'road']);
    $run2 = Activity::factory()->create(['name' => 'Slower 5K', 'sport_category' => 'running', 'sport_discipline' => 'road']);
    $run3 = Activity::factory()->create(['name' => 'Breakthrough 5K', 'sport_category' => 'running', 'sport_discipline' => 'road']);
    $run4 = Activity::factory()->create(['name' => 'Chipped 5K', 'sport_category' => 'running', 'sport_discipline' => 'road']);
    $legacyTrail = Activity::factory()->trailRunning()->create(['name' => 'Legacy Trail 5K']);
    $legacyRoadBike = Activity::factory()->roadBiking()->create(['name' => 'Legacy Road Cycling 10K']);

    BestEffort::factory()->create([
        'activity_id' => $run1->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1500.0,
        'achieved_at' => '2026-01-10 08:00:00',
    ]);
    // Non-improving effort must be skipped in progression
    BestEffort::factory()->create([
        'activity_id' => $run2->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1550.0,
        'achieved_at' => '2026-02-10 08:00:00',
    ]);
    BestEffort::factory()->create([
        'activity_id' => $run3->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1350.0, // -150s (-10.0%)
        'achieved_at' => '2026-03-10 08:00:00',
    ]);
    // Override faster than elapsed_seconds
    BestEffort::factory()->create([
        'activity_id' => $run4->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1360.0,
        'override_seconds' => 1215.0, // -135s (-10.0%), total -285s
        'achieved_at' => '2026-04-10 08:00:00',
    ]);
    // Historical trail effort stored under sport='running' must appear on trail_running, NOT running!
    BestEffort::factory()->create([
        'activity_id' => $legacyTrail->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1100.0,
        'achieved_at' => '2026-04-15 08:00:00',
    ]);
    // Legacy road_cycling sport key must appear under cycling board
    BestEffort::factory()->create([
        'activity_id' => $legacyRoadBike->id,
        'sport' => 'road_cycling',
        'distance_key' => '10k',
        'distance_meters' => 10000.0,
        'elapsed_seconds' => 950.0,
        'achieved_at' => '2026-04-20 08:00:00',
    ]);

    SplitlineServer::tool(GetBestEffortHistoryTool::class, [
        'sport' => 'running',
        'distance_key' => '5k',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('total_efforts_evaluated', 4)
            ->where('breakthrough_count', 3)
            ->where('total_improvement_seconds', -285)
            ->where('progression.0.breakthrough_number', 1)
            ->where('progression.0.improvement_seconds', null)
            ->where('progression.1.breakthrough_number', 2)
            ->where('progression.1.activity_id', $run3->id)
            ->where('progression.1.improvement_seconds', -150)
            ->where('progression.1.improvement_pct', -10)
            ->where('progression.2.breakthrough_number', 3)
            ->where('progression.2.activity_id', $run4->id)
            ->where('progression.2.effective_seconds', 1215)
            ->where('progression.2.has_override', true)
            ->where('progression.2.improvement_seconds', -135)
            ->where('progression.2.improvement_pct', -10)
            ->where('current_best.activity_id', $run4->id)
            ->etc());

    SplitlineServer::tool(ListBestEffortsTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('boards.running.efforts.0.activity_id', $run4->id)
            ->where('boards.running.efforts.0.override_seconds', 1215)
            ->where('boards.running.efforts.0.has_override', true)
            ->where('boards.trail_running.count', 1)
            ->where('boards.trail_running.efforts.0.activity_id', $legacyTrail->id)
            ->where('boards.cycling.count', 1)
            ->where('boards.cycling.efforts.0.activity_id', $legacyRoadBike->id)
            ->where('boards.cycling.efforts.0.sport', 'road_cycling')
            ->etc());
});

it('enforces sport mismatch, geometry fallback, visible cluster selection, and range filtering in route_comparison', function () {
    $makeWaypoints = static function (float $latOffset = 0.0): array {
        $waypoints = [];

        for ($i = 0; $i < 20; $i++) {
            $angle = ($i / 19) * 2.0 * M_PI;
            $waypoints[] = [
                -36.85 + 0.008 * sin($angle) + ($latOffset / 111320.0),
                174.76 + 0.008 * cos($angle),
            ];
        }

        return [
            'start_lat' => $waypoints[0][0],
            'start_lng' => $waypoints[0][1],
            'end_lat' => $waypoints[19][0],
            'end_lng' => $waypoints[19][1],
            'distance_meters' => 10000.0,
            'waypoints' => $waypoints,
        ];
    };

    // Cluster A (newer) has 2 raw rows, but 1 is excluded -> only 1 visible attempt!
    $clusterSingleVisible = RouteCluster::factory()->create([
        'name' => 'Single Visible Loop',
        'sport_category' => 'running',
        'distance_meters' => 10000.0,
        'activity_count' => 2,
    ]);
    $singleVisibleRun = Activity::factory()->create([
        'name' => 'Single Visible Run',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-14 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3000.0,
        'avg_speed' => 3.333,
    ]);
    $excludedInCluster = Activity::factory()->create([
        'name' => 'Excluded Run',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-13 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2900.0,
        'excluded_at' => now(),
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $singleVisibleRun->id,
        'route_cluster_id' => $clusterSingleVisible->id,
        ...$makeWaypoints(0.0),
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $excludedInCluster->id,
        'route_cluster_id' => $clusterSingleVisible->id,
        ...$makeWaypoints(0.0),
    ]);

    // Cluster B (mixed discipline): 2 visible runs (1 road + 1 trail), so only 1 matches sport='road_running'
    $clusterMixedSport = RouteCluster::factory()->create([
        'name' => 'Mixed Park Loop',
        'sport_category' => 'running',
        'distance_meters' => 10000.0,
        'activity_count' => 2,
    ]);
    $mixedRoadRun = Activity::factory()->create([
        'name' => 'Mixed Loop Road',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-11 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3000.0,
        'avg_speed' => 3.333,
    ]);
    $mixedTrailRun = Activity::factory()->trailRunning()->create([
        'name' => 'Mixed Loop Trail',
        'started_at_local' => '2026-06-10 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3200.0,
        'avg_speed' => 3.125,
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $mixedRoadRun->id,
        'route_cluster_id' => $clusterMixedSport->id,
        ...$makeWaypoints(0.0),
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $mixedTrailRun->id,
        'route_cluster_id' => $clusterMixedSport->id,
        ...$makeWaypoints(0.0),
    ]);

    // Separate unclustered road run on same geometry -> should be picked up by geometry fallback!
    $geomMatchRun = Activity::factory()->create([
        'name' => 'Geom Match Road Run',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-12 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2900.0,
        'avg_speed' => 3.448,
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $geomMatchRun->id,
        'route_cluster_id' => null,
        ...$makeWaypoints(15.0),
    ]);

    // Cluster C (older) has 3 visible road attempts: 2 within 90d, 1 older than 90d
    $clusterMulti = RouteCluster::factory()->create([
        'name' => 'Harbor 10K',
        'sport_category' => 'running',
        'distance_meters' => 10000.0,
        'activity_count' => 3,
    ]);
    $oldAttempt = Activity::factory()->create([
        'name' => 'Harbor Old',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2025-10-01 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3100.0,
        'avg_speed' => 3.226,
    ]);
    $recentAttempt1 = Activity::factory()->create([
        'name' => 'Harbor Recent 1',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-05-01 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3000.0,
        'avg_speed' => 3.333,
    ]);
    $recentAttempt2 = Activity::factory()->create([
        'name' => 'Harbor Recent 2',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-01 08:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 2800.0,
        'avg_speed' => 3.571,
    ]);
    foreach ([$oldAttempt, $recentAttempt1, $recentAttempt2] as $attempt) {
        ActivityRouteFingerprint::factory()->create([
            'activity_id' => $attempt->id,
            'route_cluster_id' => $clusterMulti->id,
            ...$makeWaypoints(5000.0), // far away from cluster A
        ]);
    }

    // 1. Explicit activity_id mismatched with sport is rejected
    SplitlineServer::tool(AnalyzeCorrelationsTool::class, [
        'analysis' => 'route_comparison',
        'activity_id' => $singleVisibleRun->id,
        'sport' => 'cycling',
    ])->assertHasErrors(["Activity {$singleVisibleRun->id} does not match sport 'cycling'."]);

    // 2. Cluster with 2 visible runs where only 1 matches sport='road_running' falls back to approximate_geometry
    SplitlineServer::tool(AnalyzeCorrelationsTool::class, [
        'analysis' => 'route_comparison',
        'activity_id' => $mixedRoadRun->id,
        'sport' => 'road_running',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('match_method', 'approximate_geometry')
            ->where('attempt_count', 3) // $mixedRoadRun + $singleVisibleRun + $geomMatchRun (excludes $mixedTrailRun!)
            ->where('fastest_attempt.activity_id', $geomMatchRun->id)
            ->etc());

    // 3. Default selection (no activity_id) skips clusters with < 2 qualifying attempts for road_running
    //    (both singleVisible and mixedSport have only 1 road_running attempt) in favor of Harbor 10K,
    //    and respects range filter (90d vs all)
    SplitlineServer::tool(AnalyzeCorrelationsTool::class, [
        'analysis' => 'route_comparison',
        'sport' => 'road_running',
        'range' => 'all',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('match_method', 'route_cluster')
            ->where('route.route_cluster_id', $clusterMulti->id)
            ->where('attempt_count', 3)
            ->etc());

    SplitlineServer::tool(AnalyzeCorrelationsTool::class, [
        'analysis' => 'route_comparison',
        'sport' => 'road_running',
        'range' => '90d',
    ])->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('match_method', 'route_cluster')
            ->where('route.route_cluster_id', $clusterMulti->id)
            ->where('attempt_count', 2)
            ->etc());
});

it('exposes weekly KPI coaching fields on list-activities and extended FIT stream telemetry on get-activity-analysis', function () {
    $run = Activity::factory()->create([
        'name' => 'Cruise Intervals 3x7m',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-14 07:30:00',
        'started_at_utc' => '2026-06-14 07:30:00',
        'distance_meters' => 8500.0,
        'duration_seconds' => 2600.0,
        'avg_speed' => 3.269,
        'avg_hr' => 152,
        'avg_cadence' => 164.5,
        'execution_score' => 94,
        'workout_feel' => 75,
        'workout_rpe' => 60,
        'hr_zone_1_seconds' => 300.0,
        'hr_zone_2_seconds' => 1700.0,
        'hr_zone_3_seconds' => 400.0,
        'hr_zone_4_seconds' => 200.0,
        'hr_zone_5_seconds' => 0.0,
        'unpaved_pct' => 5.0,
    ]);

    ActivityDerivedMetric::factory()->create([
        'activity_id' => $run->id,
        'efficiency_factor' => 1.32,
        'decoupling_pct' => 2.4,
        'decoupling_metric' => 'pa_hr',
        'pacing_strategy' => 'negative_split',
        'split_ratio' => 0.96,
        'pace_cv_pct' => 3.1,
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $run->id,
        'laps' => [
            [
                'start_time_seconds' => 0.0,
                'distance_meters' => 1000.0,
                'duration_seconds' => 300.0,
                'avg_speed' => 3.333,
                'avg_hr' => 166,
                'avg_cadence' => 168.0,
                'intensity' => 'active',
                'wkt_step_index' => 2,
                'execution_score' => 96,
                'avg_ground_contact_time' => 242.5,
                'avg_vertical_ratio' => 8.15,
            ],
        ],
        'workout_intervals' => [
            [
                'type' => 'active',
                'distance_meters' => 1400.0,
                'duration_seconds' => 420.0,
                'avg_speed' => 3.333,
                'avg_hr' => 167,
                'avg_cadence' => 169.0,
            ],
        ],
        'surface_segments' => [
            ['surface' => 'paved', 'distance_meters' => 8075.0],
            ['surface' => 'unpaved', 'distance_meters' => 425.0],
        ],
        'events' => [
            ['type' => 'recovery_hr', 'time' => 2720.0, 'value' => 112],
            ['type' => 'performance_condition', 'time' => 360.0, 'value' => 3],
        ],
        'devices' => [
            ['device_type' => 'heart_rate', 'name' => 'HRM-Pro', 'manufacturer' => 'garmin', 'dropout_pct' => 0.4],
        ],
    ]);

    SplitlineServer::tool(ListActivitiesTool::class, ['sport' => 'running'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('activities.0.avg_cadence', 164.5)
            ->where('activities.0.execution_score', 94)
            ->where('activities.0.workout_feel', 75)
            ->where('activities.0.workout_rpe', 60)
            ->where('activities.0.low_hr_pct', 76.9)
            ->where('activities.0.pacing_strategy', 'negative_split')
            ->where('activities.0.split_ratio', 0.96)
            ->etc());

    SplitlineServer::tool(GetActivityAnalysisTool::class, ['activity_id' => $run->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('laps.rows.0.intensity', 'active')
            ->where('laps.rows.0.execution_score', 96)
            ->where('laps.rows.0.avg_cadence', 168)
            ->where('workout_intervals.total_intervals', 1)
            ->where('workout_intervals.rows.0.type', 'active')
            ->where('surface_summary.unpaved_pct', 5)
            ->where('fit_events.recovery_hr_events.0.hr_bpm', 112)
            ->where('fit_events.performance_condition_events.0.value', 3)
            ->where('connected_devices.0.name', 'HRM-Pro')
            ->etc());
});

it('lists matched routes and returns route history without dumping map polylines', function () {
    $r1 = Activity::factory()->create([
        'name' => 'Hagley Park Loop',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-01 07:00:00',
        'started_at_utc' => '2026-06-01 07:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3300.0,
        'avg_speed' => 3.03,
        'avg_hr' => 148,
    ]);
    $r2 = Activity::factory()->create([
        'name' => 'Hagley Park Loop',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-12 07:00:00',
        'started_at_utc' => '2026-06-12 07:00:00',
        'distance_meters' => 10000.0,
        'duration_seconds' => 3150.0,
        'avg_speed' => 3.175,
        'avg_hr' => 146,
    ]);

    $cluster = RouteCluster::factory()->create([
        'name' => 'Hagley Park 10K',
        'sport_category' => 'running',
        'representative_activity_id' => $r2->id,
        'distance_meters' => 10000.0,
        'activity_count' => 2,
        'last_activity_at' => '2026-06-12 07:00:00',
    ]);

    ActivityRouteFingerprint::factory()->create(['activity_id' => $r1->id, 'route_cluster_id' => $cluster->id]);
    ActivityRouteFingerprint::factory()->create(['activity_id' => $r2->id, 'route_cluster_id' => $cluster->id]);

    SplitlineServer::tool(ListMatchedRoutesTool::class, ['sport' => 'running'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('count', 1)
            ->where('routes.0.route_id', $cluster->id)
            ->where('routes.0.name', 'Hagley Park 10K')
            ->where('routes.0.distance_km', 10)
            ->missing('routes.0.encoded_polyline')
            ->etc());

    SplitlineServer::tool(GetRouteHistoryTool::class, ['route_id' => $cluster->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('route.route_id', $cluster->id)
            ->where('total_attempts', 2)
            ->where('attempts_recent_first.0.activity_id', $r2->id)
            ->where('attempts_recent_first.0.is_pr', true)
            ->missing('polyline')
            ->etc());
});

it('lists personal segments and climbs and returns ranked segment history', function () {
    $run = Activity::factory()->create([
        'name' => 'Port Hills Climb',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'started_at_local' => '2026-06-10 08:00:00',
        'started_at_utc' => '2026-06-10 08:00:00',
        'distance_meters' => 14000.0,
        'duration_seconds' => 4800.0,
    ]);

    $segment = Segment::factory()->create([
        'name' => 'Dyers Pass Climb',
        'kind' => Segment::KIND_CLIMB,
        'sport_category' => 'running',
        'source_activity_id' => $run->id,
        'climb_category' => 'cat3',
        'distance_meters' => 2400.0,
        'elevation_gain' => 195.0,
        'avg_grade_pct' => 8.1,
        'is_climb_verified' => true,
        'is_starred' => true,
        'effort_count' => 2,
        'best_elapsed_seconds' => 820.0,
        'last_effort_at' => '2026-06-10 08:20:00',
    ]);

    $effort = SegmentEffort::factory()->create([
        'segment_id' => $segment->id,
        'activity_id' => $run->id,
        'started_at_local' => '2026-06-10 08:20:00',
        'distance_meters' => 2400.0,
        'elapsed_seconds' => 820.0,
        'avg_speed' => 2.927,
        'vam' => 856.1,
        'avg_hr' => 165,
        'rank' => 1,
        'is_pr' => true,
    ]);

    SplitlineServer::tool(ListSegmentsTool::class, ['kind' => 'climb', 'category' => 'cat3'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('count', 1)
            ->where('segments.0.segment_id', $segment->id)
            ->where('segments.0.climb_category', 'cat3')
            ->where('segments.0.distance_km', 2.4)
            ->etc());

    SplitlineServer::tool(GetSegmentHistoryTool::class, ['segment_id' => $segment->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('segment.segment_id', $segment->id)
            ->where('total_efforts', 1)
            ->where('efforts_ranked.0.effort_id', $effort->id)
            ->where('efforts_ranked.0.vam', 856.1)
            ->missing('polyline')
            ->missing('elevation_profile')
            ->etc());
});
