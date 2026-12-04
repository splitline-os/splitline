<?php

namespace App\Jobs;

use App\Models\SyncRun;
use App\Services\Garmin\GarminSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncGarminJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public readonly int $syncRunId,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(GarminSyncService $syncService): void
    {
        $syncRun = SyncRun::query()->find($this->syncRunId);

        if ($syncRun === null || ! in_array($syncRun->status, ['running', 'queued'], true)) {
            return;
        }

        $activeRun = SyncRun::findActive();

        if ($activeRun !== null && $activeRun->id !== $syncRun->id) {
            $now = CarbonImmutable::now();
            $message = $activeRun->id > $syncRun->id
                ? 'Superseded by a newer sync run.'
                : 'Skipped because another sync run is already active.';

            SyncRun::query()
                ->whereKey($syncRun->id)
                ->whereIn('status', ['running', 'queued'])
                ->update([
                    'status' => 'interrupted',
                    'finished_at' => $now,
                    'error_message' => $message,
                    'updated_at' => $now,
                ]);

            return;
        }

        $syncService->syncIncremental(existingRun: $syncRun);
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        $now = CarbonImmutable::now();

        SyncRun::query()
            ->whereKey($this->syncRunId)
            ->whereIn('status', ['running', 'queued'])
            ->update([
                'status' => 'failed',
                'finished_at' => $now,
                'error_message' => ($exception?->getMessage() ?: 'Garmin sync job failed.'),
                'updated_at' => $now,
            ]);
    }
}
