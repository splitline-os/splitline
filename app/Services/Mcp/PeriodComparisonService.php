<?php

namespace App\Services\Mcp;

use App\Models\Activity;
use App\Models\DailyMetric;
use App\Models\HeartRateZone;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Models\WeightMeasurement;
use App\Services\Activities\ActivityDerivedMetricsService;
use App\Services\Fitness\TrainingLoadService;
use App\Support\AppSettings;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use stdClass;

/**
 * Compares recovery, sleep, body composition, training load, workout performance,
 * time-of-day splits, and confounders between two date windows.
 *
 * @phpstan-type MetricComparison array{
 *     period_a: ?float,
 *     period_b: ?float,
 *     delta: ?float,
 *     pct_delta: ?float
 * }
 * @phpstan-type BodyMetricPeriodSummary array{
 *     start: ?float,
 *     end: ?float,
 *     avg: ?float,
 *     delta: ?float
 * }
 * @phpstan-type ActivityRow array{
 *     id: int,
 *     started_at_local: string,
 *     hour: int,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float,
 *     is_indoor: bool,
 *     avg_speed: ?float,
 *     avg_hr: ?int,
 *     avg_power: ?float,
 *     load: float,
 *     efficiency_factor: ?float,
 *     ef_basis: ?string,
 *     decoupling_pct: ?float,
 *     temperature_c: ?float,
 *     hr_zone_1_seconds: float,
 *     hr_zone_2_seconds: float,
 *     hr_zone_3_seconds: float,
 *     hr_zone_4_seconds: float,
 *     hr_zone_5_seconds: float
 * }
 */
class PeriodComparisonService
{
    private const int MAX_PERIOD_DAYS = 365;

    public function __construct(
        private readonly AppSettings $settings,
        private readonly SportRegistry $sports,
        private readonly HealthSourceRegistry $healthSources,
        private readonly TrainingLoadService $trainingLoad,
        private readonly ActivityDerivedMetricsService $derivedMetrics,
    ) {}

