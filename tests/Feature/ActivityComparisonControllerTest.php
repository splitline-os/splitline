<?php

use App\Models\Activity;
use App\Models\ActivityRouteFingerprint;
use App\Models\ActivityStream;
use App\Models\ActivityWeather;
use App\Models\BestEffort;
use App\Models\RouteCluster;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

it('renders the empty comparison page with recent activity candidates', function () {
    $latest = Activity::factory()->create([
        'name' => 'Morning Tempo',
        'started_at_local' => CarbonImmutable::parse('2026-11-22 07:00:00'),
    ]);
    $older = Activity::factory()->roadBiking()->create([
        'name' => 'Coastal Loop',
        'started_at_local' => CarbonImmutable::parse('2026-11-20 08:00:00'),
    ]);

    $this->get('/activities/compare')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Compare')
            ->where('align', 'distance')
            ->has('activities', 0)
            ->has('candidates', 2)
            ->where('candidates.0.id', $latest->id)
            ->where('candidates.1.id', $older->id),
        );
});

it('renders side-by-side comparison for comma-separated activity IDs', function () {
    $baseline = Activity::factory()->create([
        'name' => 'PR Waterfront 5K',
        'sport_category' => 'running',
        'distance_meters' => 5000.0,
        'duration_seconds' => 1200.0,
        'avg_speed' => 4.167,
        'avg_hr' => 170,
    ]);

    $attempt = Activity::factory()->create([
        'name' => 'Warm Waterfront 5K',
        'sport_category' => 'running',
        'distance_meters' => 5000.0,
        'duration_seconds' => 1260.0,
        'avg_speed' => 3.968,
        'avg_hr' => 174,
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $baseline->id,
        'series' => [
            ['time' => 0, 'distance' => 0, 'speed' => 4.167, 'hr' => 150, 'altitude' => 10],
            ['time' => 600, 'distance' => 2500, 'speed' => 4.167, 'hr' => 170, 'altitude' => 15],
            ['time' => 1200, 'distance' => 5000, 'speed' => 4.167, 'hr' => 182, 'altitude' => 10],
        ],
        'km_splits' => [
            [
                'km' => 1,
                'distance_meters' => 1000.0,
                'duration_seconds' => 240.0,
                'avg_speed' => 4.167,
                'pace_seconds_per_km' => 240.0,
                'gap_seconds_per_km' => null,
                'avg_hr' => 162,
                'avg_power' => null,
                'elevation_gain' => 5.0,
                'elevation_loss' => 2.0,
            ],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $attempt->id,
        'series' => [
            ['time' => 0, 'distance' => 0, 'speed' => 3.968, 'hr' => 152, 'altitude' => 10],
            ['time' => 630, 'distance' => 2500, 'speed' => 3.968, 'hr' => 175, 'altitude' => 15],
            ['time' => 1260, 'distance' => 5000, 'speed' => 3.968, 'hr' => 186, 'altitude' => 10],
        ],
        'km_splits' => [
            [
                'km' => 1,
                'distance_meters' => 1000.0,
                'duration_seconds' => 252.0,
                'avg_speed' => 3.968,
                'pace_seconds_per_km' => 252.0,
                'gap_seconds_per_km' => null,
                'avg_hr' => 168,
                'avg_power' => null,
                'elevation_gain' => 5.0,
                'elevation_loss' => 2.0,
            ],
        ],
    ]);

    ActivityWeather::factory()->create([
        'activity_id' => $baseline->id,
        'temperature_c' => 13.0,
        'wind_speed_kmh' => 8.0,
    ]);

    ActivityWeather::factory()->create([
        'activity_id' => $attempt->id,
        'temperature_c' => 21.0,
        'wind_speed_kmh' => 19.0,
    ]);

    $this->get("/activities/compare?ids={$baseline->id},{$attempt->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Compare')
            ->where('align', 'distance')
            ->where('selected_ids', [$baseline->id, $attempt->id])
            ->has('activities', 2)
            ->where('activities.0.id', $baseline->id)
            ->where('activities.0.is_baseline', true)
            ->where('activities.1.id', $attempt->id)
            ->where('activities.1.deltas.duration_delta_s', 60)
            ->where('activities.1.deltas.hr_delta', 4)
            ->where('activities.1.deltas.temp_delta_c', 8)
            ->where('activities.1.deltas.wind_delta_kmh', 11)
            ->where('aligned.mode', 'distance')
            ->where('aligned.axis_max', 5000)
            ->where('aligned.series.1.summary.final_time_delta_seconds', 60)
            ->where('split_unit', 'km')
            ->has('splits', 1)
            ->where('splits.0.entries.1.time_delta_seconds', 12),
        );
});

it('supports array ids parameter and time alignment query option', function () {
    $first = Activity::factory()->create(['name' => 'First', 'duration_seconds' => 600.0]);
    $second = Activity::factory()->create(['name' => 'Second', 'duration_seconds' => 600.0]);

    ActivityStream::factory()->create([
        'activity_id' => $first->id,
        'series' => [
            ['time' => 0, 'distance' => 0, 'hr' => 140],
            ['time' => 600, 'distance' => 2000, 'hr' => 155],
        ],
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $second->id,
        'series' => [
            ['time' => 0, 'distance' => 0, 'hr' => 142],
            ['time' => 600, 'distance' => 2200, 'hr' => 160],
        ],
    ]);

    $this->get("/activities/compare?ids[]={$second->id}&ids[]={$first->id}&align=time")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Compare')
            ->where('align', 'time')
            ->where('selected_ids', [$second->id, $first->id])
            ->where('activities.0.id', $second->id)
            ->where('aligned.mode', 'time')
            ->where('aligned.series.1.summary.final_distance_delta_meters', -200),
        );
});

