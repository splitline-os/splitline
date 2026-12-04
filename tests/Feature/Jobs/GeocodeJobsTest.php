<?php

use App\Jobs\GeocodeActivityLocationJob;
use App\Jobs\GeocodeRouteClusterJob;
use App\Jobs\GeocodeSegmentJob;
use App\Models\Activity;
use App\Models\RouteCluster;
use App\Models\Segment;
use App\Services\Geocoding\Exceptions\GeocodingUnavailableException;
use App\Services\Geocoding\NominatimClient;
use App\Services\Geocoding\ReverseGeocodingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    config([
        'services.nominatim.enabled' => true,
        'services.nominatim.base_url' => 'https://nominatim.openstreetmap.org',
    ]);
});

it('releases geocode jobs for the provider cooldown without recording an attempt', function (Closure $makeJob, Closure $subject) {
    Http::preventStrayRequests();
    Cache::put(NominatimClient::CACHE_COOLDOWN_UNTIL_KEY, microtime(true) * 1000.0 + 45_000.0, 60);

    $model = $subject();
    $job = $makeJob($model->id)->withFakeQueueInteractions();

    $job->handle(app(ReverseGeocodingService::class));

    $job->assertReleased(delay: 45);
    expect($model->fresh()?->geocode_attempted_at)->toBeNull();
    Http::assertNothingSent();
})->with([
    'route cluster' => [
        fn (int $id) => new GeocodeRouteClusterJob($id),
        fn () => RouteCluster::factory()->create(['activity_count' => 2, 'geocoded_at' => null]),
    ],
    'activity location' => [
        fn (int $id) => new GeocodeActivityLocationJob($id),
        fn () => Activity::factory()->create([
            'is_indoor' => false,
            'location_name' => null,
            'start_lat' => -36.85,
            'start_lng' => 174.76,
        ]),
    ],
    'segment' => [
        fn (int $id) => new GeocodeSegmentJob($id),
        fn () => Segment::factory()->custom()->create(['geocoded_at' => null]),
    ],
]);

it('builds deterministic unique ids, uses the shared geocode queue, and skips missing models cleanly', function () {
    Http::preventStrayRequests();

    $activityJob = new GeocodeActivityLocationJob(42, force: true);
    $clusterJob = new GeocodeRouteClusterJob(7, force: false);
    $segmentJob = new GeocodeSegmentJob(99, force: true);

    expect($activityJob->queue)->toBe('geocode')
        ->and($clusterJob->queue)->toBe('geocode')
        ->and($segmentJob->queue)->toBe('geocode')
        ->and($activityJob->uniqueId())->toBe('activity-location:42:1')
        ->and($clusterJob->uniqueId())->toBe('route-cluster:7:0')
        ->and($segmentJob->uniqueId())->toBe('segment:99:1');

    $service = app(ReverseGeocodingService::class);
    $activityJob->handle($service);
    $clusterJob->handle($service);
    $segmentJob->handle($service);

    Http::assertNothingSent();
});

