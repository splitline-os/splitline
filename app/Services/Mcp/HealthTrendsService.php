<?php

namespace App\Services\Mcp;

use App\Models\DailyMetric;
use App\Models\FitnessAgeRecord;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Models\Vo2MaxRecord;
use App\Models\WeightMeasurement;
use App\Support\AppSettings;
use App\Support\HealthSourceRegistry;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Returns daily or weekly health telemetry trends with summary stats (n, min, max, avg, first, latest, delta).
 *
 * @phpstan-type MetricSummary array{
 *     n: int,
 *     min: ?float,
 *     max: ?float,
 *     avg: ?float,
 *     first: ?float,
 *     latest: ?float,
 *     delta: ?float
 * }
 */
class HealthTrendsService
{
    /** @var list<string> */
    public const array SUPPORTED_METRICS = [
        'sleep',
        'hrv',
        'daily',
        'weight',
        'vo2_max',
        'fitness_age',
    ];

    private const int AUTO_WEEKLY_THRESHOLD_DAYS = 90;

    private const int MAX_DAILY_RANGE_DAYS = 365;

    private const int MAX_WEEKLY_RANGE_DAYS = 1825;

    public function __construct(
        private readonly HealthSourceRegistry $healthSources,
        private readonly AppSettings $settings,
    ) {}

    /**
     * @param  list<string>|null  $metrics
     * @return array<string, mixed>
     */
    public function trends(
        string $from,
        string $to,
        ?array $metrics = null,
        ?string $granularity = null,
    ): array {
        $timezone = $this->settings->displayTimezone();
        $todayDate = CarbonImmutable::now($timezone)->format('Y-m-d');

        $fromDate = McpTelemetryHelper::parseDate($from, $timezone, 'from');
        $toDate = McpTelemetryHelper::parseDate($to, $timezone, 'to');

        if ($fromDate->greaterThan($toDate)) {
            throw new InvalidArgumentException('from must be on or before to.');
        }

        $spanDays = (int) $fromDate->diffInDays($toDate) + 1;

        if ($spanDays > self::MAX_WEEKLY_RANGE_DAYS) {
            throw new InvalidArgumentException('Date range cannot exceed '.self::MAX_WEEKLY_RANGE_DAYS.' days.');
        }

        $requestedGranularity = $granularity !== null ? strtolower(trim($granularity)) : null;

        if ($requestedGranularity !== null && ! in_array($requestedGranularity, ['daily', 'weekly'], true)) {
            throw new InvalidArgumentException('granularity must be daily or weekly.');
        }

        $resolvedGranularity = $requestedGranularity ?? ($spanDays > self::AUTO_WEEKLY_THRESHOLD_DAYS ? 'weekly' : 'daily');

        // Cap very long ranges to weekly even when daily was explicitly requested so responses remain compact.
        if ($resolvedGranularity === 'daily' && $spanDays > self::MAX_DAILY_RANGE_DAYS) {
            $resolvedGranularity = 'weekly';
        }

        $selectedMetrics = $this->resolveMetrics($metrics);
        $fromStr = $fromDate->format('Y-m-d');
        $toStr = $toDate->format('Y-m-d');

        $domains = [];

        foreach ($selectedMetrics as $metric) {
            $domains[$metric] = match ($metric) {
                'sleep' => $this->buildSleepTrends($fromStr, $toStr, $resolvedGranularity, $timezone),
                'hrv' => $this->buildHrvTrends($fromStr, $toStr, $resolvedGranularity, $timezone),
                'daily' => $this->buildDailyTrends($fromStr, $toStr, $todayDate, $resolvedGranularity, $timezone),
                'weight' => $this->buildWeightTrends($fromStr, $toStr, $resolvedGranularity, $timezone),
                'vo2_max' => $this->buildVo2MaxTrends($fromStr, $toStr, $resolvedGranularity, $timezone),
                'fitness_age' => $this->buildFitnessAgeTrends($fromStr, $toStr, $resolvedGranularity, $timezone),
                default => [],
            };
        }

        return [
            'units' => 'metric',
            'from' => $fromStr,
            'to' => $toStr,
            'span_days' => $spanDays,
            'granularity' => $resolvedGranularity,
            'requested_granularity' => $requestedGranularity,
            'metrics' => $selectedMetrics,
            'domains' => $domains,
        ];
    }

