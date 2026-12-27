<?php

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\WeightMeasurement;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

it('renders an empty personal bests page when no activities or efforts exist', function () {
    $this->get('/records')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Records/Index')
            ->where('selected_year', null)
            ->where('available_years', [])
            ->where('has_any_records', false)
            ->where('summary.running_achieved', 0)
            ->where('summary.running_total', 14)
            ->where('summary.cycling_achieved', 0)
            ->where('summary.cycling_total', 7)
            ->where('summary.power_achieved', 0)
            ->where('summary.headline_count', 0)
            ->has('running.distances', 14)
            ->has('cycling.distances', 7)
            ->has('power.durations', 9)
            ->where('headlines', []),
        );
});

it('builds consolidated all-time running, cycling, power, and headline records while honoring overrides and exclusions', function () {
    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-01-10',
        'weight_grams' => 70000,
    ]);

    // Later weight must NOT retroactively apply to earlier peak power records
    WeightMeasurement::factory()->create([
        'calendar_date' => '2026-04-01',
        'weight_grams' => 86400,
    ]);

    $fastRun = Activity::factory()->create([
        'name' => 'Spring 5K Race',
        'started_at_local' => CarbonImmutable::parse('2026-03-14 08:00:00'),
        'distance_meters' => 5020.0,
        'duration_seconds' => 1140.0,
        'elevation_gain' => 25.0,
        'is_indoor' => false,
    ]);

    $longRun = Activity::factory()->create([
        'name' => 'Sunday Half Marathon',
        'started_at_local' => CarbonImmutable::parse('2025-11-02 07:30:00'),
        'distance_meters' => 21200.0,
        'duration_seconds' => 6060.0,
        'elevation_gain' => 180.0,
        'is_indoor' => false,
    ]);

    $excludedRun = Activity::factory()->excluded()->create([
        'name' => 'Glitched GPS Run',
        'started_at_local' => CarbonImmutable::parse('2026-04-01 07:00:00'),
        'distance_meters' => 50000.0,
        'duration_seconds' => 900.0,
    ]);

    $indoorRun = Activity::factory()->indoor()->create([
        'name' => 'Treadmill 5K',
        'started_at_local' => CarbonImmutable::parse('2026-02-10 06:00:00'),
        'distance_meters' => 5000.0,
        'duration_seconds' => 1000.0,
    ]);

    // Fastest 5K via override_seconds beats raw elapsed_seconds on longRun
    BestEffort::factory()->create([
        'activity_id' => $fastRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1210.0,
        'override_seconds' => 1135.0,
        'achieved_at' => $fastRun->started_at_local,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $longRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1200.0,
        'achieved_at' => $longRun->started_at_local,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $longRun->id,
        'sport' => 'running',
        'distance_key' => 'half_marathon',
        'distance_meters' => 21097.5,
        'elapsed_seconds' => 6060.0,
        'achieved_at' => $longRun->started_at_local,
    ]);

    // Excluded best effort should be ignored even though faster
    BestEffort::factory()->excluded()->create([
        'activity_id' => $fastRun->id,
        'sport' => 'running',
        'distance_key' => '1k',
        'distance_meters' => 1000.0,
        'elapsed_seconds' => 150.0,
        'achieved_at' => $fastRun->started_at_local,
    ]);

    // Effort from an excluded activity should be ignored
    BestEffort::factory()->create([
        'activity_id' => $excludedRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 600.0,
        'achieved_at' => $excludedRun->started_at_local,
    ]);

    // Effort from an indoor activity should be ignored by best effort scope
    BestEffort::factory()->create([
        'activity_id' => $indoorRun->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 950.0,
        'achieved_at' => $indoorRun->started_at_local,
    ]);

    $mountainRide = Activity::factory()->roadBiking()->create([
        'name' => 'Alpine Gran Fondo',
        'started_at_local' => CarbonImmutable::parse('2026-01-18 07:00:00'),
        'distance_meters' => 112000.0,
        'duration_seconds' => 14400.0,
        'elevation_gain' => 2150.0,
        'is_indoor' => false,
        'power_curve' => [
            '5' => 910,
            '60' => 420,
            '1200' => 280,
        ],
    ]);

    // Older ride before any weight measurement should have null w_per_kg and weight_kg
    $olderRide = Activity::factory()->roadBiking()->create([
        'name' => 'Early Season Tempo Ride',
        'started_at_local' => CarbonImmutable::parse('2025-06-01 07:00:00'),
        'distance_meters' => 45000.0,
        'duration_seconds' => 5400.0,
        'elevation_gain' => 450.0,
        'is_indoor' => false,
        'power_curve' => [
            '300' => 350,
        ],
    ]);

    BestEffort::factory()->create([
        'activity_id' => $mountainRide->id,
        'sport' => 'road_biking',
        'distance_key' => '40k',
        'distance_meters' => 40000.0,
        'elapsed_seconds' => 4000.0,
        'achieved_at' => $mountainRide->started_at_local,
    ]);

    $this->get('/records')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Records/Index')
            ->where('selected_year', null)
            ->where('available_years', [2026, 2025])
            ->where('has_any_records', true)
            ->where('summary.running_achieved', 2)
            ->where('summary.cycling_achieved', 1)
            ->where('summary.power_achieved', 4)
            ->where('summary.headline_count', 4)
            ->missing('power.weight_kg')
            ->where('running.distances', function ($distances) use ($fastRun, $longRun): bool {
                $byKey = collect($distances)->keyBy('key');

                return $byKey['5k']['best']['activity_id'] === $fastRun->id
                    && (float) $byKey['5k']['best']['effective_seconds'] === 1135.0
                    && (float) $byKey['5k']['best']['override_seconds'] === 1135.0
                    && $byKey['5k']['best']['is_all_time_pb'] === true
                    && $byKey['half_marathon']['best']['activity_id'] === $longRun->id
                    && $byKey['1k']['best'] === null;
            })
            ->where('cycling.distances', function ($distances) use ($mountainRide): bool {
                $byKey = collect($distances)->keyBy('key');

                return $byKey['40k']['is_tt'] === true
                    && $byKey['40k']['best']['activity_id'] === $mountainRide->id
                    && (float) $byKey['40k']['best']['effective_seconds'] === 4000.0
                    && (float) $byKey['40k']['best']['avg_speed'] === 10.0;
            })
            ->where('power.durations', function ($durations) use ($mountainRide, $olderRide): bool {
                $bySeconds = collect($durations)->keyBy('seconds');

                return $bySeconds[5]['best']['activity_id'] === $mountainRide->id
                    && (float) $bySeconds[5]['best']['watts'] === 910.0
                    && (float) $bySeconds[5]['best']['weight_kg'] === 70.0
                    && (float) $bySeconds[5]['best']['w_per_kg'] === 13.0
                    && (float) $bySeconds[1200]['best']['watts'] === 280.0
                    && (float) $bySeconds[1200]['best']['weight_kg'] === 70.0
                    && (float) $bySeconds[1200]['best']['w_per_kg'] === 4.0
                    && $bySeconds[300]['best']['activity_id'] === $olderRide->id
                    && (float) $bySeconds[300]['best']['watts'] === 350.0
                    && $bySeconds[300]['best']['weight_kg'] === null
                    && $bySeconds[300]['best']['w_per_kg'] === null
                    && $bySeconds[3600]['best'] === null;
            })
            ->where('headlines', function ($headlines) use ($longRun, $mountainRide): bool {
                $byKey = collect($headlines)->keyBy('key');

                return $byKey['longest_run']['activity_id'] === $longRun->id
                    && $byKey['longest_ride']['activity_id'] === $mountainRide->id
                    && $byKey['biggest_climb']['activity_id'] === $mountainRide->id
                    && $byKey['longest_session']['activity_id'] === $mountainRide->id;
            }),
        );
});