    /**
     * Compare telemetry metrics between Period A (baseline) and Period B (comparison).
     *
     * @param  array{from: string, to: string}  $periodA
     * @param  array{from: string, to: string}  $periodB
     * @return array<string, mixed>
     */
    public function compare(
        array $periodA,
        array $periodB,
        ?string $sport = null,
        bool $splitByTimeOfDay = false,
    ): array {
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $todayDate = $today->format('Y-m-d');

        [$aFrom, $aTo, $aDays, $aElapsedDays, $aEffectiveTo] = $this->parsePeriod($periodA, $timezone, $today, 'period_a');
        [$bFrom, $bTo, $bDays, $bElapsedDays, $bEffectiveTo] = $this->parsePeriod($periodB, $timezone, $today, 'period_b');

        $normalizedSport = McpTelemetryHelper::resolveSportFilter($sport, $this->sports);

        [$defaultMaxHr, $defaultRestingHr] = ($aElapsedDays > 0 && $aEffectiveTo !== null) || ($bElapsedDays > 0 && $bEffectiveTo !== null)
            ? $this->resolveDefaultHeartRateBounds()
            : [190, 50];

        $aActivities = $aElapsedDays > 0 && $aEffectiveTo !== null
            ? $this->loadActivities($aFrom, $aEffectiveTo, $normalizedSport, $timezone, $defaultMaxHr, $defaultRestingHr)
            : [];
        $bActivities = $bElapsedDays > 0 && $bEffectiveTo !== null
            ? $this->loadActivities($bFrom, $bEffectiveTo, $normalizedSport, $timezone, $defaultMaxHr, $defaultRestingHr)
            : [];

        // Compute dominant EF output basis across BOTH periods combined so W/bpm and (m/min)/bpm are never mixed.
        [$dominantEfBasis, $efExcludedA, $efExcludedB, $aActivities, $bActivities] = $this->restrictCombinedEfBasis(
            $aActivities,
            $bActivities,
        );

        $aRecovery = $aElapsedDays > 0 && $aEffectiveTo !== null
            ? $this->summarizeRecovery($aFrom, $aEffectiveTo, $todayDate)
            : $this->emptyRecoverySummary();
        $bRecovery = $bElapsedDays > 0 && $bEffectiveTo !== null
            ? $this->summarizeRecovery($bFrom, $bEffectiveTo, $todayDate)
            : $this->emptyRecoverySummary();

        $aBody = $aElapsedDays > 0 && $aEffectiveTo !== null
            ? $this->summarizeBodyComposition($aFrom, $aEffectiveTo)
            : $this->emptyBodySummary();
        $bBody = $bElapsedDays > 0 && $bEffectiveTo !== null
            ? $this->summarizeBodyComposition($bFrom, $bEffectiveTo)
            : $this->emptyBodySummary();

        $aTraining = $this->summarizeTraining($aFrom, $aEffectiveTo, $aElapsedDays, $aActivities, $normalizedSport);
        $bTraining = $this->summarizeTraining($bFrom, $bEffectiveTo, $bElapsedDays, $bActivities, $normalizedSport);

        $response = [
            'units' => 'metric',
            'today' => $todayDate,
            'filters' => [
                'sport' => $normalizedSport,
                'split_by_time_of_day' => $splitByTimeOfDay,
            ],
            'periods' => [
                'period_a' => [
                    'from' => $aFrom,
                    'to' => $aTo,
                    'days' => $aDays,
                    'elapsed_days' => $aElapsedDays,
                    'samples' => [
                        'sleep_nights' => $aRecovery['counts']['sleep_nights'],
                        'hrv_nights' => $aRecovery['counts']['hrv_nights'],
                        'daily_metric_days' => $aRecovery['counts']['daily_metric_days'],
                        'weight_measurements' => $aBody['count'],
                        'activity_count' => count($aActivities),
                    ],
                ],
                'period_b' => [
                    'from' => $bFrom,
                    'to' => $bTo,
                    'days' => $bDays,
                    'elapsed_days' => $bElapsedDays,
                    'samples' => [
                        'sleep_nights' => $bRecovery['counts']['sleep_nights'],
                        'hrv_nights' => $bRecovery['counts']['hrv_nights'],
                        'daily_metric_days' => $bRecovery['counts']['daily_metric_days'],
                        'weight_measurements' => $bBody['count'],
                        'activity_count' => count($bActivities),
                    ],
                ],
            ],
            'recovery_and_sleep' => [
                'resting_hr_bpm' => $this->compareValues($aRecovery['resting_hr'], $bRecovery['resting_hr'], 1),
                'seven_day_avg_rhr_bpm' => $this->compareValues($aRecovery['seven_day_avg_rhr'], $bRecovery['seven_day_avg_rhr'], 1),
                'hrv_ms' => $this->compareValues($aRecovery['hrv_last_night_avg'], $bRecovery['hrv_last_night_avg'], 1),
                'hrv_baseline_distribution_pct' => [
                    'in_baseline' => $this->compareValues($aRecovery['hrv_in_baseline_pct'], $bRecovery['hrv_in_baseline_pct'], 1),
                    'above_baseline' => $this->compareValues($aRecovery['hrv_above_baseline_pct'], $bRecovery['hrv_above_baseline_pct'], 1),
                    'below_baseline' => $this->compareValues($aRecovery['hrv_below_baseline_pct'], $bRecovery['hrv_below_baseline_pct'], 1),
                ],
                'sleep_duration_hours' => $this->compareValues($aRecovery['sleep_hours'], $bRecovery['sleep_hours'], 2),
                'sleep_score' => $this->compareValues($aRecovery['sleep_score'], $bRecovery['sleep_score'], 1),
                'sleep_efficiency_pct' => $this->compareValues($aRecovery['sleep_efficiency_pct'], $bRecovery['sleep_efficiency_pct'], 1),
                'deep_sleep_pct' => $this->compareValues($aRecovery['deep_pct'], $bRecovery['deep_pct'], 1),
                'rem_sleep_pct' => $this->compareValues($aRecovery['rem_pct'], $bRecovery['rem_pct'], 1),
                'avg_stress' => $this->compareValues($aRecovery['avg_stress'], $bRecovery['avg_stress'], 1),
                'body_battery_high' => $this->compareValues($aRecovery['body_battery_high'], $bRecovery['body_battery_high'], 1),
                'body_battery_sleep' => $this->compareValues($aRecovery['body_battery_sleep'], $bRecovery['body_battery_sleep'], 1),
                'avg_spo2_pct' => $this->compareValues($aRecovery['avg_spo2'], $bRecovery['avg_spo2'], 1),
                'avg_respiration_brpm' => $this->compareValues($aRecovery['avg_respiration'], $bRecovery['avg_respiration'], 1),
                'steps_per_day' => $this->compareValues($aRecovery['steps'], $bRecovery['steps'], 0),
                'total_calories_per_day' => $this->compareValues($aRecovery['total_calories'], $bRecovery['total_calories'], 0),
                'active_calories_per_day' => $this->compareValues($aRecovery['active_calories'], $bRecovery['active_calories'], 0),
                'bmr_calories_per_day' => $this->compareValues($aRecovery['bmr_calories'], $bRecovery['bmr_calories'], 0),
            ],
            'body_composition' => [
                'weight_kg' => [
                    'period_a' => $aBody['weight_kg'],
                    'period_b' => $bBody['weight_kg'],
                    'avg_comparison' => $this->compareValues($aBody['weight_kg']['avg'], $bBody['weight_kg']['avg'], 2),
                ],
                'body_fat_pct' => [
                    'period_a' => $aBody['body_fat_pct'],
                    'period_b' => $bBody['body_fat_pct'],
                    'avg_comparison' => $this->compareValues($aBody['body_fat_pct']['avg'], $bBody['body_fat_pct']['avg'], 2),
                ],
                'muscle_mass_kg' => [
                    'period_a' => $aBody['muscle_mass_kg'],
                    'period_b' => $bBody['muscle_mass_kg'],
                    'avg_comparison' => $this->compareValues($aBody['muscle_mass_kg']['avg'], $bBody['muscle_mass_kg']['avg'], 2),
                ],
                'bmi' => [
                    'period_a' => $aBody['bmi'],
                    'period_b' => $bBody['bmi'],
                    'avg_comparison' => $this->compareValues($aBody['bmi']['avg'], $bBody['bmi']['avg'], 2),
                ],
                'body_water_pct' => [
                    'period_a' => $aBody['body_water_pct'],
                    'period_b' => $bBody['body_water_pct'],
                    'avg_comparison' => $this->compareValues($aBody['body_water_pct']['avg'], $bBody['body_water_pct']['avg'], 2),
                ],
            ],
            'training_and_performance' => [
                'ef_basis' => $dominantEfBasis,
                'ef_excluded_sessions' => [
                    'period_a' => $efExcludedA,
                    'period_b' => $efExcludedB,
                ],
                'session_count' => $this->compareValues((float) $aTraining['session_count'], (float) $bTraining['session_count'], 0),
                'weekly_distance_km' => $this->compareValues($aTraining['weekly_distance_km'], $bTraining['weekly_distance_km'], 2),
                'weekly_duration_hours' => $this->compareValues($aTraining['weekly_duration_hours'], $bTraining['weekly_duration_hours'], 2),
                'weekly_elevation_m' => $this->compareValues($aTraining['weekly_elevation_m'], $bTraining['weekly_elevation_m'], 1),
                'weekly_load' => $this->compareValues($aTraining['weekly_load'], $bTraining['weekly_load'], 1),
                'avg_ctl' => $this->compareValues($aTraining['avg_ctl'], $bTraining['avg_ctl'], 1),
                'peak_ctl' => $this->compareValues($aTraining['peak_ctl'], $bTraining['peak_ctl'], 1),
                'avg_atl' => $this->compareValues($aTraining['avg_atl'], $bTraining['avg_atl'], 1),
                'peak_atl' => $this->compareValues($aTraining['peak_atl'], $bTraining['peak_atl'], 1),
                'avg_tsb' => $this->compareValues($aTraining['avg_tsb'], $bTraining['avg_tsb'], 1),
                'peak_tsb' => $this->compareValues($aTraining['peak_tsb'], $bTraining['peak_tsb'], 1),
                'avg_ramp_rate_7d' => $this->compareValues($aTraining['avg_ramp_rate'], $bTraining['avg_ramp_rate'], 1),
                'peak_ramp_rate_7d' => $this->compareValues($aTraining['peak_ramp_rate'], $bTraining['peak_ramp_rate'], 1),
                'avg_efficiency_factor' => $this->compareValues($aTraining['avg_ef'], $bTraining['avg_ef'], 3),
                'avg_decoupling_pct' => $this->compareValues($aTraining['avg_decoupling_pct'], $bTraining['avg_decoupling_pct'], 2),
                'avg_hr_bpm' => $this->compareValues($aTraining['avg_hr'], $bTraining['avg_hr'], 1),
                'polarized_hr_split' => [
                    'period_a' => $aTraining['polarized_hr_split'],
                    'period_b' => $bTraining['polarized_hr_split'],
                ],
            ],
            'confounders' => $this->buildConfounders($aRecovery, $bRecovery, $aTraining, $bTraining),
        ];

        if ($splitByTimeOfDay) {
            $response['time_of_day_split'] = $this->buildTimeOfDaySplit($aActivities, $bActivities, $dominantEfBasis);
        }

        return $response;
    }

