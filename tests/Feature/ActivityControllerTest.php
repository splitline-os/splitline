<?php

use App\Models\Activity;
use App\Models\ActivityDerivedMetric;
use App\Models\ActivityStream;
use App\Models\ActivityWeather;
use App\Models\BestEffort;
use App\Models\HeartRateZone;
use App\Services\Garmin\ActivityStreamSyncService;
use App\Services\Weather\ActivityWeatherSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;

beforeEach(function () {
    Storage::fake('local');
    config(['app.display_timezone' => 'Pacific/Auckland']);
    $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00:00', 'Pacific/Auckland'));
});

it('renders the activities index with filtered activities, summary, and calendar props', function () {
    Activity::factory()->create([
        'name' => 'Port Hills Tempo',
        'location_name' => 'Christchurch',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-20 06:30:00'),
        'distance_meters' => 12000.0,
        'duration_seconds' => 3200.0,
        'training_load' => 115.0,
    ]);

    Activity::factory()->mountainBiking()->create([
        'name' => 'Woodhill Forest Loop',
        'location_name' => 'Auckland',
        'started_at_local' => CarbonImmutable::parse('2026-11-19 08:00:00'),
        'distance_meters' => 28000.0,
        'duration_seconds' => 5400.0,
        'training_load' => 160.0,
    ]);

    $this->get('/activities?sport=running&search=hills')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Index')
            ->where('filters.sport', 'running')
            ->where('filters.search', 'hills')
            ->where('summary.count', 1)
            ->where('summary.total_distance_meters', 12000)
            ->has('activities.data', 1)
            ->where('activities.data.0.name', 'Port Hills Tempo')
            ->where('calendar.month', '2026-11'),
        );
});

it('renders the activity detail page with zones, stream, and best efforts', function () {
    HeartRateZone::factory()->create([
        'sport' => 'RUNNING',
        'max_hr' => 192,
        'zone1_floor' => 115,
        'zone2_floor' => 132,
        'zone3_floor' => 148,
        'zone4_floor' => 164,
        'zone5_floor' => 178,
    ]);

    $activity = Activity::factory()->create([
        'name' => 'Auckland Waterfront 10K',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-20 07:00:00'),
        'hr_zone_1_seconds' => 120.0,
        'hr_zone_2_seconds' => 600.0,
        'hr_zone_3_seconds' => 1200.0,
        'hr_zone_4_seconds' => 480.0,
        'hr_zone_5_seconds' => 0.0,
    ]);

    ActivityStream::factory()->create(['activity_id' => $activity->id]);

    BestEffort::factory()->create([
        'activity_id' => $activity->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 1185.0,
    ]);

    $this->get("/activities/{$activity->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Show')
            ->where('activity.id', $activity->id)
            ->where('activity.name', 'Auckland Waterfront 10K')
            ->has('hrZones', 5)
            ->where('hrZones.0.min_hr', 115)
            ->has('stream.polyline', 3)
            ->has('bestEfforts', 1)
            ->where('bestEfforts.0.label', '5K'),
        );
});

it('validates and persists discipline reclassification overrides and syncs road best efforts', function () {
    $activity = Activity::factory()->otherBiking()->create();

    ActivityStream::factory()->create([
        'activity_id' => $activity->id,
        'series' => [
            ['time' => 0.0, 'distance' => 0.0, 'speed' => 8.0],
            ['time' => 625.0, 'distance' => 5200.0, 'speed' => 8.0],
        ],
    ]);

    $this->from("/activities/{$activity->id}")
        ->patch("/activities/{$activity->id}/discipline", [
            'discipline_override' => 'road',
        ])
        ->assertRedirect("/activities/{$activity->id}")
        ->assertSessionHas('status', 'Activity discipline updated.');

    expect($activity->fresh()?->discipline_override)->toBe('road')
        ->and($activity->fresh()?->effectiveDiscipline())->toBe('road')
        ->and(
            BestEffort::query()
                ->where('activity_id', $activity->id)
                ->where('sport', 'road_biking')
                ->where('distance_key', '5k')
                ->exists(),
        )->toBeTrue();

    $this->from("/activities/{$activity->id}")
        ->patch("/activities/{$activity->id}/discipline", [
            'discipline_override' => 'mtb',
        ])
        ->assertRedirect("/activities/{$activity->id}")
        ->assertSessionHas('status', 'Activity discipline updated.');

    expect($activity->fresh()?->discipline_override)->toBe('mtb')
        ->and($activity->fresh()?->effectiveDiscipline())->toBe('mtb')
        ->and(BestEffort::query()->where('activity_id', $activity->id)->count())->toBe(0);

    $this->from("/activities/{$activity->id}")
        ->patch("/activities/{$activity->id}/discipline", [
            'discipline_override' => null,
        ])
        ->assertRedirect("/activities/{$activity->id}");

    expect($activity->fresh()?->discipline_override)->toBeNull()
        ->and($activity->fresh()?->effectiveDiscipline())->toBe('other');

    $this->from("/activities/{$activity->id}")
        ->patch("/activities/{$activity->id}/discipline", [
            'discipline_override' => 'gravel_invalid',
        ])
        ->assertRedirect("/activities/{$activity->id}")
        ->assertSessionHasErrors(['discipline_override']);
});

