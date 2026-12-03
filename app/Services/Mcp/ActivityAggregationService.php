<?php

namespace App\Services\Mcp;

use App\Models\Activity;
use App\Models\HeartRateZone;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;
use stdClass;

/**
 * Pure SQL aggregation service for activities left-joined with activity_derived_metrics
 * (and activity_gear when grouping/filtering by gear).
 *
 * Computes dominant Efficiency Factor output basis independently per group (and overall) so
 * multi-sport groupings never silence power-based or speed-based sports, and uses the same
 * load priority as TrainingLoadService (TSS > 0 -> Garmin Load > 0 -> HR-zone hrTSS -> Banister TRIMP).
 */
class ActivityAggregationService
{
    /** @var list<string> */
    public const array VALID_GROUP_BY = [
        'week',
        'month',
        'year',
        'sport_category',
        'discipline',
        'gear',
        'weekday',
        'hour',
    ];

    /**
     * SQL expression mirroring TrainingLoadService::resolveActivityLoad():
     * TSS (> 0) > Garmin training_load (> 0) > HR-zone hrTSS (ZONE_TSS_PER_HOUR)
     * > Banister TRIMP fallback (avg_hr > 0 and duration_seconds > 0) scaled by 0.6.
     *
     * Expects 4 bound parameters: [$restingHr, $hrSpan, $restingHr, $hrSpan].
     */
    private const string EFFECTIVE_LOAD_SQL = 'CASE '
        .'WHEN activities.tss > 0 THEN ROUND(activities.tss, 1) '
        .'WHEN activities.training_load > 0 THEN ROUND(activities.training_load, 1) '
        .'WHEN (COALESCE(activities.hr_zone_1_seconds, 0) + COALESCE(activities.hr_zone_2_seconds, 0) + COALESCE(activities.hr_zone_3_seconds, 0) + COALESCE(activities.hr_zone_4_seconds, 0) + COALESCE(activities.hr_zone_5_seconds, 0)) > 0 '
        .'THEN ROUND((COALESCE(activities.hr_zone_1_seconds, 0) * 38.0 + COALESCE(activities.hr_zone_2_seconds, 0) * 53.0 + COALESCE(activities.hr_zone_3_seconds, 0) * 71.0 + COALESCE(activities.hr_zone_4_seconds, 0) * 91.0 + COALESCE(activities.hr_zone_5_seconds, 0) * 114.0) / 3600.0, 1) '
        .'WHEN activities.avg_hr > 0 AND activities.duration_seconds > 0 '
        .'THEN ROUND(ROUND((CAST(activities.duration_seconds AS REAL) / 60.0) * MAX(0.05, MIN(1.0, (CAST(activities.avg_hr AS REAL) - ?) / ?)) * 0.64 * EXP(1.92 * MAX(0.05, MIN(1.0, (CAST(activities.avg_hr AS REAL) - ?) / ?))), 1) * 0.6, 1) '
        .'ELSE 0 END';

    /** @var array<int, array{key: string, label: string, order: int}> */
    private const array SQLITE_WEEKDAY_MAP = [
        1 => ['key' => 'mon', 'label' => 'Monday', 'order' => 1],
        2 => ['key' => 'tue', 'label' => 'Tuesday', 'order' => 2],
        3 => ['key' => 'wed', 'label' => 'Wednesday', 'order' => 3],
        4 => ['key' => 'thu', 'label' => 'Thursday', 'order' => 4],
        5 => ['key' => 'fri', 'label' => 'Friday', 'order' => 5],
        6 => ['key' => 'sat', 'label' => 'Saturday', 'order' => 6],
        0 => ['key' => 'sun', 'label' => 'Sunday', 'order' => 7],
    ];

