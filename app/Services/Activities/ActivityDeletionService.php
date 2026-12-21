<?php

namespace App\Services\Activities;

use App\Models\Activity;
use App\Services\Export\DataExportService;
use App\Services\Garmin\ActivityStreamSyncService;
use App\Services\Routes\RouteMatchingService;
use App\Services\Segments\SegmentMatchingService;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Permanently deletes an activity and cleans up derived route clusters, segment rankings, and cached local archives.
 */
class ActivityDeletionService
{
    public function __construct(
        private readonly RouteMatchingService $routeMatchingService,
        private readonly SegmentMatchingService $segmentMatchingService,
        private readonly ActivityStreamSyncService $streamSyncService,
        private readonly DataExportService $exportService,
    ) {}

    /**
     * Permanently delete an activity along with its telemetry, route cluster links, segment efforts, and cached FIT archive.
     */
    public function delete(Activity $activity): void
    {
        DB::transaction(function () use ($activity): void {
            $this->routeMatchingService->removeActivity($activity);
            $this->segmentMatchingService->removeActivity($activity);
            $activity->delete();
        });

        try {
            if ($this->streamSyncService->deleteLocalArchive($activity)) {
                $this->exportService->forgetArchiveStatsCache();
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
