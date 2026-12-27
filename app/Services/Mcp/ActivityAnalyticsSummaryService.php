<?php

namespace App\Services\Mcp;

use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\DailyMetric;
use App\Models\HeartRateZone;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Services\Activities\ActivityDerivedMetricsService;
use App\Services\Health\TrainingReadinessService;
use App\Support\AppSettings;
use App\Support\EfficiencyFactor;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use stdClass;

/**
 * Provides compact single-activity analysis, bounded stream window downsampling (<= 300 points),
 * and side-by-side multi-activity comparison (2–5 activities) without dumping raw 1Hz streams.
 */
class ActivityAnalyticsSummaryService
{
    public const int MIN_WINDOW_POINTS = 10;

    public const int DEFAULT_WINDOW_POINTS = 200;

    public const int MAX_WINDOW_POINTS = 300;

    private const int MAX_SPLIT_ROWS = 30;

    private const int MIN_GROUPED_SPLIT_BLOCK_KM = 5;

    private const int MAX_LAPS = 25;

    private const int PEER_LIMIT = 10;

    private const int MAX_SEGMENT_HIGHLIGHTS = 10;

    /** @var list<string> */
    public const array ALLOWED_WINDOW_FIELDS = [
        'time_s',
        'distance_m',
        'speed_kmh',
        'pace_sec_per_km',
        'gap_speed_kmh',
        'hr',
        'power_w',
        'altitude_m',
        'cadence',
        'grade_pct',
        'temperature_c',
    ];

    /** @var array<string, string> */
    private const array WINDOW_FIELD_CHANNELS = [
        'time_s' => 'time',
        'distance_m' => 'distance',
        'speed_kmh' => 'speed',
        'pace_sec_per_km' => 'speed',
        'gap_speed_kmh' => 'gap_speed',
        'hr' => 'hr',
        'power_w' => 'power',
        'altitude_m' => 'altitude',
        'cadence' => 'cadence',
        'grade_pct' => 'grade',
        'temperature_c' => 'temperature',
    ];

    public function __construct(
        private readonly ActivityDerivedMetricsService $derivedMetrics,
        private readonly HealthSourceRegistry $healthSources,
        private readonly TrainingReadinessService $readiness,
        private readonly AppSettings $settings,
        private readonly SportRegistry $sports,
    ) {}

    /**
     * Compact single-activity analysis payload. Never writes to the database.
     *
     * @return array<string, mixed>
     */
    public function analyze(Activity $activity): array
    {
        $activity->load([
            'weather',
            'derivedMetrics',
            'bestEfforts',
            'routeFingerprint.cluster',
            'segmentEfforts.segment',
        ]);

        // Load only non-series stream columns first to avoid hydrating massive 1Hz JSON arrays.
        $streamMeta = ActivityStream::query()
            ->where('activity_id', $activity->id)
            ->first([
                'id',
                'activity_id',
                'laps',
                'km_splits',
                'workout_intervals',
                'surface_segments',
                'events',
                'devices',
            ]);

        $derived = $this->resolveDerivedMetricsReadOnly($activity, $streamMeta);
        $polarized = $this->derivedMetrics->polarizedHrSplit($activity);
        $hrZones = $this->buildHrZones($activity);
        $powerZones = $this->buildPowerZones($activity);

        $splitsResult = $this->compactKmSplits($streamMeta?->km_splits);
        $lapsResult = $this->compactLaps($streamMeta?->laps);
        $workoutIntervals = $this->compactWorkoutIntervals($streamMeta?->workout_intervals);
        $surfaceSummary = $this->buildSurfaceSummary($activity, $streamMeta?->surface_segments);
        $fitEvents = $this->compactFitEvents($streamMeta?->events);
        $connectedDevices = $this->compactDevices($streamMeta?->devices);

        $sameDayHealth = $this->loadSameDayHealth($activity);
        $peerComparison = $this->buildPeerComparison($activity, $derived);
        $matchedRoute = $this->buildMatchedRouteSummary($activity);
        $segmentEfforts = $this->buildSegmentHighlights($activity);
        $bestEfforts = $this->buildBestEfforts($activity);

        $avgSpeedKmh = McpTelemetryHelper::mpsToKmh($activity->avg_speed);
        $maxSpeedKmh = McpTelemetryHelper::mpsToKmh($activity->max_speed);
        $avgPace = McpTelemetryHelper::mpsToSecPerKm($activity->avg_speed);
        $avgGapPace = McpTelemetryHelper::mpsToSecPerKm($activity->avg_grade_adjusted_speed);

        $biomechanics = array_filter([
            'avg_stride_length_m' => McpTelemetryHelper::normalizeStrideLengthMeters($activity->avg_stride_length),
            'avg_vertical_oscillation_cm' => $activity->avg_vertical_oscillation,
            'avg_vertical_ratio_pct' => $activity->avg_vertical_ratio,
            'avg_ground_contact_time_ms' => $activity->avg_ground_contact_time,
            'left_balance_pct' => $activity->left_balance,
            'avg_left_torque_effectiveness_pct' => $activity->avg_left_torque_effectiveness,
            'avg_right_torque_effectiveness_pct' => $activity->avg_right_torque_effectiveness,
            'avg_left_pedal_smoothness_pct' => $activity->avg_left_pedal_smoothness,
            'avg_right_pedal_smoothness_pct' => $activity->avg_right_pedal_smoothness,
            'grit' => $activity->grit,
            'avg_flow' => $activity->avg_flow,
            'jump_count' => $activity->jump_count,
            'unpaved_pct' => $activity->unpaved_pct,
        ], static fn (mixed $v): bool => $v !== null);

        $weather = $activity->weather;

        return [
            'units' => 'metric',
            'activity' => [
                'id' => $activity->id,
                'name' => $activity->name,
                'provider' => $activity->provider,
                'sport_key' => $this->sports->resolveActivitySportKey($activity),
                'sport_category' => $activity->sport_category,
                'effective_discipline' => $activity->effectiveDiscipline(),
                'is_indoor' => $activity->is_indoor,
                'started_at_local' => $activity->started_at_local->format('Y-m-d H:i:s'),
                'location_name' => $activity->location_name,
                'distance_km' => round($activity->distance_meters / 1000.0, 2),
                'duration_seconds' => round($activity->duration_seconds, 1),
                'moving_duration_seconds' => $activity->moving_duration_seconds !== null ? round($activity->moving_duration_seconds, 1) : null,
                'elapsed_duration_seconds' => $activity->elapsed_duration_seconds !== null ? round($activity->elapsed_duration_seconds, 1) : null,
                'elevation_gain_m' => $activity->elevation_gain !== null ? round($activity->elevation_gain, 1) : null,
                'elevation_loss_m' => $activity->elevation_loss !== null ? round($activity->elevation_loss, 1) : null,
                'avg_speed_kmh' => $avgSpeedKmh,
                'max_speed_kmh' => $maxSpeedKmh,
                'avg_pace_sec_per_km' => $avgPace,
                'avg_gap_pace_sec_per_km' => $avgGapPace,
                'avg_hr' => $activity->avg_hr,
                'max_hr' => $activity->max_hr,
                'avg_cadence' => $activity->avg_cadence !== null ? round($activity->avg_cadence, 1) : null,
                'avg_power_w' => $activity->avg_power !== null ? round($activity->avg_power, 1) : null,
                'normalized_power_w' => $activity->normalized_power !== null ? round($activity->normalized_power, 1) : null,
                'tss' => $activity->tss !== null ? round($activity->tss, 1) : null,
                'intensity_factor' => $activity->intensity_factor !== null ? round($activity->intensity_factor, 3) : null,
                'training_load' => $activity->training_load !== null ? round($activity->training_load, 1) : null,
                'aerobic_te' => $activity->aerobic_te,
                'anaerobic_te' => $activity->anaerobic_te,
                'training_effect_label' => $activity->training_effect_label,
                'calories' => $activity->calories,
                'is_favorite' => $activity->is_favorite,
                'is_pr' => $activity->is_pr,
                'has_stream' => $streamMeta !== null,
            ],
            'extended_fit_telemetry' => [
                'workout_feel' => $activity->workout_feel,
                'workout_rpe' => $activity->workout_rpe,
                'execution_score' => $activity->execution_score,
                'begin_stamina' => $activity->begin_stamina,
                'end_stamina' => $activity->end_stamina,
                'min_stamina' => $activity->min_stamina,
                'sweat_loss_ml' => $activity->sweat_loss_ml,
                'water_consumed_ml' => $activity->water_consumed_ml,
                'calories_consumed' => $activity->calories_consumed,
                'recovery_time_hours' => $activity->recovery_time_hours,
                'workout_meta' => $activity->workout_meta,
                'biomechanics' => $biomechanics !== [] ? $biomechanics : null,
            ],
            'derived_metrics' => $derived,
            'zones' => [
                'polarized_hr_split' => $polarized,
                'hr_zones' => $hrZones,
                'power_zones' => $powerZones,
            ],
            'km_splits' => $splitsResult,
            'laps' => $lapsResult,
            'workout_intervals' => $workoutIntervals,
            'surface_summary' => $surfaceSummary,
            'fit_events' => $fitEvents,
            'connected_devices' => $connectedDevices,
            'weather' => $weather !== null ? [
                'condition' => $weather->condition,
                'temperature_c' => $weather->temperature_c,
                'min_temperature_c' => $weather->min_temperature_c,
                'max_temperature_c' => $weather->max_temperature_c,
                'apparent_temperature_c' => $weather->apparent_temperature_c,
                'humidity_pct' => $weather->humidity_pct,
                'dew_point_c' => $weather->dew_point_c,
                'wind_speed_kmh' => $weather->wind_speed_kmh,
                'wind_gusts_kmh' => $weather->wind_gusts_kmh,
                'wind_direction_compass' => $weather->wind_direction_compass,
                'precipitation_mm' => $weather->precipitation_mm,
                'headwind_pct' => $weather->headwind_pct,
                'crosswind_pct' => $weather->crosswind_pct,
                'tailwind_pct' => $weather->tailwind_pct,
                'avg_effective_wind_kmh' => $weather->avg_effective_wind_kmh,
            ] : null,
            'same_day_health' => $sameDayHealth,
            'peer_comparison' => $peerComparison,
            'matched_route' => $matchedRoute,
            'segment_efforts' => $segmentEfforts,
            'best_efforts' => $bestEfforts,
        ];
    }