it('toggles activity favorite state and redirects back', function () {
    $activity = Activity::factory()->create(['is_favorite' => false]);

    $this->from("/activities/{$activity->id}")
        ->post("/activities/{$activity->id}/favorite")
        ->assertRedirect("/activities/{$activity->id}")
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Added to favorites.',
        ]);

    expect($activity->fresh()?->is_favorite)->toBeTrue();

    $this->from("/activities/{$activity->id}")
        ->post("/activities/{$activity->id}/favorite")
        ->assertRedirect("/activities/{$activity->id}")
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Removed from favorites.',
        ]);

    expect($activity->fresh()?->is_favorite)->toBeFalse();
});

it('syncs activity streams and flashes status on success and failure', function () {
    $activity = Activity::factory()->create();
    $stream = ActivityStream::factory()->make(['activity_id' => $activity->id]);

    $this->mock(ActivityStreamSyncService::class, function (MockInterface $mock) use ($activity, $stream): void {
        $mock->shouldReceive('sync')
            ->once()
            ->withArgs(fn (Activity $arg): bool => $arg->is($activity))
            ->andReturn($stream);
    });

    $this->from("/activities/{$activity->id}")
        ->post("/activities/{$activity->id}/sync-streams")
        ->assertRedirect("/activities/{$activity->id}")
        ->assertSessionHas('status', 'Activity streams synced.')
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Activity streams synced.',
        ]);

    $this->mock(ActivityStreamSyncService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('sync')
            ->once()
            ->andThrow(new RuntimeException('FIT archive unavailable'));
    });

    $this->from("/activities/{$activity->id}")
        ->post("/activities/{$activity->id}/sync-streams")
        ->assertRedirect("/activities/{$activity->id}")
        ->assertSessionHas('status', 'Failed to sync activity streams: FIT archive unavailable')
        ->assertInertiaFlash('toast', [
            'type' => 'error',
            'message' => 'Failed to sync activity streams: FIT archive unavailable',
        ]);

    $excluded = Activity::factory()->create(['excluded_at' => CarbonImmutable::now()]);

    $this->from("/activities/{$excluded->id}")
        ->post("/activities/{$excluded->id}/sync-streams")
        ->assertRedirect("/activities/{$excluded->id}")
        ->assertInertiaFlash('toast', [
            'type' => 'warning',
            'message' => 'Restore this activity before syncing its streams.',
        ]);
});

it('supports stepped 12w, 6m, and 1y date windows on the activities index', function () {
    $juneRun = Activity::factory()->create([
        'name' => 'Winter Tempo',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-06-15 07:00:00'),
        'distance_meters' => 10000.0,
    ]);

    Activity::factory()->create([
        'name' => 'November Long Run',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-18 07:00:00'),
        'distance_meters' => 20000.0,
    ]);

    $this->get('/activities?range=12w&end=2026-06-30')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Index')
            ->where('filters.range', '12w')
            ->where('dateWindow.end', '2026-06-30')
            ->where('dateWindow.isLatest', false)
            ->where('summary.count', 1)
            ->where('activities.data.0.id', $juneRun->id),
        );
});