    /**
     * @param  array{from: string, to: string}  $period
     * @return array{0: string, 1: string, 2: int, 3: int, 4: ?string}
     */
    private function parsePeriod(array $period, string $timezone, CarbonImmutable $today, string $label): array
    {
        $from = McpTelemetryHelper::parseDate($period['from'], $timezone, "{$label}.from");
        $to = McpTelemetryHelper::parseDate($period['to'], $timezone, "{$label}.to");

        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException("{$label}.from must be on or before {$label}.to.");
        }

        $days = (int) $from->diffInDays($to) + 1;

        if ($days > self::MAX_PERIOD_DAYS) {
            throw new InvalidArgumentException("{$label} cannot exceed ".self::MAX_PERIOD_DAYS.' days.');
        }

        if ($from->greaterThan($today)) {
            return [$from->format('Y-m-d'), $to->format('Y-m-d'), $days, 0, null];
        }

        $effectiveTo = $to->greaterThan($today) ? $today : $to;
        $elapsedDays = (int) $from->diffInDays($effectiveTo) + 1;

        return [$from->format('Y-m-d'), $to->format('Y-m-d'), $days, $elapsedDays, $effectiveTo->format('Y-m-d')];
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
     * @return list<ActivityRow>
     */
    private function loadActivities(
        string $from,
        string $to,
        string $sport,
        string $timezone,
        int $defaultMaxHr,
        int $defaultRestingHr,
    ): array {
        $query = $this->sports->applyScope(Activity::query(), $sport)
            ->leftJoin('activity_derived_metrics', 'activity_derived_metrics.activity_id', '=', 'activities.id')
            ->leftJoin('activity_weathers', 'activity_weathers.activity_id', '=', 'activities.id')
            ->whereBetween('activities.started_at_local', [$from.' 00:00:00', $to.' 23:59:59'])
            ->select([
                'activities.id',
                'activities.started_at_local',
                'activities.distance_meters',
                'activities.duration_seconds',
                'activities.elevation_gain',
                'activities.is_indoor',
                'activities.avg_speed',
                'activities.avg_hr',
                'activities.avg_power',
                'activities.tss',
                'activities.training_load',
                'activities.hr_zone_1_seconds',
                'activities.hr_zone_2_seconds',
                'activities.hr_zone_3_seconds',
                'activities.hr_zone_4_seconds',
                'activities.hr_zone_5_seconds',
                'activity_derived_metrics.efficiency_factor as adm_efficiency_factor',
                'activity_derived_metrics.decoupling_metric as adm_decoupling_metric',
                'activity_derived_metrics.decoupling_pct as adm_decoupling_pct',
                'activity_weathers.temperature_c as aw_temperature_c',
            ])
            ->orderBy('activities.started_at_local')
            ->orderBy('activities.id');

        /** @var list<stdClass> $rows */
        $rows = $query->toBase()->get()->all();
        $result = [];

        foreach ($rows as $row) {
            $startedAtRaw = is_string($row->started_at_local ?? null) ? $row->started_at_local : '';
            $hour = $startedAtRaw !== ''
                ? CarbonImmutable::parse($startedAtRaw, $timezone)->hour
                : 0;

            $durationSeconds = is_numeric($row->duration_seconds ?? null) ? (float) $row->duration_seconds : 0.0;
            $avgHr = is_numeric($row->avg_hr ?? null) && (int) $row->avg_hr > 0 ? (int) $row->avg_hr : null;
            $z1 = is_numeric($row->hr_zone_1_seconds ?? null) ? max(0.0, (float) $row->hr_zone_1_seconds) : 0.0;
            $z2 = is_numeric($row->hr_zone_2_seconds ?? null) ? max(0.0, (float) $row->hr_zone_2_seconds) : 0.0;
            $z3 = is_numeric($row->hr_zone_3_seconds ?? null) ? max(0.0, (float) $row->hr_zone_3_seconds) : 0.0;
            $z4 = is_numeric($row->hr_zone_4_seconds ?? null) ? max(0.0, (float) $row->hr_zone_4_seconds) : 0.0;
            $z5 = is_numeric($row->hr_zone_5_seconds ?? null) ? max(0.0, (float) $row->hr_zone_5_seconds) : 0.0;

            $loadActivity = (new Activity)->setRawAttributes([
                'duration_seconds' => $durationSeconds,
                'avg_hr' => $avgHr,
                'tss' => is_numeric($row->tss ?? null) ? (float) $row->tss : null,
                'training_load' => is_numeric($row->training_load ?? null) ? (float) $row->training_load : null,
                'hr_zone_1_seconds' => $z1,
                'hr_zone_2_seconds' => $z2,
                'hr_zone_3_seconds' => $z3,
                'hr_zone_4_seconds' => $z4,
                'hr_zone_5_seconds' => $z5,
            ]);
            $resolvedLoad = $this->trainingLoad->resolveActivityLoad($loadActivity, $defaultMaxHr, $defaultRestingHr);

            $result[] = [
                'id' => (int) $row->id,
                'started_at_local' => $startedAtRaw,
                'hour' => $hour,
                'distance_meters' => is_numeric($row->distance_meters ?? null) ? (float) $row->distance_meters : 0.0,
                'duration_seconds' => $durationSeconds,
                'elevation_gain' => is_numeric($row->elevation_gain ?? null) ? (float) $row->elevation_gain : 0.0,
                'is_indoor' => (bool) ($row->is_indoor ?? false),
                'avg_speed' => is_numeric($row->avg_speed ?? null) && (float) $row->avg_speed > 0.0 ? (float) $row->avg_speed : null,
                'avg_hr' => $avgHr,
                'avg_power' => is_numeric($row->avg_power ?? null) && (float) $row->avg_power > 0.0 ? (float) $row->avg_power : null,
                'load' => $resolvedLoad['load'] ?? 0.0,
                'efficiency_factor' => is_numeric($row->adm_efficiency_factor ?? null) && (float) $row->adm_efficiency_factor > 0.0
                    ? (float) $row->adm_efficiency_factor
                    : null,
                'ef_basis' => McpTelemetryHelper::efBasis($row->adm_decoupling_metric ?? null),
                'decoupling_pct' => is_numeric($row->adm_decoupling_pct ?? null) ? (float) $row->adm_decoupling_pct : null,
                'temperature_c' => is_numeric($row->aw_temperature_c ?? null) ? (float) $row->aw_temperature_c : null,
                'hr_zone_1_seconds' => $z1,
                'hr_zone_2_seconds' => $z2,
                'hr_zone_3_seconds' => $z3,
                'hr_zone_4_seconds' => $z4,
                'hr_zone_5_seconds' => $z5,
            ];
        }

        return $result;
    }