it('rejects invalid comparison query parameters', function (string $query, string $errorKey) {
    $this->get("/activities/compare?{$query}")
        ->assertRedirect()
        ->assertSessionHasErrors($errorKey);
})->with([
    'non-numeric id' => ['ids=abc', 'ids.0'],
    'zero id' => ['ids=0', 'ids.0'],
    'duplicate ids' => ['ids=4,4', 'ids.0'],
    'more than three ids' => ['ids=1,2,3,4', 'ids'],
    'unknown align axis' => ['ids=1,2&align=pace', 'align'],
    'invalid effort key' => ['ids=1,2&align=effort&effort=5k;drop', 'effort'],
]);

it('ignores requested activity IDs that do not exist', function () {
    $activity = Activity::factory()->create();

    $this->get("/activities/compare?ids={$activity->id},999999")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selected_ids', [$activity->id])
            ->has('activities', 1),
        );
});

it('searches candidates across the entire archive beyond the 40-activity cap with best-effort filtering and sorting', function () {
    $baseline = Activity::factory()->create([
        'name' => 'Current Base 6K',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-12-03 19:00:00'),
        'distance_meters' => 6060.0,
        'duration_seconds' => 2024.0,
        'avg_speed' => 2.994,
        'avg_hr' => 154,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $baseline->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1661.0,
        'avg_hr' => 153,
    ]);

    // Create 42 newer filler runs so a 2021 PR sits well past MAX_CANDIDATES (40)
    for ($i = 1; $i <= 42; $i++) {
        Activity::factory()->create([
            'name' => "Recent Run {$i}",
            'sport_category' => 'running',
            'started_at_local' => CarbonImmutable::parse('2026-11-30 07:00:00')->subDays($i),
            'distance_meters' => 8000.0,
            'duration_seconds' => 2800.0,
            'avg_speed' => 2.85,
            'avg_hr' => 148,
        ]);
    }

    $pr2021 = Activity::factory()->create([
        'name' => 'Historic 2021 5K PR',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2021-06-24 18:15:00'),
        'distance_meters' => 5650.0,
        'duration_seconds' => 1754.0,
        'avg_speed' => 3.22,
        'avg_hr' => 167,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $pr2021->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1542.5,
        'avg_hr' => 162,
    ]);

    $pr2021LowerHr = Activity::factory()->create([
        'name' => 'Historic 2021 Easy 5K',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2021-07-04 16:00:00'),
        'distance_meters' => 5600.0,
        'duration_seconds' => 1820.0,
        'avg_speed' => 3.08,
        'avg_hr' => 149,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $pr2021LowerHr->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1610.0,
        'avg_hr' => 146,
    ]);

    // Filter by 5k effort sorted fastest-first — finds the 2021 PRs immediately
    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&baseline_id={$baseline->id}&sport=running&effort=5k&sort=effort_fastest")
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $pr2021->id)
        ->assertJsonPath('data.0.matched_effort.distance_key', '5k')
        ->assertJsonPath('data.0.matched_effort.rank', 1)
        ->assertJsonPath('data.0.matched_effort.avg_hr', 162)
        ->assertJsonPath('data.1.id', $pr2021LowerHr->id)
        ->assertJsonPath('data.1.matched_effort.rank', 2);

    // Sort by lowest 5k effort HR
    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&baseline_id={$baseline->id}&sport=running&effort=5k&sort=effort_hr_asc")
        ->assertOk()
        ->assertJsonPath('data.0.id', $pr2021LowerHr->id)
        ->assertJsonPath('data.1.id', $pr2021->id);

    // Filter by year + similar distance (±15% of 6060m = 5151m..6969m)
    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&baseline_id={$baseline->id}&sport=running&year=2021&similar_distance=1&max_hr=155")
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $pr2021LowerHr->id);

    // Pagination across all 44 remaining running activities
    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&sport=running&per_page=20&page=1")
        ->assertOk()
        ->assertJsonPath('meta.total', 44)
        ->assertJsonPath('meta.last_page', 3)
        ->assertJsonPath('meta.has_more', true)
        ->assertJsonCount(20, 'data');
});

