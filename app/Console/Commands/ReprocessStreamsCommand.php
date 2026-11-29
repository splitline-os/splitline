<?php

namespace App\Console\Commands;

use App\Jobs\SyncActivityStreamJob;
use App\Models\Activity;
use App\Services\Garmin\ActivityStreamSyncService;
use App\Services\Garmin\GarminSyncService;
use App\Services\Ingestion\TelemetryPersistenceService;
use Illuminate\Console\Command;
use Splitline\ProviderGarminPersonal\GarminPersonalProvider;
use Throwable;

class ReprocessStreamsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'activities:reprocess-streams
        {--limit= : Maximum number of activities to reprocess}
        {--force : Reprocess all streams regardless of parser version}
        {--queue : Dispatch reprocessing jobs to the streams queue}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Re-parse outdated FIT telemetry streams from cached archives after telemetry upgrades';

    /**
     * Execute the console command.
     */
    public function handle(ActivityStreamSyncService $streamSyncService): int
    {
        $rawLimit = $this->option('limit');
        $limit = null;

        if ($rawLimit !== null && $rawLimit !== '') {
            if (! is_numeric($rawLimit) || (int) $rawLimit < 1 || (string) (int) $rawLimit !== trim((string) $rawLimit)) {
                $this->components->error('The --limit option must be a positive integer.');

                return self::FAILURE;
            }

            $limit = (int) $rawLimit;
        }

        $force = (bool) $this->option('force');
        $queue = (bool) $this->option('queue');
        $garminConfigured = GarminSyncService::isConfigured();

        $query = Activity::query()
            ->where('is_manual', false)
            ->whereHas('stream', function ($streamQuery) use ($force): void {
                if (! $force) {
                    $streamQuery->where('parser_version', '<', TelemetryPersistenceService::TELEMETRY_PARSER_VERSION);
                }
            })
            ->orderByDesc('started_at_local')
            ->orderByDesc('id');

        /** @var list<Activity> $candidates */
        $candidates = [];

        foreach ($query->cursor() as $activity) {
            if (! $this->canReprocess($activity, $streamSyncService, $garminConfigured)) {
                continue;
            }

            $candidates[] = $activity;

            if ($limit !== null && count($candidates) >= $limit) {
                break;
            }
        }

        if ($candidates === []) {
            $this->components->info('All activity telemetry streams are already up to date.');

            return self::SUCCESS;
        }

        if ($queue) {
            foreach ($candidates as $activity) {
                SyncActivityStreamJob::dispatch($activity->id, forceDownload: false);
            }

            $count = count($candidates);
            $this->components->info("Queued telemetry stream reprocessing for {$count} activity(ies).");

            return self::SUCCESS;
        }

        $total = count($candidates);
        $reprocessed = 0;
        $failed = 0;

        $this->components->info("Reprocessing telemetry streams for {$total} activity(ies)...");

        foreach ($candidates as $index => $activity) {
            $position = $index + 1;

            try {
                $streamSyncService->sync($activity, forceDownload: false);
                $reprocessed++;
                $this->components->twoColumnDetail("[{$position}/{$total}] #{$activity->id} {$activity->name}", 'reprocessed');
            } catch (Throwable $exception) {
                $failed++;
                $this->components->twoColumnDetail("[{$position}/{$total}] #{$activity->id} {$activity->name}", '<fg=red>failed</>');
                $this->line("  {$exception->getMessage()}");
            }
        }

        $this->components->info("Stream reprocessing completed ({$reprocessed} succeeded, {$failed} failed).");

        return $failed > 0 && $reprocessed === 0 ? self::FAILURE : self::SUCCESS;
    }

    private function canReprocess(
        Activity $activity,
        ActivityStreamSyncService $streamSyncService,
        bool $garminConfigured,
    ): bool {
        if ($streamSyncService->hasLocalArchive($activity)) {
            return true;
        }

        $provider = $activity->provider ?: GarminPersonalProvider::ID;

        return $provider === GarminPersonalProvider::ID && $garminConfigured;
    }
}
