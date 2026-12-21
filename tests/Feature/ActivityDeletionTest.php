<?php

use App\Models\Activity;
use App\Models\ActivityDerivedMetric;
use App\Models\ActivityRouteFingerprint;
use App\Models\ActivityStream;
use App\Models\ActivityWeather;
use App\Models\BestEffort;
use App\Models\RouteCluster;
use App\Models\Segment;
use App\Models\SegmentEffort;
use App\Services\Export\DataExportService;
use App\Services\Ingestion\AutoImportService;
use App\Services\Ingestion\TelemetryPersistenceService;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Splitline\Core\Data\NormalizedActivity;
use Splitline\ProviderFileImport\FitFileImportProvider;

beforeEach(function () {
    Storage::fake('local');
    config(['app.display_timezone' => 'Pacific/Auckland']);
    $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00:00', 'Pacific/Auckland'));
});

it('permanently deletes an active activity, cleans up routes, segments, cascades, and cached Garmin archive', function () {
    $good = Activity::factory()->create([
        'name' => 'Legit Morning Run',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-18 07:00:00'),
        'distance_meters' => 10000.0,
        'duration_seconds' => 2700.0,
    ]);

    $bad = Activity::factory()->create([
        'provider' => 'garmin_personal',
        'external_id' => '991122',
        'garmin_activity_id' => 991122,
        'name' => 'Corrupt Garmin Run',
        'sport_category' => 'running',
        'started_at_local' => CarbonImmutable::parse('2026-11-20 07:00:00'),
        'distance_meters' => 45000.0,
        'duration_seconds' => 900.0,
    ]);

    ActivityStream::factory()->create(['activity_id' => $bad->id]);
    ActivityWeather::factory()->create(['activity_id' => $bad->id]);
    ActivityDerivedMetric::factory()->create(['activity_id' => $bad->id]);
    BestEffort::factory()->create([
        'activity_id' => $bad->id,
        'sport' => 'running',
        'distance_key' => '5k',
        'distance_meters' => 5000.0,
        'elapsed_seconds' => 300.0,
        'achieved_at' => $bad->started_at_local,
    ]);

    // Shared route cluster where bad activity is currently the representative
    $sharedCluster = RouteCluster::factory()->create([
        'sport_category' => 'running',
        'representative_activity_id' => $bad->id,
        'activity_count' => 2,
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $good->id,
        'route_cluster_id' => $sharedCluster->id,
        'is_unlinked' => false,
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $bad->id,
        'route_cluster_id' => $sharedCluster->id,
        'is_unlinked' => false,
    ]);

    // Segment where bad activity holds #1 PR, a climb detection, and is the source_activity_id
    $segment = Segment::factory()->create([
        'sport_category' => 'running',
        'kind' => Segment::KIND_CLIMB,
        'source_activity_id' => $bad->id,
        'effort_count' => 2,
        'detection_count' => 2,
    ]);
    $goodEffort = SegmentEffort::factory()->create([
        'segment_id' => $segment->id,
        'activity_id' => $good->id,
        'started_at_local' => $good->started_at_local,
        'elapsed_seconds' => 210.0,
        'rank' => 2,
        'is_pr' => false,
    ]);
    SegmentEffort::factory()->create([
        'segment_id' => $segment->id,
        'activity_id' => $bad->id,
        'started_at_local' => $bad->started_at_local,
        'elapsed_seconds' => 50.0,
        'rank' => 1,
        'is_pr' => true,
    ]);
    $segment->detectedActivities()->attach([$good->id, $bad->id]);

    // Cached Garmin archive on disk and primed export archive stats cache
    Storage::disk('local')->put('garmin/fits/991122.zip', 'fake-zip-bytes');
    $exportService = app(DataExportService::class);
    expect($exportService->summaryPayload()['cached_archives_count'])->toBe(1);

    $this->from("/activities/{$bad->id}")
        ->delete(route('activities.destroy', $bad))
        ->assertRedirect(route('activities.index'))
        ->assertSessionHas('status', 'Activity "Corrupt Garmin Run" deleted.')
        ->assertInertiaFlash('toast', [
            'type' => 'success',
            'message' => 'Activity "Corrupt Garmin Run" deleted.',
        ]);

    // Activity and cascading child tables are gone
    expect(Activity::withExcluded()->whereKey($bad->id)->exists())->toBeFalse()
        ->and(ActivityStream::query()->where('activity_id', $bad->id)->exists())->toBeFalse()
        ->and(ActivityWeather::query()->where('activity_id', $bad->id)->exists())->toBeFalse()
        ->and(ActivityDerivedMetric::query()->where('activity_id', $bad->id)->exists())->toBeFalse()
        ->and(BestEffort::query()->where('activity_id', $bad->id)->exists())->toBeFalse()
        ->and(ActivityRouteFingerprint::query()->where('activity_id', $bad->id)->exists())->toBeFalse()
        ->and(SegmentEffort::query()->where('activity_id', $bad->id)->exists())->toBeFalse();

    // Detail endpoint returns 404
    $this->get("/activities/{$bad->id}")->assertNotFound();

    // Shared route cluster refreshed with remaining activity
    $refreshedCluster = $sharedCluster->fresh();
    expect($refreshedCluster)->not->toBeNull()
        ->and($refreshedCluster->activity_count)->toBe(1)
        ->and($refreshedCluster->representative_activity_id)->toBe($good->id);

    // Segment rankings and detections recalculated, source_activity_id nulled
    $refreshedSegment = $segment->fresh();
    expect($refreshedSegment)->not->toBeNull()
        ->and($refreshedSegment->source_activity_id)->toBeNull()
        ->and($refreshedSegment->effort_count)->toBe(1)
        ->and($refreshedSegment->detection_count)->toBe(1)
        ->and($refreshedSegment->best_effort_id)->toBe($goodEffort->id)
        ->and($goodEffort->fresh()?->rank)->toBe(1)
        ->and($goodEffort->fresh()?->is_pr)->toBeTrue();

    // Cached archive removed and archive stats cache invalidated
    Storage::disk('local')->assertMissing('garmin/fits/991122.zip');
    expect($exportService->summaryPayload()['cached_archives_count'])->toBe(0);
});