it('filters candidates by same route cluster when requested', function () {
    $cluster = RouteCluster::factory()->create(['name' => 'River Loop', 'sport_category' => 'running']);
    $baseline = Activity::factory()->create(['name' => 'River Loop Today', 'sport_category' => 'running']);
    $sameRouteRun = Activity::factory()->create(['name' => 'River Loop 2022', 'sport_category' => 'running']);
    $otherRun = Activity::factory()->create(['name' => 'Park Run', 'sport_category' => 'running']);

    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $baseline->id,
        'route_cluster_id' => $cluster->id,
        'is_unlinked' => false,
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $sameRouteRun->id,
        'route_cluster_id' => $cluster->id,
        'is_unlinked' => false,
    ]);

    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&baseline_id={$baseline->id}&same_route=1")
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $sameRouteRun->id)
        ->assertJsonPath('data.0.same_route', true);
});

it('rejects invalid candidate search query parameters', function (string $query, string $errorKey) {
    $this->getJson("/activities/compare/candidates?{$query}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorKey);
})->with([
    'invalid sort' => ['sort=bogus', 'sort'],
    'invalid year' => ['year=1800', 'year'],
    'invalid min_hr' => ['min_hr=5', 'min_hr'],
    'invalid per_page' => ['per_page=500', 'per_page'],
    'invalid effort key' => ['effort=5k;drop', 'effort'],
    'inverted date range' => ['from=2026-12-10&to=2026-12-01', 'to'],
    'inverted distance range' => ['min_distance_m=10000&max_distance_m=5000', 'max_distance_m'],
    'inverted hr range' => ['min_hr=170&max_hr=150', 'max_hr'],
]);

it('renders best-effort window alignment over HTTP when requested', function () {
    $baseline = Activity::factory()->create([
        'name' => 'Base Run',
        'sport_category' => 'running',
        'distance_meters' => 6000.0,
        'duration_seconds' => 1950.0,
        'avg_speed' => 3.07,
        'avg_hr' => 154,
    ]);

    $pr = Activity::factory()->create([
        'name' => '2021 5K PR',
        'sport_category' => 'running',
        'distance_meters' => 5600.0,
        'duration_seconds' => 1760.0,
        'avg_speed' => 3.18,
        'avg_hr' => 170,
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $baseline->id,
        'series' => [
            ['time' => 0, 'distance' => 0, 'speed' => 3.125, 'hr' => 150, 'altitude' => 10],
            ['time' => 800, 'distance' => 2500, 'speed' => 3.125, 'hr' => 154, 'altitude' => 12],
            ['time' => 1600, 'distance' => 5000, 'speed' => 3.125, 'hr' => 158, 'altitude' => 10],
            ['time' => 1950, 'distance' => 6000, 'speed' => 2.85, 'hr' => 145, 'altitude' => 10],
        ],
    ]);

    // PR has a 600m warm-up (240s) followed by a 1500s (25:00) 5K
    ActivityStream::factory()->create([
        'activity_id' => $pr->id,
        'series' => [
            ['time' => 0, 'distance' => 0, 'speed' => 2.5, 'hr' => 135, 'altitude' => 10],
            ['time' => 240, 'distance' => 600, 'speed' => 3.333, 'hr' => 162, 'altitude' => 10],
            ['time' => 990, 'distance' => 3100, 'speed' => 3.333, 'hr' => 172, 'altitude' => 12],
            ['time' => 1740, 'distance' => 5600, 'speed' => 3.333, 'hr' => 178, 'altitude' => 10],
        ],
    ]);

    BestEffort::factory()->create([
        'activity_id' => $baseline->id,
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
        'avg_hr' => 171,
        'start_distance_meters' => 600.0,
        'end_distance_meters' => 5600.0,
    ]);

    $this->get("/activities/compare?ids={$baseline->id},{$pr->id}&align=effort&effort=5k")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Compare')
            ->where('align', 'effort')
            ->where('requested_effort', '5k')
            ->where('fallback_reason', null)
            ->where('active_effort.key', '5k')
            ->where('active_effort.entries.1.delta_seconds', -100)
            ->where('active_effort.entries.1.hr_delta', 17)
            ->where('aligned.mode', 'effort')
            ->where('aligned.axis_max', 5000)
            ->where('aligned.series.1.summary.final_time_delta_seconds', -100)
            ->has('splits', 5),
        );
});