    public function __construct(
        private readonly SportRegistry $sports,
        private readonly HealthSourceRegistry $healthSources,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function aggregate(array $params): array
    {
        $groupBy = is_string($params['group_by'] ?? null) ? strtolower(trim($params['group_by'])) : 'week';

        if (! in_array($groupBy, self::VALID_GROUP_BY, true)) {
            throw new InvalidArgumentException('Invalid group_by value.');
        }

        $rawSport = is_string($params['sport'] ?? null) ? $params['sport'] : null;
        $normalizedSport = McpTelemetryHelper::resolveSportFilter($rawSport, $this->sports);
        $isIndoor = array_key_exists('is_indoor', $params) && $params['is_indoor'] !== null
            ? filter_var($params['is_indoor'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
            : null;

        [$defaultMaxHr, $defaultRestingHr] = $this->resolveDefaultHeartRateBounds();
        $hrSpan = max(30, $defaultMaxHr - $defaultRestingHr);
        $loadBindings = [$defaultRestingHr, $hrSpan, $defaultRestingHr, $hrSpan];

        $groupedBaseQuery = $this->buildFilteredQuery($params, $normalizedSport, $isIndoor, $groupBy === 'gear');
        $totalsBaseQuery = $groupBy === 'gear'
            ? $this->buildFilteredQuery($params, $normalizedSport, $isIndoor, false)
            : (clone $groupedBaseQuery);
        $groupConfig = $this->resolveGroupExpression($groupBy);

        $groupedQuery = $this->applyAggregationSelects(
            (clone $groupedBaseQuery)
                ->toBase()
                ->selectRaw($groupConfig['key_select'])
                ->selectRaw($groupConfig['label_select']),
            $loadBindings,
        )->groupByRaw($groupConfig['group_by_raw']);

        /** @var list<stdClass> $rows */
        $rows = $groupedQuery->get()->all();

        $buckets = [];

        foreach ($rows as $row) {
            [$groupKey, $groupLabel, $sortOrder] = $this->formatGroupIdentity($groupBy, $row);
            [$groupEfBasis, $groupAvgEf, $groupEfExcluded] = $this->resolveRowEf($row);

            $buckets[] = [
                '_sort' => $sortOrder,
                'group_key' => $groupKey,
                'group_label' => $groupLabel,
                'count' => (int) ($row->activity_count ?? 0),
                'total_distance_km' => round(((float) ($row->total_distance_meters ?? 0.0)) / 1000.0, 2),
                'total_duration_hours' => round(((float) ($row->total_duration_seconds ?? 0.0)) / 3600.0, 2),
                'total_elevation_m' => round((float) ($row->total_elevation_gain ?? 0.0), 1),
                'longest_distance_km' => round(((float) ($row->longest_distance_meters ?? 0.0)) / 1000.0, 2),
                'longest_duration_hours' => round(((float) ($row->longest_duration_seconds ?? 0.0)) / 3600.0, 2),
                'avg_hr' => is_numeric($row->avg_hr ?? null) ? round((float) $row->avg_hr, 1) : null,
                'avg_power_w' => is_numeric($row->avg_power ?? null) ? round((float) $row->avg_power, 1) : null,
                'total_load' => round((float) ($row->total_load ?? 0.0), 1),
                'ef_basis' => $groupEfBasis,
                'ef_excluded_sessions' => $groupEfExcluded,
                'avg_efficiency_factor' => $groupAvgEf,
                'avg_decoupling_pct' => is_numeric($row->avg_decoupling_pct ?? null) ? round((float) $row->avg_decoupling_pct, 2) : null,
                'polarized_hr_split' => $this->polarizedSplit(
                    (float) ($row->hr_low_seconds ?? 0.0),
                    (float) ($row->hr_moderate_seconds ?? 0.0),
                    (float) ($row->hr_high_seconds ?? 0.0),
                ),
            ];
        }

        usort($buckets, static fn (array $a, array $b): int => $a['_sort'] <=> $b['_sort']);

        $groups = array_map(static function (array $bucket): array {
            unset($bucket['_sort']);

            return $bucket;
        }, $buckets);

        $totalsRow = $this->applyAggregationSelects(
            (clone $totalsBaseQuery)->toBase(),
            $loadBindings,
        )->first();

        [$dominantEfBasis, $totalsAvgEf, $efExcludedCount] = $totalsRow instanceof stdClass
            ? $this->resolveRowEf($totalsRow)
            : [null, null, 0];

        $totals = [
            'count' => (int) ($totalsRow->activity_count ?? 0),
            'total_distance_km' => round(((float) ($totalsRow->total_distance_meters ?? 0.0)) / 1000.0, 2),
            'total_duration_hours' => round(((float) ($totalsRow->total_duration_seconds ?? 0.0)) / 3600.0, 2),
            'total_elevation_m' => round((float) ($totalsRow->total_elevation_gain ?? 0.0), 1),
            'longest_distance_km' => round(((float) ($totalsRow->longest_distance_meters ?? 0.0)) / 1000.0, 2),
            'longest_duration_hours' => round(((float) ($totalsRow->longest_duration_seconds ?? 0.0)) / 3600.0, 2),
            'avg_hr' => is_numeric($totalsRow->avg_hr ?? null) ? round((float) $totalsRow->avg_hr, 1) : null,
            'avg_power_w' => is_numeric($totalsRow->avg_power ?? null) ? round((float) $totalsRow->avg_power, 1) : null,
            'total_load' => round((float) ($totalsRow->total_load ?? 0.0), 1),
            'ef_basis' => $dominantEfBasis,
            'avg_efficiency_factor' => $totalsAvgEf,
            'avg_decoupling_pct' => is_numeric($totalsRow->avg_decoupling_pct ?? null) ? round((float) $totalsRow->avg_decoupling_pct, 2) : null,
            'polarized_hr_split' => $this->polarizedSplit(
                (float) ($totalsRow->hr_low_seconds ?? 0.0),
                (float) ($totalsRow->hr_moderate_seconds ?? 0.0),
                (float) ($totalsRow->hr_high_seconds ?? 0.0),
            ),
        ];

        return [
            'units' => 'metric',
            'group_by' => $groupBy,
            'ef_basis' => $dominantEfBasis,
            'ef_excluded_sessions' => $efExcludedCount,
            'filters' => [
                'sport' => $normalizedSport,
                'discipline' => $params['discipline'] ?? null,
                'from' => $params['from'] ?? null,
                'to' => $params['to'] ?? null,
                'is_indoor' => $isIndoor,
                'time_of_day' => $params['time_of_day'] ?? null,
                'gear_item_id' => $params['gear_item_id'] ?? null,
            ],
            'totals' => $totals,
            'groups' => $groups,
        ];
    }

    /**
     * @param  list<int>  $loadBindings
     */
    private function applyAggregationSelects(QueryBuilder $query, array $loadBindings): QueryBuilder
    {
        return $query
            ->selectRaw('COUNT(activities.id) as activity_count')
            ->selectRaw('COALESCE(SUM(activities.distance_meters), 0) as total_distance_meters')
            ->selectRaw('COALESCE(SUM(activities.duration_seconds), 0) as total_duration_seconds')
            ->selectRaw('COALESCE(SUM(COALESCE(activities.elevation_gain, 0)), 0) as total_elevation_gain')
            ->selectRaw('COALESCE(MAX(activities.distance_meters), 0) as longest_distance_meters')
            ->selectRaw('COALESCE(MAX(activities.duration_seconds), 0) as longest_duration_seconds')
            ->selectRaw('AVG(activities.avg_hr) as avg_hr')
            ->selectRaw('AVG(activities.avg_power) as avg_power')
            ->selectRaw('COALESCE(SUM('.self::EFFECTIVE_LOAD_SQL.'), 0) as total_load', $loadBindings)
            ->selectRaw("COUNT(CASE WHEN activity_derived_metrics.decoupling_metric = 'power' AND activity_derived_metrics.efficiency_factor > 0 THEN 1 END) as ef_power_count")
            ->selectRaw("AVG(CASE WHEN activity_derived_metrics.decoupling_metric = 'power' AND activity_derived_metrics.efficiency_factor > 0 THEN activity_derived_metrics.efficiency_factor END) as avg_ef_power")
            ->selectRaw("COUNT(CASE WHEN activity_derived_metrics.decoupling_metric IN ('speed', 'gap') AND activity_derived_metrics.efficiency_factor > 0 THEN 1 END) as ef_speed_count")
            ->selectRaw("AVG(CASE WHEN activity_derived_metrics.decoupling_metric IN ('speed', 'gap') AND activity_derived_metrics.efficiency_factor > 0 THEN activity_derived_metrics.efficiency_factor END) as avg_ef_speed")
            ->selectRaw('AVG(activity_derived_metrics.decoupling_pct) as avg_decoupling_pct')
            ->selectRaw('COALESCE(SUM(COALESCE(activities.hr_zone_1_seconds, 0) + COALESCE(activities.hr_zone_2_seconds, 0)), 0) as hr_low_seconds')
            ->selectRaw('COALESCE(SUM(COALESCE(activities.hr_zone_3_seconds, 0)), 0) as hr_moderate_seconds')
            ->selectRaw('COALESCE(SUM(COALESCE(activities.hr_zone_4_seconds, 0) + COALESCE(activities.hr_zone_5_seconds, 0)), 0) as hr_high_seconds');
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolveDefaultHeartRateBounds(): array
    {
        $defaultZone = $this->healthSources
            ->applyScope(HeartRateZone::query(), 'heart_rate_zones')
            ->where('sport', 'DEFAULT')
            ->first(['max_hr', 'resting_hr']);

        $maxHr = ($defaultZone !== null && $defaultZone->max_hr !== null && $defaultZone->max_hr > 0)
            ? $defaultZone->max_hr
            : 190;
        $restingHr = ($defaultZone !== null && $defaultZone->resting_hr !== null && $defaultZone->resting_hr > 0)
            ? $defaultZone->resting_hr
            : 50;

        return [$maxHr, $restingHr];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Builder<Activity>
     */
    private function buildFilteredQuery(
        array $params,
        string $normalizedSport,
        ?bool $isIndoor,
        bool $joinGear,
    ): Builder {
        $query = Activity::query()
            ->leftJoin('activity_derived_metrics', 'activity_derived_metrics.activity_id', '=', 'activities.id');

        if ($joinGear) {
            $query->join('activity_gear', 'activity_gear.activity_id', '=', 'activities.id')
                ->join('gear_items', 'gear_items.id', '=', 'activity_gear.gear_item_id');
        }

        if ($normalizedSport !== 'all') {
            $this->sports->applyScope($query, $normalizedSport);
        }

        if (is_string($params['discipline'] ?? null) && trim($params['discipline']) !== '') {
            $query->whereRaw('COALESCE(activities.discipline_override, activities.sport_discipline) = ?', [
                strtolower(trim($params['discipline'])),
            ]);
        }

        if (is_string($params['from'] ?? null) && trim($params['from']) !== '') {
            $query->where('activities.started_at_local', '>=', trim($params['from']).' 00:00:00');
        }

        if (is_string($params['to'] ?? null) && trim($params['to']) !== '') {
            $query->where('activities.started_at_local', '<=', trim($params['to']).' 23:59:59');
        }

        if ($isIndoor !== null) {
            $query->where('activities.is_indoor', $isIndoor);
        }

        if (is_string($params['time_of_day'] ?? null)) {
            $tod = strtolower(trim($params['time_of_day']));

            // Consistent with compare-periods morning cutoff (< 11:00 local).
            if ($tod === 'morning') {
                $query->whereRaw("CAST(strftime('%H', activities.started_at_local) AS INTEGER) < 11");
            } elseif ($tod === 'afternoon') {
                $query->whereRaw("CAST(strftime('%H', activities.started_at_local) AS INTEGER) BETWEEN 11 AND 16");
            } elseif ($tod === 'evening') {
                $query->whereRaw("CAST(strftime('%H', activities.started_at_local) AS INTEGER) >= 17");
            }
        }

        if (isset($params['gear_item_id']) && is_numeric($params['gear_item_id'])) {
            $gearItemId = (int) $params['gear_item_id'];

            if ($joinGear) {
                $query->where('activity_gear.gear_item_id', $gearItemId);
            } else {
                $query->whereExists(static function (QueryBuilder $sub) use ($gearItemId): void {
                    $sub->selectRaw('1')
                        ->from('activity_gear')
                        ->whereColumn('activity_gear.activity_id', 'activities.id')
                        ->where('activity_gear.gear_item_id', $gearItemId);
                });
            }
        }

        return $query;
    }

    /**
     * Pick dominant EF basis for a single SQL aggregation row without pooling W/bpm and (m/min)/bpm.
     *
     * @return array{0: ?string, 1: ?float, 2: int}
     */
    private function resolveRowEf(stdClass $row): array
    {
        $powerCount = (int) ($row->ef_power_count ?? 0);
        $speedCount = (int) ($row->ef_speed_count ?? 0);

        if ($powerCount === 0 && $speedCount === 0) {
            return [null, null, 0];
        }

        if ($powerCount >= $speedCount) {
            $avg = is_numeric($row->avg_ef_power ?? null) ? round((float) $row->avg_ef_power, 3) : null;

            return ['power', $avg, $speedCount];
        }

        $avg = is_numeric($row->avg_ef_speed ?? null) ? round((float) $row->avg_ef_speed, 3) : null;

        return ['speed', $avg, $powerCount];
    }

    /**
     * @return array{key_select: literal-string, label_select: literal-string, group_by_raw: literal-string}
     */
    private function resolveGroupExpression(string $groupBy): array
    {
        return match ($groupBy) {
            'week' => [
                'key_select' => "date(activities.started_at_local, 'weekday 0', '-6 days') as group_key",
                'label_select' => "date(activities.started_at_local, 'weekday 0', '-6 days') as group_label",
                'group_by_raw' => "date(activities.started_at_local, 'weekday 0', '-6 days')",
            ],
            'month' => [
                'key_select' => "strftime('%Y-%m', activities.started_at_local) as group_key",
                'label_select' => "strftime('%Y-%m', activities.started_at_local) as group_label",
                'group_by_raw' => "strftime('%Y-%m', activities.started_at_local)",
            ],
            'year' => [
                'key_select' => "strftime('%Y', activities.started_at_local) as group_key",
                'label_select' => "strftime('%Y', activities.started_at_local) as group_label",
                'group_by_raw' => "strftime('%Y', activities.started_at_local)",
            ],
            'sport_category' => [
                'key_select' => 'activities.sport_category as group_key',
                'label_select' => 'activities.sport_category as group_label',
                'group_by_raw' => 'activities.sport_category',
            ],
            'discipline' => [
                'key_select' => "COALESCE(activities.discipline_override, activities.sport_discipline, 'unspecified') as group_key",
                'label_select' => "COALESCE(activities.discipline_override, activities.sport_discipline, 'unspecified') as group_label",
                'group_by_raw' => "COALESCE(activities.discipline_override, activities.sport_discipline, 'unspecified')",
            ],
            'gear' => [
                'key_select' => 'CAST(gear_items.id AS TEXT) as group_key',
                'label_select' => 'gear_items.name as group_label',
                'group_by_raw' => 'gear_items.id, gear_items.name',
            ],
            'weekday' => [
                'key_select' => "CAST(strftime('%w', activities.started_at_local) AS INTEGER) as group_key",
                'label_select' => "CAST(strftime('%w', activities.started_at_local) AS INTEGER) as group_label",
                'group_by_raw' => "CAST(strftime('%w', activities.started_at_local) AS INTEGER)",
            ],
            'hour' => [
                'key_select' => "CAST(strftime('%H', activities.started_at_local) AS INTEGER) as group_key",
                'label_select' => "CAST(strftime('%H', activities.started_at_local) AS INTEGER) as group_label",
                'group_by_raw' => "CAST(strftime('%H', activities.started_at_local) AS INTEGER)",
            ],
            default => throw new InvalidArgumentException("Unsupported group_by [{$groupBy}]."),
        };
    }

    /**
     * @return array{0: string, 1: string, 2: int|string}
     */
    private function formatGroupIdentity(string $groupBy, stdClass $row): array
    {
        if ($groupBy === 'weekday') {
            $dayNum = (int) ($row->group_key ?? 0);
            $meta = self::SQLITE_WEEKDAY_MAP[$dayNum] ?? ['key' => (string) $dayNum, 'label' => (string) $dayNum, 'order' => 99];

            return [$meta['key'], $meta['label'], $meta['order']];
        }

        if ($groupBy === 'hour') {
            $hour = (int) ($row->group_key ?? 0);
            $label = sprintf('%02d:00', $hour);

            return [sprintf('%02d', $hour), $label, $hour];
        }

        $key = (string) ($row->group_key ?? '');
        $label = (string) ($row->group_label ?? $key);

        return [$key, $label, $key];
    }

    /**
     * @return array{hr_low_pct: ?float, hr_moderate_pct: ?float, hr_high_pct: ?float}
     */
    private function polarizedSplit(float $low, float $moderate, float $high): array
    {
        $total = $low + $moderate + $high;

        if ($total <= 0.0) {
            return [
                'hr_low_pct' => null,
                'hr_moderate_pct' => null,
                'hr_high_pct' => null,
            ];
        }

        return [
            'hr_low_pct' => round(($low / $total) * 100.0, 1),
            'hr_moderate_pct' => round(($moderate / $total) * 100.0, 1),
            'hr_high_pct' => round(($high / $total) * 100.0, 1),
        ];
    }
}