it('deletes a sole-member route cluster and removes cached fit_upload archives when deleting an activity', function () {
    $providerId = app(FitFileImportProvider::class)->id();

    $uploaded = Activity::factory()->create([
        'provider' => $providerId,
        'external_id' => 'sha256-bad-upload',
        'garmin_activity_id' => null,
        'name' => 'Bad FIT Upload',
        'sport_category' => 'running',
    ]);

    $soleCluster = RouteCluster::factory()->create([
        'sport_category' => 'running',
        'representative_activity_id' => $uploaded->id,
        'activity_count' => 1,
    ]);
    ActivityRouteFingerprint::factory()->create([
        'activity_id' => $uploaded->id,
        'route_cluster_id' => $soleCluster->id,
        'is_unlinked' => false,
    ]);

    Storage::disk('local')->put("{$providerId}/fits/sha256-bad-upload.fit", 'raw-fit-bytes');

    $this->from("/activities/{$uploaded->id}")
        ->delete(route('activities.destroy', $uploaded))
        ->assertRedirect(route('activities.index'));

    expect(Activity::withExcluded()->whereKey($uploaded->id)->exists())->toBeFalse()
        ->and($soleCluster->fresh())->toBeNull();

    Storage::disk('local')->assertMissing("{$providerId}/fits/sha256-bad-upload.fit");
});