    /**
     * @param  list<ActivityRow>  $periodA
     * @param  list<ActivityRow>  $periodB
     * @return array{0: ?string, 1: int, 2: int, 3: list<ActivityRow>, 4: list<ActivityRow>}
     */
    private function restrictCombinedEfBasis(array $periodA, array $periodB): array
    {
        $counts = ['power' => 0, 'speed' => 0];

        foreach ([...$periodA, ...$periodB] as $row) {
            if ($row['efficiency_factor'] !== null && $row['ef_basis'] !== null) {
                $counts[$row['ef_basis']]++;
            }
        }

        $dominant = ($counts['power'] === 0 && $counts['speed'] === 0)
            ? null
            : ($counts['power'] >= $counts['speed'] ? 'power' : 'speed');

        $excludedA = 0;
        $excludedB = 0;

        foreach ($periodA as $index => $row) {
            if ($row['efficiency_factor'] !== null && ($dominant === null || $row['ef_basis'] !== $dominant)) {
                $periodA[$index]['efficiency_factor'] = null;
                $excludedA++;
            }
        }

        foreach ($periodB as $index => $row) {
            if ($row['efficiency_factor'] !== null && ($dominant === null || $row['ef_basis'] !== $dominant)) {
                $periodB[$index]['efficiency_factor'] = null;
                $excludedB++;
            }
        }

        return [$dominant, $excludedA, $excludedB, $periodA, $periodB];
    }

    /**
     * @return array{
     *     counts: array{sleep_nights: int, hrv_nights: int, daily_metric_days: int},
     *     resting_hr: ?float,
     *     seven_day_avg_rhr: ?float,
     *     hrv_last_night_avg: ?float,
     *     hrv_in_baseline_pct: ?float,
     *     hrv_above_baseline_pct: ?float,
     *     hrv_below_baseline_pct: ?float,
     *     sleep_hours: ?float,
     *     sleep_score: ?float,
     *     sleep_efficiency_pct: ?float,
     *     deep_pct: ?float,
     *     rem_pct: ?float,
     *     avg_stress: ?float,
     *     body_battery_high: ?float,
     *     body_battery_sleep: ?float,
     *     avg_spo2: ?float,
     *     avg_respiration: ?float,
     *     steps: ?float,
     *     total_calories: ?float,
     *     active_calories: ?float,
     *     bmr_calories: ?float,
     *     travel_days: int
     * }
     */
    private function emptyRecoverySummary(): array
    {
        return [
            'counts' => ['sleep_nights' => 0, 'hrv_nights' => 0, 'daily_metric_days' => 0],
            'resting_hr' => null,
            'seven_day_avg_rhr' => null,
            'hrv_last_night_avg' => null,
            'hrv_in_baseline_pct' => null,
            'hrv_above_baseline_pct' => null,
            'hrv_below_baseline_pct' => null,
            'sleep_hours' => null,
            'sleep_score' => null,
            'sleep_efficiency_pct' => null,
            'deep_pct' => null,
            'rem_pct' => null,
            'avg_stress' => null,
            'body_battery_high' => null,
            'body_battery_sleep' => null,
            'avg_spo2' => null,
            'avg_respiration' => null,
            'steps' => null,
            'total_calories' => null,
            'active_calories' => null,
            'bmr_calories' => null,
            'travel_days' => 0,
        ];
    }

