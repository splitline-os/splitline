<?php

namespace App\Mcp\Resources;

use App\Mcp\Concerns\ChecksMcpEnabled;
use App\Models\Activity;
use App\Models\DailyMetric;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Models\WeightMeasurement;
use App\Support\AppSettings;
use App\Support\AppVersion;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Cacheable;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('splitline-overview')]
#[Description('Overview of this Splitline instance: app version, user preferred unit_system (all MCP payloads use canonical metric/SI units), display timezone, synced telemetry date ranges, activity count, active providers, valid categories & disciplines, and enabled sports config.')]
#[Uri('splitline://overview')]
#[MimeType('application/json')]
#[Cacheable(ttlMs: 60_000)]
class SplitlineOverviewResource extends Resource
{
    use ChecksMcpEnabled;

    public function __construct(
        private readonly AppVersion $appVersion,
        private readonly AppSettings $settings,
        private readonly SportRegistry $sports,
        private readonly HealthSourceRegistry $healthSources,
    ) {}

    public function handle(): Response
    {
        $activityBounds = Activity::query()
            ->toBase()
            ->selectRaw('COUNT(*) as total, MIN(started_at_local) as min_date, MAX(started_at_local) as max_date')
            ->first();

        $activityProviders = Activity::query()
            ->distinct()
            ->whereNotNull('provider')
            ->orderBy('provider')
            ->pluck('provider')
            ->filter(static fn (mixed $p): bool => is_string($p) && $p !== '')
            ->values()
            ->all();

        $sleepRange = $this->dateRangeForHealth(
            $this->healthSources->applyScope(SleepRecord::query(), 'sleep'),
        );
        $hrvRange = $this->dateRangeForHealth(
            $this->healthSources->applyScope(HrvRecord::query(), 'hrv'),
        );
        $dailyRange = $this->dateRangeForHealth(
            $this->healthSources->applyScope(DailyMetric::query(), 'daily_metrics'),
        );
        $weightRange = $this->dateRangeForHealth(
            $this->healthSources->applyScope(WeightMeasurement::query(), 'weight'),
        );

        $healthProviders = [];

        foreach (HealthSourceRegistry::domainKeys() as $domain) {
            $healthProviders[$domain] = [
                'resolved' => $this->healthSources->resolveProvider($domain),
                'available' => $this->healthSources->availableProviders($domain),
            ];
        }

        $categoryDisciplines = [];

        foreach (['running', 'biking'] as $cat) {
            $categoryDisciplines[$cat] = $this->sports->validDisciplineValuesForCategory($cat);
        }

        $payload = [
            'app_version' => $this->appVersion->current(),
            'release_tag' => $this->appVersion->releaseTag(),
            'unit_system' => $this->settings->unitSystem(),
            'canonical_mcp_units' => 'metric',
            'timezone' => $this->settings->displayTimezone(),
            'activity_count' => (int) ($activityBounds->total ?? 0),
            'date_ranges' => [
                'activities' => [
                    'from' => is_string($activityBounds->min_date ?? null) ? substr($activityBounds->min_date, 0, 10) : null,
                    'to' => is_string($activityBounds->max_date ?? null) ? substr($activityBounds->max_date, 0, 10) : null,
                ],
                'sleep' => $sleepRange,
                'hrv' => $hrvRange,
                'daily_metrics' => $dailyRange,
                'weight' => $weightRange,
            ],
            'active_providers' => [
                'activities' => $activityProviders,
                'health' => $healthProviders,
            ],
            'valid_categories' => array_values(array_unique(array_map(
                static fn (array $entry): string => $entry['sport_category'],
                $this->sports->catalog(),
            ))),
            'valid_disciplines' => $categoryDisciplines,
            'enabled_sports' => [
                'active_keys' => $this->sports->activeSportKeys(),
                'filterable' => $this->sports->filterableSports(),
                'config' => $this->sports->resolvedConfig(),
            ],
        ];

        return Response::text(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{from: ?string, to: ?string, count: int}
     */
    private function dateRangeForHealth(Builder $query): array
    {
        $row = $query->toBase()
            ->selectRaw('COUNT(*) as total, MIN(calendar_date) as min_date, MAX(calendar_date) as max_date')
            ->first();

        return [
            'from' => is_string($row->min_date ?? null) ? $row->min_date : null,
            'to' => is_string($row->max_date ?? null) ? $row->max_date : null,
            'count' => (int) ($row->total ?? 0),
        ];
    }
}
