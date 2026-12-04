<?php

namespace App\Jobs;

use App\Models\Activity;
use App\Services\Geocoding\ReverseGeocodingService;

class GeocodeActivityLocationJob extends GeocodeModelJob
{
    public function __construct(
        public readonly int $activityId,
        bool $force = false,
    ) {
        parent::__construct($force);
    }

    protected function uniquePrefix(): string
    {
        return 'activity-location';
    }

    protected function targetModelId(): int
    {
        return $this->activityId;
    }

    protected function enrich(ReverseGeocodingService $service): void
    {
        $activity = Activity::query()->find($this->activityId);

        if ($activity === null) {
            return;
        }

        $service->enrichActivityLocation($activity, force: $this->force);
    }
}