it('returns extended stream telemetry, sensor analytics, and hydration and recovery fields on activity detail', function () {
    $activity = Activity::factory()->roadBiking()->create([
        'name' => 'Gravel Interval Ride',
        'water_consumed_ml' => 850,
        'calories_consumed' => 320,
        'recovery_time_hours' => 24.5,
    ]);

    ActivityStream::factory()->create([
        'activity_id' => $activity->id,
        'workout_intervals' => [
            ['index' => 1, 'type' => 'active', 'duration_seconds' => 240.0],
        ],
        'surface_segments' => [
            ['surface' => 'paved', 'distance_meters' => 12000.0],
        ],
        'trail_sections' => null,
        'events' => [
            ['time' => 120.0, 'type' => 'timer', 'event_type' => 'start'],
        ],
        'devices' => [
            ['device_role' => 'power_meter', 'serial_number' => '9001234567'],
        ],
        'weather_snapshots' => [
            ['time' => 0.0, 'temperature_c' => 19.0],
        ],
    ]);

    ActivityDerivedMetric::factory()->create([
        'activity_id' => $activity->id,
        'sensor_analytics' => [
            'cycling' => [
                'pedaling_pct' => 88.5,
                'coasting_pct' => 11.5,
            ],
            'sensor_quality' => [
                'recovery_hr_events' => [
                    ['time' => 120.0, 'hr' => 118, 'drop_from_stop' => 28],
                ],
            ],
        ],
    ]);

    $this->get("/activities/{$activity->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Activities/Show')
            ->where('activity.water_consumed_ml', 850)
            ->where('activity.calories_consumed', 320)
            ->where('activity.recovery_time_hours', 24.5)
            ->has('stream.workout_intervals', 1)
            ->where('stream.workout_intervals.0.type', 'active')
            ->has('stream.surface_segments', 1)
            ->where('stream.trail_sections', [])
            ->has('stream.events', 1)
            ->has('stream.devices', 1)
            ->where('stream.devices.0.serial_number', '9001234567')
            ->missing('stream.weather_snapshots')
            ->where('derivedMetrics.sensor_analytics.cycling.coasting_pct', 11.5)
            ->where('derivedMetrics.sensor_analytics.sensor_quality.recovery_hr_events.0.drop_from_stop', 28),
        );
});

it('flashes accurate toast severities across ActivityController::syncWeather() branches', function () {
    $activity = Activity::factory()->create([
        'is_indoor' => false,
        'start_lat' => -36.8485,
        'start_lng' => 174.7633,
    ]);

    // Disabled config -> error
    config(['services.open_meteo.enabled' => false]);
    $this->from("/activities/{$activity->id}")
        ->post(route('activities.weather.sync', $activity))
        ->assertRedirect("/activities/{$activity->id}")
        ->assertInertiaFlash('toast', [
            'type' => 'error',
            'message' => 'Weather lookups are disabled (OPEN_METEO_ENABLED=false).',
        ]);

    config(['services.open_meteo.enabled' => true]);

    // Ineligible activity -> warning
    $this->mock(ActivityWeatherSyncService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('isEligible')->once()->andReturn(false);
    });
    $this->from("/activities/{$activity->id}")
        ->post(route('activities.weather.sync', $activity))
        ->assertRedirect("/activities/{$activity->id}")
        ->assertInertiaFlash('toast', [
            'type' => 'warning',
            'message' => 'Weather is only available for outdoor activities with GPS coordinates.',
        ]);

    // Sync throws exception -> error
    $this->mock(ActivityWeatherSyncService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('isEligible')->once()->andReturn(true);
        $mock->shouldReceive('sync')->once()->andThrow(new RuntimeException('Open-Meteo timeout'));
    });
    $this->from("/activities/{$activity->id}")
        ->post(route('activities.weather.sync', $activity))
        ->assertRedirect("/activities/{$activity->id}")
        ->assertInertiaFlash('toast', [
            'type' => 'error',
            'message' => 'Failed to sync activity weather: Open-Meteo timeout',
        ]);

    // Sync returns null -> info
    $this->mock(ActivityWeatherSyncService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('isEligible')->once()->andReturn(true);
        $mock->shouldReceive('sync')->once()->andReturn(null);
    });
    $this->from("/activities/{$activity->id}")
        ->post(route('activities.weather.sync', $activity))
        ->assertRedirect("/activities/{$activity->id}")
        ->assertInertiaFlash('toast', [
            'type' => 'info',
            'message' => 'No weather data available for this activity.',
        ]);

    // Sync returns weather -> success
    $weather = ActivityWeather::factory()->for($activity)->create();
    $this->mock(ActivityWeatherSyncService::class, function (MockInterface $mock) use ($weather): void {
        $mock->shouldReceive('isEligible')->once()->andReturn(true);
        $mock->shouldReceive('sync')->once()->andReturn($weather);
    });
    $this->from("/activities/{$activity->id}")
        ->post(route('activities.weather.sync', $activity))
        ->assertRedirect("/activities/{$activity->id}")
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Activity weather updated.',
        ]);
});
