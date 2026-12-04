<?php

namespace App\Services\Mcp;

use App\Models\Activity;
use App\Models\ActivityDerivedMetric;
use App\Models\ActivityRouteFingerprint;
use App\Models\ActivityWeather;
use App\Models\RouteCluster;
use App\Services\Insights\CorrelationService;
use App\Services\Routes\RouteMatchingService;
use App\Support\AppSettings;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use stdClass;

/**
 * Delegates the 5 standard health/weather/schedule correlation analyses to CorrelationService::build()
 * (omitting raw 250-point scatter arrays and normalizing metric units), and adds monthly
 * aerobic_efficiency_trend and repeated route_comparison analyses.
 */
class CorrelationAnalysisService
{
    /** @var list<string> */
    public const array STANDARD_ANALYSES = [
        'sleep_vs_performance',
        'hrv_vs_performance',
        'weather_impact',
        'workout_to_recovery',
        'schedule_patterns',
    ];

    /** @var list<string> */
    public const array ALL_ANALYSES = [
        ...self::STANDARD_ANALYSES,
        'aerobic_efficiency_trend',
        'route_comparison',
    ];

    /**
     * Standard analyses compare sport-specific performance (pace or power), so they default to running
     * rather than pooling every sport; this matches the Insights page default.
     */
    public const string STANDARD_DEFAULT_SPORT = 'running';

    private const int MAX_ROUTE_ATTEMPTS = 50;

    /** @var list<string> */
    private const array ROUTE_ATTEMPT_COLUMNS = [
        'activities.id',
        'activities.name',
        'activities.started_at_local',
        'activities.distance_meters',
        'activities.duration_seconds',
        'activities.moving_duration_seconds',
        'activities.avg_speed',
        'activities.avg_hr',
        'activities.avg_power',
    ];

    /** @var list<string> */
    private const array ROUTE_CLUSTER_COLUMNS = [
        'id',
        'name',
        'name_override',
        'place_label',
        'sport_category',
        'distance_meters',
        'elevation_gain',
        'is_loop',
    ];