    /**
     * Validate window slice selector parameters before any stream series is loaded.
     *
     * Enforces mutual exclusion across lap, time, and distance selectors, finite non-negative bounds,
     * and start <= end ordering regardless of whether the activity has a stored stream.
     *
     * @param  array<string, mixed>  $params
     * @return array{
     *     mode: 'full'|'lap'|'time'|'distance',
     *     lap_index: ?int,
     *     start: float,
     *     end: float
     * }
     */
    public function validateWindowParams(array $params): array
    {
        $hasLap = array_key_exists('lap_index', $params) && $params['lap_index'] !== null;
        $hasStartTime = array_key_exists('start_seconds', $params) && $params['start_seconds'] !== null;
        $hasEndTime = array_key_exists('end_seconds', $params) && $params['end_seconds'] !== null;
        $hasTime = $hasStartTime || $hasEndTime;
        $hasStartDistance = array_key_exists('start_distance_m', $params) && $params['start_distance_m'] !== null;
        $hasEndDistance = array_key_exists('end_distance_m', $params) && $params['end_distance_m'] !== null;
        $hasDistance = $hasStartDistance || $hasEndDistance;

        $activeModes = ($hasLap ? 1 : 0) + ($hasTime ? 1 : 0) + ($hasDistance ? 1 : 0);

        if ($activeModes > 1) {
            throw new InvalidArgumentException(
                'Specify at most one slice selector mode: lap_index, start_seconds/end_seconds, or start_distance_m/end_distance_m.'
            );
        }

        if ($hasLap) {
            $rawLap = $params['lap_index'];

            if (is_bool($rawLap) || ! is_numeric($rawLap) || ! is_finite((float) $rawLap) || (float) (int) $rawLap !== (float) $rawLap || (int) $rawLap < 1) {
                throw new InvalidArgumentException('lap_index must be a positive integer.');
            }

            return [
                'mode' => 'lap',
                'lap_index' => (int) $rawLap,
                'start' => 0.0,
                'end' => INF,
            ];
        }

        if ($hasTime) {
            $start = $hasStartTime
                ? $this->parseNonNegativeFinite($params['start_seconds'], 'start_seconds')
                : 0.0;
            $end = $hasEndTime
                ? $this->parseNonNegativeFinite($params['end_seconds'], 'end_seconds')
                : INF;

            if ($start > $end) {
                throw new InvalidArgumentException('start_seconds must be less than or equal to end_seconds.');
            }

            return [
                'mode' => 'time',
                'lap_index' => null,
                'start' => $start,
                'end' => $end,
            ];
        }

        if ($hasDistance) {
            $start = $hasStartDistance
                ? $this->parseNonNegativeFinite($params['start_distance_m'], 'start_distance_m')
                : 0.0;
            $end = $hasEndDistance
                ? $this->parseNonNegativeFinite($params['end_distance_m'], 'end_distance_m')
                : INF;

            if ($start > $end) {
                throw new InvalidArgumentException('start_distance_m must be less than or equal to end_distance_m.');
            }

            return [
                'mode' => 'distance',
                'lap_index' => null,
                'start' => $start,
                'end' => $end,
            ];
        }

        return [
            'mode' => 'full',
            'lap_index' => null,
            'start' => 0.0,
            'end' => INF,
        ];
    }