it('exposes pr_activity_id on activity detail best efforts for one-click compare vs PR', function () {
    $prRun = Activity::factory()->create(['sport_category' => 'running']);
    $recentRun = Activity::factory()->create(['sport_category' => 'running']);

    BestEffort::factory()->create([
        'activity_id' => $prRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1500.0,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $recentRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1660.0,
    ]);

    $this->get("/activities/{$recentRun->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Show')
            ->where('bestEfforts.0.distance_key', '5k')
            ->where('bestEfforts.0.pr_activity_id', $prRun->id)
            ->where('bestEfforts.0.pr_seconds', 1500),
        );
});

it('handles mixed archives containing other-category activities and non-best-effort sports without crashing', function () {
    $run = Activity::factory()->create([
        'name' => 'Morning Run',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-20 07:00:00'),
    ]);

    BestEffort::factory()->create([
        'activity_id' => $run->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1500.0,
    ]);

    $other = Activity::factory()->create([
        'name' => 'Kayak Paddle',
        'sport_category' => 'other',
        'started_at_local' => CarbonImmutable::parse('2026-11-21 09:00:00'),
    ]);

    $swim = Activity::factory()->create([
        'name' => 'Pool Swim',
        'sport_category' => 'swimming',
        'started_at_local' => CarbonImmutable::parse('2026-11-19 06:30:00'),
    ]);

    // Compare page with `other` in archive must not 500
    $this->get("/activities/compare?ids={$run->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Compare')
            ->where('filter_options.available_efforts.0.key', '5k'),
        );

    // Compare page with `other` as baseline must not 500 and must report zero best efforts
    $this->get("/activities/compare?ids={$other->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Compare')
            ->where('filter_options.available_efforts', []),
        );

    // Non-best-effort sport candidate search with effort=5k must return empty (never leak running efforts)
    $this->getJson("/activities/compare/candidates?baseline_id={$swim->id}&sport=swimming&effort=5k")
        ->assertOk()
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('facets.available_efforts', []);

    // Explicit sport=all must search across sports and never cross-rank running/cycling efforts
    $this->getJson("/activities/compare/candidates?baseline_id={$run->id}&sport=all&effort=5k")
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $run->id)
        ->assertJsonPath('data.0.matched_effort.rank', null);
});