    public function __construct(
        private readonly CorrelationService $correlationService,
        private readonly SportRegistry $sports,
        private readonly AppSettings $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function analyze(array $params): array
    {
        $analysis = is_string($params['analysis'] ?? null) ? strtolower(trim($params['analysis'])) : '';

        if (! in_array($analysis, self::ALL_ANALYSES, true)) {
            throw new InvalidArgumentException("Unsupported correlation analysis [{$analysis}].");
        }

        $rawSport = is_string($params['sport'] ?? null) && trim($params['sport']) !== ''
            ? trim($params['sport'])
            : null;
        $normalizedSport = $rawSport !== null
            ? McpTelemetryHelper::resolveSportFilter($rawSport, $this->sports)
            : null;
        $range = is_string($params['range'] ?? null) && trim($params['range']) !== ''
            ? trim($params['range'])
            : null;

        if (in_array($analysis, self::STANDARD_ANALYSES, true)) {
            return $this->projectStandardAnalysis($analysis, $normalizedSport ?? self::STANDARD_DEFAULT_SPORT, $range);
        }

        if ($analysis === 'aerobic_efficiency_trend') {
            $months = is_numeric($params['months'] ?? null) ? max(1, min(60, (int) $params['months'])) : 12;

            return $this->buildAerobicEfficiencyTrend($normalizedSport ?? 'all', $range, $months);
        }

        $activityId = is_numeric($params['activity_id'] ?? null) ? (int) $params['activity_id'] : null;

        return $this->buildRouteComparison($activityId, $normalizedSport, $range);
    }

    /**
     * @return array<string, mixed>
     */
    private function projectStandardAnalysis(string $analysis, string $sport, ?string $range): array
    {
        $payload = $this->correlationService->build(
            sport: $sport,
            range: $range,
            unitSystem: AppSettings::UNIT_METRIC,
        );

        /** @var array<string, mixed> $section */
        $section = $payload[$analysis];
        unset($section['scatter']);

        $section = $this->convertSectionUnitsToMetric($analysis, $section);

        return [
            'units' => 'metric',
            'analysis' => $analysis,
            'filters' => $payload['filters'],
            'date_window' => [
                'range' => $payload['dateWindow']['range'],
                'start' => $payload['dateWindow']['start'],
                'end' => $payload['dateWindow']['end'],
                'label' => $payload['dateWindow']['label'],
            ],
            'has_data' => $payload['has_data'],
            'summary' => $payload['summary'],
            'result' => $section,
        ];
    }

    /**
     * Convert raw m/s speeds and meter totals inside CorrelationService buckets to km/h and km.
     *
     * @param  array<string, mixed>  $section
     * @return array<string, mixed>
     */
    private function convertSectionUnitsToMetric(string $analysis, array $section): array
    {
        $convertSpeedBuckets = static function (array $buckets): array {
            return array_map(static function (array $bucket): array {
                if (array_key_exists('avg_speed', $bucket)) {
                    $mps = is_numeric($bucket['avg_speed']) ? (float) $bucket['avg_speed'] : null;
                    unset($bucket['avg_speed']);
                    $bucket['avg_speed_kmh'] = McpTelemetryHelper::mpsToKmh($mps);
                }

                if (array_key_exists('total_distance_meters', $bucket)) {
                    $meters = is_numeric($bucket['total_distance_meters']) ? (float) $bucket['total_distance_meters'] : 0.0;
                    unset($bucket['total_distance_meters']);
                    $bucket['total_distance_km'] = round($meters / 1000.0, 2);
                }

                return $bucket;
            }, $buckets);
        };

        if ($analysis === 'sleep_vs_performance') {
            if (is_array($section['duration_buckets'] ?? null)) {
                $section['duration_buckets'] = $convertSpeedBuckets($section['duration_buckets']);
            }

            if (is_array($section['score_buckets'] ?? null)) {
                $section['score_buckets'] = $convertSpeedBuckets($section['score_buckets']);
            }
        } elseif ($analysis === 'weather_impact') {
            if (is_array($section['temperature_buckets'] ?? null)) {
                $section['temperature_buckets'] = $convertSpeedBuckets($section['temperature_buckets']);
            }

            if (is_array($section['wind_buckets'] ?? null)) {
                $section['wind_buckets'] = $convertSpeedBuckets($section['wind_buckets']);
            }
        } elseif ($analysis === 'schedule_patterns') {
            if (is_array($section['by_day_of_week'] ?? null)) {
                $section['by_day_of_week'] = $convertSpeedBuckets($section['by_day_of_week']);
            }

            if (is_array($section['by_time_of_day'] ?? null)) {
                $section['by_time_of_day'] = $convertSpeedBuckets($section['by_time_of_day']);
            }
        }

        return $section;
    }

    /**
     * Monthly Efficiency Factor and aerobic decoupling progression restricted to the dominant EF basis.
     *
     * @return array<string, mixed>
     */
    private function buildAerobicEfficiencyTrend(string $normalizedSport, ?string $range, int $months): array
    {
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();

        $startDate = match ($range) {
            '90d' => $today->subDays(89)->format('Y-m-d'),
            '180d' => $today->subDays(179)->format('Y-m-d'),
            '1y' => $today->subYear()->addDay()->format('Y-m-d'),
            'all' => null,
            default => $today->startOfMonth()->subMonths($months - 1)->format('Y-m-d'),
        };

        $query = $this->sports->applyScope(Activity::query(), $normalizedSport)
            ->join('activity_derived_metrics', 'activity_derived_metrics.activity_id', '=', 'activities.id')
            ->where('activities.started_at_local', '<=', $today->format('Y-m-d').' 23:59:59');

        if ($startDate !== null) {
            $query->where('activities.started_at_local', '>=', $startDate.' 00:00:00');
        }

        /** @var list<stdClass> $rows */
        $rows = $query
            ->select([
                'activities.started_at_local',
                'activities.avg_hr',
                'activities.avg_speed',
                'activities.avg_power',
                'activity_derived_metrics.efficiency_factor as adm_ef',
                'activity_derived_metrics.decoupling_metric as adm_metric',
                'activity_derived_metrics.decoupling_pct as adm_decoupling',
            ])
            ->orderBy('activities.started_at_local')
            ->toBase()
            ->get()
            ->all();

        $basisCounts = ['power' => 0, 'speed' => 0];

        foreach ($rows as $row) {
            $ef = is_numeric($row->adm_ef ?? null) && (float) $row->adm_ef > 0.0 ? (float) $row->adm_ef : null;
            $basis = McpTelemetryHelper::efBasis($row->adm_metric ?? null);

            if ($ef !== null && $basis !== null) {
                $basisCounts[$basis]++;
            }
        }

        $dominantBasis = ($basisCounts['power'] === 0 && $basisCounts['speed'] === 0)
            ? null
            : ($basisCounts['power'] >= $basisCounts['speed'] ? 'power' : 'speed');

        $excludedSessions = 0;

        /** @var array<string, array{month: string, count: int, efs: list<float>, decs: list<float>, hrs: list<float>, speeds: list<float>, powers: list<float>}> $monthly */
        $monthly = [];

        foreach ($rows as $row) {
            $startedAt = is_string($row->started_at_local ?? null) ? $row->started_at_local : '';

            if (strlen($startedAt) < 7) {
                continue;
            }

            $monthKey = substr($startedAt, 0, 7);

            if (! isset($monthly[$monthKey])) {
                $monthly[$monthKey] = [
                    'month' => $monthKey,
                    'count' => 0,
                    'efs' => [],
                    'decs' => [],
                    'hrs' => [],
                    'speeds' => [],
                    'powers' => [],
                ];
            }

            $monthly[$monthKey]['count']++;

            $ef = is_numeric($row->adm_ef ?? null) && (float) $row->adm_ef > 0.0 ? (float) $row->adm_ef : null;
            $basis = McpTelemetryHelper::efBasis($row->adm_metric ?? null);

            if ($ef !== null) {
                if ($dominantBasis !== null && $basis === $dominantBasis) {
                    $monthly[$monthKey]['efs'][] = $ef;
                } else {
                    $excludedSessions++;
                }
            }

            if (is_numeric($row->adm_decoupling ?? null)) {
                $monthly[$monthKey]['decs'][] = (float) $row->adm_decoupling;
            }

            if (is_numeric($row->avg_hr ?? null) && (int) $row->avg_hr > 0) {
                $monthly[$monthKey]['hrs'][] = (float) $row->avg_hr;
            }

            if (is_numeric($row->avg_speed ?? null) && (float) $row->avg_speed > 0.0) {
                $monthly[$monthKey]['speeds'][] = (float) $row->avg_speed * 3.6;
            }

            if (is_numeric($row->avg_power ?? null) && (float) $row->avg_power > 0.0) {
                $monthly[$monthKey]['powers'][] = (float) $row->avg_power;
            }
        }

        ksort($monthly);

        $series = [];
        $firstEf = null;
        $latestEf = null;

        foreach ($monthly as $bucket) {
            $avgEf = $bucket['efs'] !== [] ? round(array_sum($bucket['efs']) / count($bucket['efs']), 3) : null;

            if ($avgEf !== null) {
                $firstEf ??= $avgEf;
                $latestEf = $avgEf;
            }

            $series[] = [
                'month' => $bucket['month'],
                'activity_count' => $bucket['count'],
                'ef_sample_count' => count($bucket['efs']),
                'avg_efficiency_factor' => $avgEf,
                'avg_decoupling_pct' => $bucket['decs'] !== [] ? round(array_sum($bucket['decs']) / count($bucket['decs']), 2) : null,
                'avg_hr' => $bucket['hrs'] !== [] ? round(array_sum($bucket['hrs']) / count($bucket['hrs']), 1) : null,
                'avg_speed_kmh' => $bucket['speeds'] !== [] ? round(array_sum($bucket['speeds']) / count($bucket['speeds']), 2) : null,
                'avg_power_w' => $bucket['powers'] !== [] ? round(array_sum($bucket['powers']) / count($bucket['powers']), 1) : null,
            ];
        }

        $efDelta = ($firstEf !== null && $latestEf !== null) ? round($latestEf - $firstEf, 3) : null;
        $efPctDelta = ($firstEf !== null && $latestEf !== null && $firstEf > 0.0)
            ? round((($latestEf - $firstEf) / $firstEf) * 100.0, 1)
            : null;

        return [
            'units' => 'metric',
            'analysis' => 'aerobic_efficiency_trend',
            'filters' => [
                'sport' => $normalizedSport,
                'range' => $range,
                'months' => $months,
                'from' => $startDate,
                'to' => $today->format('Y-m-d'),
            ],
            'has_data' => $series !== [],
            'ef_basis' => $dominantBasis,
            'ef_excluded_sessions' => $excludedSessions,
            'trend' => [
                'months_with_data' => count($series),
                'first_month_ef' => $firstEf,
                'latest_month_ef' => $latestEf,
                'ef_delta' => $efDelta,
                'ef_pct_delta' => $efPctDelta,
            ],
            'monthly' => $series,
        ];
    }

    /**
     * Compare repeated efforts on the same route using route_cluster_id, or an approximate geometry
     * search with the route matcher's thresholds when the activity has no multi-activity cluster.
     *
     * @return array<string, mixed>
     */
    private function buildRouteComparison(?int $activityId, ?string $normalizedSport, ?string $range): array
    {
        $effectiveRange = in_array($range, ['90d', '180d', '1y', 'all'], true) ? $range : 'all';
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();

        $startDate = match ($effectiveRange) {
            '90d' => $today->subDays(89)->format('Y-m-d'),
            '180d' => $today->subDays(179)->format('Y-m-d'),
            '1y' => $today->subYear()->addDay()->format('Y-m-d'),
            default => null,
        };
        $endDateTime = $today->format('Y-m-d').' 23:59:59';

        $filters = [
            'sport' => $normalizedSport ?? 'all',
            'range' => $effectiveRange,
            'from' => $startDate,
            'to' => $startDate !== null ? $today->format('Y-m-d') : null,
        ];

        $cluster = null;
        $matchMethod = 'route_cluster';
        /** @var array<int, float> $waypointOffsets */
        $waypointOffsets = [];
        /** @var Builder<Activity>|null $activitiesQuery */
        $activitiesQuery = null;

        if ($activityId !== null) {
            $activity = Activity::query()
                ->select(['id', 'sport_category'])
                ->with([
                    'routeFingerprint',
                    'routeFingerprint.cluster:'.implode(',', self::ROUTE_CLUSTER_COLUMNS),
                ])
                ->find($activityId);

            if ($activity === null) {
                throw new InvalidArgumentException("Activity {$activityId} not found.");
            }

            if ($normalizedSport !== null && $normalizedSport !== 'all') {
                $matchesSport = $this->sports->applyScope(
                    Activity::query()->whereKey($activity->id),
                    $normalizedSport,
                )->exists();

                if (! $matchesSport) {
                    throw new InvalidArgumentException("Activity {$activityId} does not match sport '{$normalizedSport}'.");
                }
            }

            $fingerprint = $activity->routeFingerprint;

            if ($fingerprint === null) {
                return [
                    'units' => 'metric',
                    'analysis' => 'route_comparison',
                    'filters' => $filters,
                    'has_data' => false,
                    'activity_id' => $activityId,
                    'message' => 'Activity does not have a route fingerprint (indoor or no GPS track).',
                    'attempts' => [],
                ];
            }

            // Respect manual unlinking: never re-match an activity the user deliberately unlinked.
            if ($fingerprint->is_unlinked) {
                return [
                    'units' => 'metric',
                    'analysis' => 'route_comparison',
                    'filters' => $filters,
                    'has_data' => false,
                    'activity_id' => $activityId,
                    'match_method' => 'unlinked',
                    'message' => 'Activity was manually unlinked from route matching.',
                    'attempts' => [],
                ];
            }

            if ($fingerprint->route_cluster_id !== null && $fingerprint->cluster !== null) {
                $clusterQuery = $this->qualifyingClusterActivitiesQuery(
                    $fingerprint->route_cluster_id,
                    $normalizedSport,
                    $startDate,
                    $endDateTime,
                );

                if ((clone $clusterQuery)->count() >= 2) {
                    $cluster = $fingerprint->cluster;
                    $activitiesQuery = $clusterQuery;
                }
            }

            if ($cluster === null) {
                // No qualifying multi-activity route cluster: search individual fingerprints with the
                // route matcher's own thresholds. Results are approximate because the matcher already
                // judged them a different route from this activity's cluster representative.
                $matchMethod = 'approximate_geometry';
                $waypointOffsets = $this->findSimilarRouteActivityIds(
                    $activity,
                    $fingerprint,
                    $normalizedSport,
                    $startDate,
                    $endDateTime,
                );
                $matchedActivityIds = array_keys($waypointOffsets);

                if ($matchedActivityIds !== []) {
                    $activitiesQuery = $this->applyRouteComparisonFilters(
                        Activity::query()->whereIn('activities.id', $matchedActivityIds),
                        $normalizedSport,
                        $startDate,
                        $endDateTime,
                    );
                }
            }
        } else {
            $bestClusterId = $this->findBestQualifyingRouteClusterId($normalizedSport, $startDate, $endDateTime);

            if ($bestClusterId !== null) {
                $cluster = RouteCluster::query()
                    ->select(self::ROUTE_CLUSTER_COLUMNS)
                    ->find($bestClusterId);

                if ($cluster !== null) {
                    $activitiesQuery = $this->qualifyingClusterActivitiesQuery(
                        $cluster->id,
                        $normalizedSport,
                        $startDate,
                        $endDateTime,
                    );
                }
            }
        }

        if ($activitiesQuery === null) {
            return $this->emptyRouteComparisonResponse($filters, $matchMethod);
        }

        /** @var list<stdClass> $rows */
        $rows = $activitiesQuery
            ->orderBy('activities.started_at_local')
            ->orderBy('activities.id')
            ->toBase()
            ->get(self::ROUTE_ATTEMPT_COLUMNS)
            ->all();

        $totalAttempts = count($rows);

        if ($totalAttempts === 0) {
            return $this->emptyRouteComparisonResponse($filters, $matchMethod);
        }

        $distances = array_map(
            static fn (stdClass $row): float => is_numeric($row->distance_meters ?? null) ? (float) $row->distance_meters : 0.0,
            $rows,
        );
        $canonicalDistanceM = $cluster !== null && $cluster->distance_meters > 0.0
            ? $cluster->distance_meters
            : RouteMatchingService::median($distances);

        /** @var array<int, array{effective_speed_mps: ?float, normalized_duration_seconds: float}> $metricsByActivityId */
        $metricsByActivityId = [];
        $fastestRow = null;
        $fastestNormalizedDuration = null;

        foreach ($rows as $row) {
            $rowId = (int) $row->id;
            $distanceMeters = is_numeric($row->distance_meters ?? null) ? (float) $row->distance_meters : 0.0;
            $durationSeconds = is_numeric($row->duration_seconds ?? null) ? (float) $row->duration_seconds : 0.0;
            $movingDuration = is_numeric($row->moving_duration_seconds ?? null) ? (float) $row->moving_duration_seconds : null;
            $avgSpeed = is_numeric($row->avg_speed ?? null) ? (float) $row->avg_speed : null;

            $effectiveDuration = ($movingDuration !== null && $movingDuration > 0.0)
                ? $movingDuration
                : $durationSeconds;
            $effectiveSpeedMps = ($avgSpeed !== null && $avgSpeed > 0.0)
                ? $avgSpeed
                : ($effectiveDuration > 0.0 ? ($distanceMeters / $effectiveDuration) : null);
            $normalizedDuration = ($canonicalDistanceM > 0.0 && $effectiveSpeedMps !== null && $effectiveSpeedMps > 0.0)
                ? round($canonicalDistanceM / $effectiveSpeedMps, 1)
                : round($effectiveDuration, 1);

            $metricsByActivityId[$rowId] = [
                'effective_speed_mps' => $effectiveSpeedMps,
                'normalized_duration_seconds' => $normalizedDuration,
            ];

            if ($fastestNormalizedDuration === null || $normalizedDuration < $fastestNormalizedDuration) {
                $fastestRow = $row;
                $fastestNormalizedDuration = $normalizedDuration;
            }
        }

        $truncated = $totalAttempts > self::MAX_ROUTE_ATTEMPTS;
        $selectedRows = $truncated
            ? array_slice($rows, -self::MAX_ROUTE_ATTEMPTS)
            : $rows;

        $detailIds = array_map(static fn (stdClass $row): int => (int) $row->id, $selectedRows);
        $fastestId = (int) $fastestRow->id;
        $detailIds[] = $fastestId;
        $detailIds = array_values(array_unique($detailIds));

        $derivedMetricsByActivity = ActivityDerivedMetric::query()
            ->whereIn('activity_id', $detailIds)
            ->get(['activity_id', 'efficiency_factor', 'decoupling_metric', 'decoupling_pct'])
            ->keyBy('activity_id');

        $weatherByActivity = ActivityWeather::query()
            ->whereIn('activity_id', $detailIds)
            ->get(['activity_id', 'temperature_c', 'wind_speed_kmh', 'avg_effective_wind_kmh'])
            ->keyBy('activity_id');

        $attempts = [];

        foreach ($selectedRows as $row) {
            $rowId = (int) $row->id;
            $attempts[] = $this->formatRouteAttempt(
                $row,
                $metricsByActivityId[$rowId],
                $derivedMetricsByActivity->get($rowId),
                $weatherByActivity->get($rowId),
                $matchMethod,
                $waypointOffsets,
            );
        }

        $fastest = $this->formatRouteAttempt(
            $fastestRow,
            $metricsByActivityId[$fastestId],
            $derivedMetricsByActivity->get($fastestId),
            $weatherByActivity->get($fastestId),
            $matchMethod,
            $waypointOffsets,
        );

        return [
            'units' => 'metric',
            'analysis' => 'route_comparison',
            'filters' => $filters,
            'has_data' => true,
            'match_method' => $matchMethod,
            'route' => $cluster !== null ? [
                'route_cluster_id' => $cluster->id,
                'name' => $cluster->displayName(),
                'place_label' => $cluster->place_label,
                'sport_category' => $cluster->sport_category,
                'distance_km' => round($cluster->distance_meters / 1000.0, 2),
                'elevation_gain_m' => $cluster->elevation_gain !== null ? round($cluster->elevation_gain, 1) : null,
                'is_loop' => $cluster->is_loop,
            ] : null,
            'attempt_count' => count($attempts),
            'total_attempts' => $totalAttempts,
            'truncated' => $truncated,
            'fastest_attempt' => $fastest,
            'attempts' => $attempts,
        ];
    }

    /**
     * @param  array{sport: string, range: string, from: ?string, to: ?string}  $filters
     * @return array<string, mixed>
     */
    private function emptyRouteComparisonResponse(array $filters, string $matchMethod): array
    {
        return [
            'units' => 'metric',
            'analysis' => 'route_comparison',
            'filters' => $filters,
            'has_data' => false,
            'match_method' => $matchMethod,
            'route' => null,
            'attempt_count' => 0,
            'total_attempts' => 0,
            'truncated' => false,
            'attempts' => [],
        ];
    }

    /**
     * Build a query for non-excluded, non-unlinked activities in one route cluster matching sport and range filters.
     *
     * @return Builder<Activity>
     */
    private function qualifyingClusterActivitiesQuery(
        int $clusterId,
        ?string $normalizedSport,
        ?string $startDate,
        string $endDateTime,
    ): Builder {
        $query = Activity::query()
            ->whereHas('routeFingerprint', static function (Builder $fpQuery) use ($clusterId): void {
                $fpQuery->where('route_cluster_id', $clusterId)
                    ->where('is_unlinked', false);
            });

        return $this->applyRouteComparisonFilters($query, $normalizedSport, $startDate, $endDateTime);
    }

    /**
     * Apply optional sport and date-range filters to a route comparison Activity query.
     *
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    private function applyRouteComparisonFilters(
        Builder $query,
        ?string $normalizedSport,
        ?string $startDate,
        string $endDateTime,
    ): Builder {
        if ($normalizedSport !== null && $normalizedSport !== 'all') {
            $this->sports->applyScope($query, $normalizedSport);
        }

        if ($startDate !== null) {
            $query->where('activities.started_at_local', '>=', $startDate.' 00:00:00')
                ->where('activities.started_at_local', '<=', $endDateTime);
        }

        return $query;
    }

    /**
     * Find the most recently completed route cluster that actually has >= 2 qualifying
     * (non-excluded, non-unlinked, sport- and range-matching) attempts.
     */
    private function findBestQualifyingRouteClusterId(
        ?string $normalizedSport,
        ?string $startDate,
        string $endDateTime,
    ): ?int {
        $query = Activity::query()
            ->join('activity_route_fingerprints', 'activity_route_fingerprints.activity_id', '=', 'activities.id')
            ->whereNotNull('activity_route_fingerprints.route_cluster_id')
            ->where('activity_route_fingerprints.is_unlinked', false);

        $this->applyRouteComparisonFilters($query, $normalizedSport, $startDate, $endDateTime);

        $row = $query
            ->toBase()
            ->select('activity_route_fingerprints.route_cluster_id')
            ->selectRaw('COUNT(*) as qualifying_count')
            ->selectRaw('MAX(activities.started_at_local) as latest_activity_at')
            ->groupBy('activity_route_fingerprints.route_cluster_id')
            ->havingRaw('COUNT(*) >= 2')
            ->orderByDesc('latest_activity_at')
            ->orderByDesc('qualifying_count')
            ->orderByDesc('activity_route_fingerprints.route_cluster_id')
            ->first();

        if ($row === null || ! is_numeric($row->route_cluster_id ?? null)) {
            return null;
        }

        return (int) $row->route_cluster_id;
    }

    /**
     * @param  array{effective_speed_mps: ?float, normalized_duration_seconds: float}  $metrics
     * @param  array<int, float>  $waypointOffsets
     * @return array<string, mixed>
     */
    private function formatRouteAttempt(
        stdClass $row,
        array $metrics,
        ?ActivityDerivedMetric $derivedMetrics,
        ?ActivityWeather $weather,
        string $matchMethod,
        array $waypointOffsets,
    ): array {
        $rowId = (int) $row->id;
        $distanceMeters = is_numeric($row->distance_meters ?? null) ? (float) $row->distance_meters : 0.0;
        $durationSeconds = is_numeric($row->duration_seconds ?? null) ? (float) $row->duration_seconds : 0.0;
        $movingDuration = is_numeric($row->moving_duration_seconds ?? null) ? (float) $row->moving_duration_seconds : null;
        $avgHr = is_numeric($row->avg_hr ?? null) ? (int) $row->avg_hr : null;
        $avgPower = is_numeric($row->avg_power ?? null) ? (float) $row->avg_power : null;

        $startedAtRaw = is_string($row->started_at_local ?? null) ? trim($row->started_at_local) : '';
        $startedAt = $startedAtRaw !== '' ? CarbonImmutable::parse($startedAtRaw) : null;

        $attempt = [
            'activity_id' => $rowId,
            'name' => is_string($row->name ?? null) ? $row->name : 'Activity',
            'date' => $startedAt !== null ? $startedAt->format('Y-m-d') : '',
            'started_at_local' => $startedAt !== null ? $startedAt->format('Y-m-d H:i:s') : '',
            'distance_km' => round($distanceMeters / 1000.0, 2),
            'duration_seconds' => round($durationSeconds, 1),
            'moving_duration_seconds' => $movingDuration !== null ? round($movingDuration, 1) : null,
            'normalized_duration_seconds' => $metrics['normalized_duration_seconds'],
            'avg_speed_kmh' => McpTelemetryHelper::mpsToKmh($metrics['effective_speed_mps']),
            'avg_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($metrics['effective_speed_mps']),
            'avg_hr' => $avgHr,
            'avg_power_w' => $avgPower !== null ? round($avgPower, 1) : null,
            'efficiency_factor' => $derivedMetrics?->efficiency_factor,
            'ef_basis' => McpTelemetryHelper::efBasis($derivedMetrics?->decoupling_metric),
            'decoupling_pct' => $derivedMetrics?->decoupling_pct,
            'temperature_c' => $weather?->temperature_c,
            'wind_speed_kmh' => $weather?->wind_speed_kmh,
            'avg_effective_wind_kmh' => $weather?->avg_effective_wind_kmh,
        ];

        if ($matchMethod === 'approximate_geometry') {
            $attempt['mean_waypoint_offset_m'] = $waypointOffsets[$rowId] ?? null;
        }

        return $attempt;
    }

    /**
     * Fingerprints of the same sport category that match the source geometry under the route matcher's
     * own thresholds, keyed by activity ID with each mean waypoint offset in meters (the source is 0.0).
     *
     * @return array<int, float>
     */
    private function findSimilarRouteActivityIds(
        Activity $activity,
        ActivityRouteFingerprint $source,
        ?string $normalizedSport,
        ?string $startDate,
        string $endDateTime,
    ): array {
        $minDist = $source->distance_meters * (1.0 - RouteMatchingService::CANDIDATE_DISTANCE_TOLERANCE);
        $maxDist = $source->distance_meters * (1.0 + RouteMatchingService::CANDIDATE_DISTANCE_TOLERANCE);
        $padding = RouteMatchingService::CANDIDATE_BBOX_PADDING_DEG;

        $candidatesQuery = ActivityRouteFingerprint::query()
            ->join('activities', 'activities.id', '=', 'activity_route_fingerprints.activity_id')
            ->whereNull('activities.excluded_at')
            ->where('activity_route_fingerprints.is_unlinked', false)
            ->where('activity_route_fingerprints.activity_id', '!=', $activity->id)
            ->where('activities.sport_category', $activity->sport_category)
            ->whereBetween('activity_route_fingerprints.distance_meters', [$minDist, $maxDist])
            ->where('activity_route_fingerprints.bbox_max_lat', '>=', $source->bbox_min_lat - $padding)
            ->where('activity_route_fingerprints.bbox_min_lat', '<=', $source->bbox_max_lat + $padding)
            ->where('activity_route_fingerprints.bbox_max_lng', '>=', $source->bbox_min_lng - $padding)
            ->where('activity_route_fingerprints.bbox_min_lng', '<=', $source->bbox_max_lng + $padding);

        if ($startDate !== null) {
            $candidatesQuery
                ->where('activities.started_at_local', '>=', $startDate.' 00:00:00')
                ->where('activities.started_at_local', '<=', $endDateTime);
        }

        if ($normalizedSport !== null && $normalizedSport !== 'all') {
            $candidatesQuery->whereHas('activity', function ($actQuery) use ($normalizedSport): void {
                $this->sports->applyScope($actQuery, $normalizedSport);
            });
        }

        $candidates = $candidatesQuery->get([
            'activity_route_fingerprints.activity_id',
            'activity_route_fingerprints.start_lat',
            'activity_route_fingerprints.start_lng',
            'activity_route_fingerprints.end_lat',
            'activity_route_fingerprints.end_lng',
            'activity_route_fingerprints.distance_meters',
            'activity_route_fingerprints.waypoints',
        ]);

        $reference = $this->routeGeometry($source);
        $offsets = [$activity->id => 0.0];

        foreach ($candidates as $candidate) {
            $offset = RouteMatchingService::geometryMatchOffset($reference, $this->routeGeometry($candidate));

            if ($offset !== null) {
                $offsets[$candidate->activity_id] = round($offset, 1);
            }
        }

        return $offsets;
    }

    /**
     * @return array{start_lat: float, start_lng: float, end_lat: float, end_lng: float, distance_meters: float, waypoints: list<array{0: float, 1: float}>}
     */
    private function routeGeometry(ActivityRouteFingerprint $fingerprint): array
    {
        return [
            'start_lat' => $fingerprint->start_lat,
            'start_lng' => $fingerprint->start_lng,
            'end_lat' => $fingerprint->end_lat,
            'end_lng' => $fingerprint->end_lng,
            'distance_meters' => $fingerprint->distance_meters,
            'waypoints' => $fingerprint->waypoints,
        ];
    }
}