    /**
     * @return array{
     *     counts: array{sleep_nights: int, hrv_nights: int, daily_metric_days: int},
     *     resting_hr: ?float,
     *     seven_day_avg_rhr: ?float,
     *     hrv_last_night_avg: ?float,
     *     hrv_in_baseline_pct: ?float,
     *     hrv_above_baseline_pct: ?float,
     *     hrv_below_baseline_pct: ?float,
     *     sleep_hours: ?float,
     *     sleep_score: ?float,
     *     sleep_efficiency_pct: ?float,
     *     deep_pct: ?float,
     *     rem_pct: ?float,
     *     avg_stress: ?float,
     *     body_battery_high: ?float,
     *     body_battery_sleep: ?float,
     *     avg_spo2: ?float,
     *     avg_respiration: ?float,
     *     steps: ?float,
     *     total_calories: ?float,
     *     active_calories: ?float,
     *     bmr_calories: ?float,
     *     travel_days: int
     * }
     */
    private function summarizeRecovery(string $from, string $to, string $todayDate): array
    {
        $sleepRows = $this->healthSources->applyScope(SleepRecord::query(), 'sleep')
            ->whereBetween('calendar_date', [$from, $to])
            ->get([
                'calendar_date',
                'sleep_seconds',
                'deep_seconds',
                'light_seconds',
                'rem_seconds',
                'awake_seconds',
                'sleep_score',
            ]);

        $sleepHours = [];
        $sleepScores = [];
        $sleepEfficiencies = [];
        $deepPcts = [];
        $remPcts = [];
        $sleepNights = 0;

        foreach ($sleepRows as $sleep) {
            $hasValidDuration = $sleep->sleep_seconds !== null && $sleep->sleep_seconds > 0;
            $hasValidScore = $sleep->sleep_score !== null && $sleep->sleep_score > 0;

            if ($hasValidDuration) {
                $sleepHours[] = $sleep->sleep_seconds / 3600.0;

                $efficiency = $sleep->efficiencyPct();

                if ($efficiency !== null) {
                    $sleepEfficiencies[] = $efficiency;
                }

                if ($sleep->deep_seconds !== null) {
                    $deepPcts[] = ($sleep->deep_seconds / $sleep->sleep_seconds) * 100.0;
                }

                if ($sleep->rem_seconds !== null) {
                    $remPcts[] = ($sleep->rem_seconds / $sleep->sleep_seconds) * 100.0;
                }
            }

            if ($hasValidScore) {
                $sleepScores[] = (float) $sleep->sleep_score;
            }

            if ($hasValidDuration || $hasValidScore) {
                $sleepNights++;
            }
        }

        $hrvRows = $this->healthSources->applyScope(HrvRecord::query(), 'hrv')
            ->whereBetween('calendar_date', [$from, $to])
            ->get([
                'calendar_date',
                'last_night_avg',
                'baseline_balanced_low',
                'baseline_balanced_upper',
            ]);

        $hrvVals = [];
        $baselineEvaluated = 0;
        $inBaseline = 0;
        $aboveBaseline = 0;
        $belowBaseline = 0;

        foreach ($hrvRows as $hrv) {
            if ($hrv->last_night_avg === null || $hrv->last_night_avg <= 0) {
                continue;
            }

            $hrvVals[] = (float) $hrv->last_night_avg;

            if ($hrv->baseline_balanced_low !== null && $hrv->baseline_balanced_upper !== null) {
                $baselineEvaluated++;

                if ($hrv->last_night_avg < $hrv->baseline_balanced_low) {
                    $belowBaseline++;
                } elseif ($hrv->last_night_avg > $hrv->baseline_balanced_upper) {
                    $aboveBaseline++;
                } else {
                    $inBaseline++;
                }
            }
        }

        $dailyRows = $this->healthSources->applyScope(DailyMetric::query(), 'daily_metrics')
            ->whereBetween('calendar_date', [$from, $to])
            ->get([
                'calendar_date',
                'day_duration_seconds',
                'resting_hr',
                'seven_day_avg_rhr',
                'avg_stress',
                'body_battery_high',
                'body_battery_sleep',
                'avg_spo2',
                'avg_respiration',
                'steps',
                'total_calories',
                'active_calories',
                'bmr_calories',
            ]);

        $rhrVals = [];
        $rhr7dVals = [];
        $stressVals = [];
        $bbHighVals = [];
        $bbSleepVals = [];
        $spo2Vals = [];
        $respVals = [];
        $stepsVals = [];
        $totalCalVals = [];
        $activeCalVals = [];
        $bmrCalVals = [];
        $travelDays = 0;

        foreach ($dailyRows as $daily) {
            if ($daily->isTravelDay($todayDate)) {
                $travelDays++;
            }

            if ($daily->resting_hr !== null && $daily->resting_hr > 0) {
                $rhrVals[] = (float) $daily->resting_hr;
            }

            if ($daily->seven_day_avg_rhr !== null && $daily->seven_day_avg_rhr > 0) {
                $rhr7dVals[] = (float) $daily->seven_day_avg_rhr;
            }

            if ($daily->avg_stress !== null && $daily->avg_stress >= 0) {
                $stressVals[] = (float) $daily->avg_stress;
            }

            if ($daily->body_battery_high !== null) {
                $bbHighVals[] = (float) $daily->body_battery_high;
            }

            if ($daily->body_battery_sleep !== null) {
                $bbSleepVals[] = (float) $daily->body_battery_sleep;
            }

            if ($daily->avg_spo2 !== null && $daily->avg_spo2 > 0.0) {
                $spo2Vals[] = $daily->avg_spo2;
            }

            if ($daily->avg_respiration !== null && $daily->avg_respiration > 0.0) {
                $respVals[] = $daily->avg_respiration;
            }

            if ($daily->steps !== null) {
                $stepsVals[] = (float) $daily->steps;
            }

            $calories = $daily->normalizedCalories($todayDate);

            if ($calories['total'] !== null) {
                $totalCalVals[] = (float) $calories['total'];
            }

            if ($calories['active'] !== null) {
                $activeCalVals[] = (float) $calories['active'];
            }

            if ($calories['bmr'] !== null) {
                $bmrCalVals[] = (float) $calories['bmr'];
            }
        }

        return [
            'counts' => [
                'sleep_nights' => $sleepNights,
                'hrv_nights' => count($hrvVals),
                'daily_metric_days' => $dailyRows->count(),
            ],
            'resting_hr' => $this->average($rhrVals, 1),
            'seven_day_avg_rhr' => $this->average($rhr7dVals, 1),
            'hrv_last_night_avg' => $this->average($hrvVals, 1),
            'hrv_in_baseline_pct' => $baselineEvaluated > 0 ? round(($inBaseline / $baselineEvaluated) * 100.0, 1) : null,
            'hrv_above_baseline_pct' => $baselineEvaluated > 0 ? round(($aboveBaseline / $baselineEvaluated) * 100.0, 1) : null,
            'hrv_below_baseline_pct' => $baselineEvaluated > 0 ? round(($belowBaseline / $baselineEvaluated) * 100.0, 1) : null,
            'sleep_hours' => $this->average($sleepHours, 2),
            'sleep_score' => $this->average($sleepScores, 1),
            'sleep_efficiency_pct' => $this->average($sleepEfficiencies, 1),
            'deep_pct' => $this->average($deepPcts, 1),
            'rem_pct' => $this->average($remPcts, 1),
            'avg_stress' => $this->average($stressVals, 1),
            'body_battery_high' => $this->average($bbHighVals, 1),
            'body_battery_sleep' => $this->average($bbSleepVals, 1),
            'avg_spo2' => $this->average($spo2Vals, 1),
            'avg_respiration' => $this->average($respVals, 1),
            'steps' => $this->average($stepsVals, 0),
            'total_calories' => $this->average($totalCalVals, 0),
            'active_calories' => $this->average($activeCalVals, 0),
            'bmr_calories' => $this->average($bmrCalVals, 0),
            'travel_days' => $travelDays,
        ];
    }

