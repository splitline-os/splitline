<?php

namespace App\Jobs;

use App\Models\Segment;
use App\Services\Geocoding\ReverseGeocodingService;

class GeocodeSegmentJob extends GeocodeModelJob
{
    public function __construct(
        public readonly int $segmentId,
        bool $force = false,
    ) {
        parent::__construct($force);
    }

    protected function uniquePrefix(): string
    {
        return 'segment';
    }

    protected function targetModelId(): int
    {
        return $this->segmentId;
    }

    protected function enrich(ReverseGeocodingService $service): void
    {
        $segment = Segment::query()->find($this->segmentId);

        if ($segment === null) {
            return;
        }

        $service->enrichSegment($segment, force: $this->force);
    }
}