it('filters personal bests by year and marks which season bests are also all-time PBs', function () {
    $run2025 = Activity::factory()->create([
        'name' => '2025 Autumn 5K',
        'started_at_local' => CarbonImmutable::parse('2025-09-20 08:00:00'),
        'distance_meters' => 15000.0,
        'duration_seconds' => 4500.0,
        'elevation_gain' => 250.0,
        'is_indoor' => false,
    ]);

    $run2026 = Activity::factory()->create([
        'name' => '2026 PB 5K',
        'started_at_local' => CarbonImmutable::parse('2026-05-10 08:00:00'),
        'distance_meters' => 10000.0,
        'duration_seconds' => 2700.0,
        'elevation_gain' => 90.0,
        'is_indoor' => false,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $run2025->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1320.0,
        'achieved_at' => $run2025->started_at_local,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $run2026->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1210.0,
        'achieved_at' => $run2026->started_at_local,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $run2025->id,
        'sport' => 'running',
        'distance_key' => '10k',
        'distance_meters' => 10000.0,
        'elapsed_seconds' => 2800.0,
        'achieved_at' => $run2025->started_at_local,
    ]);

    $this->get('/records?year=2025')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Records/Index')
            ->where('selected_year', 2025)
            ->where('summary.running_achieved', 2)
            ->where('running.distances', function ($distances) use ($run2025): bool {
                $byKey = collect($distances)->keyBy('key');

                // 2025 5K was beaten in 2026 -> not an all-time PB
                // 2025 10K is still the fastest ever -> is_all_time_pb = true
                return $byKey['5k']['best']['activity_id'] === $run2025->id
                    && $byKey['5k']['best']['is_all_time_pb'] === false
                    && $byKey['10k']['best']['activity_id'] === $run2025->id
                    && $byKey['10k']['best']['is_all_time_pb'] === true;
            })
            ->where('headlines', function ($headlines) use ($run2025): bool {
                $byKey = collect($headlines)->keyBy('key');

                return $byKey['longest_run']['activity_id'] === $run2025->id
                    && $byKey['longest_run']['is_all_time_pb'] === true;
            }),
        );

    // Invalid year parameter safely falls back to All-Time
    $this->get('/records?year=invalid')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Records/Index')
            ->where('selected_year', null),
        );
});