    /**
     * @return array{
     *     count: int,
     *     weight_kg: BodyMetricPeriodSummary,
     *     body_fat_pct: BodyMetricPeriodSummary,
     *     muscle_mass_kg: BodyMetricPeriodSummary,
     *     bmi: BodyMetricPeriodSummary,
     *     body_water_pct: BodyMetricPeriodSummary
     * }
     */
    private function emptyBodySummary(): array
    {
        $empty = ['start' => null, 'end' => null, 'avg' => null, 'delta' => null];

        return [
            'count' => 0,
            'weight_kg' => $empty,
            'body_fat_pct' => $empty,
            'muscle_mass_kg' => $empty,
            'bmi' => $empty,
            'body_water_pct' => $empty,
        ];
    }

    /**
     * @return array{
     *     count: int,
     *     weight_kg: BodyMetricPeriodSummary,
     *     body_fat_pct: BodyMetricPeriodSummary,
     *     muscle_mass_kg: BodyMetricPeriodSummary,
     *     bmi: BodyMetricPeriodSummary,
     *     body_water_pct: BodyMetricPeriodSummary
     * }
     */
    private function summarizeBodyComposition(string $from, string $to): array
    {
        $rows = $this->healthSources->applyScope(WeightMeasurement::query(), 'weight')
            ->whereBetween('calendar_date', [$from, $to])
            ->orderBy('calendar_date')
            ->orderBy('measured_at')
            ->orderBy('id')
            ->get([
                'calendar_date',
                'weight_grams',
                'body_fat_pct',
                'muscle_mass_grams',
                'bmi',
                'body_water_pct',
            ]);

        $weights = [];
        $bodyFats = [];
        $muscles = [];
        $bmis = [];
        $waters = [];

        foreach ($rows as $row) {
            if ($row->weight_grams > 0) {
                $weights[] = $row->weight_grams / 1000.0;
            }

            if ($row->body_fat_pct !== null) {
                $bodyFats[] = $row->body_fat_pct;
            }

            if ($row->muscle_mass_grams !== null && $row->muscle_mass_grams > 0) {
                $muscles[] = $row->muscle_mass_grams / 1000.0;
            }

            if ($row->bmi !== null) {
                $bmis[] = $row->bmi;
            }

            if ($row->body_water_pct !== null) {
                $waters[] = $row->body_water_pct;
            }
        }

        return [
            'count' => $rows->count(),
            'weight_kg' => $this->summarizeSeriesEndpoints($weights, 2),
            'body_fat_pct' => $this->summarizeSeriesEndpoints($bodyFats, 2),
            'muscle_mass_kg' => $this->summarizeSeriesEndpoints($muscles, 2),
            'bmi' => $this->summarizeSeriesEndpoints($bmis, 2),
            'body_water_pct' => $this->summarizeSeriesEndpoints($waters, 2),
        ];
    }