    /**
     * Slice and uniformly downsample an activity's stream into <= 300 points in a memory-bounded pass.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function window(Activity $activity, array $params = []): array
    {
        $validatedSelectors = $this->validateWindowParams($params);

        $maxPointsRaw = is_numeric($params['max_points'] ?? null)
            ? (int) $params['max_points']
            : self::DEFAULT_WINDOW_POINTS;
        $maxPoints = max(self::MIN_WINDOW_POINTS, min(self::MAX_WINDOW_POINTS, $maxPointsRaw));

        $fields = $this->resolveWindowFields($params['fields'] ?? null);

        if ($validatedSelectors['mode'] === 'lap') {
            // Validate lap existence before ever hydrating the massive 1Hz stream series JSON column.
            $streamMeta = ActivityStream::query()
                ->where('activity_id', $activity->id)
                ->first(['id', 'activity_id', 'laps']);

            $sliceSpec = $this->resolveSliceSpec($streamMeta?->laps, $validatedSelectors);

            $stream = $streamMeta !== null
                ? ActivityStream::query()->where('id', $streamMeta->id)->first(['id', 'series'])
                : null;
        } else {
            $sliceSpec = $this->resolveSliceSpec(null, $validatedSelectors);

            $stream = ActivityStream::query()
                ->where('activity_id', $activity->id)
                ->first(['id', 'activity_id', 'series']);
        }

        $rawSeries = $stream?->series;

        // Release the raw series attribute from the Eloquent model immediately to avoid holding multiple copies.
        $stream?->offsetUnset('series');

        if (! is_array($rawSeries) || $rawSeries === []) {
            return [
                'units' => 'metric',
                'activity_id' => $activity->id,
                'activity_name' => $activity->name,
                'has_stream' => false,
                'slice' => null,
                'total_source_points' => 0,
                'window_source_points' => 0,
                'returned_points' => 0,
                'downsampled' => false,
                'fields' => $fields,
                'points' => [],
            ];
        }

        [$formatted, $totalSourcePoints, $windowCount, $downsampled] = $this->sliceAndDownsampleStream(
            $rawSeries,
            $sliceSpec,
            $maxPoints,
            $fields,
        );
        unset($rawSeries);

        return [
            'units' => 'metric',
            'activity_id' => $activity->id,
            'activity_name' => $activity->name,
            'has_stream' => true,
            'slice' => $sliceSpec['meta'],
            'total_source_points' => $totalSourcePoints,
            'window_source_points' => $windowCount,
            'returned_points' => count($formatted),
            'downsampled' => $downsampled,
            'fields' => $fields,
            'points' => $formatted,
        ];
    }

    /**
     * Side-by-side normalized comparison for 2–5 unique non-excluded activities without loading raw 1Hz streams.
     *
     * @param  list<int>  $activityIds
     * @return array<string, mixed>
     */
    public function compare(array $activityIds): array
    {
        $normalizedIds = array_map('intval', $activityIds);
        $uniqueIds = array_values(array_unique($normalizedIds));

        if (count($uniqueIds) !== count($normalizedIds)) {
            throw new InvalidArgumentException('activity_ids must not contain duplicate activity IDs.');
        }

        if (count($uniqueIds) < 2 || count($uniqueIds) > 5) {
            throw new InvalidArgumentException('activity_ids must contain between 2 and 5 unique activity IDs.');
        }

        $found = Activity::query()
            ->select([
                'id',
                'name',
                'sport_category',
                'sport_discipline',
                'discipline_override',
                'is_indoor',
                'started_at_local',
                'distance_meters',
                'duration_seconds',
                'moving_duration_seconds',
                'elevation_gain',
                'avg_speed',
                'avg_hr',
                'max_hr',
                'avg_power',
                'normalized_power',
                'tss',
                'training_load',
                'calories',
                'hr_zone_1_seconds',
                'hr_zone_2_seconds',
                'hr_zone_3_seconds',
                'hr_zone_4_seconds',
                'hr_zone_5_seconds',
                'power_zone_1_seconds',
                'power_zone_2_seconds',
                'power_zone_3_seconds',
                'power_zone_4_seconds',
                'power_zone_5_seconds',
                'power_zone_6_seconds',
                'power_zone_7_seconds',
            ])
            ->with([
                'derivedMetrics:id,activity_id,efficiency_factor,decoupling_metric,decoupling_pct,decoupling_rating,pacing_strategy,split_ratio,pace_cv_pct',
                'weather:id,activity_id,condition,temperature_c,wind_speed_kmh,headwind_pct,tailwind_pct,avg_effective_wind_kmh',
            ])
            ->whereIn('id', $uniqueIds)
            ->get()
            ->keyBy('id');

        $baselineId = $uniqueIds[0];
        $baseline = $found->get($baselineId);

        if (! $baseline instanceof Activity) {
            throw new InvalidArgumentException("Baseline activity {$baselineId} was not found or is excluded.");
        }

        /** @var list<Activity> $ordered */
        $ordered = [];
        $missingIds = [];

        foreach ($uniqueIds as $id) {
            $activity = $found->get($id);

            if ($activity instanceof Activity) {
                $ordered[] = $activity;
            } else {
                $missingIds[] = $id;
            }
        }

        if (count($ordered) < 2) {
            throw new InvalidArgumentException('At least 2 non-excluded activities must exist to compare.');
        }

        $readinessByActivityId = $this->batchLoadPreActivityReadiness($ordered);
        $hrZoneConfigs = $this->batchLoadHrZoneConfigs($ordered);

        $baselineEf = $baseline->derivedMetrics?->efficiency_factor;
        $baselineEfBasis = EfficiencyFactor::basis($baseline->derivedMetrics?->decoupling_metric);
        $baselineDec = $baseline->derivedMetrics?->decoupling_pct;
        $baselineSpeedKmh = McpTelemetryHelper::mpsToKmh($baseline->avg_speed);
        $baselinePace = McpTelemetryHelper::mpsToSecPerKm($baseline->avg_speed);

        $rows = [];

        foreach ($ordered as $index => $activity) {
            $isBaseline = $index === 0;
            $speedKmh = McpTelemetryHelper::mpsToKmh($activity->avg_speed);
            $pace = McpTelemetryHelper::mpsToSecPerKm($activity->avg_speed);
            $ef = $activity->derivedMetrics?->efficiency_factor;
            $efBasis = EfficiencyFactor::basis($activity->derivedMetrics?->decoupling_metric);
            $dec = $activity->derivedMetrics?->decoupling_pct;
            $weather = $activity->weather;
            $readiness = $readinessByActivityId[$activity->id] ?? [
                'scope' => 'pre_activity',
                'evaluated_as_of' => $activity->started_at_local->format('Y-m-d H:i:s'),
                'score' => null,
                'level' => null,
            ];

            $sameEfBasis = $efBasis !== null && $baselineEfBasis !== null && $efBasis === $baselineEfBasis;

            $rows[] = [
                'id' => $activity->id,
                'name' => $activity->name,
                'is_baseline' => $isBaseline,
                'started_at_local' => $activity->started_at_local->format('Y-m-d H:i:s'),
                'sport_key' => $this->sports->resolveActivitySportKey($activity),
                'sport_category' => $activity->sport_category,
                'effective_discipline' => $activity->effectiveDiscipline(),
                'is_indoor' => $activity->is_indoor,
                'metrics' => [
                    'distance_km' => round($activity->distance_meters / 1000.0, 2),
                    'duration_seconds' => round($activity->duration_seconds, 1),
                    'moving_duration_seconds' => $activity->moving_duration_seconds !== null ? round($activity->moving_duration_seconds, 1) : null,
                    'elevation_gain_m' => $activity->elevation_gain !== null ? round($activity->elevation_gain, 1) : null,
                    'avg_speed_kmh' => $speedKmh,
                    'avg_pace_sec_per_km' => $pace,
                    'avg_hr' => $activity->avg_hr,
                    'max_hr' => $activity->max_hr,
                    'avg_power_w' => $activity->avg_power !== null ? round($activity->avg_power, 1) : null,
                    'normalized_power_w' => $activity->normalized_power !== null ? round($activity->normalized_power, 1) : null,
                    'tss' => $activity->tss !== null ? round($activity->tss, 1) : null,
                    'training_load' => $activity->training_load !== null ? round($activity->training_load, 1) : null,
                    'calories' => $activity->calories,
                ],
                'derived' => [
                    'efficiency_factor' => $ef,
                    'ef_basis' => $efBasis,
                    'decoupling_pct' => $dec,
                    'decoupling_rating' => $activity->derivedMetrics?->decoupling_rating,
                    'pacing_strategy' => $activity->derivedMetrics?->pacing_strategy,
                    'split_ratio' => $activity->derivedMetrics?->split_ratio,
                    'pace_cv_pct' => $activity->derivedMetrics?->pace_cv_pct,
                ],
                'polarized_hr_split' => $this->derivedMetrics->polarizedHrSplit($activity),
                'hr_zones' => $this->buildHrZones($activity, $hrZoneConfigs),
                'power_zones' => $this->buildPowerZones($activity),
                'weather' => $weather !== null ? [
                    'condition' => $weather->condition,
                    'temperature_c' => $weather->temperature_c,
                    'wind_speed_kmh' => $weather->wind_speed_kmh,
                    'headwind_pct' => $weather->headwind_pct,
                    'tailwind_pct' => $weather->tailwind_pct,
                    'avg_effective_wind_kmh' => $weather->avg_effective_wind_kmh,
                ] : null,
                'readiness' => $readiness,
                'deltas_vs_baseline' => $isBaseline ? null : [
                    'distance_delta_km' => round(($activity->distance_meters - $baseline->distance_meters) / 1000.0, 2),
                    'duration_delta_s' => round($activity->duration_seconds - $baseline->duration_seconds, 1),
                    'elevation_gain_delta_m' => $this->diffFloat($activity->elevation_gain, $baseline->elevation_gain, 1),
                    'speed_delta_kmh' => $this->diffFloat($speedKmh, $baselineSpeedKmh, 2),
                    'pace_delta_sec_per_km' => $this->diffFloat($pace, $baselinePace, 1),
                    'hr_delta' => $this->diffInt($activity->avg_hr, $baseline->avg_hr),
                    'power_delta_w' => $this->diffFloat($activity->avg_power, $baseline->avg_power, 1),
                    'ef_delta' => $sameEfBasis ? $this->diffFloat($ef, $baselineEf, 3) : null,
                    'decoupling_delta_pct' => $this->diffFloat($dec, $baselineDec, 2),
                    'temp_delta_c' => $this->diffFloat($weather?->temperature_c, $baseline->weather?->temperature_c, 1),
                ],
            ];
        }

        return [
            'units' => 'metric',
            'baseline_activity_id' => $baseline->id,
            'compared_count' => count($rows),
            'missing_or_excluded_ids' => $missingIds,
            'activities' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveDerivedMetricsReadOnly(Activity $activity, ?ActivityStream $streamMeta): ?array
    {
        $stored = $activity->derivedMetrics;

        if ($stored !== null) {
            return [
                'decoupling_pct' => $stored->decoupling_pct,
                'decoupling_metric' => $stored->decoupling_metric,
                'decoupling_rating' => $stored->decoupling_rating,
                'efficiency_factor' => $stored->efficiency_factor,
                'ef_basis' => EfficiencyFactor::basis($stored->decoupling_metric),
                'first_half_ef' => $stored->first_half_ef,
                'second_half_ef' => $stored->second_half_ef,
                'pacing_strategy' => $stored->pacing_strategy,
                'split_ratio' => $stored->split_ratio,
                'pace_cv_pct' => $stored->pace_cv_pct,
                'sensor_analytics' => $stored->sensor_analytics,
                'computed_on_the_fly' => false,
            ];
        }

        if ($streamMeta === null) {
            return null;
        }

        // Pure zero-write fallback: load series only when derived_metrics row does not exist yet.
        $streamForCompute = ActivityStream::query()
            ->where('activity_id', $activity->id)
            ->first(['id', 'activity_id', 'series', 'km_splits']);

        if ($streamForCompute === null) {
            return null;
        }

        $computed = $this->derivedMetrics->compute($activity, $streamForCompute);

        return [
            ...$computed,
            'ef_basis' => EfficiencyFactor::basis($computed['decoupling_metric']),
            'sensor_analytics' => null,
            'computed_on_the_fly' => true,
        ];
    }

    /**
     * Batch-load HR zone configurations for a list of activities in a single query.
     *
     * @param  list<Activity>  $activities
     * @return array<string, HeartRateZone>
     */
    private function batchLoadHrZoneConfigs(array $activities): array
    {
        $sports = ['DEFAULT'];

        foreach ($activities as $activity) {
            $sports[] = $this->hrZoneSportKey($activity);
        }

        $rows = $this->healthSources->applyScope(HeartRateZone::query(), 'heart_rate_zones')
            ->whereIn('sport', array_values(array_unique($sports)))
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[$row->sport] = $row;
        }

        return $map;
    }

    private function hrZoneSportKey(Activity $activity): string
    {
        return match ($activity->sport_category) {
            'running' => 'RUNNING',
            'biking' => 'CYCLING',
            default => 'DEFAULT',
        };
    }

    /**
     * @param  array<string, HeartRateZone>|null  $preloadedSportZones
     * @return list<array{zone: int, min_hr: ?int, max_hr: ?int, seconds: float, pct: float}>
     */
    private function buildHrZones(Activity $activity, ?array $preloadedSportZones = null): array
    {
        $zoneSeconds = [
            1 => max(0.0, (float) ($activity->hr_zone_1_seconds ?? 0.0)),
            2 => max(0.0, (float) ($activity->hr_zone_2_seconds ?? 0.0)),
            3 => max(0.0, (float) ($activity->hr_zone_3_seconds ?? 0.0)),
            4 => max(0.0, (float) ($activity->hr_zone_4_seconds ?? 0.0)),
            5 => max(0.0, (float) ($activity->hr_zone_5_seconds ?? 0.0)),
        ];

        $total = array_sum($zoneSeconds);

        if ($total <= 0.0) {
            return [];
        }

        $preferredSport = $this->hrZoneSportKey($activity);
        $sportZones = $preloadedSportZones ?? $this->batchLoadHrZoneConfigs([$activity]);
        $config = $sportZones[$preferredSport] ?? $sportZones['DEFAULT'] ?? null;

        $bounds = [
            1 => [$config?->zone1_floor, $config?->zone2_floor !== null ? $config->zone2_floor - 1 : null],
            2 => [$config?->zone2_floor, $config?->zone3_floor !== null ? $config->zone3_floor - 1 : null],
            3 => [$config?->zone3_floor, $config?->zone4_floor !== null ? $config->zone4_floor - 1 : null],
            4 => [$config?->zone4_floor, $config?->zone5_floor !== null ? $config->zone5_floor - 1 : null],
            5 => [$config?->zone5_floor, $config?->max_hr],
        ];

        $result = [];

        foreach ($zoneSeconds as $zone => $seconds) {
            $result[] = [
                'zone' => $zone,
                'min_hr' => $bounds[$zone][0],
                'max_hr' => $bounds[$zone][1],
                'seconds' => round($seconds, 1),
                'pct' => round(($seconds / $total) * 100.0, 1),
            ];
        }

        return $result;
    }

    /**
     * @return list<array{zone: int, seconds: float, pct: float}>
     */
    private function buildPowerZones(Activity $activity): array
    {
        $zoneSeconds = [
            1 => max(0.0, (float) ($activity->power_zone_1_seconds ?? 0.0)),
            2 => max(0.0, (float) ($activity->power_zone_2_seconds ?? 0.0)),
            3 => max(0.0, (float) ($activity->power_zone_3_seconds ?? 0.0)),
            4 => max(0.0, (float) ($activity->power_zone_4_seconds ?? 0.0)),
            5 => max(0.0, (float) ($activity->power_zone_5_seconds ?? 0.0)),
            6 => max(0.0, (float) ($activity->power_zone_6_seconds ?? 0.0)),
            7 => max(0.0, (float) ($activity->power_zone_7_seconds ?? 0.0)),
        ];

        $total = array_sum($zoneSeconds);

        if ($total <= 0.0) {
            return [];
        }

        $result = [];

        foreach ($zoneSeconds as $zone => $seconds) {
            if ($zone > 5 && $seconds <= 0.0 && $activity->sport_category === 'running') {
                continue;
            }

            $result[] = [
                'zone' => $zone,
                'seconds' => round($seconds, 1),
                'pct' => round(($seconds / $total) * 100.0, 1),
            ];
        }

        return $result;
    }

    /**
     * Compact km splits into <= 30 rows using a dynamic block size (>= 5 km when > 30 splits)
     * so long rides/ultras (> 150 km) never silently drop trailing splits, and weight HR/power by split duration.
     *
     * @param  array<int|string, mixed>|null  $rawSplits
     * @return array<string, mixed>
     */
    private function compactKmSplits(?array $rawSplits): array
    {
        if (! is_array($rawSplits) || $rawSplits === []) {
            return ['grouped' => false, 'block_size_km' => 1, 'total_splits' => 0, 'rows' => []];
        }

        $splits = array_values(array_filter($rawSplits, 'is_array'));
        $total = count($splits);

        if ($total <= self::MAX_SPLIT_ROWS) {
            $rows = [];

            foreach ($splits as $index => $split) {
                $distanceM = is_numeric($split['distance_meters'] ?? null) ? (float) $split['distance_meters'] : null;
                $durationS = is_numeric($split['duration_seconds'] ?? null) ? (float) $split['duration_seconds'] : null;
                $avgSpeed = is_numeric($split['avg_speed'] ?? null) ? (float) $split['avg_speed'] : null;
                $pace = is_numeric($split['pace_seconds_per_km'] ?? null)
                    ? round((float) $split['pace_seconds_per_km'], 1)
                    : McpTelemetryHelper::mpsToSecPerKm($avgSpeed);

                $rows[] = [
                    'km' => is_numeric($split['km'] ?? null) ? (int) $split['km'] : ($index + 1),
                    'distance_km' => $distanceM !== null ? round($distanceM / 1000.0, 2) : null,
                    'duration_seconds' => $durationS !== null ? round($durationS, 1) : null,
                    'avg_pace_sec_per_km' => $pace,
                    'avg_speed_kmh' => McpTelemetryHelper::mpsToKmh($avgSpeed),
                    'avg_hr' => is_numeric($split['avg_hr'] ?? null) ? (int) round((float) $split['avg_hr']) : null,
                    'avg_power_w' => is_numeric($split['avg_power'] ?? null) ? round((float) $split['avg_power'], 1) : null,
                    'elevation_gain_m' => is_numeric($split['elevation_gain'] ?? null) ? round((float) $split['elevation_gain'], 1) : null,
                    'elevation_loss_m' => is_numeric($split['elevation_loss'] ?? null) ? round((float) $split['elevation_loss'], 1) : null,
                ];
            }

            return [
                'grouped' => false,
                'block_size_km' => 1,
                'total_splits' => $total,
                'rows' => $rows,
            ];
        }

        $blockSize = max(self::MIN_GROUPED_SPLIT_BLOCK_KM, (int) ceil($total / self::MAX_SPLIT_ROWS));
        $groupedRows = [];

        foreach (array_chunk($splits, $blockSize) as $chunkIdx => $chunk) {
            $startKm = ($chunkIdx * $blockSize) + 1;
            $endKm = $startKm + count($chunk) - 1;
            $distM = 0.0;
            $durS = 0.0;
            $elevGain = 0.0;
            $elevLoss = 0.0;
            $hrWeightedSum = 0.0;
            $hrWeight = 0.0;
            $powerWeightedSum = 0.0;
            $powerWeight = 0.0;

            foreach ($chunk as $split) {
                $splitDist = is_numeric($split['distance_meters'] ?? null) ? (float) $split['distance_meters'] : 0.0;
                $splitDur = is_numeric($split['duration_seconds'] ?? null) ? (float) $split['duration_seconds'] : 0.0;
                $weight = $splitDur > 0.0 ? $splitDur : 1.0;

                $distM += $splitDist;
                $durS += $splitDur;
                $elevGain += is_numeric($split['elevation_gain'] ?? null) ? (float) $split['elevation_gain'] : 0.0;
                $elevLoss += is_numeric($split['elevation_loss'] ?? null) ? (float) $split['elevation_loss'] : 0.0;

                if (is_numeric($split['avg_hr'] ?? null)) {
                    $hrWeightedSum += ((float) $split['avg_hr']) * $weight;
                    $hrWeight += $weight;
                }

                if (is_numeric($split['avg_power'] ?? null)) {
                    $powerWeightedSum += ((float) $split['avg_power']) * $weight;
                    $powerWeight += $weight;
                }
            }

            $avgSpeedMps = ($durS > 0.0 && $distM > 0.0) ? ($distM / $durS) : null;

            $groupedRows[] = [
                'km_range' => "{$startKm}-{$endKm}",
                'distance_km' => round($distM / 1000.0, 2),
                'duration_seconds' => round($durS, 1),
                'avg_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($avgSpeedMps),
                'avg_speed_kmh' => McpTelemetryHelper::mpsToKmh($avgSpeedMps),
                'avg_hr' => $hrWeight > 0.0 ? (int) round($hrWeightedSum / $hrWeight) : null,
                'avg_power_w' => $powerWeight > 0.0 ? round($powerWeightedSum / $powerWeight, 1) : null,
                'elevation_gain_m' => round($elevGain, 1),
                'elevation_loss_m' => round($elevLoss, 1),
            ];
        }

        return [
            'grouped' => true,
            'block_size_km' => $blockSize,
            'total_splits' => $total,
            'rows' => $groupedRows,
        ];
    }

    /**
     * @param  array<int|string, mixed>|null  $rawLaps
     * @return array<string, mixed>
     */
    private function compactLaps(?array $rawLaps): array
    {
        if (! is_array($rawLaps) || $rawLaps === []) {
            return ['total_laps' => 0, 'truncated' => false, 'rows' => []];
        }

        $laps = array_values(array_filter($rawLaps, 'is_array'));
        $total = count($laps);
        $sliced = array_slice($laps, 0, self::MAX_LAPS);

        $rows = [];

        foreach ($sliced as $index => $lap) {
            $distanceM = is_numeric($lap['distance_meters'] ?? $lap['distance'] ?? null)
                ? (float) ($lap['distance_meters'] ?? $lap['distance'])
                : null;
            $durationS = is_numeric($lap['duration_seconds'] ?? $lap['duration'] ?? null)
                ? (float) ($lap['duration_seconds'] ?? $lap['duration'])
                : null;
            $elapsedS = is_numeric($lap['elapsed_seconds'] ?? null)
                ? (float) $lap['elapsed_seconds']
                : null;
            $startTime = is_numeric($lap['start_time'] ?? $lap['start_time_seconds'] ?? null)
                ? (float) ($lap['start_time'] ?? $lap['start_time_seconds'])
                : null;
            $avgSpeed = is_numeric($lap['avg_speed'] ?? null)
                ? (float) $lap['avg_speed']
                : (($distanceM !== null && $durationS !== null && $durationS > 0.0) ? ($distanceM / $durationS) : null);

            $rows[] = array_filter([
                'lap_index' => $index + 1,
                'start_time_seconds' => $startTime !== null ? round($startTime, 1) : null,
                'distance_km' => $distanceM !== null ? round($distanceM / 1000.0, 2) : null,
                'duration_seconds' => $durationS !== null ? round($durationS, 1) : null,
                'elapsed_seconds' => $elapsedS !== null ? round($elapsedS, 1) : null,
                'avg_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($avgSpeed),
                'avg_speed_kmh' => McpTelemetryHelper::mpsToKmh($avgSpeed),
                'avg_hr' => is_numeric($lap['avg_hr'] ?? null) ? (int) round((float) $lap['avg_hr']) : null,
                'max_hr' => is_numeric($lap['max_hr'] ?? null) ? (int) round((float) $lap['max_hr']) : null,
                'avg_cadence' => is_numeric($lap['avg_cadence'] ?? null) ? round((float) $lap['avg_cadence'], 1) : null,
                'avg_power_w' => is_numeric($lap['avg_power'] ?? null) ? round((float) $lap['avg_power'], 1) : null,
                'elevation_gain_m' => is_numeric($lap['elevation_gain'] ?? null) ? round((float) $lap['elevation_gain'], 1) : null,
                'intensity' => is_string($lap['intensity'] ?? null) ? $lap['intensity'] : null,
                'wkt_step_index' => is_numeric($lap['wkt_step_index'] ?? null) ? (int) $lap['wkt_step_index'] : null,
                'execution_score' => is_numeric($lap['execution_score'] ?? null) ? (int) round((float) $lap['execution_score']) : null,
                'avg_gct_ms' => is_numeric($lap['avg_ground_contact_time'] ?? null) ? round((float) $lap['avg_ground_contact_time'], 1) : null,
                'avg_vertical_ratio_pct' => is_numeric($lap['avg_vertical_ratio'] ?? null) ? round((float) $lap['avg_vertical_ratio'], 2) : null,
            ], static fn (mixed $v, string $k): bool => $v !== null || in_array($k, [
                'lap_index',
                'start_time_seconds',
                'distance_km',
                'duration_seconds',
                'elapsed_seconds',
                'avg_pace_sec_per_km',
                'avg_speed_kmh',
                'avg_hr',
                'max_hr',
                'avg_power_w',
                'elevation_gain_m',
            ], true), ARRAY_FILTER_USE_BOTH);
        }

        return [
            'total_laps' => $total,
            'truncated' => $total > self::MAX_LAPS,
            'rows' => $rows,
        ];
    }

    /**
     * Compact FIT MSG 312 workout intervals (warmup, active, recovery, rest, cooldown).
     *
     * @param  array<int|string, mixed>|null  $rawIntervals
     * @return array<string, mixed>|null
     */
    private function compactWorkoutIntervals(?array $rawIntervals): ?array
    {
        if (! is_array($rawIntervals) || $rawIntervals === []) {
            return null;
        }

        $intervals = array_values(array_filter($rawIntervals, 'is_array'));
        $total = count($intervals);

        if ($total === 0) {
            return null;
        }

        $rows = [];

        foreach (array_slice($intervals, 0, self::MAX_LAPS) as $index => $iv) {
            $distM = is_numeric($iv['distance_meters'] ?? null) ? (float) $iv['distance_meters'] : null;
            $durS = is_numeric($iv['duration_seconds'] ?? null) ? (float) $iv['duration_seconds'] : null;
            $avgSpeed = is_numeric($iv['avg_speed'] ?? null) ? (float) $iv['avg_speed'] : null;
            $gapSpeed = is_numeric($iv['avg_gap_speed'] ?? null) ? (float) $iv['avg_gap_speed'] : null;

            $rows[] = array_filter([
                'index' => $index + 1,
                'type' => is_string($iv['type'] ?? $iv['split_type'] ?? null) ? (string) ($iv['type'] ?? $iv['split_type']) : null,
                'distance_km' => $distM !== null ? round($distM / 1000.0, 3) : null,
                'duration_seconds' => $durS !== null ? round($durS, 1) : null,
                'avg_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($avgSpeed),
                'avg_gap_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($gapSpeed),
                'avg_hr' => is_numeric($iv['avg_hr'] ?? null) ? (int) round((float) $iv['avg_hr']) : null,
                'max_hr' => is_numeric($iv['max_hr'] ?? null) ? (int) round((float) $iv['max_hr']) : null,
                'avg_power_w' => is_numeric($iv['avg_power'] ?? null) ? round((float) $iv['avg_power'], 1) : null,
                'normalized_power_w' => is_numeric($iv['normalized_power'] ?? null) ? round((float) $iv['normalized_power'], 1) : null,
                'avg_cadence' => is_numeric($iv['avg_cadence'] ?? null) ? round((float) $iv['avg_cadence'], 1) : null,
                'avg_gct_ms' => is_numeric($iv['avg_ground_contact_time'] ?? null) ? round((float) $iv['avg_ground_contact_time'], 1) : null,
                'avg_vertical_ratio_pct' => is_numeric($iv['avg_vertical_ratio'] ?? null) ? round((float) $iv['avg_vertical_ratio'], 2) : null,
            ], static fn (mixed $v): bool => $v !== null);
        }

        return [
            'total_intervals' => $total,
            'truncated' => $total > self::MAX_LAPS,
            'rows' => $rows,
        ];
    }

    /**
     * Summarize paved vs. unpaved distance from FIT surface segments.
     *
     * @param  array<int|string, mixed>|null  $rawSurface
     * @return array<string, mixed>|null
     */
    private function buildSurfaceSummary(Activity $activity, ?array $rawSurface): ?array
    {
        $segments = is_array($rawSurface) ? array_values(array_filter($rawSurface, 'is_array')) : [];

        if ($segments === [] && $activity->unpaved_pct === null) {
            return null;
        }

        $pavedM = 0.0;
        $unpavedM = 0.0;

        foreach ($segments as $seg) {
            $dist = is_numeric($seg['distance_meters'] ?? null) ? (float) $seg['distance_meters'] : 0.0;
            $type = strtolower((string) ($seg['surface'] ?? $seg['surface_type'] ?? $seg['type'] ?? ''));

            if ($type === 'unpaved') {
                $unpavedM += $dist;
            } elseif ($type === 'paved') {
                $pavedM += $dist;
            }
        }

        $totalM = $pavedM + $unpavedM;
        $computedUnpavedPct = $totalM > 0.0 ? round(($unpavedM / $totalM) * 100.0, 1) : null;

        return [
            'segment_count' => count($segments),
            'paved_km' => $totalM > 0.0 ? round($pavedM / 1000.0, 2) : null,
            'unpaved_km' => $totalM > 0.0 ? round($unpavedM / 1000.0, 2) : null,
            'unpaved_pct' => $activity->unpaved_pct !== null ? round($activity->unpaved_pct, 1) : $computedUnpavedPct,
        ];
    }

    /**
     * Extract coaching-relevant FIT MSG 21 events (2-min recovery HR, performance condition, pace alerts).
     *
     * @param  array<int|string, mixed>|null  $rawEvents
     * @return array<string, mixed>|null
     */
    private function compactFitEvents(?array $rawEvents): ?array
    {
        if (! is_array($rawEvents) || $rawEvents === []) {
            return null;
        }

        $recoveryHr = [];
        $perfCondition = [];
        $paceAlerts = 0;

        foreach ($rawEvents as $ev) {
            if (! is_array($ev)) {
                continue;
            }

            $type = strtolower((string) ($ev['type'] ?? $ev['event'] ?? ''));

            if (str_contains($type, 'recovery_hr')) {
                $recoveryHr[] = array_filter([
                    'time_s' => is_numeric($ev['time'] ?? $ev['elapsed_seconds'] ?? null) ? round((float) ($ev['time'] ?? $ev['elapsed_seconds']), 1) : null,
                    'hr_bpm' => is_numeric($ev['value'] ?? $ev['hr'] ?? null) ? (int) round((float) ($ev['value'] ?? $ev['hr'])) : null,
                ], static fn (mixed $v): bool => $v !== null);
            } elseif (str_contains($type, 'performance_condition')) {
                $perfCondition[] = array_filter([
                    'time_s' => is_numeric($ev['time'] ?? $ev['elapsed_seconds'] ?? null) ? round((float) ($ev['time'] ?? $ev['elapsed_seconds']), 1) : null,
                    'value' => is_numeric($ev['value'] ?? null) ? round((float) $ev['value'], 1) : null,
                ], static fn (mixed $v): bool => $v !== null);
            } elseif (str_contains($type, 'alert') || str_contains($type, 'target')) {
                $paceAlerts++;
            }
        }

        if ($recoveryHr === [] && $perfCondition === [] && $paceAlerts === 0) {
            return null;
        }

        return [
            'recovery_hr_events' => $recoveryHr,
            'performance_condition_events' => $perfCondition,
            'target_alert_count' => $paceAlerts,
        ];
    }

    /**
     * Compact connected devices & sensors (identifies chest strap vs wrist OHR, power meter, battery/ANT+ health).
     *
     * @param  array<int|string, mixed>|null  $rawDevices
     * @return list<array<string, mixed>>|null
     */
    private function compactDevices(?array $rawDevices): ?array
    {
        if (! is_array($rawDevices) || $rawDevices === []) {
            return null;
        }

        $items = [];

        foreach (array_slice(array_values(array_filter($rawDevices, 'is_array')), 0, 12) as $dev) {
            $items[] = array_filter([
                'device_type' => is_string($dev['device_type'] ?? $dev['type'] ?? null) ? (string) ($dev['device_type'] ?? $dev['type']) : null,
                'name' => is_string($dev['name'] ?? $dev['product_name'] ?? null) ? (string) ($dev['name'] ?? $dev['product_name']) : null,
                'manufacturer' => is_string($dev['manufacturer'] ?? null) ? $dev['manufacturer'] : null,
                'serial_number' => isset($dev['serial_number']) && is_scalar($dev['serial_number']) ? (string) $dev['serial_number'] : null,
                'battery_status' => is_string($dev['battery_status'] ?? null) ? $dev['battery_status'] : null,
                'battery_voltage' => is_numeric($dev['battery_voltage'] ?? null) ? round((float) $dev['battery_voltage'], 2) : null,
                'dropout_pct' => is_numeric($dev['dropout_pct'] ?? null) ? round((float) $dev['dropout_pct'], 2) : null,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');
        }

        $items = array_values(array_filter($items, static fn (array $row): bool => $row !== []));

        return $items !== [] ? $items : null;
    }

    /**
     * Load same-day health and pre-activity readiness (evaluated strictly before the activity started).
     *
     * @return array<string, mixed>
     */
    private function loadSameDayHealth(Activity $activity): array
    {
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $todayStr = $today->format('Y-m-d');
        $activityDateStr = $activity->started_at_local->format('Y-m-d');
        $activityDate = CarbonImmutable::createFromFormat('!Y-m-d', $activityDateStr, $timezone) ?? $today;
        $activityStart = CarbonImmutable::parse($activity->started_at_local->format('Y-m-d H:i:s'), $timezone);

        $daily = $this->healthSources->applyScope(DailyMetric::query(), 'daily_metrics')
            ->where('calendar_date', $activityDateStr)
            ->orderByDesc('id')
            ->first();

        $sleep = $this->healthSources->applyScope(SleepRecord::query(), 'sleep')
            ->where('calendar_date', $activityDateStr)
            ->orderByDesc('id')
            ->first();

        $hrv = $this->healthSources->applyScope(HrvRecord::query(), 'hrv')
            ->where('calendar_date', $activityDateStr)
            ->orderByDesc('id')
            ->first();

        $readiness = $this->readiness->forDate(
            selectedDate: $activityDate,
            today: $today,
            dailyMetric: $daily,
            sleepRecord: $sleep,
            hrvRecord: $hrv,
            timezone: $timezone,
            asOf: $activityStart,
        );

        $sleepCompletedBeforeActivity = $sleep !== null && (
            $sleep->sleep_end_local === null
            || CarbonImmutable::parse($sleep->sleep_end_local->format('Y-m-d H:i:s'), $timezone)->lessThanOrEqualTo($activityStart)
        );

        return [
            'date' => $activityDateStr,
            'readiness' => [
                'scope' => 'pre_activity',
                'evaluated_as_of' => $activityStart->format('Y-m-d H:i:s'),
                'score' => $readiness['score'],
                'level' => $readiness['level'],
                'recovery_hours' => $readiness['recoveryHours'],
                'excluded_same_day_daily_stress' => $daily?->avg_stress !== null,
                'excluded_post_activity_sleep' => $sleep !== null && ! $sleepCompletedBeforeActivity,
            ],
            'sleep' => $sleep !== null ? [
                'scope' => $sleepCompletedBeforeActivity ? 'pre_activity' : 'post_activity',
                'sleep_end_local' => $sleep->sleep_end_local?->format('Y-m-d H:i:s'),
                'sleep_hours' => $sleep->sleep_seconds !== null ? round($sleep->sleep_seconds / 3600.0, 2) : null,
                'sleep_score' => $sleep->sleep_score,
                'sleep_efficiency_pct' => $sleep->efficiencyPct(),
            ] : null,
            'hrv' => $hrv !== null ? [
                'scope' => 'same_day_overnight',
                'last_night_avg' => $hrv->last_night_avg,
                'weekly_avg' => $hrv->weekly_avg,
                'status' => $hrv->status,
            ] : null,
            'daily' => $daily !== null ? [
                'scope' => 'full_day_summary',
                'resting_hr' => $daily->resting_hr,
                'avg_stress' => $daily->avg_stress,
                'body_battery_high' => $daily->body_battery_high,
                'is_travel_day' => $daily->isTravelDay($todayStr),
            ] : null,
        ];
    }

    /**
     * Batch-preload same-day health rows in 3 queries instead of 3*N for compare-activities.
     *
     * @param  list<Activity>  $activities
     * @return array<int, array{scope: 'pre_activity', evaluated_as_of: string, score: ?int, level: ?string}>
     */
    private function batchLoadPreActivityReadiness(array $activities): array
    {
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();

        $dates = array_values(array_unique(array_map(
            static fn (Activity $a): string => $a->started_at_local->format('Y-m-d'),
            $activities,
        )));

        $dailies = $this->healthSources->applyScope(DailyMetric::query(), 'daily_metrics')
            ->whereIn('calendar_date', $dates)
            ->orderBy('id')
            ->get()
            ->keyBy('calendar_date');

        $sleeps = $this->healthSources->applyScope(SleepRecord::query(), 'sleep')
            ->whereIn('calendar_date', $dates)
            ->orderBy('id')
            ->get()
            ->keyBy('calendar_date');

        $hrvs = $this->healthSources->applyScope(HrvRecord::query(), 'hrv')
            ->whereIn('calendar_date', $dates)
            ->orderBy('id')
            ->get()
            ->keyBy('calendar_date');

        $result = [];

        foreach ($activities as $activity) {
            $dateStr = $activity->started_at_local->format('Y-m-d');
            $activityDate = CarbonImmutable::createFromFormat('!Y-m-d', $dateStr, $timezone) ?? $today;
            $activityStart = CarbonImmutable::parse($activity->started_at_local->format('Y-m-d H:i:s'), $timezone);

            $readiness = $this->readiness->forDate(
                selectedDate: $activityDate,
                today: $today,
                dailyMetric: $dailies->get($dateStr),
                sleepRecord: $sleeps->get($dateStr),
                hrvRecord: $hrvs->get($dateStr),
                timezone: $timezone,
                asOf: $activityStart,
            );

            $result[$activity->id] = [
                'scope' => 'pre_activity',
                'evaluated_as_of' => $activityStart->format('Y-m-d H:i:s'),
                'score' => $readiness['score'],
                'level' => $readiness['level'],
            ];
        }

        return $result;
    }

    /**
     * Compare against the last 10 non-excluded peers matching sport_category, discipline, indoor/outdoor,
     * and ±30% distance without ever pooling power and speed EF bases.
     *
     * @param  array<string, mixed>|null  $derived
     * @return array<string, mixed>
     */
    private function buildPeerComparison(Activity $activity, ?array $derived): array
    {
        $query = Activity::query()
            ->leftJoin('activity_derived_metrics', 'activity_derived_metrics.activity_id', '=', 'activities.id')
            ->where('activities.id', '!=', $activity->id)
            ->where('activities.sport_category', $activity->sport_category)
            ->where('activities.is_indoor', $activity->is_indoor)
            ->where('activities.started_at_local', '<=', $activity->started_at_local->format('Y-m-d H:i:s'));

        $discipline = $activity->effectiveDiscipline();

        if ($discipline !== null) {
            $query->whereRaw('COALESCE(activities.discipline_override, activities.sport_discipline) = ?', [$discipline]);
        } else {
            $query->whereRaw('COALESCE(activities.discipline_override, activities.sport_discipline) IS NULL');
        }

        if ($activity->distance_meters > 0.0) {
            $query->whereBetween('activities.distance_meters', [
                $activity->distance_meters * 0.7,
                $activity->distance_meters * 1.3,
            ]);
        }

        /** @var list<stdClass> $peers */
        $peers = $query
            ->select([
                'activities.distance_meters',
                'activities.duration_seconds',
                'activities.avg_speed',
                'activities.avg_hr',
                'activities.avg_power',
                'activity_derived_metrics.efficiency_factor as adm_ef',
                'activity_derived_metrics.decoupling_metric as adm_metric',
                'activity_derived_metrics.decoupling_pct as adm_decoupling',
            ])
            ->orderByDesc('activities.started_at_local')
            ->orderByDesc('activities.id')
            ->limit(self::PEER_LIMIT)
            ->toBase()
            ->get()
            ->all();

        if ($peers === []) {
            return ['peer_count' => 0];
        }

        $activityEfBasis = is_array($derived) ? EfficiencyFactor::basis($derived['decoupling_metric'] ?? null) : null;
        $activityEf = is_array($derived) && is_numeric($derived['efficiency_factor'] ?? null)
            ? (float) $derived['efficiency_factor']
            : null;
        $activityDec = is_array($derived) && is_numeric($derived['decoupling_pct'] ?? null)
            ? (float) $derived['decoupling_pct']
            : null;

        // If the target activity lacks an EF basis, choose the dominant EF basis among peers so
        // power (W/bpm) and speed ((m/min)/bpm) are never pooled.
        $peerEfBasis = $activityEfBasis;

        if ($peerEfBasis === null) {
            $peerBases = [];

            foreach ($peers as $peer) {
                if (is_numeric($peer->adm_ef ?? null) && (float) $peer->adm_ef > 0.0) {
                    $peerBases[] = EfficiencyFactor::basis($peer->adm_metric ?? null);
                }
            }

            $peerEfBasis = EfficiencyFactor::dominantBasis($peerBases);
        }

        $distances = [];
        $speedsKmh = [];
        $hrs = [];
        $powers = [];
        $efs = [];
        $decs = [];

        foreach ($peers as $peer) {
            $distances[] = ((float) $peer->distance_meters) / 1000.0;

            if (is_numeric($peer->avg_speed ?? null) && (float) $peer->avg_speed > 0.0) {
                $speedsKmh[] = (float) $peer->avg_speed * 3.6;
            }

            if (is_numeric($peer->avg_hr ?? null) && (int) $peer->avg_hr > 0) {
                $hrs[] = (float) $peer->avg_hr;
            }

            if (is_numeric($peer->avg_power ?? null) && (float) $peer->avg_power > 0.0) {
                $powers[] = (float) $peer->avg_power;
            }

            if ($peerEfBasis !== null && is_numeric($peer->adm_ef ?? null) && (float) $peer->adm_ef > 0.0) {
                $basis = EfficiencyFactor::basis($peer->adm_metric ?? null);

                if ($basis === $peerEfBasis) {
                    $efs[] = (float) $peer->adm_ef;
                }
            }

            if (is_numeric($peer->adm_decoupling ?? null)) {
                $decs[] = (float) $peer->adm_decoupling;
            }
        }

        $peerAvgSpeed = $this->avg($speedsKmh, 2);
        $peerAvgHr = $this->avg($hrs, 1);
        $peerAvgPower = $this->avg($powers, 1);
        $peerAvgEf = $this->avg($efs, 3);
        $peerAvgDec = $this->avg($decs, 2);

        return [
            'peer_count' => count($peers),
            'peer_ef_basis' => $peerEfBasis,
            'peer_avg_distance_km' => $this->avg($distances, 2),
            'peer_avg_speed_kmh' => $peerAvgSpeed,
            'peer_avg_hr' => $peerAvgHr,
            'peer_avg_power_w' => $peerAvgPower,
            'peer_avg_ef' => $peerAvgEf,
            'peer_avg_decoupling_pct' => $peerAvgDec,
            'deltas_vs_peers' => [
                'speed_kmh' => $this->diffFloat(McpTelemetryHelper::mpsToKmh($activity->avg_speed), $peerAvgSpeed, 2),
                'hr' => $this->diffFloat($activity->avg_hr !== null ? (float) $activity->avg_hr : null, $peerAvgHr, 1),
                'power_w' => $this->diffFloat($activity->avg_power, $peerAvgPower, 1),
                'ef' => ($activityEfBasis !== null && $activityEfBasis === $peerEfBasis)
                    ? $this->diffFloat($activityEf, $peerAvgEf, 3)
                    : null,
                'decoupling_pct' => $this->diffFloat($activityDec, $peerAvgDec, 2),
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildMatchedRouteSummary(Activity $activity): ?array
    {
        $cluster = $activity->routeFingerprint?->cluster;

        if ($cluster === null) {
            return null;
        }

        return [
            'route_cluster_id' => $cluster->id,
            'name' => $cluster->displayName(),
            'place_label' => $cluster->place_label,
            'activity_count' => $cluster->activity_count,
            'distance_km' => round($cluster->distance_meters / 1000.0, 2),
            'elevation_gain_m' => $cluster->elevation_gain !== null ? round($cluster->elevation_gain, 1) : null,
            'is_loop' => $cluster->is_loop,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildSegmentHighlights(Activity $activity): array
    {
        $efforts = $activity->segmentEfforts
            ->sortBy([
                ['is_pr', 'desc'],
                ['rank', 'asc'],
                ['elevation_gain', 'desc'],
            ])
            ->take(self::MAX_SEGMENT_HIGHLIGHTS)
            ->values();

        $result = [];

        foreach ($efforts as $effort) {
            $segment = $effort->segment;

            $result[] = [
                'segment_id' => $effort->segment_id,
                'segment_name' => $segment->displayName(),
                'kind' => $segment->kind,
                'climb_category' => $segment->climb_category,
                'distance_km' => round($effort->distance_meters / 1000.0, 2),
                'elapsed_seconds' => round($effort->elapsed_seconds, 1),
                'avg_speed_kmh' => McpTelemetryHelper::mpsToKmh($effort->avg_speed),
                'avg_pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($effort->avg_speed),
                'elevation_gain_m' => $effort->elevation_gain !== null ? round($effort->elevation_gain, 1) : null,
                'avg_grade_pct' => $effort->avg_grade_pct !== null ? round($effort->avg_grade_pct, 1) : null,
                'avg_hr' => $effort->avg_hr,
                'avg_power_w' => $effort->avg_power !== null ? round($effort->avg_power, 1) : null,
                'rank' => $effort->rank,
                'is_pr' => $effort->is_pr,
            ];
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildBestEfforts(Activity $activity): array
    {
        $result = [];

        foreach ($activity->bestEfforts->where('is_excluded', false)->sortBy('distance_meters') as $effort) {
            $effectiveSec = $effort->effectiveSeconds();
            $speedMps = $effectiveSec > 0.0 ? ($effort->distance_meters / $effectiveSec) : null;

            $result[] = [
                'sport' => $effort->sport,
                'distance_key' => $effort->distance_key,
                'distance_km' => round($effort->distance_meters / 1000.0, 3),
                'effective_seconds' => round($effectiveSec, 1),
                'has_override' => $effort->override_seconds !== null,
                'source' => $effort->source,
                'pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($speedMps),
                'speed_kmh' => McpTelemetryHelper::mpsToKmh($speedMps),
                'avg_hr' => $effort->avg_hr,
            ];
        }

        return $result;
    }

    /**
     * Resolve slice boundaries before touching raw 1Hz stream points.
     *
     * Lap slicing uses FIT `start_time` (with `start_time_seconds` alias) and wall-clock
     * `elapsed_seconds` (falling back to `duration_seconds`), matching WorkoutExecutionCalculator
     * so pauses before or during laps never cause window drift.
     *
     * @param  array<int|string, mixed>|null  $rawLaps
     * @param  array{mode: 'full'|'lap'|'time'|'distance', lap_index: ?int, start: float, end: float}  $selectors
     * @return array{
     *     axis: 'full'|'time'|'distance',
     *     start: float,
     *     end: float,
     *     end_exclusive: bool,
     *     meta: array<string, mixed>
     * }
     */
    private function resolveSliceSpec(?array $rawLaps, array $selectors): array
    {
        if ($selectors['mode'] === 'lap' && $selectors['lap_index'] !== null) {
            $lapIndex = $selectors['lap_index'];
            $laps = is_array($rawLaps) ? array_values(array_filter($rawLaps, 'is_array')) : [];
            $lapCount = count($laps);

            if ($lapIndex < 1 || $lapIndex > $lapCount) {
                throw new InvalidArgumentException("lap_index {$lapIndex} is out of range (activity has {$lapCount} laps).");
            }

            $cursor = 0.0;
            $lapStart = 0.0;
            $lapEnd = 0.0;

            for ($i = 0; $i < $lapIndex; $i++) {
                $lap = $laps[$i];
                $rawStart = $lap['start_time'] ?? $lap['start_time_seconds'] ?? null;
                $start = is_numeric($rawStart) ? (float) $rawStart : $cursor;
                $rawElapsed = $lap['elapsed_seconds'] ?? $lap['duration_seconds'] ?? $lap['duration'] ?? 0.0;
                $elapsed = is_numeric($rawElapsed) ? max(0.0, (float) $rawElapsed) : 0.0;
                $end = $start + $elapsed;

                if ($i === $lapIndex - 1) {
                    $lapStart = $start;
                    $lapEnd = $end;
                }

                $cursor = $end;
            }

            $endExclusive = false;

            if ($lapIndex < $lapCount) {
                $nextLap = $laps[$lapIndex];
                $nextRawStart = $nextLap['start_time'] ?? $nextLap['start_time_seconds'] ?? null;

                if (is_numeric($nextRawStart)) {
                    $nextStart = (float) $nextRawStart;

                    if ($nextStart >= $lapStart && $nextStart <= $lapEnd) {
                        $lapEnd = $nextStart;
                        $endExclusive = true;
                    }
                }
            }

            return [
                'axis' => 'time',
                'start' => $lapStart,
                'end' => $lapEnd,
                'end_exclusive' => $endExclusive,
                'meta' => [
                    'mode' => 'lap',
                    'lap_index' => $lapIndex,
                    'start_seconds' => round($lapStart, 1),
                    'end_seconds' => round($lapEnd, 1),
                ],
            ];
        }

        if ($selectors['mode'] === 'time') {
            $start = $selectors['start'];
            $end = $selectors['end'];

            return [
                'axis' => 'time',
                'start' => $start,
                'end' => $end,
                'end_exclusive' => false,
                'meta' => [
                    'mode' => 'time',
                    'start_seconds' => round($start, 1),
                    'end_seconds' => is_finite($end) ? round($end, 1) : null,
                ],
            ];
        }

        if ($selectors['mode'] === 'distance') {
            $start = $selectors['start'];
            $end = $selectors['end'];

            return [
                'axis' => 'distance',
                'start' => $start,
                'end' => $end,
                'end_exclusive' => false,
                'meta' => [
                    'mode' => 'distance',
                    'start_distance_m' => round($start, 1),
                    'end_distance_m' => is_finite($end) ? round($end, 1) : null,
                ],
            ];
        }

        return [
            'axis' => 'full',
            'start' => 0.0,
            'end' => INF,
            'end_exclusive' => false,
            'meta' => ['mode' => 'full'],
        ];
    }

    /**
     * Slice and uniformly downsample a raw series (columnar or row-oriented) directly into at most
     * $maxPoints accumulators without materializing a full-length normalized point array.
     *
     * @param  array<int|string, mixed>  $rawSeries
     * @param  array{axis: 'full'|'time'|'distance', start: float, end: float, end_exclusive: bool, meta: array<string, mixed>}  $sliceSpec
     * @param  list<string>  $fields
     * @return array{0: list<array<string, ?float>>, 1: int, 2: int, 3: bool}
     */
    private function sliceAndDownsampleStream(
        array $rawSeries,
        array $sliceSpec,
        int $maxPoints,
        array $fields,
    ): array {
        $neededChannels = [];

        foreach ($fields as $field) {
            $channel = self::WINDOW_FIELD_CHANNELS[$field] ?? null;

            if ($channel !== null && ! in_array($channel, $neededChannels, true)) {
                $neededChannels[] = $channel;
            }
        }

        if (isset($rawSeries['time']) && is_array($rawSeries['time'])) {
            return $this->sliceAndDownsampleColumnar($rawSeries, $sliceSpec, $maxPoints, $fields, $neededChannels);
        }

        return $this->sliceAndDownsampleRows($rawSeries, $sliceSpec, $maxPoints, $fields, $neededChannels);
    }

    /**
     * @param  array<int|string, mixed>  $rawSeries
     * @param  array{axis: 'full'|'time'|'distance', start: float, end: float, end_exclusive: bool, meta: array<string, mixed>}  $sliceSpec
     * @param  list<string>  $fields
     * @param  list<string>  $neededChannels
     * @return array{0: list<array<string, ?float>>, 1: int, 2: int, 3: bool}
     */
    private function sliceAndDownsampleColumnar(
        array $rawSeries,
        array $sliceSpec,
        int $maxPoints,
        array $fields,
        array $neededChannels,
    ): array {
        $axis = $sliceSpec['axis'];
        $start = $sliceSpec['start'];
        $end = $sliceSpec['end'];
        $endExclusive = $sliceSpec['end_exclusive'];

        $rawTimeCol = is_array($rawSeries['time'] ?? null) ? $rawSeries['time'] : [];
        $times = array_is_list($rawTimeCol) ? $rawTimeCol : array_values($rawTimeCol);

        $rawDistCol = is_array($rawSeries['distance'] ?? null) ? $rawSeries['distance'] : [];
        $distances = array_is_list($rawDistCol) ? $rawDistCol : array_values($rawDistCol);

        $totalSourcePoints = 0;
        $windowCount = 0;
        $epochOffset = null;
        $firstMatchIdx = null;
        $lastMatchIdx = null;
        $timeCount = count($times);

        // Pass 1: O(1)-memory scan over time (and distance if needed) to count window points and locate bounds.
        for ($idx = 0; $idx < $timeCount; $idx++) {
            $rawTime = $times[$idx];

            if (is_bool($rawTime) || ! is_numeric($rawTime)) {
                continue;
            }

            $time = (float) $rawTime;

            if (! is_finite($time)) {
                continue;
            }

            if ($epochOffset === null) {
                $epochOffset = $time > 1_000_000_000.0 ? $time : 0.0;
            }

            $time = max(0.0, $time - $epochOffset);
            $totalSourcePoints++;

            $distance = $axis === 'distance' ? $this->toNullableFloat($distances[$idx] ?? null) : null;

            if (! $this->pointInSlice($axis, $time, $distance, $start, $end, $endExclusive)) {
                continue;
            }

            if ($firstMatchIdx === null) {
                $firstMatchIdx = $idx;
            }

            $lastMatchIdx = $idx;
            $windowCount++;
        }

        if ($windowCount === 0 || $firstMatchIdx === null || $lastMatchIdx === null) {
            return [[], $totalSourcePoints, 0, false];
        }

        $epoch = $epochOffset ?? 0.0;
        $needDistance = $axis === 'distance' || in_array('distance', $neededChannels, true);

        /** @var array<string, list<mixed>> $columns */
        $columns = [];

        foreach ($neededChannels as $ch) {
            if ($ch === 'time' || $ch === 'distance') {
                continue;
            }

            $rawCol = is_array($rawSeries[$ch] ?? null) ? $rawSeries[$ch] : [];
            $columns[$ch] = array_is_list($rawCol) ? $rawCol : array_values($rawCol);
        }

        $downsampled = $windowCount > $maxPoints;

        if (! $downsampled) {
            $formatted = [];

            for ($idx = $firstMatchIdx; $idx <= $lastMatchIdx; $idx++) {
                $rawTime = $times[$idx];

                if (is_bool($rawTime) || ! is_numeric($rawTime)) {
                    continue;
                }

                $time = (float) $rawTime;

                if (! is_finite($time)) {
                    continue;
                }

                $time = max(0.0, $time - $epoch);
                $distance = $needDistance ? $this->toNullableFloat($distances[$idx] ?? null) : null;

                if (! $this->pointInSlice($axis, $time, $distance, $start, $end, $endExclusive)) {
                    continue;
                }

                $point = [];

                foreach ($neededChannels as $ch) {
                    $point[$ch] = match ($ch) {
                        'time' => $time,
                        'distance' => $distance,
                        default => $this->toNullableFloat($columns[$ch][$idx] ?? null),
                    };
                }

                $formatted[] = $this->formatWindowPoint($point, $fields);
            }

            return [$formatted, $totalSourcePoints, $windowCount, false];
        }

        [$bucketSums, $bucketCounts] = $this->initBucketAccumulators($maxPoints, $neededChannels);
        $bucketSize = $windowCount / $maxPoints;
        $bucketIdx = 0;
        $bucketEnd = max(1, min($windowCount, (int) floor($bucketSize)));
        $matchedIdx = 0;

        // Pass 2: single streaming pass over matched index range into <= $maxPoints accumulators.
        for ($idx = $firstMatchIdx; $idx <= $lastMatchIdx; $idx++) {
            $rawTime = $times[$idx];

            if (is_bool($rawTime) || ! is_numeric($rawTime)) {
                continue;
            }

            $time = (float) $rawTime;

            if (! is_finite($time)) {
                continue;
            }

            $time = max(0.0, $time - $epoch);
            $distance = $needDistance ? $this->toNullableFloat($distances[$idx] ?? null) : null;

            if (! $this->pointInSlice($axis, $time, $distance, $start, $end, $endExclusive)) {
                continue;
            }

            while ($matchedIdx >= $bucketEnd && $bucketIdx + 1 < $maxPoints) {
                $bucketIdx++;
                $bucketEnd = ($bucketIdx + 1 === $maxPoints)
                    ? $windowCount
                    : max($bucketEnd + 1, min($windowCount, (int) floor(($bucketIdx + 1) * $bucketSize)));
            }

            foreach ($neededChannels as $ch) {
                $val = match ($ch) {
                    'time' => $time,
                    'distance' => $distance,
                    default => $this->toNullableFloat($columns[$ch][$idx] ?? null),
                };

                if ($val !== null) {
                    $bucketSums[$bucketIdx][$ch] += $val;
                    $bucketCounts[$bucketIdx][$ch]++;
                }
            }

            $matchedIdx++;
        }

        return [
            $this->finalizeBuckets($bucketSums, $bucketCounts, $maxPoints, $neededChannels, $fields),
            $totalSourcePoints,
            $windowCount,
            true,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $rawSeries
     * @param  array{axis: 'full'|'time'|'distance', start: float, end: float, end_exclusive: bool, meta: array<string, mixed>}  $sliceSpec
     * @param  list<string>  $fields
     * @param  list<string>  $neededChannels
     * @return array{0: list<array<string, ?float>>, 1: int, 2: int, 3: bool}
     */
    private function sliceAndDownsampleRows(
        array $rawSeries,
        array $sliceSpec,
        int $maxPoints,
        array $fields,
        array $neededChannels,
    ): array {
        $axis = $sliceSpec['axis'];
        $start = $sliceSpec['start'];
        $end = $sliceSpec['end'];
        $endExclusive = $sliceSpec['end_exclusive'];

        $isList = array_is_list($rawSeries);
        $totalSourcePoints = 0;
        $windowCount = 0;
        $epochOffset = null;
        $firstMatchIdx = null;
        $lastMatchIdx = null;

        // Pass 1: O(1)-memory scan over rows to count window points and locate bounds.
        foreach ($rawSeries as $idx => $row) {
            if (! is_array($row) || ! isset($row['time']) || is_bool($row['time']) || ! is_numeric($row['time'])) {
                continue;
            }

            $time = (float) $row['time'];

            if (! is_finite($time)) {
                continue;
            }

            if ($epochOffset === null) {
                $epochOffset = $time > 1_000_000_000.0 ? $time : 0.0;
            }

            $time = max(0.0, $time - $epochOffset);
            $totalSourcePoints++;

            $distance = $axis === 'distance' ? $this->toNullableFloat($row['distance'] ?? null) : null;

            if (! $this->pointInSlice($axis, $time, $distance, $start, $end, $endExclusive)) {
                continue;
            }

            if ($isList && is_int($idx)) {
                if ($firstMatchIdx === null) {
                    $firstMatchIdx = $idx;
                }

                $lastMatchIdx = $idx;
            }

            $windowCount++;
        }

        if ($windowCount === 0) {
            return [[], $totalSourcePoints, 0, false];
        }

        $epoch = $epochOffset ?? 0.0;
        $needDistance = $axis === 'distance' || in_array('distance', $neededChannels, true);
        $downsampled = $windowCount > $maxPoints;

        $bucketSums = [];
        $bucketCounts = [];
        $bucketSize = 1.0;
        $bucketIdx = 0;
        $bucketEnd = 1;
        $matchedIdx = 0;
        $formatted = [];

        if ($downsampled) {
            [$bucketSums, $bucketCounts] = $this->initBucketAccumulators($maxPoints, $neededChannels);
            $bucketSize = $windowCount / $maxPoints;
            $bucketEnd = max(1, min($windowCount, (int) floor($bucketSize)));
        }

        $processRow = function (mixed $row) use (
            $axis,
            $start,
            $end,
            $endExclusive,
            $epoch,
            $needDistance,
            $neededChannels,
            $fields,
            $downsampled,
            $maxPoints,
            $windowCount,
            $bucketSize,
            &$bucketSums,
            &$bucketCounts,
            &$bucketIdx,
            &$bucketEnd,
            &$matchedIdx,
            &$formatted,
        ): void {
            if (! is_array($row) || ! isset($row['time']) || is_bool($row['time']) || ! is_numeric($row['time'])) {
                return;
            }

            $time = (float) $row['time'];

            if (! is_finite($time)) {
                return;
            }

            $time = max(0.0, $time - $epoch);
            $distance = $needDistance ? $this->toNullableFloat($row['distance'] ?? null) : null;

            if (! $this->pointInSlice($axis, $time, $distance, $start, $end, $endExclusive)) {
                return;
            }

            if (! $downsampled) {
                $point = [];

                foreach ($neededChannels as $ch) {
                    $point[$ch] = $this->extractRowChannel($row, $ch, $time, $distance);
                }

                $formatted[] = $this->formatWindowPoint($point, $fields);

                return;
            }

            while ($matchedIdx >= $bucketEnd && $bucketIdx + 1 < $maxPoints) {
                $bucketIdx++;
                $bucketEnd = ($bucketIdx + 1 === $maxPoints)
                    ? $windowCount
                    : max($bucketEnd + 1, min($windowCount, (int) floor(($bucketIdx + 1) * $bucketSize)));
            }

            foreach ($neededChannels as $ch) {
                $val = $this->extractRowChannel($row, $ch, $time, $distance);

                if ($val !== null) {
                    $bucketSums[$bucketIdx][$ch] += $val;
                    $bucketCounts[$bucketIdx][$ch]++;
                }
            }

            $matchedIdx++;
        };

        // Pass 2: single streaming pass over matched rows into <= $maxPoints accumulators.
        if ($isList && $firstMatchIdx !== null) {
            for ($idx = $firstMatchIdx; $idx <= $lastMatchIdx; $idx++) {
                $processRow($rawSeries[$idx]);
            }
        } else {
            foreach ($rawSeries as $row) {
                $processRow($row);
            }
        }

        if ($downsampled) {
            $formatted = $this->finalizeBuckets($bucketSums, $bucketCounts, $maxPoints, $neededChannels, $fields);
        }

        return [$formatted, $totalSourcePoints, $windowCount, $downsampled];
    }

    /**
     * @param  array<int|string, mixed>  $row
     */
    private function extractRowChannel(array $row, string $channel, float $time, ?float $distance): ?float
    {
        return match ($channel) {
            'time' => $time,
            'distance' => $distance,
            'grade' => $this->toNullableFloat($row['grade'] ?? $row['grade_pct'] ?? null),
            'temperature' => $this->toNullableFloat($row['temperature'] ?? $row['temperature_c'] ?? null),
            default => $this->toNullableFloat($row[$channel] ?? null),
        };
    }

    /**
     * @param  list<string>  $channels
     * @return array{0: list<array<string, float>>, 1: list<array<string, int>>}
     */
    private function initBucketAccumulators(int $maxPoints, array $channels): array
    {
        $zeroSums = [];
        $zeroCounts = [];

        foreach ($channels as $ch) {
            $zeroSums[$ch] = 0.0;
            $zeroCounts[$ch] = 0;
        }

        $sums = [];
        $counts = [];

        for ($i = 0; $i < $maxPoints; $i++) {
            $sums[] = $zeroSums;
            $counts[] = $zeroCounts;
        }

        return [$sums, $counts];
    }

    /**
     * @param  list<array<string, float>>  $bucketSums
     * @param  list<array<string, int>>  $bucketCounts
     * @param  list<string>  $channels
     * @param  list<string>  $fields
     * @return list<array<string, ?float>>
     */
    private function finalizeBuckets(
        array $bucketSums,
        array $bucketCounts,
        int $maxPoints,
        array $channels,
        array $fields,
    ): array {
        $formatted = [];

        for ($b = 0; $b < $maxPoints; $b++) {
            $averaged = [];

            foreach ($channels as $ch) {
                $count = $bucketCounts[$b][$ch];
                $averaged[$ch] = $count > 0 ? ($bucketSums[$b][$ch] / $count) : null;
            }

            $formatted[] = $this->formatWindowPoint($averaged, $fields);
        }

        return $formatted;
    }

    /**
     * @param  'full'|'time'|'distance'  $axis
     */
    private function pointInSlice(
        string $axis,
        float $time,
        ?float $distance,
        float $start,
        float $end,
        bool $endExclusive,
    ): bool {
        if ($axis === 'full') {
            return true;
        }

        $value = $axis === 'time' ? $time : $distance;

        if ($value === null || $value < $start) {
            return false;
        }

        return $endExclusive ? $value < $end : $value <= $end;
    }

    /**
     * @return list<string>
     */
    private function resolveWindowFields(mixed $rawFields): array
    {
        if (! is_array($rawFields) || $rawFields === []) {
            return self::ALLOWED_WINDOW_FIELDS;
        }

        $selected = [];

        foreach ($rawFields as $field) {
            if (is_string($field) && in_array($field, self::ALLOWED_WINDOW_FIELDS, true) && ! in_array($field, $selected, true)) {
                $selected[] = $field;
            }
        }

        return $selected !== [] ? $selected : self::ALLOWED_WINDOW_FIELDS;
    }

    /**
     * @param  array<string, ?float>  $point
     * @param  list<string>  $fields
     * @return array<string, ?float>
     */
    private function formatWindowPoint(array $point, array $fields): array
    {
        $projected = [];

        foreach ($fields as $field) {
            $projected[$field] = match ($field) {
                'time_s' => ($point['time'] ?? null) !== null ? round($point['time'], 1) : null,
                'distance_m' => ($point['distance'] ?? null) !== null ? round($point['distance'], 1) : null,
                'speed_kmh' => McpTelemetryHelper::mpsToKmh($point['speed'] ?? null),
                'pace_sec_per_km' => McpTelemetryHelper::mpsToSecPerKm($point['speed'] ?? null),
                'gap_speed_kmh' => McpTelemetryHelper::mpsToKmh($point['gap_speed'] ?? null),
                'hr' => ($point['hr'] ?? null) !== null ? round($point['hr'], 1) : null,
                'power_w' => ($point['power'] ?? null) !== null ? round($point['power'], 1) : null,
                'altitude_m' => ($point['altitude'] ?? null) !== null ? round($point['altitude'], 1) : null,
                'cadence' => ($point['cadence'] ?? null) !== null ? round($point['cadence'], 1) : null,
                'grade_pct' => ($point['grade'] ?? null) !== null ? round($point['grade'], 1) : null,
                'temperature_c' => ($point['temperature'] ?? null) !== null ? round($point['temperature'], 1) : null,
                default => null,
            };
        }

        return $projected;
    }

    private function parseNonNegativeFinite(mixed $value, string $field): float
    {
        if (is_bool($value) || ! is_numeric($value)) {
            throw new InvalidArgumentException("{$field} must be a finite non-negative number.");
        }

        $float = (float) $value;

        if (! is_finite($float) || $float < 0.0) {
            throw new InvalidArgumentException("{$field} must be a finite non-negative number.");
        }

        return $float;
    }

    /**
     * @param  list<float>  $values
     */
    private function avg(array $values, int $precision): ?float
    {
        return $values !== [] ? round(array_sum($values) / count($values), $precision) : null;
    }

    private function diffFloat(?float $a, ?float $b, int $precision): ?float
    {
        return ($a !== null && $b !== null) ? round($a - $b, $precision) : null;
    }

    private function diffInt(?int $a, ?int $b): ?int
    {
        return ($a !== null && $b !== null) ? ($a - $b) : null;
    }

    private function toNullableFloat(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $float = (float) $value;

        return is_finite($float) ? $float : null;
    }
}