    /**
     * @param  list<string>|null  $metrics
     * @return list<string>
     */
    private function resolveMetrics(?array $metrics): array
    {
        if ($metrics === null || $metrics === []) {
            return self::SUPPORTED_METRICS;
        }

        $selected = [];

        foreach ($metrics as $metric) {
            $normalized = strtolower(trim($metric));

            if (in_array($normalized, self::SUPPORTED_METRICS, true) && ! in_array($normalized, $selected, true)) {
                $selected[] = $normalized;
            }
        }

        return $selected !== [] ? $selected : self::SUPPORTED_METRICS;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSleepTrends(string $from, string $to, string $granularity, string $timezone): array
    {
        $rows = $this->healthSources->applyScope(SleepRecord::query(), 'sleep')
            ->whereBetween('calendar_date', [$from, $to])
            ->orderBy('calendar_date')
            ->orderBy('id')
            ->get([
                'calendar_date',
                'sleep_seconds',
                'deep_seconds',
                'light_seconds',
                'rem_seconds',
                'awake_seconds',
                'nap_seconds',
                'sleep_score',
                'sleep_need_minutes',
            ]);

        $dailyPoints = [];

        foreach ($rows as $row) {
            $sleepSec = ($row->sleep_seconds !== null && $row->sleep_seconds > 0) ? $row->sleep_seconds : null;
            $awakeSec = ($row->awake_seconds !== null && $row->awake_seconds >= 0) ? $row->awake_seconds : null;

            $dailyPoints[] = [
                'date' => $row->calendar_date,
                'sleep_hours' => $sleepSec !== null ? round($sleepSec / 3600.0, 2) : null,
                'deep_hours' => ($row->deep_seconds !== null && $row->deep_seconds >= 0) ? round($row->deep_seconds / 3600.0, 2) : null,
                'light_hours' => ($row->light_seconds !== null && $row->light_seconds >= 0) ? round($row->light_seconds / 3600.0, 2) : null,
                'rem_hours' => ($row->rem_seconds !== null && $row->rem_seconds >= 0) ? round($row->rem_seconds / 3600.0, 2) : null,
                'awake_hours' => $awakeSec !== null ? round($awakeSec / 3600.0, 2) : null,
                'nap_hours' => ($row->nap_seconds !== null && $row->nap_seconds >= 0) ? round($row->nap_seconds / 3600.0, 2) : null,
                'sleep_efficiency_pct' => $row->efficiencyPct(),
                'sleep_score' => ($row->sleep_score !== null && $row->sleep_score > 0) ? $row->sleep_score : null,
                'sleep_need_minutes' => ($row->sleep_need_minutes !== null && $row->sleep_need_minutes > 0) ? $row->sleep_need_minutes : null,
            ];
        }

        $numericFields = [
            'sleep_hours' => 2,
            'deep_hours' => 2,
            'light_hours' => 2,
            'rem_hours' => 2,
            'awake_hours' => 2,
            'nap_hours' => 2,
            'sleep_efficiency_pct' => 1,
            'sleep_score' => 1,
            'sleep_need_minutes' => 0,
        ];

        $series = $granularity === 'weekly'
            ? $this->bucketWeekly($dailyPoints, $numericFields, $timezone)
            : $dailyPoints;

        return [
            'provider' => $this->healthSources->resolveProvider('sleep'),
            'record_count' => count($dailyPoints),
            'summary' => $this->summarizeFields($dailyPoints, $numericFields),
            'series' => $series,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildHrvTrends(string $from, string $to, string $granularity, string $timezone): array
    {
        $rows = $this->healthSources->applyScope(HrvRecord::query(), 'hrv')
            ->whereBetween('calendar_date', [$from, $to])
            ->orderBy('calendar_date')
            ->orderBy('id')
            ->get([
                'calendar_date',
                'last_night_avg',
                'weekly_avg',
                'last_night_5min_high',
                'status',
                'baseline_balanced_low',
                'baseline_balanced_upper',
            ]);

        $dailyPoints = [];

        foreach ($rows as $row) {
            $dailyPoints[] = [
                'date' => $row->calendar_date,
                'last_night_avg' => ($row->last_night_avg !== null && $row->last_night_avg > 0) ? $row->last_night_avg : null,
                'weekly_avg' => ($row->weekly_avg !== null && $row->weekly_avg > 0) ? $row->weekly_avg : null,
                'last_night_5min_high' => ($row->last_night_5min_high !== null && $row->last_night_5min_high > 0) ? $row->last_night_5min_high : null,
                'status' => $row->status,
                'baseline_balanced_low' => $row->baseline_balanced_low,
                'baseline_balanced_upper' => $row->baseline_balanced_upper,
            ];
        }

        $numericFields = [
            'last_night_avg' => 1,
            'weekly_avg' => 1,
            'last_night_5min_high' => 1,
            'baseline_balanced_low' => 1,
            'baseline_balanced_upper' => 1,
        ];

        $series = $granularity === 'weekly'
            ? $this->bucketWeekly($dailyPoints, $numericFields, $timezone, ['status'])
            : $dailyPoints;

        return [
            'provider' => $this->healthSources->resolveProvider('hrv'),
            'record_count' => count($dailyPoints),
            'summary' => $this->summarizeFields($dailyPoints, $numericFields),
            'series' => $series,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDailyTrends(
        string $from,
        string $to,
        string $todayDate,
        string $granularity,
        string $timezone,
    ): array {
        $rows = $this->healthSources->applyScope(DailyMetric::query(), 'daily_metrics')
            ->whereBetween('calendar_date', [$from, $to])
            ->orderBy('calendar_date')
            ->orderBy('id')
            ->get([
                'calendar_date',
                'day_duration_seconds',
                'resting_hr',
                'seven_day_avg_rhr',
                'avg_stress',
                'body_battery_high',
                'body_battery_low',
                'body_battery_sleep',
                'steps',
                'bmr_calories',
                'active_calories',
                'total_calories',
                'avg_spo2',
                'lowest_spo2',
                'avg_respiration',
                'hydration_ml',
            ]);

        $dailyPoints = [];
        $travelDayCount = 0;

        foreach ($rows as $row) {
            $isTravel = $row->isTravelDay($todayDate);

            if ($isTravel) {
                $travelDayCount++;
            }

            $calories = $row->normalizedCalories($todayDate);

            $dailyPoints[] = [
                'date' => $row->calendar_date,
                'resting_hr' => ($row->resting_hr !== null && $row->resting_hr > 0) ? $row->resting_hr : null,
                'seven_day_avg_rhr' => ($row->seven_day_avg_rhr !== null && $row->seven_day_avg_rhr > 0) ? $row->seven_day_avg_rhr : null,
                'avg_stress' => ($row->avg_stress !== null && $row->avg_stress >= 0) ? $row->avg_stress : null,
                'body_battery_high' => $row->body_battery_high,
                'body_battery_low' => $row->body_battery_low,
                'body_battery_sleep' => $row->body_battery_sleep,
                'steps' => $row->steps,
                'bmr_calories' => $calories['bmr'],
                'active_calories' => $calories['active'],
                'total_calories' => $calories['total'],
                'calories_normalized' => $calories['isNormalized'],
                'avg_spo2' => ($row->avg_spo2 !== null && $row->avg_spo2 > 0.0) ? round($row->avg_spo2, 1) : null,
                'lowest_spo2' => ($row->lowest_spo2 !== null && $row->lowest_spo2 > 0.0) ? round($row->lowest_spo2, 1) : null,
                'avg_respiration' => ($row->avg_respiration !== null && $row->avg_respiration > 0.0) ? round($row->avg_respiration, 1) : null,
                'hydration_ml' => $row->hydration_ml,
                'is_travel_day' => $isTravel,
            ];
        }

        $numericFields = [
            'resting_hr' => 1,
            'seven_day_avg_rhr' => 1,
            'avg_stress' => 1,
            'body_battery_high' => 1,
            'body_battery_low' => 1,
            'body_battery_sleep' => 1,
            'steps' => 0,
            'bmr_calories' => 0,
            'active_calories' => 0,
            'total_calories' => 0,
            'avg_spo2' => 1,
            'lowest_spo2' => 1,
            'avg_respiration' => 1,
            'hydration_ml' => 0,
        ];

        $series = $granularity === 'weekly'
            ? $this->bucketWeekly($dailyPoints, $numericFields, $timezone, [], ['is_travel_day' => 'travel_days'])
            : $dailyPoints;

        return [
            'provider' => $this->healthSources->resolveProvider('daily_metrics'),
            'record_count' => count($dailyPoints),
            'travel_days' => $travelDayCount,
            'summary' => $this->summarizeFields($dailyPoints, $numericFields),
            'series' => $series,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWeightTrends(string $from, string $to, string $granularity, string $timezone): array
    {
        $rows = $this->healthSources->applyScope(WeightMeasurement::query(), 'weight')
            ->whereBetween('calendar_date', [$from, $to])
            ->orderBy('calendar_date')
            ->orderBy('measured_at')
            ->orderBy('id')
            ->get([
                'calendar_date',
                'weight_grams',
                'bmi',
                'body_fat_pct',
                'muscle_mass_grams',
                'body_water_pct',
                'bone_mass_grams',
            ]);

        $dailyPoints = [];

        foreach ($rows as $row) {
            $dailyPoints[] = [
                'date' => $row->calendar_date,
                'weight_kg' => $row->weight_grams > 0 ? round($row->weight_grams / 1000.0, 2) : null,
                'bmi' => $row->bmi !== null ? round($row->bmi, 2) : null,
                'body_fat_pct' => $row->body_fat_pct !== null ? round($row->body_fat_pct, 2) : null,
                'muscle_mass_kg' => $row->muscle_mass_grams !== null && $row->muscle_mass_grams > 0
                    ? round($row->muscle_mass_grams / 1000.0, 2)
                    : null,
                'body_water_pct' => $row->body_water_pct !== null ? round($row->body_water_pct, 2) : null,
                'bone_mass_kg' => $row->bone_mass_grams !== null && $row->bone_mass_grams > 0
                    ? round($row->bone_mass_grams / 1000.0, 2)
                    : null,
            ];
        }

        $numericFields = [
            'weight_kg' => 2,
            'bmi' => 2,
            'body_fat_pct' => 2,
            'muscle_mass_kg' => 2,
            'body_water_pct' => 2,
            'bone_mass_kg' => 2,
        ];

        $series = $granularity === 'weekly'
            ? $this->bucketWeekly($dailyPoints, $numericFields, $timezone, includeSampleCount: true)
            : $dailyPoints;

        return [
            'provider' => $this->healthSources->resolveProvider('weight'),
            'record_count' => count($dailyPoints),
            'summary' => $this->summarizeFields($dailyPoints, $numericFields),
            'series' => $series,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildVo2MaxTrends(string $from, string $to, string $granularity, string $timezone): array
    {
        $rows = $this->healthSources->applyScope(Vo2MaxRecord::query(), 'vo2_max')
            ->whereBetween('calendar_date', [$from, $to])
            ->orderBy('calendar_date')
            ->orderBy('id')
            ->get([
                'calendar_date',
                'sport',
                'vo2_max_precise',
                'vo2_max',
                'sub_sport',
            ]);

        /** @var array<string, list<array{date: string, vo2_max: float, sub_sport: ?string}>> $bySport */
        $bySport = [];

        foreach ($rows as $row) {
            $value = $row->vo2_max_precise ?? $row->vo2_max;

            if ($value === null) {
                continue;
            }

            $sportKey = strtolower(trim($row->sport));
            $bySport[$sportKey][] = [
                'date' => $row->calendar_date,
                'vo2_max' => round($value, 1),
                'sub_sport' => $row->sub_sport,
            ];
        }

        $sportsPayload = [];

        foreach ($bySport as $sportKey => $points) {
            $numericFields = ['vo2_max' => 1];
            $series = $granularity === 'weekly'
                ? $this->bucketWeekly($points, $numericFields, $timezone)
                : $points;

            $sportsPayload[$sportKey] = [
                'record_count' => count($points),
                'summary' => $this->summarizeFields($points, $numericFields)['vo2_max'],
                'series' => $series,
            ];
        }

        return [
            'provider' => $this->healthSources->resolveProvider('vo2_max'),
            'record_count' => $rows->count(),
            'by_sport' => $sportsPayload,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFitnessAgeTrends(string $from, string $to, string $granularity, string $timezone): array
    {
        $rows = $this->healthSources->applyScope(FitnessAgeRecord::query(), 'fitness_age')
            ->whereBetween('calendar_date', [$from, $to])
            ->orderBy('calendar_date')
            ->orderBy('id')
            ->get([
                'calendar_date',
                'chronological_age',
                'fitness_age',
                'previous_fitness_age',
            ]);

        $dailyPoints = [];

        foreach ($rows as $row) {
            $dailyPoints[] = [
                'date' => $row->calendar_date,
                'fitness_age' => $row->fitness_age !== null ? round($row->fitness_age, 1) : null,
                'chronological_age' => $row->chronological_age !== null ? round($row->chronological_age, 1) : null,
                'previous_fitness_age' => $row->previous_fitness_age !== null ? round($row->previous_fitness_age, 1) : null,
            ];
        }

        $numericFields = [
            'fitness_age' => 1,
            'chronological_age' => 1,
        ];

        $series = $granularity === 'weekly'
            ? $this->bucketWeekly($dailyPoints, $numericFields, $timezone)
            : $dailyPoints;

        return [
            'provider' => $this->healthSources->resolveProvider('fitness_age'),
            'record_count' => count($dailyPoints),
            'summary' => $this->summarizeFields($dailyPoints, $numericFields),
            'series' => $series,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $numericFields
     * @return array<string, MetricSummary>
     */
    private function summarizeFields(array $rows, array $numericFields): array
    {
        $summary = [];

        foreach ($numericFields as $field => $precision) {
            /** @var list<float> $values */
            $values = [];

            foreach ($rows as $row) {
                $val = $row[$field] ?? null;

                if (is_numeric($val)) {
                    $values[] = (float) $val;
                }
            }

            if ($values === []) {
                $summary[$field] = [
                    'n' => 0,
                    'min' => null,
                    'max' => null,
                    'avg' => null,
                    'first' => null,
                    'latest' => null,
                    'delta' => null,
                ];

                continue;
            }

            $count = count($values);
            $first = $values[0];
            $latest = $values[$count - 1];

            $summary[$field] = [
                'n' => $count,
                'min' => round(min($values), $precision),
                'max' => round(max($values), $precision),
                'avg' => round(array_sum($values) / $count, $precision),
                'first' => round($first, $precision),
                'latest' => round($latest, $precision),
                'delta' => round($latest - $first, $precision),
            ];
        }

        return $summary;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $numericFields
     * @param  list<string>  $latestStringFields
     * @param  array<string, string>  $booleanCountFields
     * @return list<array<string, mixed>>
     */
    private function bucketWeekly(
        array $rows,
        array $numericFields,
        string $timezone,
        array $latestStringFields = [],
        array $booleanCountFields = [],
        bool $includeSampleCount = false,
    ): array {
        /** @var array<string, array{week_start: string, dates: array<string, true>, sample_count: int, sums: array<string, float>, counts: array<string, int>, latest: array<string, ?string>, bool_counts: array<string, int>}> $buckets */
        $buckets = [];

        foreach ($rows as $row) {
            $dateStr = (string) ($row['date'] ?? '');

            if ($dateStr === '') {
                continue;
            }

            $weekKey = CarbonImmutable::parse($dateStr, $timezone)
                ->startOfWeek(CarbonInterface::MONDAY)
                ->format('Y-m-d');

            if (! isset($buckets[$weekKey])) {
                $buckets[$weekKey] = [
                    'week_start' => $weekKey,
                    'dates' => [],
                    'sample_count' => 0,
                    'sums' => [],
                    'counts' => [],
                    'latest' => [],
                    'bool_counts' => [],
                ];

                foreach ($booleanCountFields as $outputKey) {
                    $buckets[$weekKey]['bool_counts'][$outputKey] = 0;
                }
            }

            $buckets[$weekKey]['dates'][$dateStr] = true;
            $buckets[$weekKey]['sample_count']++;

            foreach ($numericFields as $field => $precision) {
                $val = $row[$field] ?? null;

                if (is_numeric($val)) {
                    $buckets[$weekKey]['sums'][$field] = ($buckets[$weekKey]['sums'][$field] ?? 0.0) + (float) $val;
                    $buckets[$weekKey]['counts'][$field] = ($buckets[$weekKey]['counts'][$field] ?? 0) + 1;
                }
            }

            foreach ($latestStringFields as $field) {
                $val = $row[$field] ?? null;

                if (is_string($val) && $val !== '') {
                    $buckets[$weekKey]['latest'][$field] = $val;
                }
            }

            foreach ($booleanCountFields as $sourceField => $outputKey) {
                if ((bool) ($row[$sourceField] ?? false)) {
                    $buckets[$weekKey]['bool_counts'][$outputKey]++;
                }
            }
        }

        $result = [];

        foreach ($buckets as $bucket) {
            $point = [
                'week_start' => $bucket['week_start'],
                'sample_days' => count($bucket['dates']),
            ];

            if ($includeSampleCount) {
                $point['sample_count'] = $bucket['sample_count'];
            }

            foreach ($numericFields as $field => $precision) {
                $count = $bucket['counts'][$field] ?? 0;
                $point[$field] = $count > 0
                    ? round($bucket['sums'][$field] / $count, $precision)
                    : null;
            }

            foreach ($latestStringFields as $field) {
                $point[$field] = $bucket['latest'][$field] ?? null;
            }

            foreach ($booleanCountFields as $outputKey) {
                $point[$outputKey] = $bucket['bool_counts'][$outputKey] ?? 0;
            }

            $result[] = $point;
        }

        return $result;
    }
}