    /**
     * @param  list<ActivityRow>  $activities
     * @return array{
     *     session_count: int,
     *     weekly_distance_km: ?float,
     *     weekly_duration_hours: ?float,
     *     weekly_elevation_m: ?float,
     *     weekly_load: ?float,
     *     avg_ctl: ?float,
     *     peak_ctl: ?float,
     *     avg_atl: ?float,
     *     peak_atl: ?float,
     *     avg_tsb: ?float,
     *     peak_tsb: ?float,
     *     avg_ramp_rate: ?float,
     *     peak_ramp_rate: ?float,
     *     avg_ef: ?float,
     *     avg_decoupling_pct: ?float,
     *     avg_hr: ?float,
     *     avg_temp_c: ?float,
     *     indoor_ratio_pct: ?float,
     *     polarized_hr_split: array{hr_low_pct: ?float, hr_moderate_pct: ?float, hr_high_pct: ?float}
     * }
     */
    private function summarizeTraining(
        string $from,
        ?string $effectiveTo,
        int $elapsedDays,
        array $activities,
        string $sport,
    ): array {
        if ($elapsedDays <= 0 || $effectiveTo === null) {
            return [
                'session_count' => 0,
                'weekly_distance_km' => null,
                'weekly_duration_hours' => null,
                'weekly_elevation_m' => null,
                'weekly_load' => null,
                'avg_ctl' => null,
                'peak_ctl' => null,
                'avg_atl' => null,
                'peak_atl' => null,
                'avg_tsb' => null,
                'peak_tsb' => null,
                'avg_ramp_rate' => null,
                'peak_ramp_rate' => null,
                'avg_ef' => null,
                'avg_decoupling_pct' => null,
                'avg_hr' => null,
                'avg_temp_c' => null,
                'indoor_ratio_pct' => null,
                'polarized_hr_split' => [
                    'hr_low_pct' => null,
                    'hr_moderate_pct' => null,
                    'hr_high_pct' => null,
                ],
            ];
        }

        $weeks = max(1.0 / 7.0, $elapsedDays / 7.0);
        $totalDistanceMeters = 0.0;
        $totalDurationSeconds = 0.0;
        $totalElevation = 0.0;
        $totalLoad = 0.0;
        $indoorCount = 0;

        $efVals = [];
        $decVals = [];
        $hrVals = [];
        $tempVals = [];

        $z1 = 0.0;
        $z2 = 0.0;
        $z3 = 0.0;
        $z4 = 0.0;
        $z5 = 0.0;

        foreach ($activities as $activity) {
            $totalDistanceMeters += $activity['distance_meters'];
            $totalDurationSeconds += $activity['duration_seconds'];
            $totalElevation += $activity['elevation_gain'];
            $totalLoad += $activity['load'];

            if ($activity['is_indoor']) {
                $indoorCount++;
            }

            if ($activity['efficiency_factor'] !== null) {
                $efVals[] = $activity['efficiency_factor'];
            }

            if ($activity['decoupling_pct'] !== null) {
                $decVals[] = $activity['decoupling_pct'];
            }

            if ($activity['avg_hr'] !== null) {
                $hrVals[] = (float) $activity['avg_hr'];
            }

            if ($activity['temperature_c'] !== null) {
                $tempVals[] = $activity['temperature_c'];
            }

            $z1 += $activity['hr_zone_1_seconds'];
            $z2 += $activity['hr_zone_2_seconds'];
            $z3 += $activity['hr_zone_3_seconds'];
            $z4 += $activity['hr_zone_4_seconds'];
            $z5 += $activity['hr_zone_5_seconds'];
        }

        $zoneActivity = (new Activity)->setRawAttributes([
            'hr_zone_1_seconds' => $z1,
            'hr_zone_2_seconds' => $z2,
            'hr_zone_3_seconds' => $z3,
            'hr_zone_4_seconds' => $z4,
            'hr_zone_5_seconds' => $z5,
        ]);

        $pmc = $this->trainingLoad->build(
            sport: $sport,
            range: 'custom',
            from: $from,
            to: $effectiveTo,
        );

        $ctls = [];
        $atls = [];
        $tsbs = [];
        $ramps = [];
        $pmcLoadTotal = 0.0;

        foreach ($pmc['daily'] as $day) {
            $ctls[] = $day['ctl'];
            $atls[] = $day['atl'];
            $tsbs[] = $day['tsb'];
            $ramps[] = $day['ramp_rate'];
            $pmcLoadTotal += $day['load'];
        }

        $effectiveLoadTotal = $pmcLoadTotal > 0.0 ? $pmcLoadTotal : $totalLoad;
        $sessionCount = count($activities);

        return [
            'session_count' => $sessionCount,
            'weekly_distance_km' => round(($totalDistanceMeters / 1000.0) / $weeks, 2),
            'weekly_duration_hours' => round(($totalDurationSeconds / 3600.0) / $weeks, 2),
            'weekly_elevation_m' => round($totalElevation / $weeks, 1),
            'weekly_load' => round($effectiveLoadTotal / $weeks, 1),
            'avg_ctl' => $this->average($ctls, 1),
            'peak_ctl' => $ctls !== [] ? round(max($ctls), 1) : null,
            'avg_atl' => $this->average($atls, 1),
            'peak_atl' => $atls !== [] ? round(max($atls), 1) : null,
            'avg_tsb' => $this->average($tsbs, 1),
            'peak_tsb' => $tsbs !== [] ? round(max($tsbs), 1) : null,
            'avg_ramp_rate' => $this->average($ramps, 1),
            'peak_ramp_rate' => $ramps !== [] ? round(max($ramps), 1) : null,
            'avg_ef' => $this->average($efVals, 3),
            'avg_decoupling_pct' => $this->average($decVals, 2),
            'avg_hr' => $this->average($hrVals, 1),
            'avg_temp_c' => $this->average($tempVals, 1),
            'indoor_ratio_pct' => $sessionCount > 0 ? round(($indoorCount / $sessionCount) * 100.0, 1) : null,
            'polarized_hr_split' => $this->derivedMetrics->polarizedHrSplit($zoneActivity),
        ];
    }

    /**
     * @param  list<ActivityRow>  $aActivities
     * @param  list<ActivityRow>  $bActivities
     * @return array<string, mixed>
     */
    private function buildTimeOfDaySplit(array $aActivities, array $bActivities, ?string $efBasis): array
    {
        $aMorning = array_values(array_filter($aActivities, static fn (array $r): bool => $r['hour'] < 11));
        $aLater = array_values(array_filter($aActivities, static fn (array $r): bool => $r['hour'] >= 11));
        $bMorning = array_values(array_filter($bActivities, static fn (array $r): bool => $r['hour'] < 11));
        $bLater = array_values(array_filter($bActivities, static fn (array $r): bool => $r['hour'] >= 11));

        $morningA = $this->summarizeBucket($aMorning);
        $morningB = $this->summarizeBucket($bMorning);
        $laterA = $this->summarizeBucket($aLater);
        $laterB = $this->summarizeBucket($bLater);

        return [
            'cutoff_local_hour' => 11,
            'ef_basis' => $efBasis,
            'morning' => [
                'label' => 'Morning (< 11:00 local)',
                'count' => $this->compareValues((float) $morningA['count'], (float) $morningB['count'], 0),
                'avg_ef' => $this->compareValues($morningA['avg_ef'], $morningB['avg_ef'], 3),
                'avg_decoupling_pct' => $this->compareValues($morningA['avg_decoupling_pct'], $morningB['avg_decoupling_pct'], 2),
                'avg_speed_kmh' => $this->compareValues($morningA['avg_speed_kmh'], $morningB['avg_speed_kmh'], 2),
                'avg_power_w' => $this->compareValues($morningA['avg_power_w'], $morningB['avg_power_w'], 1),
                'avg_hr_bpm' => $this->compareValues($morningA['avg_hr'], $morningB['avg_hr'], 1),
            ],
            'later' => [
                'label' => 'Later (>= 11:00 local)',
                'count' => $this->compareValues((float) $laterA['count'], (float) $laterB['count'], 0),
                'avg_ef' => $this->compareValues($laterA['avg_ef'], $laterB['avg_ef'], 3),
                'avg_decoupling_pct' => $this->compareValues($laterA['avg_decoupling_pct'], $laterB['avg_decoupling_pct'], 2),
                'avg_speed_kmh' => $this->compareValues($laterA['avg_speed_kmh'], $laterB['avg_speed_kmh'], 2),
                'avg_power_w' => $this->compareValues($laterA['avg_power_w'], $laterB['avg_power_w'], 1),
                'avg_hr_bpm' => $this->compareValues($laterA['avg_hr'], $laterB['avg_hr'], 1),
            ],
        ];
    }

