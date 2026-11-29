<?php

use App\Jobs\SyncActivityStreamJob;
use App\Models\Activity;
use App\Models\ActivityStream;
use App\Services\Ingestion\TelemetryPersistenceService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

it('queues reprocessing only for outdated streams with available local archives', function (): void {
    Queue::fake();
    Storage::fake('local');
    config()->set('services.garmin.key', '');

    $outdatedWithArchive = Activity::factory()->create([
        'provider' => 'garmin_personal',
        'garmin_activity_id' => 111001,
        'external_id' => '111001',
        'is_manual' => false,
    ]);
    ActivityStream::factory()->create([
        'activity_id' => $outdatedWithArchive->id,
        'parser_version' => 1,
    ]);
    Storage::disk('local')->put('garmin/fits/111001.zip', 'fake-zip-bytes');

    $outdatedWithoutArchive = Activity::factory()->create([
        'provider' => 'file_import',
        'garmin_activity_id' => null,
        'external_id' => 'missing-file',
        'is_manual' => false,
    ]);
    ActivityStream::factory()->create([
        'activity_id' => $outdatedWithoutArchive->id,
        'parser_version' => 1,
    ]);

    $currentWithArchive = Activity::factory()->create([
        'provider' => 'garmin_personal',
        'garmin_activity_id' => 111002,
        'external_id' => '111002',
        'is_manual' => false,
    ]);
    ActivityStream::factory()->create([
        'activity_id' => $currentWithArchive->id,
        'parser_version' => TelemetryPersistenceService::TELEMETRY_PARSER_VERSION,
    ]);
    Storage::disk('local')->put('garmin/fits/111002.zip', 'fake-zip-bytes');

    $this->artisan('activities:reprocess-streams', ['--queue' => true])
        ->assertSuccessful();

    Queue::assertPushed(SyncActivityStreamJob::class, 1);
    Queue::assertPushed(
        SyncActivityStreamJob::class,
        fn (SyncActivityStreamJob $job): bool => $job->activityId === $outdatedWithArchive->id
            && $job->forceDownload === false,
    );
});

it('re-queues current streams when --force is passed and respects --limit', function (): void {
    Queue::fake();
    Storage::fake('local');
    config()->set('services.garmin.key', '');

    $first = Activity::factory()->create([
        'provider' => 'garmin_personal',
        'garmin_activity_id' => 222001,
        'external_id' => '222001',
        'is_manual' => false,
    ]);
    ActivityStream::factory()->create([
        'activity_id' => $first->id,
        'parser_version' => TelemetryPersistenceService::TELEMETRY_PARSER_VERSION,
    ]);
    Storage::disk('local')->put('garmin/fits/222001.zip', 'fake-zip-bytes');

    $second = Activity::factory()->create([
        'provider' => 'garmin_personal',
        'garmin_activity_id' => 222002,
        'external_id' => '222002',
        'is_manual' => false,
    ]);
    ActivityStream::factory()->create([
        'activity_id' => $second->id,
        'parser_version' => TelemetryPersistenceService::TELEMETRY_PARSER_VERSION,
    ]);
    Storage::disk('local')->put('garmin/fits/222002.zip', 'fake-zip-bytes');

    $this->artisan('activities:reprocess-streams', [
        '--queue' => true,
        '--force' => true,
        '--limit' => '1',
    ])->assertSuccessful();

    Queue::assertPushed(SyncActivityStreamJob::class, 1);
});

it('rejects invalid --limit values', function (): void {
    $this->artisan('activities:reprocess-streams', ['--limit' => '0'])
        ->assertFailed();
});