it('sorts effort_hr_asc using the same canonical best-effort row displayed on each candidate and excludes indoor PRs', function () {
    $baseline = Activity::factory()->create([
        'name' => 'Baseline Run',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
    ]);

    $outdoorHighHr = Activity::factory()->create([
        'name' => 'Outdoor Duplicate Rows',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'is_indoor' => false,
    ]);

    // Canonical 'running' row has 170 bpm; duplicate 'trail_running' row has 140 bpm
    BestEffort::factory()->create([
        'activity_id' => $outdoorHighHr->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1550.0,
        'avg_hr' => 170,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $outdoorHighHr->id,
        'sport' => 'trail_running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1600.0,
        'avg_hr' => 140,
    ]);

    $outdoorLowHr = Activity::factory()->create([
        'name' => 'Outdoor Low HR',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
        'is_indoor' => false,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $outdoorLowHr->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1620.0,
        'avg_hr' => 145,
    ]);

    // Indoor treadmill run should not qualify for outdoor PR board
    $treadmill = Activity::factory()->indoor()->create([
        'name' => 'Fast Treadmill 5K',
        'sport_category' => 'running',
        'sport_discipline' => 'road',
    ]);

    BestEffort::factory()->create([
        'activity_id' => $treadmill->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1400.0,
        'avg_hr' => 135,
    ]);

    // effort_hr_asc must put 145 bpm ahead of 170 bpm, and exclude indoor treadmill from PR board
    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&baseline_id={$baseline->id}&sport=running&effort=5k&sort=effort_hr_asc")
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $outdoorLowHr->id)
        ->assertJsonPath('data.0.matched_effort.avg_hr', 145)
        ->assertJsonPath('data.1.id', $outdoorHighHr->id)
        ->assertJsonPath('data.1.matched_effort.avg_hr', 170);

    // Activity Show pr_activity_id must also ignore indoor treadmill PR
    $this->get("/activities/{$outdoorLowHr->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('bestEfforts.0.pr_activity_id', $outdoorHighHr->id),
        );
});

it('handles accented Unicode search, SQL wildcards, unlinked routes, pr_only without effort, and out-of-bounds pages', function () {
    $cluster = RouteCluster::factory()->create(['name' => 'River Loop', 'sport_category' => 'running']);
    $baseline = Activity::factory()->create(['name' => 'Baseline', 'sport_category' => 'running']);

    // Unlinked baseline must NOT match same_route=1
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $baseline->id,
        'route_cluster_id' => $cluster->id,
        'is_unlinked' => true,
    ]);

    $otherOnCluster = Activity::factory()->create(['name' => 'Cluster Peer', 'sport_category' => 'running']);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $otherOnCluster->id,
        'route_cluster_id' => $cluster->id,
        'is_unlinked' => false,
    ]);

    $accented = Activity::factory()->create([
        'name' => 'Élan Tempo 100%',
        'sport_category' => 'running',
        'is_pr' => true,
    ]);

    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&baseline_id={$baseline->id}&same_route=1")
        ->assertOk()
        ->assertJsonPath('meta.total', 0);

    // Lowercase accented search matches uppercase accented stored name
    $this->getJson('/activities/compare/candidates?search='.urlencode('élan'))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $accented->id);

    // Literal '%' search is escaped properly
    $this->getJson('/activities/compare/candidates?search='.urlencode('100%'))
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $accented->id);

    // pr_only without effort + page past last_page clamps cleanly
    $this->getJson('/activities/compare/candidates?sport=running&pr_only=1&page=99')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('data.0.id', $accented->id);
});