it('scopes models awaiting geocoding with model-specific constraints and the shared retry window', function () {
    config(['services.nominatim.retry_failed_days' => 7]);

    $eligibleActivity = Activity::factory()->create([
        'is_indoor' => false,
        'start_lat' => -36.85,
        'start_lng' => 174.76,
        'location_name' => null,
        'geocode_attempted_at' => null,
    ]);
    $retryableActivity = Activity::factory()->create([
        'is_indoor' => false,
        'start_lat' => -36.85,
        'start_lng' => 174.76,
        'location_name' => '',
        'geocode_attempted_at' => now()->subDays(8),
    ]);
    Activity::factory()->create([
        'is_indoor' => false,
        'start_lat' => -36.85,
        'start_lng' => 174.76,
        'location_name' => null,
        'geocode_attempted_at' => now()->subDays(2),
    ]);
    Activity::factory()->create([
        'is_indoor' => true,
        'start_lat' => -36.85,
        'start_lng' => 174.76,
        'location_name' => null,
    ]);

    expect(Activity::query()->awaitingGeocoding()->orderBy('id')->pluck('id')->all())
        ->toBe([$eligibleActivity->id, $retryableActivity->id]);

    $eligibleCluster = RouteCluster::factory()->create([
        'activity_count' => 2,
        'geocoded_at' => null,
        'geocode_attempted_at' => null,
    ]);
    RouteCluster::factory()->create([
        'activity_count' => 1,
        'geocoded_at' => null,
    ]);
    RouteCluster::factory()->create([
        'activity_count' => 3,
        'geocoded_at' => null,
        'geocode_attempted_at' => now()->subDays(1),
    ]);

    expect(RouteCluster::query()->awaitingGeocoding()->pluck('id')->all())
        ->toBe([$eligibleCluster->id]);

    $customSegment = Segment::factory()->custom()->create([
        'geocoded_at' => null,
        'geocode_attempted_at' => null,
    ]);
    $twoEffortClimb = Segment::factory()->climb()->create([
        'effort_count' => 2,
        'is_climb_verified' => true,
        'is_sub_climb' => false,
        'geocoded_at' => null,
    ]);
    Segment::factory()->custom()->create([
        'geocoded_at' => null,
        'geocode_attempted_at' => now()->subHours(6),
    ]);

    expect(Segment::query()->awaitingGeocoding(minEfforts: 2)->orderBy('id')->pluck('id')->all())
        ->toBe([$customSegment->id, $twoEffortClimb->id])
        ->and(Segment::query()->awaitingGeocoding(minEfforts: 5)->pluck('id')->all())
        ->toBe([$customSegment->id]);
});

it('round-trips geocode jobs through PHP serialization with retry and uniqueness configuration intact', function () {
    $frozen = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
    $this->travelTo($frozen);

    $jobs = [
        ['job' => new GeocodeActivityLocationJob(42, force: true), 'prop' => 'activityId', 'id' => 42, 'force' => true, 'uniqueId' => 'activity-location:42:1'],
        ['job' => new GeocodeRouteClusterJob(7, force: false), 'prop' => 'routeClusterId', 'id' => 7, 'force' => false, 'uniqueId' => 'route-cluster:7:0'],
        ['job' => new GeocodeSegmentJob(99, force: true), 'prop' => 'segmentId', 'id' => 99, 'force' => true, 'uniqueId' => 'segment:99:1'],
    ];

    foreach ($jobs as $case) {
        $restored = unserialize(serialize($case['job']));

        expect($restored)->toBeInstanceOf($case['job']::class)
            ->and($restored->{$case['prop']})->toBe($case['id'])
            ->and($restored->force)->toBe($case['force'])
            ->and($restored->queue)->toBe('geocode')
            ->and($restored->uniqueId())->toBe($case['uniqueId'])
            ->and($restored->backoff)->toBe([15, 30, 60, 120])
            ->and($restored->maxExceptions)->toBe(3)
            ->and($restored->uniqueFor)->toBe(14400)
            ->and($restored->retryUntil()->getTimestamp())->toBe($frozen->addDay()->getTimestamp());
    }
});

it('releases queued geocode jobs with retryAfterSeconds and rethrows when executed synchronously', function (Closure $makeJob, Closure $subject, string $serviceMethod) {
    $model = $subject();

    $service = Mockery::mock(ReverseGeocodingService::class);
    $service->shouldReceive($serviceMethod)
        ->twice()
        ->andThrow(new GeocodingUnavailableException('Provider cooling down', retryAfterSeconds: 73));

    // Queued execution ($this->job !== null) releases with the exception's retryAfterSeconds.
    $queuedJob = $makeJob($model->id)->withFakeQueueInteractions();
    $queuedJob->handle($service);
    $queuedJob->assertReleased(delay: 73);

    // Synchronous execution ($this->job === null) rethrows the exception.
    $syncJob = $makeJob($model->id);
    expect(fn () => $syncJob->handle($service))
        ->toThrow(GeocodingUnavailableException::class, 'Provider cooling down');
})->with([
    'route cluster' => [
        fn (int $id) => new GeocodeRouteClusterJob($id),
        fn () => RouteCluster::factory()->create(['activity_count' => 2, 'geocoded_at' => null]),
        'enrichRouteCluster',
    ],
    'activity location' => [
        fn (int $id) => new GeocodeActivityLocationJob($id),
        fn () => Activity::factory()->create([
            'is_indoor' => false,
            'location_name' => null,
            'start_lat' => -36.85,
            'start_lng' => 174.76,
        ]),
        'enrichActivityLocation',
    ],
    'segment' => [
        fn (int $id) => new GeocodeSegmentJob($id),
        fn () => Segment::factory()->custom()->create(['geocoded_at' => null]),
        'enrichSegment',
    ],
]);

