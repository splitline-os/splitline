<?php

namespace App\Jobs;

use App\Models\RouteCluster;
use App\Services\Geocoding\ReverseGeocodingService;

class GeocodeRouteClusterJob extends GeocodeModelJob
{
    public function __construct(
        public readonly int $routeClusterId,
        bool $force = false,
    ) {
        parent::__construct($force);
    }

    protected function uniquePrefix(): string
    {
        return 'route-cluster';
    }

    protected function targetModelId(): int
    {
        return $this->routeClusterId;
    }

    protected function enrich(ReverseGeocodingService $service): void
    {
        $cluster = RouteCluster::query()->find($this->routeClusterId);

        if ($cluster === null) {
            return;
        }

        $service->enrichRouteCluster($cluster, force: $this->force);
    }
}