it('links running and cycling board hrefs to split discipline hubs when split mode is enabled', function () {
    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'families' => [
            'running' => ['mode' => 'split'],
            'cycling' => ['mode' => 'combined'],
        ],
    ]);

    $this->get('/records')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Records/Index')
            ->where('running.board_href', '/running/road#best-efforts-board')
            ->where('cycling.board_href', '/cycling#cycling-best-efforts')
            ->where('power.board_href', '/cycling#power-curve'),
        );
});

it('filters personal bests by sport and excludes chairlift snow sports from all-sports biggest climb', function () {
    $trailRun = Activity::factory()->create([
        'name' => 'Ridge Trail 20K',
        'started_at_local' => CarbonImmutable::parse('2026-02-15 07:00:00'),
        'distance_meters' => 20000.0,
        'duration_seconds' => 6300.0,
        'elevation_gain' => 950.0,
        'is_indoor' => false,
    ]);

    BestEffort::factory()->create([
        'activity_id' => $trailRun->id,
        'sport' => 'running',
        'distance_key' => '10k',
        'distance_meters' => 10000.0,
        'elapsed_seconds' => 2950.0,
        'achieved_at' => $trailRun->started_at_local,
    ]);

    $bigRide = Activity::factory()->roadBiking()->create([
        'name' => 'Mountain Pass Century',
        'started_at_local' => CarbonImmutable::parse('2026-03-01 08:00:00'),
        'distance_meters' => 120000.0,
        'duration_seconds' => 15000.0,
        'elevation_gain' => 2200.0,
        'is_indoor' => false,
        'power_curve' => ['300' => 340],
    ]);

    BestEffort::factory()->create([
        'activity_id' => $bigRide->id,
        'sport' => 'road_biking',
        'distance_key' => '40k',
        'distance_meters' => 40000.0,
        'elapsed_seconds' => 4200.0,
        'achieved_at' => $bigRide->started_at_local,
    ]);

    $bigHike = Activity::factory()->hiking()->create([
        'name' => 'Summit Traverse',
        'started_at_local' => CarbonImmutable::parse('2026-01-12 06:30:00'),
        'distance_meters' => 18500.0,
        'duration_seconds' => 18000.0,
        'elevation_gain' => 1650.0,
    ]);

    // Chairlift snowboarding day with huge vertical gain
    $snowboardDay = Activity::factory()->create([
        'name' => 'Whistler Powder Day',
        'activity_type_key' => 'resort_snowboarding',
        'sport_category' => 'other',
        'sport_discipline' => null,
        'started_at_local' => CarbonImmutable::parse('2026-01-25 09:00:00'),
        'distance_meters' => 42000.0,
        'duration_seconds' => 16200.0,
        'elevation_gain' => 5400.0,
    ]);

    // Under All Sports, Biggest Climb skips chairlift snowboarding and picks the mountain ride
    $this->get('/records')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selected_sport', null)
            ->where('running.visible', true)
            ->where('cycling.visible', true)
            ->where('power.visible', true)
            ->where('headlines', function ($headlines) use ($bigRide): bool {
                $byKey = collect($headlines)->keyBy('key');

                return $byKey['biggest_climb']['activity_id'] === $bigRide->id;
            }),
        );

    // Selecting Running shows only running tables and scopes Biggest Climb to running
    $this->get('/records?sport=running')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selected_sport', 'running')
            ->where('running.visible', true)
            ->where('cycling.visible', false)
            ->where('power.visible', false)
            ->where('summary.running_achieved', 1)
            ->where('summary.cycling_achieved', 0)
            ->where('summary.power_achieved', 0)
            ->where('headlines', function ($headlines) use ($trailRun): bool {
                $byKey = collect($headlines)->keyBy('key');

                return $byKey->count() === 3
                    && $byKey['longest_run']['activity_id'] === $trailRun->id
                    && $byKey['biggest_climb']['activity_id'] === $trailRun->id
                    && $byKey['longest_session']['activity_id'] === $trailRun->id;
            }),
        );

    // Selecting Hiking hides running & cycling tables and surfaces hiking headline records
    $this->get('/records?sport=hiking')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selected_sport', 'hiking')
            ->where('has_any_records', true)
            ->where('running.visible', false)
            ->where('cycling.visible', false)
            ->where('power.visible', false)
            ->where('headlines', function ($headlines) use ($bigHike): bool {
                $byKey = collect($headlines)->keyBy('key');

                return $byKey['longest_distance']['activity_id'] === $bigHike->id
                    && $byKey['biggest_climb']['activity_id'] === $bigHike->id
                    && $byKey['longest_session']['activity_id'] === $bigHike->id;
            }),
        );

    // Explicitly selecting Other still surfaces snowboarding if the user wants to inspect it
    $this->get('/records?sport=other')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selected_sport', 'other')
            ->where('headlines', function ($headlines) use ($snowboardDay): bool {
                $byKey = collect($headlines)->keyBy('key');

                return $byKey['biggest_climb']['activity_id'] === $snowboardDay->id;
            }),
        );

    // Unknown sport falls back cleanly to All Sports
    $this->get('/records?sport=nonexistent')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selected_sport', null),
        );
});

it('exposes only clean top-level sport families in available_sports even with treadmill, indoor, and split disciplines', function () {
    Activity::factory()->create(['sport_category' => 'running', 'sport_discipline' => 'road', 'is_indoor' => false]);
    Activity::factory()->trailRunning()->create();
    Activity::factory()->indoor()->create(['sport_category' => 'running', 'sport_discipline' => 'road']);
    Activity::factory()->roadBiking()->create(['is_indoor' => false]);
    Activity::factory()->roadBiking()->indoor()->create();
    Activity::factory()->hiking()->create();

    app(SportRegistry::class)->saveConfig([
        'mode' => 'custom',
        'families' => [
            'running' => ['mode' => 'split', 'disciplines' => ['road_running', 'trail_running']],
            'cycling' => ['mode' => 'split', 'disciplines' => ['road_cycling', 'indoor_cycling']],
        ],
        'secondary' => ['hiking'],
    ]);

    $this->get('/records')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('available_sports', fn ($sports): bool => collect($sports)->pluck('key')->all() === ['running', 'cycling', 'hiking']),
        );
});
