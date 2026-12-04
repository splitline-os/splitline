<?php

namespace App\Models\Concerns;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

trait AwaitingGeocoding
{
    /**
     * Scope models eligible for reverse geocoding that have not had an attempt within the configured retry window.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAwaitingGeocoding(Builder $query): Builder
    {
        return $this->applyAwaitingGeocodingRetryWindow(
            $this->applyAwaitingGeocodingConstraints($query),
        );
    }

    /**
     * Restrict the query to rows whose last geocoding attempt is null or older than the configured retry window.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    protected function applyAwaitingGeocodingRetryWindow(Builder $query): Builder
    {
        $retryCutoff = CarbonImmutable::now('UTC')->subDays(
            max(1, (int) config('services.nominatim.retry_failed_days', 7)),
        );
        $attemptedColumn = $this->qualifyColumn('geocode_attempted_at');

        return $query->where(function (Builder $attemptQuery) use ($attemptedColumn, $retryCutoff): void {
            $attemptQuery
                ->whereNull($attemptedColumn)
                ->orWhere($attemptedColumn, '<', $retryCutoff);
        });
    }

    /**
     * Apply model-specific eligibility constraints before the shared retry-window filter.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    abstract protected function applyAwaitingGeocodingConstraints(Builder $query): Builder;
}