    /**
     * @param  list<ActivityRow>  $rows
     * @return array{
     *     count: int,
     *     avg_ef: ?float,
     *     avg_decoupling_pct: ?float,
     *     avg_speed_kmh: ?float,
     *     avg_power_w: ?float,
     *     avg_hr: ?float
     * }
     */
    private function summarizeBucket(array $rows): array
    {
        $efs = [];
        $decs = [];
        $speeds = [];
        $powers = [];
        $hrs = [];

        foreach ($rows as $row) {
            if ($row['efficiency_factor'] !== null) {
                $efs[] = $row['efficiency_factor'];
            }

            if ($row['decoupling_pct'] !== null) {
                $decs[] = $row['decoupling_pct'];
            }

            if ($row['avg_speed'] !== null) {
                $speeds[] = $row['avg_speed'] * 3.6;
            }

            if ($row['avg_power'] !== null) {
                $powers[] = $row['avg_power'];
            }

            if ($row['avg_hr'] !== null) {
                $hrs[] = (float) $row['avg_hr'];
            }
        }

        return [
            'count' => count($rows),
            'avg_ef' => $this->average($efs, 3),
            'avg_decoupling_pct' => $this->average($decs, 2),
            'avg_speed_kmh' => $this->average($speeds, 2),
            'avg_power_w' => $this->average($powers, 1),
            'avg_hr' => $this->average($hrs, 1),
        ];
    }

    /**
     * @param  array<string, mixed>  $aRecovery
     * @param  array<string, mixed>  $bRecovery
     * @param  array<string, mixed>  $aTraining
     * @param  array<string, mixed>  $bTraining
     * @return array<string, mixed>
     */
    private function buildConfounders(
        array $aRecovery,
        array $bRecovery,
        array $aTraining,
        array $bTraining,
    ): array {
        $travelA = (int) $aRecovery['travel_days'];
        $travelB = (int) $bRecovery['travel_days'];

        /** @var ?float $distA */
        $distA = $aTraining['weekly_distance_km'];
        /** @var ?float $distB */
        $distB = $bTraining['weekly_distance_km'];
        /** @var ?float $durA */
        $durA = $aTraining['weekly_duration_hours'];
        /** @var ?float $durB */
        $durB = $bTraining['weekly_duration_hours'];
        /** @var ?float $loadA */
        $loadA = $aTraining['weekly_load'];
        /** @var ?float $loadB */
        $loadB = $bTraining['weekly_load'];

        $weeklyDistanceCmp = $this->compareValues($distA, $distB, 2);
        $weeklyDurationCmp = $this->compareValues($durA, $durB, 2);
        $weeklyLoadCmp = $this->compareValues($loadA, $loadB, 1);

        /** @var ?float $tempA */
        $tempA = $aTraining['avg_temp_c'];
        /** @var ?float $tempB */
        $tempB = $bTraining['avg_temp_c'];
        $tempCmp = $this->compareValues($tempA, $tempB, 1);

        /** @var ?float $indoorA */
        $indoorA = $aTraining['indoor_ratio_pct'];
        /** @var ?float $indoorB */
        $indoorB = $bTraining['indoor_ratio_pct'];
        $indoorCmp = $this->compareValues($indoorA, $indoorB, 1);

        $flags = [];

        if ($travelA > 0 || $travelB > 0) {
            $flags[] = "Timezone travel days detected (Period A: {$travelA}, Period B: {$travelB}); daily calories were 24h-normalized where applicable.";
        }

        if ($weeklyLoadCmp['pct_delta'] !== null && abs($weeklyLoadCmp['pct_delta']) >= 20.0) {
            $flags[] = sprintf('Weekly training load shifted by %+.1f%% between periods.', $weeklyLoadCmp['pct_delta']);
        }

        if ($tempCmp['delta'] !== null && abs($tempCmp['delta']) >= 5.0) {
            $flags[] = sprintf('Average workout ambient temperature shifted by %+.1f°C.', $tempCmp['delta']);
        }

        if ($indoorCmp['delta'] !== null && abs($indoorCmp['delta']) >= 20.0) {
            $flags[] = sprintf('Indoor workout share shifted by %+.1f percentage points.', $indoorCmp['delta']);
        }

        return [
            'travel_days' => [
                'period_a' => $travelA,
                'period_b' => $travelB,
                'delta' => $travelB - $travelA,
            ],
            'training_volume_shift_pct' => [
                'weekly_distance_pct' => $weeklyDistanceCmp['pct_delta'],
                'weekly_duration_pct' => $weeklyDurationCmp['pct_delta'],
                'weekly_load_pct' => $weeklyLoadCmp['pct_delta'],
            ],
            'ambient_temperature_c' => $tempCmp,
            'indoor_ratio_pct' => $indoorCmp,
            'flags' => $flags,
        ];
    }

    /**
     * @param  list<float>  $values
     * @return BodyMetricPeriodSummary
     */
    private function summarizeSeriesEndpoints(array $values, int $precision): array
    {
        if ($values === []) {
            return [
                'start' => null,
                'end' => null,
                'avg' => null,
                'delta' => null,
            ];
        }

        $start = $values[0];
        $end = $values[count($values) - 1];

        return [
            'start' => round($start, $precision),
            'end' => round($end, $precision),
            'avg' => round(array_sum($values) / count($values), $precision),
            'delta' => round($end - $start, $precision),
        ];
    }

    /**
     * @return MetricComparison
     */
    private function compareValues(?float $a, ?float $b, int $precision): array
    {
        $roundedA = $a !== null ? round($a, $precision) : null;
        $roundedB = $b !== null ? round($b, $precision) : null;

        if ($a === null || $b === null) {
            return [
                'period_a' => $roundedA,
                'period_b' => $roundedB,
                'delta' => null,
                'pct_delta' => null,
            ];
        }

        $delta = round($b - $a, $precision);
        $pctDelta = abs($a) > 0.000001 ? round((($b - $a) / abs($a)) * 100.0, 1) : null;

        return [
            'period_a' => $roundedA,
            'period_b' => $roundedB,
            'delta' => $delta,
            'pct_delta' => $pctDelta,
        ];
    }

    /**
     * @param  list<float>  $values
     */
    private function average(array $values, int $precision): ?float
    {
        if ($values === []) {
            return null;
        }

        return round(array_sum($values) / count($values), $precision);
    }
}
