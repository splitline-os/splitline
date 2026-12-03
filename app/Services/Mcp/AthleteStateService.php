<?php

namespace App\Services\Mcp;

use App\Models\Activity;
use App\Models\DailyMetric;
use App\Models\FitnessAgeRecord;
use App\Models\HeartRateZone;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Models\Vo2MaxRecord;
use App\Models\WeightGoal;
use App\Models\WeightMeasurement;
use App\Services\Activities\ActivityDerivedMetricsService;
use App\Services\Fitness\TrainingLoadService;
use App\Services\Gear\GearService;
use App\Services\Goals\GoalProgressService;
use App\Services\Health\TrainingReadinessService;
use App\Support\AppSettings;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Provides athlete state snapshots (readiness, PMC, rolling load/HR split, health baselines,
 * goals, gear alerts, recent activities) and athlete physiological profile (HR zones/LTHR,
 * VO2 max, body composition + weight goal, fitness age, sweat rate).
 */
class AthleteStateService
{
    public function __construct(
        private readonly AppSettings $settings,
        private readonly SportRegistry $sports,
        private readonly HealthSourceRegistry $healthSources,
        private readonly TrainingReadinessService $readiness,
        private readonly TrainingLoadService $trainingLoad,
        private readonly GoalProgressService $goals,
        private readonly GearService $gear,
        private readonly ActivityDerivedMetricsService $derivedMetrics,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(?string $date = null): array
    {
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $todayStr = $today->format('Y-m-d');

        if ($date !== null && trim($date) !== '') {
            $selectedDate = McpTelemetryHelper::parseDate($date, $timezone, 'date')->startOfDay();

            if ($selectedDate->greaterThan($today)) {
                throw new InvalidArgumentException('date cannot be in the future.');
            }
        } else {
            $selectedDate = $today;
        }

        $selectedDateStr = $selectedDate->format('Y-m-d');

        $dailyMetric = $this->healthSources->applyScope(DailyMetric::query(), 'daily_metrics')
            ->where('calendar_date', $selectedDateStr)
            ->orderByDesc('id')
            ->first();

        $sleepRecord = $this->healthSources->applyScope(SleepRecord::query(), 'sleep')
            ->where('calendar_date', $selectedDateStr)
            ->orderByDesc('id')
            ->first();

        $hrvRecord = $this->healthSources->applyScope(HrvRecord::query(), 'hrv')
            ->where('calendar_date', $selectedDateStr)
            ->orderByDesc('id')
            ->first();

        $readinessPayload = $this->readiness->forDate(
            selectedDate: $selectedDate,
            today: $today,
            dailyMetric: $dailyMetric,
            sleepRecord: $sleepRecord,
            hrvRecord: $hrvRecord,
            timezone: $timezone,
        );

        $pmc = $this->trainingLoad->build(
            sport: 'all',
            range: '90d',
            end: $selectedDateStr,
        );

        [$defaultMaxHr, $defaultRestingHr] = $this->resolveDefaultHeartRateBounds();

        $rolling7d = $this->rollingActivitySummary($selectedDate->subDays(6), $selectedDate, $defaultMaxHr, $defaultRestingHr);
        $rolling28d = $this->rollingActivitySummary($selectedDate->subDays(27), $selectedDate, $defaultMaxHr, $defaultRestingHr);

        $healthBaselines = [
            'last_7d' => $this->healthBaselineWindow($selectedDate->subDays(6)->format('Y-m-d'), $selectedDateStr),
            'last_28d' => $this->healthBaselineWindow($selectedDate->subDays(27)->format('Y-m-d'), $selectedDateStr),
        ];

        $activeGoals = $this->goals->activeGoals(null, null, $selectedDate);
        $streaks = $this->goals->streaks($selectedDate);
        $gearList = $this->gear->list();

        $gearAlerts = [];

        foreach ($gearList['active'] as $item) {
            if ($item['alert_status'] !== 'ok') {
                $gearAlerts[] = [
                    'id' => $item['id'],
                    'name' => $item['name'],
                    'type' => $item['type'],
                    'alert_status' => $item['alert_status'],
                    'total_distance_km' => round($item['total_distance_meters'] / 1000.0, 1),
                    'max_distance_km' => $item['max_distance_meters'] !== null ? round($item['max_distance_meters'] / 1000.0, 1) : null,
                    'usage_pct' => $item['usage_pct'],
                ];
            }
        }

        $recentActivities = Activity::query()
            ->where('started_at_local', '<=', $selectedDateStr.' 23:59:59')
            ->orderByDesc('started_at_local')
            ->orderByDesc('id')
            ->limit(7)
            ->get([
                'id',
                'name',
                'sport_category',
                'sport_discipline',
                'discipline_override',
                'is_indoor',
                'started_at_local',
                'distance_meters',
                'duration_seconds',
                'elevation_gain',
                'avg_speed',
                'avg_hr',
                'avg_power',
                'training_load',
                'tss',
                'hr_zone_1_seconds',
                'hr_zone_2_seconds',
                'hr_zone_3_seconds',
                'hr_zone_4_seconds',
                'hr_zone_5_seconds',
                'aerobic_te',
            ])
            ->map(function (Activity $activity) use ($defaultMaxHr, $defaultRestingHr): array {
                $speedKmh = $activity->avg_speed !== null && $activity->avg_speed > 0.0
                    ? round($activity->avg_speed * 3.6, 2)
                    : null;
                $paceSecPerKm = $activity->avg_speed !== null && $activity->avg_speed > 0.0
                    ? round(1000.0 / $activity->avg_speed, 1)
                    : null;
                $resolvedLoad = $this->trainingLoad->resolveActivityLoad($activity, $defaultMaxHr, $defaultRestingHr);

                return [
                    'id' => $activity->id,
                    'name' => $activity->name,
                    'sport_key' => $this->sports->resolveActivitySportKey($activity),
                    'sport_category' => $activity->sport_category,
                    'effective_discipline' => $activity->effectiveDiscipline(),
                    'is_indoor' => $activity->is_indoor,
                    'started_at_local' => $activity->started_at_local->format('Y-m-d H:i:s'),
                    'distance_km' => round($activity->distance_meters / 1000.0, 2),
                    'duration_seconds' => round($activity->duration_seconds, 1),
                    'elevation_gain_m' => $activity->elevation_gain !== null ? round($activity->elevation_gain, 1) : null,
                    'avg_speed_kmh' => $speedKmh,
                    'avg_pace_sec_per_km' => $paceSecPerKm,
                    'avg_hr' => $activity->avg_hr,
                    'avg_power_w' => $activity->avg_power !== null ? round($activity->avg_power, 1) : null,
                    'load' => $resolvedLoad !== null ? $resolvedLoad['load'] : null,
                    'aerobic_te' => $activity->aerobic_te,
                ];
            })
            ->all();

        $sleepEfficiencyPct = $sleepRecord?->efficiencyPct();

        return [
            'units' => 'metric',
            'unit_system' => $this->settings->unitSystem(),
            'timezone' => $timezone,
            'date' => $selectedDateStr,
            'readiness' => $readinessPayload,
            'day_health' => [
                'resting_hr' => $dailyMetric?->resting_hr,
                'avg_stress' => $dailyMetric?->avg_stress,
                'body_battery_high' => $dailyMetric?->body_battery_high,
                'body_battery_low' => $dailyMetric?->body_battery_low,
                'steps' => $dailyMetric?->steps,
                'is_travel_day' => $dailyMetric?->isTravelDay($todayStr) ?? false,
                'sleep_hours' => $sleepRecord?->sleep_seconds !== null ? round($sleepRecord->sleep_seconds / 3600.0, 2) : null,
                'sleep_score' => $sleepRecord?->sleep_score,
                'sleep_efficiency_pct' => $sleepEfficiencyPct,
                'hrv_last_night_avg' => $hrvRecord?->last_night_avg,
                'hrv_weekly_avg' => $hrvRecord?->weekly_avg,
                'hrv_status' => $hrvRecord?->status,
            ],
            'pmc' => [
                'ctl' => $pmc['summary']['ctl'],
                'atl' => $pmc['summary']['atl'],
                'tsb' => $pmc['summary']['tsb'],
                'acwr' => $pmc['summary']['acwr'],
                'ramp_rate_7d' => $pmc['summary']['ramp_rate_7d'],
                'load_7d' => $pmc['summary']['load_7d'],
                'load_28d' => $pmc['summary']['load_28d'],
                'form_zone' => $pmc['summary']['form_zone'],
                'acwr_status' => $pmc['summary']['acwr_status'],
            ],
            'rolling_training' => [
                'last_7d' => $rolling7d,
                'last_28d' => $rolling28d,
            ],
            'health_baselines' => $healthBaselines,
            'goals' => [
                'active' => $activeGoals,
                'streaks' => [
                    'current_daily_streak' => $streaks['current_daily_streak'],
                    'longest_daily_streak' => $streaks['longest_daily_streak'],
                    'current_weekly_streak' => $streaks['current_weekly_streak'],
                    'longest_weekly_streak' => $streaks['longest_weekly_streak'],
                ],
            ],
            'gear' => [
                'active_count' => $gearList['summary']['active_count'],
                'alerts_count' => $gearList['summary']['alerts_count'],
                'alerts' => $gearAlerts,
            ],
            'recent_activities' => $recentActivities,
        ];
    }

    /**
     * Build the athlete physiological profile for `splitline://athlete/profile`.
     *
     * @return array<string, mixed>
     */
    public function profile(): array
    {
        $hrZones = $this->healthSources->applyScope(HeartRateZone::query(), 'heart_rate_zones')
            ->orderBy('sport')
            ->get()
            ->map(static function (HeartRateZone $zone): array {
                return [
                    'sport' => $zone->sport,
                    'training_method' => $zone->training_method,
                    'max_hr' => $zone->max_hr,
                    'resting_hr' => $zone->resting_hr,
                    'lactate_threshold_hr' => $zone->lactate_threshold_hr,
                    'zones' => [
                        ['zone' => 1, 'min_hr' => $zone->zone1_floor, 'max_hr' => $zone->zone2_floor !== null ? $zone->zone2_floor - 1 : null],
                        ['zone' => 2, 'min_hr' => $zone->zone2_floor, 'max_hr' => $zone->zone3_floor !== null ? $zone->zone3_floor - 1 : null],
                        ['zone' => 3, 'min_hr' => $zone->zone3_floor, 'max_hr' => $zone->zone4_floor !== null ? $zone->zone4_floor - 1 : null],
                        ['zone' => 4, 'min_hr' => $zone->zone4_floor, 'max_hr' => $zone->zone5_floor !== null ? $zone->zone5_floor - 1 : null],
                        ['zone' => 5, 'min_hr' => $zone->zone5_floor, 'max_hr' => $zone->max_hr],
                    ],
                ];
            })
            ->values()
            ->all();

        $vo2Rows = $this->healthSources->applyScope(Vo2MaxRecord::query(), 'vo2_max')
            ->orderByDesc('calendar_date')
            ->orderByDesc('id')
            ->get(['calendar_date', 'sport', 'vo2_max_precise', 'vo2_max', 'sub_sport']);

        $latestVo2BySport = [];

        foreach ($vo2Rows as $row) {
            $sportKey = strtolower(trim($row->sport));

            if (isset($latestVo2BySport[$sportKey])) {
                continue;
            }

            $value = $row->vo2_max_precise ?? $row->vo2_max;

            if ($value === null) {
                continue;
            }

            $latestVo2BySport[$sportKey] = [
                'sport' => $sportKey,
                'calendar_date' => $row->calendar_date,
                'vo2_max' => round($value, 1),
                'sub_sport' => $row->sub_sport,
            ];
        }

        $latestWeight = $this->healthSources->applyScope(WeightMeasurement::query(), 'weight')
            ->orderByDesc('calendar_date')
            ->orderByDesc('measured_at')
            ->orderByDesc('id')
            ->first();

        $latestWeightGoal = $this->healthSources->applyScope(WeightGoal::query(), 'weight')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        $latestFitnessAge = $this->healthSources->applyScope(FitnessAgeRecord::query(), 'fitness_age')
            ->orderByDesc('calendar_date')
            ->orderByDesc('id')
            ->first();

        $sweatRate = $this->computeRecentSweatRate();

        return [
            'units' => 'metric',
            'unit_system' => $this->settings->unitSystem(),
            'timezone' => $this->settings->displayTimezone(),
            'heart_rate_zones' => $hrZones,
            'vo2_max' => array_values($latestVo2BySport),
            'body_composition' => $latestWeight !== null ? [
                'calendar_date' => $latestWeight->calendar_date,
                'weight_kg' => $latestWeight->weight_grams > 0 ? round($latestWeight->weight_grams / 1000.0, 2) : null,
                'bmi' => $latestWeight->bmi !== null ? round($latestWeight->bmi, 2) : null,
                'body_fat_pct' => $latestWeight->body_fat_pct !== null ? round($latestWeight->body_fat_pct, 2) : null,
                'muscle_mass_kg' => $latestWeight->muscle_mass_grams !== null && $latestWeight->muscle_mass_grams > 0
                    ? round($latestWeight->muscle_mass_grams / 1000.0, 2)
                    : null,
                'body_water_pct' => $latestWeight->body_water_pct !== null ? round($latestWeight->body_water_pct, 2) : null,
                'bone_mass_kg' => $latestWeight->bone_mass_grams !== null && $latestWeight->bone_mass_grams > 0
                    ? round($latestWeight->bone_mass_grams / 1000.0, 2)
                    : null,
            ] : null,
            'weight_goal' => $latestWeightGoal !== null ? [
                'goal_kg' => $latestWeightGoal->goal_grams > 0 ? round($latestWeightGoal->goal_grams / 1000.0, 2) : null,
                'start_date' => $latestWeightGoal->start_date,
                'end_date' => $latestWeightGoal->end_date,
            ] : null,
            'fitness_age' => $latestFitnessAge !== null ? [
                'calendar_date' => $latestFitnessAge->calendar_date,
                'fitness_age' => $latestFitnessAge->fitness_age !== null ? round($latestFitnessAge->fitness_age, 1) : null,
                'chronological_age' => $latestFitnessAge->chronological_age !== null ? round($latestFitnessAge->chronological_age, 1) : null,
                'previous_fitness_age' => $latestFitnessAge->previous_fitness_age !== null ? round($latestFitnessAge->previous_fitness_age, 1) : null,
                'components' => $latestFitnessAge->components,
            ] : null,
            'hydration' => $sweatRate,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolveDefaultHeartRateBounds(): array
    {
        $defaultZone = $this->healthSources->applyScope(HeartRateZone::query(), 'heart_rate_zones')
            ->where('sport', 'DEFAULT')
            ->first(['max_hr', 'resting_hr']);
        $defaultMaxHr = ($defaultZone !== null && $defaultZone->max_hr !== null && $defaultZone->max_hr > 0)
            ? $defaultZone->max_hr
            : 190;
        $defaultRestingHr = ($defaultZone !== null && $defaultZone->resting_hr !== null && $defaultZone->resting_hr > 0)
            ? $defaultZone->resting_hr
            : 50;

        return [$defaultMaxHr, $defaultRestingHr];
    }

    /**
     * @return array<string, mixed>
     */
    private function rollingActivitySummary(
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $defaultMaxHr,
        int $defaultRestingHr,
    ): array {
        $activities = Activity::query()
            ->whereBetween('started_at_local', [
                $from->format('Y-m-d').' 00:00:00',
                $to->format('Y-m-d').' 23:59:59',
            ])
            ->get([
                'distance_meters',
                'duration_seconds',
                'elevation_gain',
                'avg_hr',
                'tss',
                'training_load',
                'hr_zone_1_seconds',
                'hr_zone_2_seconds',
                'hr_zone_3_seconds',
                'hr_zone_4_seconds',
                'hr_zone_5_seconds',
            ]);

        $distanceMeters = 0.0;
        $durationSeconds = 0.0;
        $elevation = 0.0;
        $load = 0.0;
        $z1 = 0.0;
        $z2 = 0.0;
        $z3 = 0.0;
        $z4 = 0.0;
        $z5 = 0.0;

        foreach ($activities as $activity) {
            $distanceMeters += $activity->distance_meters;
            $durationSeconds += $activity->duration_seconds;
            $elevation += $activity->elevation_gain ?? 0.0;
            $resolvedLoad = $this->trainingLoad->resolveActivityLoad($activity, $defaultMaxHr, $defaultRestingHr);
            $load += $resolvedLoad['load'] ?? 0.0;
            $z1 += max(0.0, (float) ($activity->hr_zone_1_seconds ?? 0.0));
            $z2 += max(0.0, (float) ($activity->hr_zone_2_seconds ?? 0.0));
            $z3 += max(0.0, (float) ($activity->hr_zone_3_seconds ?? 0.0));
            $z4 += max(0.0, (float) ($activity->hr_zone_4_seconds ?? 0.0));
            $z5 += max(0.0, (float) ($activity->hr_zone_5_seconds ?? 0.0));
        }

        $zoneActivity = (new Activity)->setRawAttributes([
            'hr_zone_1_seconds' => $z1,
            'hr_zone_2_seconds' => $z2,
            'hr_zone_3_seconds' => $z3,
            'hr_zone_4_seconds' => $z4,
            'hr_zone_5_seconds' => $z5,
        ]);

        return [
            'activity_count' => $activities->count(),
            'distance_km' => round($distanceMeters / 1000.0, 2),
            'duration_hours' => round($durationSeconds / 3600.0, 2),
            'elevation_m' => round($elevation, 1),
            'load' => round($load, 1),
            'polarized_hr_split' => $this->derivedMetrics->polarizedHrSplit($zoneActivity),
        ];
    }

    /**
     * @return array<string, ?float>
     */
    private function healthBaselineWindow(string $from, string $to): array
    {
        $dailyRows = $this->healthSources->applyScope(DailyMetric::query(), 'daily_metrics')
            ->whereBetween('calendar_date', [$from, $to])
            ->get(['calendar_date', 'day_duration_seconds', 'resting_hr', 'avg_stress']);

        $hrvRows = $this->healthSources->applyScope(HrvRecord::query(), 'hrv')
            ->whereBetween('calendar_date', [$from, $to])
            ->get(['last_night_avg']);

        $sleepRows = $this->healthSources->applyScope(SleepRecord::query(), 'sleep')
            ->whereBetween('calendar_date', [$from, $to])
            ->get(['sleep_seconds', 'awake_seconds', 'sleep_score']);

        $rhrs = [];
        $stresses = [];

        foreach ($dailyRows as $row) {
            if ($row->resting_hr !== null && $row->resting_hr > 0) {
                $rhrs[] = (float) $row->resting_hr;
            }

            if ($row->avg_stress !== null && $row->avg_stress >= 0) {
                $stresses[] = (float) $row->avg_stress;
            }
        }

        $hrvs = [];

        foreach ($hrvRows as $row) {
            if ($row->last_night_avg !== null && $row->last_night_avg > 0) {
                $hrvs[] = (float) $row->last_night_avg;
            }
        }

        $sleepHours = [];
        $sleepScores = [];
        $sleepEfficiencies = [];

        foreach ($sleepRows as $row) {
            if ($row->sleep_seconds !== null && $row->sleep_seconds > 0) {
                $sleepHours[] = $row->sleep_seconds / 3600.0;
                $efficiency = $row->efficiencyPct();

                if ($efficiency !== null) {
                    $sleepEfficiencies[] = $efficiency;
                }
            }

            if ($row->sleep_score !== null && $row->sleep_score > 0) {
                $sleepScores[] = (float) $row->sleep_score;
            }
        }

        return [
            'avg_rhr' => $rhrs !== [] ? round(array_sum($rhrs) / count($rhrs), 1) : null,
            'avg_hrv' => $hrvs !== [] ? round(array_sum($hrvs) / count($hrvs), 1) : null,
            'avg_sleep_hours' => $sleepHours !== [] ? round(array_sum($sleepHours) / count($sleepHours), 2) : null,
            'avg_sleep_score' => $sleepScores !== [] ? round(array_sum($sleepScores) / count($sleepScores), 1) : null,
            'avg_sleep_efficiency_pct' => $sleepEfficiencies !== [] ? round(array_sum($sleepEfficiencies) / count($sleepEfficiencies), 1) : null,
            'avg_stress' => $stresses !== [] ? round(array_sum($stresses) / count($stresses), 1) : null,
        ];
    }

    /**
     * Compute recent outdoor sweat rate (ml/hour) from outdoor activities in the last 180 days with sweat_loss_ml > 0.
     *
     * @return array{
     *     avg_sweat_loss_ml_per_hour: ?float,
     *     min_sweat_loss_ml_per_hour: ?float,
     *     max_sweat_loss_ml_per_hour: ?float,
     *     sample_count: int,
     *     lookback_days: int
     * }
     */
    private function computeRecentSweatRate(): array
    {
        $lookbackDays = 180;
        $timezone = $this->settings->displayTimezone();
        $cutoff = CarbonImmutable::now($timezone)->startOfDay()->subDays($lookbackDays - 1)->format('Y-m-d').' 00:00:00';

        $rows = Activity::query()
            ->where('is_indoor', false)
            ->where('started_at_local', '>=', $cutoff)
            ->whereNotNull('sweat_loss_ml')
            ->where('sweat_loss_ml', '>', 0)
            ->where('duration_seconds', '>=', 900)
            ->orderByDesc('started_at_local')
            ->orderByDesc('id')
            ->limit(30)
            ->get(['sweat_loss_ml', 'duration_seconds']);

        $rates = [];

        foreach ($rows as $row) {
            if ($row->sweat_loss_ml === null || $row->duration_seconds <= 0.0) {
                continue;
            }

            $hours = $row->duration_seconds / 3600.0;
            $rates[] = $row->sweat_loss_ml / $hours;
        }

        if ($rates === []) {
            return [
                'avg_sweat_loss_ml_per_hour' => null,
                'min_sweat_loss_ml_per_hour' => null,
                'max_sweat_loss_ml_per_hour' => null,
                'sample_count' => 0,
                'lookback_days' => $lookbackDays,
            ];
        }

        return [
            'avg_sweat_loss_ml_per_hour' => round(array_sum($rates) / count($rates), 1),
            'min_sweat_loss_ml_per_hour' => round(min($rates), 1),
            'max_sweat_loss_ml_per_hour' => round(max($rates), 1),
            'sample_count' => count($rates),
            'lookback_days' => $lookbackDays,
        ];
    }
}
