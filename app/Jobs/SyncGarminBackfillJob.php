<?php

namespace App\Jobs;

use App\Models\SyncRun;
use App\Services\Garmin\GarminSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncGarminBackfillJob implements ShouldQueue
{
    use Queueable;

    public const int MAX_WINDOWS_PER_CHUNK = 2;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public readonly int $syncRunId,
        public readonly ?string $untilDate = null,
        public readonly bool $includeInitialSetup = true,
        public readonly int $consecutiveEmptyWindows = 0,
        public readonly int $windowsPerChunk = self::MAX_WINDOWS_PER_CHUNK,
        public readonly bool $queueEnrichment = true,
        public readonly bool $includeIntradayHr = false,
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

        $effectiveUntilDate = $this->untilDate ?? $syncRun->until_date;
        $shouldRunInitialSetup = $this->includeInitialSetup && ! $syncRun->initial_setup_completed;
        $effectiveWindowsPerChunk = max(1, min($this->windowsPerChunk, self::MAX_WINDOWS_PER_CHUNK));

        $result = $syncService->syncBackfillChunk(
            syncRun: $syncRun,
            maxWindows: $effectiveWindowsPerChunk,
            untilDate: $effectiveUntilDate,
            includeInitialSetup: $shouldRunInitialSetup,
            consecutiveEmptyWindows: $this->consecutiveEmptyWindows,
            queueEnrichment: $this->queueEnrichment,
            includeIntradayHr: $this->includeIntradayHr,
        );

        if (! $result['completed']) {
            self::dispatch(
                syncRunId: $syncRun->id,
                untilDate: $effectiveUntilDate,
                includeInitialSetup: false,
                consecutiveEmptyWindows: $result['consecutiveEmptyWindows'],
                windowsPerChunk: $effectiveWindowsPerChunk,
                queueEnrichment: false,
                includeIntradayHr: $this->includeIntradayHr,
            );
        }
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
                'error_message' => $exception?->getMessage() ?? 'Garmin backfill job failed.',
                'updated_at' => $now,
            ]);
    }
}