it('groups retry-window OR predicates inside awaitingGeocoding when chained after outer where clauses', function () {
    config(['services.nominatim.retry_failed_days' => 7]);

    $eligibleActivity = Activity::factory()->create([
        'sport_category' => 'running',
        'is_indoor' => false,
        'start_lat' => -36.85,
        'start_lng' => 174.76,
        'location_name' => null,
        'geocode_attempted_at' => null,
    ]);
    // Ineligible because of outer where('sport_category', 'running') despite old geocode_attempted_at.
    Activity::factory()->create([
        'sport_category' => 'biking',
        'is_indoor' => false,
        'start_lat' => -36.85,
        'start_lng' => 174.76,
        'location_name' => null,
        'geocode_attempted_at' => now()->subDays(14),
    ]);
    // Ineligible because indoor despite old geocode_attempted_at.
    Activity::factory()->create([
        'sport_category' => 'running',
        'is_indoor' => true,
        'start_lat' => -36.85,
        'start_lng' => 174.76,
        'location_name' => null,
        'geocode_attempted_at' => now()->subDays(14),
    ]);

    expect(
        Activity::query()
            ->where('sport_category', 'running')
            ->awaitingGeocoding()
            ->pluck('id')
            ->all(),
    )->toBe([$eligibleActivity->id]);

    $eligibleCluster = RouteCluster::factory()->create([
        'sport_category' => 'running',
        'activity_count' => 2,
        'geocoded_at' => null,
        'geocode_attempted_at' => null,
    ]);
    // Ineligible because of outer where('sport_category', 'running') despite old geocode_attempted_at.
    RouteCluster::factory()->create([
        'sport_category' => 'biking',
        'activity_count' => 3,
        'geocoded_at' => null,
        'geocode_attempted_at' => now()->subDays(14),
    ]);
    // Ineligible because activity_count < 2 despite old geocode_attempted_at.
    RouteCluster::factory()->create([
        'sport_category' => 'running',
        'activity_count' => 1,
        'geocoded_at' => null,
        'geocode_attempted_at' => now()->subDays(14),
    ]);

    expect(
        RouteCluster::query()
            ->where('sport_category', 'running')
            ->awaitingGeocoding()
            ->pluck('id')
            ->all(),
    )->toBe([$eligibleCluster->id]);

    $eligibleSegment = Segment::factory()->custom()->create([
        'sport_category' => 'running',
        'geocoded_at' => null,
        'geocode_attempted_at' => null,
    ]);
    // Ineligible because of outer where('sport_category', 'running') despite old geocode_attempted_at.
    Segment::factory()->custom()->create([
        'sport_category' => 'biking',
        'geocoded_at' => null,
        'geocode_attempted_at' => now()->subDays(14),
    ]);
    // Ineligible because already geocoded despite old geocode_attempted_at.
    Segment::factory()->custom()->create([
        'sport_category' => 'running',
        'geocoded_at' => now()->subDays(10),
        'geocode_attempted_at' => now()->subDays(14),
    ]);

    expect(
        Segment::query()
            ->where('sport_category', 'running')
            ->awaitingGeocoding()
            ->pluck('id')
            ->all(),
    )->toBe([$eligibleSegment->id]);
});