it('scopes candidate data and total to baseline sport when sport query param is omitted', function () {
    $baseline = Activity::factory()->create([
        'name' => 'Baseline Run',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-20 07:00:00'),
    ]);
    $peerRun = Activity::factory()->create([
        'name' => 'Peer Run',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-18 07:00:00'),
    ]);
    Activity::factory()->roadBiking()->create([
        'name' => 'Road Ride',
        'started_at_local' => CarbonImmutable::parse('2025-08-10 08:00:00'),
    ]);

    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&baseline_id={$baseline->id}")
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $peerRun->id)
        ->assertJsonPath('facets.available_years', [2026]);

    // Explicit sport=all still returns activities across all sports
    $this->getJson("/activities/compare/candidates?exclude_ids={$baseline->id}&baseline_id={$baseline->id}&sport=all")
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonCount(2, 'data');
});

it('respects ebike_cycling exclude rollup when filtering candidates by sport=biking', function () {
    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'rollups' => [
            'ebike_cycling' => 'exclude',
        ],
    ]);

    $roadRide = Activity::factory()->roadBiking()->create([
        'name' => 'Road Ride',
        'started_at_local' => CarbonImmutable::parse('2026-06-15 08:00:00'),
    ]);
    Activity::factory()->create([
        'name' => 'E-Bike Commute',
        'sport_category' => 'biking',
        'sport_discipline' => 'ebike',
        'started_at_local' => CarbonImmutable::parse('2025-06-15 08:00:00'),
    ]);

    $this->getJson('/activities/compare/candidates?sport=biking')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $roadRide->id)
        ->assertJsonPath('facets.available_years', [2026]);
});

it('excludes indoor activities and non-positive efforts from sport=all effort searches and facets', function () {
    $outdoorRun = Activity::factory()->create([
        'name' => 'Outdoor 5K',
        'sport_category' => 'running',
        'is_indoor' => false,
    ]);
    $indoorRun = Activity::factory()->indoor()->create([
        'name' => 'Indoor Treadmill 5K',
        'sport_category' => 'running',
    ]);
    $zeroSecondRun = Activity::factory()->create([
        'name' => 'Corrupted Effort Run',
        'sport_category' => 'running',
        'is_indoor' => false,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $outdoorRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1520.0,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $indoorRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1400.0,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $indoorRun->id,
        'sport' => 'running',
        'distance_key' => '10k',
        'distance_meters' => 10000.0,
        'elapsed_seconds' => 2900.0,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $zeroSecondRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 0.0,
    ]);

    $this->getJson('/activities/compare/candidates?sport=all&effort=5k')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $outdoorRun->id)
        ->assertJsonCount(1, 'facets.available_efforts')
        ->assertJsonPath('facets.available_efforts.0.key', '5k')
        ->assertJsonPath('facets.available_efforts.0.count', 1);
});

it('returns 422 JSON validation errors on /activities/compare/candidates without an Accept JSON header', function () {
    $this->get('/activities/compare/candidates?sort=bogus')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sort');
});

it('aligns effort_fastest tie-breaking with effort_rank so rank 1 always sorts before rank 2', function () {
    $older = Activity::factory()->create([
        'name' => 'Older Tied 5K',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2024-05-01 07:00:00'),
    ]);
    $newer = Activity::factory()->create([
        'name' => 'Newer Tied 5K',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-05-01 07:00:00'),
    ]);

    BestEffort::factory()->create([
        'activity_id' => $older->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1500.0,
    ]);
    BestEffort::factory()->create([
        'activity_id' => $newer->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1500.0,
    ]);

    $this->getJson('/activities/compare/candidates?sport=running&effort=5k&sort=effort_fastest')
        ->assertOk()
        ->assertJsonPath('data.0.id', $older->id)
        ->assertJsonPath('data.0.matched_effort.rank', 1)
        ->assertJsonPath('data.1.id', $newer->id)
        ->assertJsonPath('data.1.matched_effort.rank', 2);
});