it('deletes excluded activities and redirects appropriately from detail and excluded index views', function () {
    $excludedOne = Activity::factory()->excluded()->create(['name' => 'Excluded Run One']);
    $excludedTwo = Activity::factory()->excluded()->create(['name' => 'Excluded Run Two']);
    $excludedThree = Activity::factory()->excluded()->create(['name' => 'Excluded Run Three']);

    // Deleting from the excluded index redirects back to /activities?excluded=1
    $this->from('/activities?excluded=1')
        ->delete(route('activities.destroy', $excludedOne))
        ->assertRedirect('/activities?excluded=1')
        ->assertSessionHas('status', 'Activity "Excluded Run One" deleted.');

    expect(Activity::withExcluded()->whereKey($excludedOne->id)->exists())->toBeFalse()
        ->and(Activity::onlyExcluded()->count())->toBe(2);

    // Deleting from an excluded activity detail page redirects to /activities?excluded=1 while other excluded activities remain
    $this->from("/activities/{$excludedTwo->id}")
        ->delete(route('activities.destroy', $excludedTwo))
        ->assertRedirect(route('activities.index', ['excluded' => 1]));

    expect(Activity::withExcluded()->whereKey($excludedTwo->id)->exists())->toBeFalse()
        ->and(Activity::onlyExcluded()->count())->toBe(1);

    // Deleting the last excluded activity from its detail page returns to the active /activities index
    $this->from("/activities/{$excludedThree->id}")
        ->delete(route('activities.destroy', $excludedThree))
        ->assertRedirect(route('activities.index'));

    expect(Activity::withExcluded()->whereKey($excludedThree->id)->exists())->toBeFalse()
        ->and(Activity::onlyExcluded()->count())->toBe(0);
});

it('allows a deleted activity to be synced again if it still exists at the source', function () {
    Queue::fake();

    $persistence = app(TelemetryPersistenceService::class);
    $startedLocal = CarbonImmutable::parse('2026-11-20 07:00:00', 'Pacific/Auckland');

    $dto = new NormalizedActivity(
        provider: 'garmin_personal',
        externalId: '888444',
        name: 'Morning Run',
        activityTypeKey: 'running',
        sportCategory: 'running',
        sportDiscipline: 'road',
        isIndoor: false,
        startedAtLocal: $startedLocal,
        startedAtUtc: $startedLocal->setTimezone('UTC'),
        distanceMeters: 10000.0,
        durationSeconds: 2700.0,
    );

    $original = $persistence->upsertActivity($dto, dispatchEnrichments: false);

    $this->delete(route('activities.destroy', $original))
        ->assertRedirect(route('activities.index'));

    expect(Activity::withExcluded()->where('external_id', '888444')->exists())->toBeFalse();

    $resynced = $persistence->upsertActivity($dto, dispatchEnrichments: false);

    expect($resynced->exists)->toBeTrue()
        ->and($resynced->id)->not->toBe($original->id)
        ->and($resynced->isExcluded())->toBeFalse();
});

it('filters deleted activities out of AutoImportService recent_imports', function () {
    $kept = Activity::factory()->create(['name' => 'Kept Upload']);
    $deleted = Activity::factory()->create(['name' => 'Deleted Upload']);

    app(AppSettings::class)->set(AutoImportService::LAST_RUN_SETTING_KEY, [
        'ran_at' => CarbonImmutable::now('UTC')->toIso8601String(),
        'directory' => '/tmp/imports',
        'mode' => AutoImportService::MODE_KEEP,
        'created' => 2,
        'skipped' => 0,
        'failed' => 0,
        'deferred_recent' => 0,
        'last_error' => null,
        'recent_imports' => [
            [
                'activity_id' => $deleted->id,
                'name' => $deleted->name,
                'filename' => 'deleted.fit',
                'imported_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ],
            [
                'activity_id' => $kept->id,
                'name' => $kept->name,
                'filename' => 'kept.fit',
                'imported_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ],
        ],
    ]);

    $this->delete(route('activities.destroy', $deleted))
        ->assertRedirect(route('activities.index'));

    $status = app(AutoImportService::class)->statusPayload();

    expect($status['last_run'])->not->toBeNull()
        ->and($status['last_run']['recent_imports'])->toHaveCount(1)
        ->and($status['last_run']['recent_imports'][0]['activity_id'])->toBe($kept->id);
});
