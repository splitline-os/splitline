<?php

namespace App\Services\Activities;

use App\Models\Activity;
use App\Models\ActivityWeather;
use App\Models\BestEffort;
use App\Support\AppSettings;
use App\Support\SportRegistry;

/**
 * Builds side-by-side activity comparisons ("Ghost Pacer"):
 * headline KPI + weather + efficiency diffs, distance-, time-, or best-effort-window-aligned
 * interpolated telemetry and time-gap curves, and aligned kilometer/mile split diffs.
 *
 * @phpstan-import-type ComparisonCandidate from ActivityComparisonCandidateService
 * @phpstan-import-type CandidateFilterOptions from ActivityComparisonCandidateService
 * @phpstan-import-type CandidateSuggestionGroup from ActivityComparisonCandidateService
 *
 * @phpstan-type StreamPoint array{
 *     time: float,
 *     distance: ?float,
 *     speed: ?float,
 *     gap_speed: ?float,
 *     hr: ?float,
 *     power: ?float,
 *     altitude: ?float,
 *     cadence: ?float
 * }
 * @phpstan-type ComparisonWeather array{
 *     condition: string,
 *     icon: string,
 *     temperature_c: ?float,
 *     apparent_temperature_c: ?float,
 *     humidity_pct: ?int,
 *     wind_speed_kmh: ?float,
 *     headwind_pct: ?float,
 *     tailwind_pct: ?float,
 *     avg_effective_wind_kmh: ?float
 * }
 * @phpstan-type ComparisonDeltas array{
 *     duration_delta_s: ?float,
 *     moving_duration_delta_s: ?float,
 *     distance_delta_m: ?float,
 *     elevation_gain_delta_m: ?float,
 *     speed_delta: ?float,
 *     gap_speed_delta: ?float,
 *     hr_delta: ?int,
 *     max_hr_delta: ?int,
 *     power_delta: ?float,
 *     normalized_power_delta: ?float,
 *     cadence_delta: ?float,
 *     training_load_delta: ?float,
 *     tss_delta: ?float,
 *     calories_delta: ?int,
 *     efficiency_factor_delta: ?float,
 *     decoupling_pct_delta: ?float,
 *     temp_delta_c: ?float,
 *     wind_delta_kmh: ?float,
 *     effective_wind_delta_kmh: ?float
 * }
 * @phpstan-type ComparisonActivity array{
 *     id: int,
 *     name: string,
 *     started_at_local: string,
 *     sport_category: string,
 *     effective_discipline: ?string,
 *     is_indoor: bool,
 *     location_name: ?string,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     moving_duration_seconds: ?float,
 *     elevation_gain: ?float,
 *     avg_speed: ?float,
 *     avg_grade_adjusted_speed: ?float,
 *     avg_hr: ?int,
 *     max_hr: ?int,
 *     avg_power: ?float,
 *     normalized_power: ?float,
 *     avg_cadence: ?float,
 *     training_load: ?float,
 *     tss: ?float,
 *     calories: ?int,
 *     efficiency_factor: ?float,
 *     efficiency_basis: 'power'|'gap'|'speed'|null,
 *     power_ef_metric: 'np'|'avg'|null,
 *     decoupling_pct: ?float,
 *     decoupling_metric: ?string,
 *     decoupling_rating: ?string,
 *     pacing_strategy: ?string,
 *     has_streams: bool,
 *     is_baseline: bool,
 *     weather: ?ComparisonWeather,
 *     deltas: ?ComparisonDeltas
 * }
 * @phpstan-type SharedEffortOption array{
 *     key: string,
 *     label: string,
 *     distance_meters: float,
 *     can_slice: bool
 * }
 * @phpstan-type ActiveEffortEntry array{
 *     activity_id: int,
 *     effective_seconds: float,
 *     elapsed_seconds: float,
 *     has_override: bool,
 *     stream_elapsed_seconds: ?float,
 *     avg_speed_mps: ?float,
 *     avg_hr: ?int,
 *     efficiency_factor: ?float,
 *     elevation_delta: ?float,
 *     start_distance_meters: ?float,
 *     end_distance_meters: ?float,
 *     delta_seconds: ?float,
 *     hr_delta: ?int,
 *     efficiency_factor_delta: ?float
 * }
 * @phpstan-type ActiveEffortSummary array{
 *     key: string,
 *     label: string,
 *     distance_meters: float,
 *     can_align_streams: bool,
 *     entries: list<ActiveEffortEntry>
 * }
 * @phpstan-type AlignedSeriesSummary array{
 *     final_time_delta_seconds: ?float,
 *     final_distance_delta_meters: ?float
 * }
 * @phpstan-type AlignedTelemetrySeries array{
 *     activity_id: int,
 *     is_baseline: bool,
 *     has_stream: bool,
 *     elapsed_seconds: list<?float>,
 *     distance_meters: list<?float>,
 *     time_delta_seconds: list<?float>,
 *     distance_delta_meters: list<?float>,
 *     speed: list<?float>,
 *     gap_speed: list<?float>,
 *     hr: list<?float>,
 *     power: list<?float>,
 *     altitude: list<?float>,
 *     cadence: list<?float>,
 *     summary: AlignedSeriesSummary
 * }
 * @phpstan-type AlignedTelemetryPayload array{
 *     mode: 'distance'|'time'|'effort',
 *     can_align_distance: bool,
 *     axis_max: float,
 *     bins: list<float>,
 *     has_speed: bool,
 *     has_gap: bool,
 *     has_hr: bool,
 *     has_power: bool,
 *     has_altitude: bool,
 *     has_cadence: bool,
 *     series: list<AlignedTelemetrySeries>
 * }
 * @phpstan-type AlignedSplitEntry array{
 *     activity_id: int,
 *     distance_meters: ?float,
 *     duration_seconds: ?float,
 *     avg_speed: ?float,
 *     pace_seconds_per_km: ?float,
 *     gap_seconds_per_km: ?float,
 *     avg_hr: ?int,
 *     avg_power: ?float,
 *     elevation_gain: ?float,
 *     elevation_loss: ?float,
 *     elevation_delta: ?float,
 *     time_delta_seconds: ?float,
 *     time_delta_basis: 'duration'|'pace'|null,
 *     hr_delta: ?int,
 *     is_partial: bool
 * }
 * @phpstan-type AlignedSplitRow array{
 *     split_index: int,
 *     label: string,
 *     entries: list<AlignedSplitEntry>
 * }
 * @phpstan-type SplitSource array{
 *     km: int,
 *     distance_meters: ?float,
 *     duration_seconds: ?float,
 *     avg_speed: ?float,
 *     pace_seconds_per_km: ?float,
 *     gap_seconds_per_km: ?float,
 *     avg_hr: ?int,
 *     avg_power: ?float,
 *     elevation_gain: ?float,
 *     elevation_loss: ?float
 * }
 */
class ActivityComparisonService
{
    public const int MAX_ACTIVITIES = 3;

    public const int MAX_CANDIDATES = 40;

    public const int SAMPLE_BINS = 160;

    public const float METERS_PER_KM = 1000.0;

    public const float METERS_PER_MILE = 1609.344;

    /**
     * Splits shorter than this fraction of the split length are treated as partial.
     */
    private const float PARTIAL_SPLIT_RATIO = 0.95;

    /**
     * Trailing stream remainders shorter than this are dropped when building splits from streams.
     */
    private const float MIN_TRAILING_SPLIT_METERS = 100.0;

    public function __construct(
        private readonly AppSettings $settings,
        private readonly ActivityComparisonCandidateService $candidateService,
        private readonly SportRegistry $sports,
    ) {}

    /**
     * Parse requested activity IDs from comma-separated string, array, or integer.
     * Preserves requested order, deduplicates, and caps at MAX_ACTIVITIES.
     *
     * @return list<int>
     */
    public function parseIds(mixed $rawIds): array
    {
        $tokens = [];

        if (is_int($rawIds)) {
            $tokens[] = (string) $rawIds;
        } elseif (is_string($rawIds)) {
            $tokens = explode(',', $rawIds);
        } elseif (is_array($rawIds)) {
            foreach ($rawIds as $item) {
                if (is_int($item)) {
                    $tokens[] = (string) $item;
                } elseif (is_string($item)) {
                    foreach (explode(',', $item) as $part) {
                        $tokens[] = $part;
                    }
                }
            }
        }

        $ids = [];

        foreach ($tokens as $token) {
            $trimmed = trim($token);

            if ($trimmed === '' || ctype_digit($trimmed) === false) {
                continue;
            }

            $id = (int) $trimmed;

            if ($id <= 0 || in_array($id, $ids, true)) {
                continue;
            }

            $ids[] = $id;

            if (count($ids) >= self::MAX_ACTIVITIES) {
                break;
            }
        }

        return $ids;
    }

    /**
     * Normalize requested alignment axis.
     *
     * @return 'distance'|'time'|'effort'
     */
    public function normalizeAlign(mixed $align): string
    {
        return match ($align) {
            'time' => 'time',
            'effort' => 'effort',
            default => 'distance',
        };
    }

    /**
     * Build the full side-by-side comparison payload for up to 3 activities.
     *
     * @return array{
     *     align: 'distance'|'time'|'effort',
     *     requested_align: 'distance'|'time'|'effort',
     *     requested_effort: ?string,
     *     fallback_reason: ?string,
     *     selected_ids: list<int>,
     *     activities: list<ComparisonActivity>,
     *     candidates: list<ComparisonCandidate>,
     *     filter_options: CandidateFilterOptions,
     *     suggestions: list<CandidateSuggestionGroup>,
     *     shared_efforts: list<SharedEffortOption>,
     *     active_effort: ?ActiveEffortSummary,
     *     aligned: AlignedTelemetryPayload,
     *     split_unit: 'km'|'mi',
     *     splits: list<AlignedSplitRow>
     * }
     */
    public function compare(mixed $rawIds = null, mixed $align = 'distance', mixed $requestedEffort = null): array
    {
        $requestedIds = $this->parseIds($rawIds);
        $requestedAlign = $this->normalizeAlign($align);
        $normalizedEffort = is_string($requestedEffort) && trim($requestedEffort) !== ''
            ? trim($requestedEffort)
            : null;

        /** @var list<Activity> $activities */
        $activities = [];

        if ($requestedIds !== []) {
            $found = Activity::query()
                ->with([
                    'stream:id,activity_id,series,km_splits',
                    'weather',
                    'derivedMetrics',
                    'bestEfforts',
                    'routeFingerprint.cluster',
                ])
                ->whereIn('id', $requestedIds)
                ->get()
                ->keyBy('id');

            foreach ($requestedIds as $id) {
                $activity = $found->get($id);

                if ($activity instanceof Activity) {
                    $activities[] = $activity;
                }
            }
        }

        $selectedIds = array_map(
            static fn (Activity $activity): int => $activity->id,
            $activities,
        );

        /** @var array<int, list<StreamPoint>> $distanceStreams */
        $distanceStreams = [];
        /** @var array<int, list<StreamPoint>> $firstArrivalDistanceStreams */
        $firstArrivalDistanceStreams = [];
        /** @var array<int, list<StreamPoint>> $timeStreams */
        $timeStreams = [];
        /** @var array<int, bool> $hasStreams */
        $hasStreams = [];

        foreach ($activities as $activity) {
            $points = $this->normalizeSeries($activity->stream?->series);

            // Free the full-resolution raw series once normalised so up to three streams are not held twice.
            $activity->stream?->offsetUnset('series');

            $hasStreams[$activity->id] = count($points) >= 2;
            $distanceStreams[$activity->id] = $this->extractMonotonicPoints($points, 'distance', keepLastDuplicate: true);
            $firstArrivalDistanceStreams[$activity->id] = $this->extractMonotonicPoints($points, 'distance', keepLastDuplicate: false);
            $timeStreams[$activity->id] = $this->extractMonotonicPoints($points, 'time', keepLastDuplicate: true);

            unset($points);
        }

        $baseline = $activities[0] ?? null;
        [$efficiencyBasis, $powerEfMetric] = $this->resolveEfficiencyBasis($activities);
        $mappedActivities = [];

        foreach ($activities as $index => $activity) {
            $mappedActivities[] = $this->mapActivity(
                $activity,
                $index === 0 ? null : $baseline,
                $hasStreams[$activity->id],
                $efficiencyBasis,
                $powerEfMetric,
            );
        }

        $canAddMore = count($activities) < self::MAX_ACTIVITIES;
        $candidates = $canAddMore
            ? $this->candidateService->recentCandidates(
                $selectedIds,
                $baseline?->sport_category,
                self::MAX_CANDIDATES,
            )
            : [];
        $filterOptions = $canAddMore
            ? $this->candidateService->filterOptions($baseline, $selectedIds)
            : $this->candidateService->emptyFilterOptions();
        $suggestions = count($activities) < 2
            ? $this->candidateService->smartSuggestions($baseline, $selectedIds, $normalizedEffort)
            : [];

        [$sharedEfforts, $effortsByKey, $slicedByKey] = $this->resolveSharedEfforts(
            $activities,
            $firstArrivalDistanceStreams,
            $timeStreams,
        );

        unset($firstArrivalDistanceStreams);

        $activeEffortKey = null;
        /** @var array<int, list<StreamPoint>> $effortDistanceStreams */
        $effortDistanceStreams = [];
        $activeEffortSummary = null;
        $effortFallbackReason = null;

        if ($requestedAlign === 'effort' && count($activities) >= 2) {
            $candidateKey = $normalizedEffort;

            if ($candidateKey === null) {
                $firstSliceable = null;

                foreach ($sharedEfforts as $opt) {
                    if ($opt['can_slice']) {
                        $firstSliceable = $opt['key'];
                        break;
                    }
                }

                $candidateKey = $firstSliceable ?? ($sharedEfforts[0]['key'] ?? null);
            }

            if ($candidateKey !== null && isset($effortsByKey[$candidateKey])) {
                $matchedEfforts = $effortsByKey[$candidateKey];
                $slicedForKey = $slicedByKey[$candidateKey] ?? [];
                $baselineId = $activities[0]->id;
                $canAlignEffortStreams = isset($slicedForKey[$baselineId]) && count($slicedForKey) >= 2;

                if ($canAlignEffortStreams) {
                    $activeEffortKey = $candidateKey;
                    $effortDistanceStreams = $slicedForKey;

                    if (count($slicedForKey) < count($activities)) {
                        $effortFallbackReason = 'partial_effort_window';
                    }
                } else {
                    $effortFallbackReason = 'missing_effort_window';
                }

                // Always build the saved Best-Effort summary even when stream slicing falls back.
                $activeEffortSummary = $this->buildActiveEffortSummary(
                    $candidateKey,
                    $activities,
                    $matchedEfforts,
                    $slicedForKey,
                    $canAlignEffortStreams,
                );
            } else {
                $effortFallbackReason = 'missing_shared_effort';
            }
        }

        unset($slicedByKey);

        $telemetryRequestedAlign = $requestedAlign === 'effort' && $activeEffortKey === null
            ? 'distance'
            : $requestedAlign;

        [$aligned, $telemetryFallbackReason] = $this->buildAlignedTelemetry(
            $activities,
            $activeEffortKey !== null ? $effortDistanceStreams : $distanceStreams,
            $timeStreams,
            $telemetryRequestedAlign,
        );

        $fallbackReason = $effortFallbackReason ?? $telemetryFallbackReason;
        $activeDistanceStreams = $aligned['mode'] === 'effort' ? $effortDistanceStreams : $distanceStreams;
        $splitUnit = $this->resolveSplitUnit($activities, $activeDistanceStreams);
        $splits = $this->buildAlignedSplits(
            $activities,
            $activeDistanceStreams,
            $splitUnit,
            $aligned['mode'] === 'effort',
        );

        return [
            'align' => $aligned['mode'],
            'requested_align' => $requestedAlign,
            'requested_effort' => $activeEffortKey ?? $activeEffortSummary['key'] ?? $normalizedEffort,
            'fallback_reason' => $fallbackReason,
            'selected_ids' => $selectedIds,
            'activities' => $mappedActivities,
            'candidates' => $candidates,
            'filter_options' => $filterOptions,
            'suggestions' => $suggestions,
            'shared_efforts' => $sharedEfforts,
            'active_effort' => $activeEffortSummary,
            'aligned' => $aligned,
            'split_unit' => $splitUnit,
            'splits' => $splits,
        ];
    }

    /**
     * Resolve a single comparable Efficiency Factor basis across all selected activities so deltas
     * never mix W/bpm with m/min/bpm, or Normalized Power with Average Power.
     *
     * @param  list<Activity>  $activities
     * @return array{0: 'power'|'gap'|'speed'|null, 1: 'np'|'avg'|null}
     */
    private function resolveEfficiencyBasis(array $activities): array
    {
        if ($activities === []) {
            return [null, null];
        }

        $baseline = $activities[0];
        $allHaveNpHr = true;
        $allHaveAvgPowerHr = true;
        $anyHasNpHr = false;
        $anyHasAvgPowerHr = false;
        $allHaveGapHr = true;
        $anyHasSpeedHr = false;

        foreach ($activities as $activity) {
            $hasHr = $activity->avg_hr !== null && $activity->avg_hr > 0;
            $hasNpHr = $hasHr && $activity->normalized_power !== null && $activity->normalized_power > 0.0;
            $hasAvgPowerHr = $hasHr && $activity->avg_power !== null && $activity->avg_power > 0.0;
            $hasGapHr = $hasHr && $activity->avg_grade_adjusted_speed !== null && $activity->avg_grade_adjusted_speed > 0.0;
            $hasSpeedHr = $hasHr && $activity->avg_speed !== null && $activity->avg_speed > 0.0;

            $allHaveNpHr = $allHaveNpHr && $hasNpHr;
            $allHaveAvgPowerHr = $allHaveAvgPowerHr && $hasAvgPowerHr;
            $anyHasNpHr = $anyHasNpHr || $hasNpHr;
            $anyHasAvgPowerHr = $anyHasAvgPowerHr || $hasAvgPowerHr;
            $allHaveGapHr = $allHaveGapHr && $hasGapHr;
            $anyHasSpeedHr = $anyHasSpeedHr || $hasSpeedHr;
        }

        if ($baseline->sport_category === 'biking') {
            if ($allHaveNpHr) {
                return ['power', 'np'];
            }

            if ($allHaveAvgPowerHr) {
                return ['power', 'avg'];
            }
        }

        if ($allHaveGapHr) {
            return ['gap', null];
        }

        if ($anyHasSpeedHr) {
            return ['speed', null];
        }

        if ($anyHasNpHr) {
            return ['power', $allHaveNpHr ? 'np' : ($allHaveAvgPowerHr ? 'avg' : 'np')];
        }

        if ($anyHasAvgPowerHr) {
            return ['power', 'avg'];
        }

        return [null, null];
    }

    /**
     * Compute activity Efficiency Factor on the shared comparison basis.
     *
     * @param  'power'|'gap'|'speed'|null  $basis
     * @param  'np'|'avg'|null  $powerMetric
     */
    private function computeEfficiencyFactor(Activity $activity, ?string $basis, ?string $powerMetric): ?float
    {
        if ($basis === null || $activity->avg_hr === null || $activity->avg_hr <= 0) {
            return null;
        }

        if ($basis === 'power') {
            $power = $powerMetric === 'np' ? $activity->normalized_power : $activity->avg_power;

            if ($power === null || $power <= 0.0) {
                return null;
            }

            return round($power / $activity->avg_hr, 3);
        }

        $speed = $basis === 'gap' ? $activity->avg_grade_adjusted_speed : $activity->avg_speed;

        if ($speed === null || $speed <= 0.0) {
            return null;
        }

        return round(($speed * 60.0) / $activity->avg_hr, 3);
    }

    /**
     * @param  'power'|'gap'|'speed'|null  $efficiencyBasis
     * @param  'np'|'avg'|null  $powerEfMetric
     * @return ComparisonActivity
     */
    private function mapActivity(
        Activity $activity,
        ?Activity $baseline,
        bool $hasStreams,
        ?string $efficiencyBasis,
        ?string $powerEfMetric,
    ): array {
        $weather = $this->mapWeather($activity->weather);
        $derived = $activity->derivedMetrics;
        $ef = $this->computeEfficiencyFactor($activity, $efficiencyBasis, $powerEfMetric);
        $baseEf = $baseline !== null ? $this->computeEfficiencyFactor($baseline, $efficiencyBasis, $powerEfMetric) : null;
        $deltas = $baseline !== null
            ? $this->computeDeltas($activity, $baseline, $ef, $baseEf)
            : null;

        return [
            'id' => $activity->id,
            'name' => $activity->name,
            'started_at_local' => $activity->started_at_local->format('Y-m-d H:i:s'),
            'sport_category' => $activity->sport_category,
            'effective_discipline' => $activity->effectiveDiscipline(),
            'is_indoor' => $activity->is_indoor,
            'location_name' => $activity->location_name,
            'distance_meters' => $activity->distance_meters,
            'duration_seconds' => $activity->duration_seconds,
            'moving_duration_seconds' => $activity->moving_duration_seconds,
            'elevation_gain' => $activity->elevation_gain,
            'avg_speed' => $activity->avg_speed,
            'avg_grade_adjusted_speed' => $activity->avg_grade_adjusted_speed,
            'avg_hr' => $activity->avg_hr,
            'max_hr' => $activity->max_hr,
            'avg_power' => $activity->avg_power,
            'normalized_power' => $activity->normalized_power,
            'avg_cadence' => $activity->avg_cadence,
            'training_load' => $activity->training_load,
            'tss' => $activity->tss,
            'calories' => $activity->calories,
            'efficiency_factor' => $ef,
            'efficiency_basis' => $ef !== null ? $efficiencyBasis : null,
            'power_ef_metric' => $ef !== null && $efficiencyBasis === 'power' ? $powerEfMetric : null,
            'decoupling_pct' => $derived?->decoupling_pct !== null ? round($derived->decoupling_pct, 1) : null,
            'decoupling_metric' => $derived?->decoupling_metric,
            'decoupling_rating' => $derived?->decoupling_rating,
            'pacing_strategy' => $derived?->pacing_strategy,
            'has_streams' => $hasStreams,
            'is_baseline' => $baseline === null,
            'weather' => $weather,
            'deltas' => $deltas,
        ];
    }

    /**
     * @return ?ComparisonWeather
     */
    private function mapWeather(?ActivityWeather $weather): ?array
    {
        if ($weather === null) {
            return null;
        }

        return [
            'condition' => $weather->condition,
            'icon' => $weather->icon,
            'temperature_c' => $weather->temperature_c,
            'apparent_temperature_c' => $weather->apparent_temperature_c,
            'humidity_pct' => $weather->humidity_pct,
            'wind_speed_kmh' => $weather->wind_speed_kmh,
            'headwind_pct' => $weather->headwind_pct,
            'tailwind_pct' => $weather->tailwind_pct,
            'avg_effective_wind_kmh' => $weather->avg_effective_wind_kmh,
        ];
    }

    /**
     * @return ComparisonDeltas
     */
    private function computeDeltas(
        Activity $activity,
        Activity $baseline,
        ?float $efficiencyFactor,
        ?float $baselineEfficiencyFactor,
    ): array {
        $weather = $activity->weather;
        $baseWeather = $baseline->weather;
        $derived = $activity->derivedMetrics;
        $baseDerived = $baseline->derivedMetrics;

        $sameDecouplingMetric = $derived?->decoupling_metric !== null
            && $derived->decoupling_metric === $baseDerived?->decoupling_metric;

        return [
            'duration_delta_s' => round($activity->duration_seconds - $baseline->duration_seconds, 1),
            'moving_duration_delta_s' => $this->diffFloat($activity->moving_duration_seconds, $baseline->moving_duration_seconds, 1),
            'distance_delta_m' => round($activity->distance_meters - $baseline->distance_meters, 1),
            'elevation_gain_delta_m' => $this->diffFloat($activity->elevation_gain, $baseline->elevation_gain, 1),
            'speed_delta' => $this->diffFloat($activity->avg_speed, $baseline->avg_speed, 4),
            'gap_speed_delta' => $this->diffFloat($activity->avg_grade_adjusted_speed, $baseline->avg_grade_adjusted_speed, 4),
            'hr_delta' => $this->diffInt($activity->avg_hr, $baseline->avg_hr),
            'max_hr_delta' => $this->diffInt($activity->max_hr, $baseline->max_hr),
            'power_delta' => $this->diffFloat($activity->avg_power, $baseline->avg_power, 1),
            'normalized_power_delta' => $this->diffFloat($activity->normalized_power, $baseline->normalized_power, 1),
            'cadence_delta' => $this->diffFloat($activity->avg_cadence, $baseline->avg_cadence, 1),
            'training_load_delta' => $this->diffFloat($activity->training_load, $baseline->training_load, 1),
            'tss_delta' => $this->diffFloat($activity->tss, $baseline->tss, 1),
            'calories_delta' => $this->diffInt($activity->calories, $baseline->calories),
            'efficiency_factor_delta' => $this->diffFloat($efficiencyFactor, $baselineEfficiencyFactor, 3),
            'decoupling_pct_delta' => $sameDecouplingMetric
                ? $this->diffFloat($derived->decoupling_pct, $baseDerived->decoupling_pct, 1)
                : null,
            'temp_delta_c' => $this->diffFloat($weather?->temperature_c, $baseWeather?->temperature_c, 1),
            'wind_delta_kmh' => $this->diffFloat($weather?->wind_speed_kmh, $baseWeather?->wind_speed_kmh, 1),
            'effective_wind_delta_kmh' => $this->diffFloat($weather?->avg_effective_wind_kmh, $baseWeather?->avg_effective_wind_kmh, 1),
        ];
    }

    /**
     * Find canonical BestEffort distance keys present across every compared activity and pre-slice
     * eligible streams so callers know which shared efforts can align telemetry.
     *
     * @param  list<Activity>  $activities
     * @param  array<int, list<StreamPoint>>  $firstArrivalDistanceStreams
     * @param  array<int, list<StreamPoint>>  $timeStreams
     * @return array{
     *     0: list<SharedEffortOption>,
     *     1: array<string, array<int, BestEffort>>,
     *     2: array<string, array<int, list<StreamPoint>>>
     * }
     */
    private function resolveSharedEfforts(
        array $activities,
        array $firstArrivalDistanceStreams,
        array $timeStreams,
    ): array {
        if (count($activities) < 2) {
            return [[], [], []];
        }

        /** @var array<int, array<string, BestEffort>> $perActivity */
        $perActivity = [];

        foreach ($activities as $activity) {
            $boardKey = $this->sports->resolveBestEffortBoardKey($activity);

            if ($activity->is_indoor || $boardKey === null) {
                $perActivity[$activity->id] = [];

                continue;
            }

            $effortSports = $this->sports->bestEffortSportsFor($boardKey);

            if ($effortSports === []) {
                $perActivity[$activity->id] = [];

                continue;
            }

            $eligible = [];

            foreach ($activity->bestEfforts as $effort) {
                if ($effort->is_excluded || $effort->effectiveSeconds() <= 0.0) {
                    continue;
                }

                if (! in_array($effort->sport, $effortSports, true)) {
                    continue;
                }

                $effort->setRelation('activity', $activity);
                $eligible[] = $effort;
            }

            $canonical = $this->sports->deduplicateBestEfforts($eligible, $boardKey, $effortSports);
            $bestByKey = [];

            foreach ($canonical as $effort) {
                $bestByKey[$effort->distance_key] = $effort;
            }

            $perActivity[$activity->id] = $bestByKey;
        }

        $baselineId = $activities[0]->id;
        $baselineMap = $perActivity[$baselineId] ?? [];
        $sharedOptions = [];
        $effortsByKey = [];
        $slicedByKey = [];

        foreach ($baselineMap as $distanceKey => $baseEffort) {
            $matched = [$baselineId => $baseEffort];
            $allHave = true;

            for ($i = 1; $i < count($activities); $i++) {
                $otherId = $activities[$i]->id;

                if (! isset($perActivity[$otherId][$distanceKey])) {
                    $allHave = false;
                    break;
                }

                $matched[$otherId] = $perActivity[$otherId][$distanceKey];
            }

            if (! $allHave) {
                continue;
            }

            /** @var array<int, list<StreamPoint>> $slicedForKey */
            $slicedForKey = [];

            foreach ($activities as $activity) {
                $sliced = $this->sliceStreamForEffort(
                    $firstArrivalDistanceStreams[$activity->id] ?? [],
                    $timeStreams[$activity->id] ?? [],
                    $matched[$activity->id],
                );

                if (count($sliced) >= 2) {
                    $slicedForKey[$activity->id] = $sliced;
                }
            }

            $canSlice = isset($slicedForKey[$baselineId]) && count($slicedForKey) >= 2;

            $sharedOptions[] = [
                'key' => $distanceKey,
                'label' => BestEffort::distanceLabel($distanceKey),
                'distance_meters' => $baseEffort->distance_meters,
                'can_slice' => $canSlice,
            ];
            $effortsByKey[$distanceKey] = $matched;
            $slicedByKey[$distanceKey] = $slicedForKey;
        }

        usort(
            $sharedOptions,
            static fn (array $a, array $b): int => $b['distance_meters'] <=> $a['distance_meters'],
        );

        return [$sharedOptions, $effortsByKey, $slicedByKey];
    }

    /**
     * Slice an activity's first-arrival monotonic distance stream to a BestEffort's window and rebase
     * distance and time to 0. Bounds samples by `start_offset_seconds` + `elapsed_seconds` when present
     * so post-finish pauses never inflate effort time, and rejects materially truncated windows (< 95%).
     *
     * @param  list<StreamPoint>  $distancePoints
     * @param  list<StreamPoint>  $timePoints
     * @return list<StreamPoint>
     */
    private function sliceStreamForEffort(array $distancePoints, array $timePoints, BestEffort $effort): array
    {
        if (count($distancePoints) < 2) {
            return [];
        }

        // If time bounds exist, prefer the time-bounded slice so pauses before start or after finish are excluded.
        $workingPoints = $distancePoints;

        if ($effort->start_offset_seconds !== null && $effort->elapsed_seconds > 0.0) {
            $startT = $effort->start_offset_seconds;
            $endT = $effort->start_offset_seconds + $effort->elapsed_seconds;
            $minT = max(0.0, $startT - 2.0);
            $maxT = $endT + 2.0;

            $firstIdx = null;
            $lastIdx = null;
            $pointCount = count($distancePoints);

            for ($i = 0; $i < $pointCount; $i++) {
                $t = $distancePoints[$i]['time'];

                if ($t >= $minT && $t <= $maxT) {
                    $firstIdx ??= $i;
                    $lastIdx = $i;
                }
            }

            if ($firstIdx !== null && $lastIdx !== null) {
                if ($firstIdx > 0 && $distancePoints[$firstIdx]['time'] > $startT) {
                    $firstIdx--;
                }

                if ($lastIdx < $pointCount - 1 && $distancePoints[$lastIdx]['time'] < $endT) {
                    $lastIdx++;
                }

                $bounded = array_slice($distancePoints, $firstIdx, ($lastIdx - $firstIdx) + 1);

                if (count($bounded) >= 2) {
                    $workingPoints = $bounded;
                }
            }
        }

        $startDist = $effort->start_distance_meters;
        $endDist = $effort->end_distance_meters;

        if ($startDist === null || $endDist === null || $endDist <= $startDist) {
            if ($effort->start_offset_seconds === null || $effort->elapsed_seconds <= 0.0 || count($timePoints) < 2) {
                return [];
            }

            $startPt = $this->interpolatePointAtAxis($timePoints, $effort->start_offset_seconds, 'time');
            $endPt = $this->interpolatePointAtAxis($timePoints, $effort->start_offset_seconds + $effort->elapsed_seconds, 'time');
            $startDist = $startPt['distance'];
            $endDist = $endPt['distance'];

            if ($startDist === null || $endDist === null || $endDist <= $startDist) {
                return [];
            }
        }

        $streamMinDist = $workingPoints[0]['distance'] ?? 0.0;
        $streamMaxDist = $workingPoints[count($workingPoints) - 1]['distance'] ?? 0.0;

        if ($endDist <= $streamMinDist || $startDist >= $streamMaxDist) {
            // Retry against unbounded distance points in case stored offsets slightly drifted from distance coordinates.
            if ($workingPoints !== $distancePoints) {
                $workingPoints = $distancePoints;
                $streamMinDist = $workingPoints[0]['distance'] ?? 0.0;
                $streamMaxDist = $workingPoints[count($workingPoints) - 1]['distance'] ?? 0.0;
            }

            if ($endDist <= $streamMinDist || $startDist >= $streamMaxDist) {
                return [];
            }
        }

        $clampedStart = max($startDist, $streamMinDist);
        $clampedEnd = min($endDist, $streamMaxDist);
        $requiredSpan = max(self::MIN_TRAILING_SPLIT_METERS, $effort->distance_meters * self::PARTIAL_SPLIT_RATIO);

        if (($clampedEnd - $clampedStart) < $requiredSpan) {
            if ($workingPoints !== $distancePoints) {
                $workingPoints = $distancePoints;
                $streamMinDist = $workingPoints[0]['distance'] ?? 0.0;
                $streamMaxDist = $workingPoints[count($workingPoints) - 1]['distance'] ?? 0.0;
                $clampedStart = max($startDist, $streamMinDist);
                $clampedEnd = min($endDist, $streamMaxDist);
            }

            if (($clampedEnd - $clampedStart) < $requiredSpan) {
                return [];
            }
        }

        $startPoint = $this->interpolatePointAtAxis($workingPoints, $clampedStart, 'distance');
        $endPoint = $this->interpolatePointAtAxis($workingPoints, $clampedEnd, 'distance');
        $baseTime = $startPoint['time'];
        $rebasedEndDist = round($clampedEnd - $clampedStart, 2);

        $sliced = [$this->rebaseStreamPoint($startPoint, $clampedStart, $baseTime)];
        $lastRebasedDist = 0.0;

        foreach ($workingPoints as $point) {
            $dist = $point['distance'];

            if ($dist === null || $dist <= $clampedStart || $dist >= $clampedEnd) {
                continue;
            }

            $rebased = $this->rebaseStreamPoint($point, $clampedStart, $baseTime);
            $rebasedDist = $rebased['distance'] ?? 0.0;

            if ($rebasedDist <= $lastRebasedDist || $rebasedDist >= $rebasedEndDist) {
                continue;
            }

            $sliced[] = $rebased;
            $lastRebasedDist = $rebasedDist;
        }

        $sliced[] = $this->rebaseStreamPoint($endPoint, $clampedStart, $baseTime);

        return $sliced;
    }

    /**
     * @param  list<StreamPoint>  $points
     * @param  'distance'|'time'  $axis
     * @return StreamPoint
     */
    private function interpolatePointAtAxis(array $points, float $target, string $axis): array
    {
        $count = count($points);

        if ($target <= ($points[0][$axis] ?? 0.0)) {
            return $points[0];
        }

        if ($target >= ($points[$count - 1][$axis] ?? 0.0)) {
            return $points[$count - 1];
        }

        $lo = 0;
        $hi = $count - 1;

        while ($lo + 1 < $hi) {
            $mid = intdiv($lo + $hi, 2);

            if (($points[$mid][$axis] ?? 0.0) <= $target) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }

        $p0 = $points[$lo];
        $p1 = $points[$hi];
        $x0 = $p0[$axis] ?? 0.0;
        $x1 = $p1[$axis] ?? $x0;
        $t = $x1 > $x0 ? ($target - $x0) / ($x1 - $x0) : 0.0;

        return [
            'time' => $axis === 'time' ? $target : ($p0['time'] + ($t * ($p1['time'] - $p0['time']))),
            'distance' => $axis === 'distance' ? $target : $this->lerpNullable($p0['distance'], $p1['distance'], $t, 2),
            'speed' => $this->lerpNullable($p0['speed'], $p1['speed'], $t, 3),
            'gap_speed' => $this->lerpNullable($p0['gap_speed'], $p1['gap_speed'], $t, 3),
            'hr' => $this->lerpNullable($p0['hr'], $p1['hr'], $t, 1),
            'power' => $this->lerpNullable($p0['power'], $p1['power'], $t, 1),
            'altitude' => $this->lerpNullable($p0['altitude'], $p1['altitude'], $t, 2),
            'cadence' => $this->lerpNullable($p0['cadence'], $p1['cadence'], $t, 1),
        ];
    }

    /**
     * @param  StreamPoint  $point
     * @return StreamPoint
     */
    private function rebaseStreamPoint(array $point, float $baseDistance, float $baseTime): array
    {
        return [
            'time' => max(0.0, round($point['time'] - $baseTime, 3)),
            'distance' => $point['distance'] !== null ? max(0.0, round($point['distance'] - $baseDistance, 2)) : null,
            'speed' => $point['speed'],
            'gap_speed' => $point['gap_speed'],
            'hr' => $point['hr'],
            'power' => $point['power'],
            'altitude' => $point['altitude'],
            'cadence' => $point['cadence'],
        ];
    }

    /**
     * @param  list<Activity>  $activities
     * @param  array<int, BestEffort>  $matchedEfforts
     * @param  array<int, list<StreamPoint>>  $slicedForKey
     * @return ActiveEffortSummary
     */
    private function buildActiveEffortSummary(
        string $distanceKey,
        array $activities,
        array $matchedEfforts,
        array $slicedForKey,
        bool $canAlignStreams,
    ): array {
        $baseEffort = $matchedEfforts[$activities[0]->id];
        $baseSeconds = $baseEffort->effectiveSeconds();
        $baseSpeed = $baseSeconds > 0.0 ? $baseEffort->distance_meters / $baseSeconds : null;
        $baseEf = ($baseSpeed !== null && $baseEffort->avg_hr !== null && $baseEffort->avg_hr > 0)
            ? round(($baseSpeed * 60.0) / $baseEffort->avg_hr, 3)
            : null;
        $entries = [];

        foreach ($activities as $idx => $activity) {
            $effort = $matchedEfforts[$activity->id];
            $effectiveSeconds = $effort->effectiveSeconds();
            $avgSpeed = $effectiveSeconds > 0.0 ? $effort->distance_meters / $effectiveSeconds : null;
            $ef = ($avgSpeed !== null && $effort->avg_hr !== null && $effort->avg_hr > 0)
                ? round(($avgSpeed * 60.0) / $effort->avg_hr, 3)
                : null;
            $sliced = $slicedForKey[$activity->id] ?? [];
            $streamElapsed = count($sliced) >= 2
                ? round($sliced[count($sliced) - 1]['time'], 2)
                : null;

            $entries[] = [
                'activity_id' => $activity->id,
                'effective_seconds' => round($effectiveSeconds, 2),
                'elapsed_seconds' => round($effort->elapsed_seconds, 2),
                'has_override' => $effort->override_seconds !== null,
                'stream_elapsed_seconds' => $streamElapsed,
                'avg_speed_mps' => $avgSpeed !== null ? round($avgSpeed, 4) : null,
                'avg_hr' => $effort->avg_hr,
                'efficiency_factor' => $ef,
                'elevation_delta' => $effort->elevation_delta !== null ? round($effort->elevation_delta, 1) : null,
                'start_distance_meters' => $effort->start_distance_meters !== null ? round($effort->start_distance_meters, 1) : null,
                'end_distance_meters' => $effort->end_distance_meters !== null ? round($effort->end_distance_meters, 1) : null,
                'delta_seconds' => $idx > 0
                    ? round($effectiveSeconds - $baseSeconds, 2)
                    : null,
                'hr_delta' => $idx > 0
                    ? $this->diffInt($effort->avg_hr, $baseEffort->avg_hr)
                    : null,
                'efficiency_factor_delta' => $idx > 0
                    ? $this->diffFloat($ef, $baseEf, 3)
                    : null,
            ];
        }

        return [
            'key' => $distanceKey,
            'label' => BestEffort::distanceLabel($distanceKey),
            'distance_meters' => $baseEffort->distance_meters,
            'can_align_streams' => $canAlignStreams,
            'entries' => $entries,
        ];
    }

    /**
     * Normalize stream series from either row-oriented points or columnar arrays.
     *
     * @param  array<int|string, mixed>|null  $rawSeries
     * @return list<StreamPoint>
     */
    private function normalizeSeries(?array $rawSeries): array
    {
        if ($rawSeries === null || $rawSeries === []) {
            return [];
        }

        $points = [];

        if (isset($rawSeries['time']) && is_array($rawSeries['time'])) {
            $times = array_values($rawSeries['time']);
            $distances = is_array($rawSeries['distance'] ?? null) ? array_values($rawSeries['distance']) : [];
            $speeds = is_array($rawSeries['speed'] ?? null) ? array_values($rawSeries['speed']) : [];
            $gapSpeeds = is_array($rawSeries['gap_speed'] ?? null) ? array_values($rawSeries['gap_speed']) : [];
            $hrs = is_array($rawSeries['hr'] ?? null) ? array_values($rawSeries['hr']) : [];
            $powers = is_array($rawSeries['power'] ?? null) ? array_values($rawSeries['power']) : [];
            $altitudes = is_array($rawSeries['altitude'] ?? null) ? array_values($rawSeries['altitude']) : [];
            $cadences = is_array($rawSeries['cadence'] ?? null) ? array_values($rawSeries['cadence']) : [];

            foreach ($times as $idx => $time) {
                if (! is_numeric($time)) {
                    continue;
                }

                $points[] = [
                    'time' => (float) $time,
                    'distance' => $this->toNullableFloat($distances[$idx] ?? null),
                    'speed' => $this->toNullableFloat($speeds[$idx] ?? null),
                    'gap_speed' => $this->toNullableFloat($gapSpeeds[$idx] ?? null),
                    'hr' => $this->toNullableFloat($hrs[$idx] ?? null),
                    'power' => $this->toNullableFloat($powers[$idx] ?? null),
                    'altitude' => $this->toNullableFloat($altitudes[$idx] ?? null),
                    'cadence' => $this->toNullableFloat($cadences[$idx] ?? null),
                ];
            }
        } else {
            foreach ($rawSeries as $row) {
                if (! is_array($row) || ! isset($row['time']) || ! is_numeric($row['time'])) {
                    continue;
                }

                $points[] = [
                    'time' => (float) $row['time'],
                    'distance' => $this->toNullableFloat($row['distance'] ?? null),
                    'speed' => $this->toNullableFloat($row['speed'] ?? null),
                    'gap_speed' => $this->toNullableFloat($row['gap_speed'] ?? null),
                    'hr' => $this->toNullableFloat($row['hr'] ?? null),
                    'power' => $this->toNullableFloat($row['power'] ?? null),
                    'altitude' => $this->toNullableFloat($row['altitude'] ?? null),
                    'cadence' => $this->toNullableFloat($row['cadence'] ?? null),
                ];
            }
        }

        if ($points === []) {
            return [];
        }

        // Normalize Unix epoch timestamps if ever encountered
        $firstTime = $points[0]['time'];

        if ($firstTime > 1_000_000_000.0) {
            foreach ($points as $idx => $point) {
                $points[$idx]['time'] = max(0.0, $point['time'] - $firstTime);
            }
        }

        return $points;
    }

    /**
     * Build distance-, time-, or best-effort-window-aligned telemetry curves and Ghost Pacer gap deltas.
     *
     * @param  list<Activity>  $activities
     * @param  array<int, list<StreamPoint>>  $monotonicDistanceStreams
     * @param  array<int, list<StreamPoint>>  $monotonicTimeStreams
     * @param  'distance'|'time'|'effort'  $requestedAlign
     * @return array{0: AlignedTelemetryPayload, 1: ?string}
     */
    private function buildAlignedTelemetry(
        array $activities,
        array $monotonicDistanceStreams,
        array $monotonicTimeStreams,
        string $requestedAlign,
    ): array {
        if (count($activities) < 2) {
            return [$this->emptyAlignedPayload($requestedAlign, false), null];
        }

        /** @var array<int, list<StreamPoint>> $distanceStreams */
        $distanceStreams = [];
        /** @var array<int, float> $maxDistances */
        $maxDistances = [];

        /** @var array<int, list<StreamPoint>> $timeStreams */
        $timeStreams = [];
        /** @var array<int, float> $maxTimes */
        $maxTimes = [];

        foreach ($activities as $activity) {
            $distPoints = $monotonicDistanceStreams[$activity->id] ?? [];
            $lastDist = $distPoints !== [] ? ($distPoints[count($distPoints) - 1]['distance'] ?? 0.0) : 0.0;

            if (count($distPoints) >= 2 && $lastDist > 0.0) {
                $distanceStreams[$activity->id] = $distPoints;
                $maxDistances[$activity->id] = $lastDist;
            }

            $timePoints = $monotonicTimeStreams[$activity->id] ?? [];
            $lastTime = $timePoints !== [] ? $timePoints[count($timePoints) - 1]['time'] : 0.0;

            if (count($timePoints) >= 2 && $lastTime > 0.0) {
                $timeStreams[$activity->id] = $timePoints;
                $maxTimes[$activity->id] = $lastTime;
            }
        }

        $baselineId = $activities[0]->id;
        $canAlignDistance = isset($distanceStreams[$baselineId]) && count($distanceStreams) >= 2;
        $canAlignTime = isset($timeStreams[$baselineId]) && count($timeStreams) >= 2;

        $effectiveAlign = $requestedAlign;
        $fallbackReason = null;

        if (($requestedAlign === 'distance' || $requestedAlign === 'effort') && ! $canAlignDistance) {
            if (! $canAlignTime) {
                return [$this->emptyAlignedPayload($requestedAlign, false), 'missing_streams'];
            }

            $effectiveAlign = 'time';
            $fallbackReason = 'missing_distance_stream';
        }

        if ($requestedAlign === 'time' && ! $canAlignTime) {
            if (! $canAlignDistance) {
                return [$this->emptyAlignedPayload('time', false), 'missing_streams'];
            }

            $effectiveAlign = 'distance';
            $fallbackReason = 'missing_time_stream';
        }

        $isDistanceAxis = $effectiveAlign === 'distance' || $effectiveAlign === 'effort';
        $sampleAxis = $isDistanceAxis ? 'distance' : 'time';
        $axisMax = 0.0;

        if ($isDistanceAxis && $maxDistances !== []) {
            $axisMax = min($maxDistances);
        } elseif (! $isDistanceAxis && $maxTimes !== []) {
            $axisMax = min($maxTimes);
        }

        if ($axisMax <= 0.0) {
            return [$this->emptyAlignedPayload($effectiveAlign, $canAlignDistance), 'missing_streams'];
        }

        $binCount = self::SAMPLE_BINS;
        $bins = [];

        for ($i = 0; $i < $binCount; $i++) {
            $bins[] = round(($axisMax * $i) / ($binCount - 1), 2);
        }

        $rawSampled = [];

        foreach ($activities as $index => $activity) {
            $points = $isDistanceAxis
                ? ($distanceStreams[$activity->id] ?? null)
                : ($timeStreams[$activity->id] ?? null);

            if ($points === null) {
                $rawSampled[$index] = null;

                continue;
            }

            $rawSampled[$index] = $this->sampleStreamAtBins($points, $bins, $sampleAxis);
        }

        $baselineSampled = $rawSampled[0];
        $series = [];

        $hasSpeed = false;
        $hasGap = false;
        $hasHr = false;
        $hasPower = false;
        $hasAltitude = false;
        $hasCadence = false;

        foreach ($activities as $index => $activity) {
            $sampled = $rawSampled[$index];
            $isBaseline = $index === 0;

            if ($sampled === null) {
                $nulls = array_fill(0, $binCount, null);
                $series[] = [
                    'activity_id' => $activity->id,
                    'is_baseline' => $isBaseline,
                    'has_stream' => false,
                    'elapsed_seconds' => $nulls,
                    'distance_meters' => $nulls,
                    'time_delta_seconds' => $nulls,
                    'distance_delta_meters' => $nulls,
                    'speed' => $nulls,
                    'gap_speed' => $nulls,
                    'hr' => $nulls,
                    'power' => $nulls,
                    'altitude' => $nulls,
                    'cadence' => $nulls,
                    'summary' => [
                        'final_time_delta_seconds' => null,
                        'final_distance_delta_meters' => null,
                    ],
                ];

                continue;
            }

            $hasSpeed = $hasSpeed || $this->hasAnyPositiveValue($sampled['speed']);
            $hasGap = $hasGap || $this->hasAnyPositiveValue($sampled['gap_speed']);
            $hasHr = $hasHr || $this->hasAnyNonNullValue($sampled['hr']);
            $hasPower = $hasPower || $this->hasAnyPositiveValue($sampled['power']);
            $hasAltitude = $hasAltitude || $this->hasAnyNonNullValue($sampled['altitude']);
            $hasCadence = $hasCadence || $this->hasAnyPositiveValue($sampled['cadence']);

            $timeDeltas = [];
            $distanceDeltas = [];
            $finalTimeDelta = null;
            $finalDistanceDelta = null;

            for ($i = 0; $i < $binCount; $i++) {
                if ($isDistanceAxis) {
                    $distanceDeltas[] = null;

                    if ($isBaseline) {
                        $timeDeltas[] = 0.0;
                    } elseif (
                        $baselineSampled !== null
                        && $sampled['elapsed_seconds'][$i] !== null
                        && $baselineSampled['elapsed_seconds'][$i] !== null
                    ) {
                        $delta = round($sampled['elapsed_seconds'][$i] - $baselineSampled['elapsed_seconds'][$i], 2);
                        $timeDeltas[] = $delta;
                        $finalTimeDelta = $delta;
                    } else {
                        $timeDeltas[] = null;
                    }
                } else {
                    $timeDeltas[] = null;

                    if ($isBaseline) {
                        $distanceDeltas[] = 0.0;
                    } elseif (
                        $baselineSampled !== null
                        && $sampled['distance_meters'][$i] !== null
                        && $baselineSampled['distance_meters'][$i] !== null
                    ) {
                        $distDelta = round($sampled['distance_meters'][$i] - $baselineSampled['distance_meters'][$i], 1);
                        $distanceDeltas[] = $distDelta;
                        $finalDistanceDelta = $distDelta;
                    } else {
                        $distanceDeltas[] = null;
                    }
                }
            }

            $series[] = [
                'activity_id' => $activity->id,
                'is_baseline' => $isBaseline,
                'has_stream' => true,
                'elapsed_seconds' => $sampled['elapsed_seconds'],
                'distance_meters' => $sampled['distance_meters'],
                'time_delta_seconds' => $timeDeltas,
                'distance_delta_meters' => $distanceDeltas,
                'speed' => $sampled['speed'],
                'gap_speed' => $sampled['gap_speed'],
                'hr' => $sampled['hr'],
                'power' => $sampled['power'],
                'altitude' => $sampled['altitude'],
                'cadence' => $sampled['cadence'],
                'summary' => [
                    'final_time_delta_seconds' => $isBaseline ? 0.0 : $finalTimeDelta,
                    'final_distance_delta_meters' => $isBaseline ? 0.0 : $finalDistanceDelta,
                ],
            ];
        }

        return [
            [
                'mode' => $effectiveAlign,
                'can_align_distance' => $canAlignDistance,
                'axis_max' => round($axisMax, 2),
                'bins' => $bins,
                'has_speed' => $hasSpeed,
                'has_gap' => $hasGap,
                'has_hr' => $hasHr,
                'has_power' => $hasPower,
                'has_altitude' => $hasAltitude,
                'has_cadence' => $hasCadence,
                'series' => $series,
            ],
            $fallbackReason,
        ];
    }

    /**
     * Filter stream points to those monotonically non-decreasing along the chosen axis.
     *
     * @param  list<StreamPoint>  $points
     * @param  'distance'|'time'  $axis
     * @param  bool  $keepLastDuplicate  Keep the latest sample at a repeated coordinate (full-run pauses) or the first arrival (effort windows).
     * @return list<StreamPoint>
     */
    private function extractMonotonicPoints(array $points, string $axis, bool $keepLastDuplicate = true): array
    {
        $filtered = [];
        $lastAxis = null;

        foreach ($points as $point) {
            $value = $point[$axis];

            if ($value === null || ! is_finite($value)) {
                continue;
            }

            if ($lastAxis !== null && $value < $lastAxis) {
                continue;
            }

            if ($lastAxis !== null && $value === $lastAxis && $filtered !== []) {
                if ($keepLastDuplicate) {
                    $filtered[count($filtered) - 1] = $point;
                }

                continue;
            }

            $filtered[] = $point;
            $lastAxis = $value;
        }

        return $filtered;
    }

    /**
     * Linearly interpolate all telemetry channels across evenly spaced axis bins.
     *
     * @param  list<StreamPoint>  $points
     * @param  list<float>  $bins
     * @param  'distance'|'time'  $axis
     * @return array{
     *     elapsed_seconds: list<?float>,
     *     distance_meters: list<?float>,
     *     speed: list<?float>,
     *     gap_speed: list<?float>,
     *     hr: list<?float>,
     *     power: list<?float>,
     *     altitude: list<?float>,
     *     cadence: list<?float>
     * }
     */
    private function sampleStreamAtBins(array $points, array $bins, string $axis): array
    {
        $count = count($points);
        $cursor = 0;

        $elapsed = [];
        $distance = [];
        $speed = [];
        $gapSpeed = [];
        $hr = [];
        $power = [];
        $altitude = [];
        $cadence = [];

        foreach ($bins as $targetX) {
            while ($cursor + 1 < $count && ($points[$cursor + 1][$axis] ?? 0.0) <= $targetX) {
                $cursor++;
            }

            $p0 = $points[$cursor];
            $p1 = $points[min($cursor + 1, $count - 1)];

            $x0 = $p0[$axis] ?? 0.0;
            $x1 = $p1[$axis] ?? $x0;

            if ($targetX <= $x0 || $x1 <= $x0) {
                $t = 0.0;
            } elseif ($targetX >= $x1) {
                $t = 1.0;
            } else {
                $t = ($targetX - $x0) / ($x1 - $x0);
            }

            $elapsed[] = $axis === 'time'
                ? round($targetX, 2)
                : $this->lerpNullable($p0['time'], $p1['time'], $t, 2);

            $distance[] = $axis === 'distance'
                ? round($targetX, 1)
                : $this->lerpNullable($p0['distance'], $p1['distance'], $t, 1);

            $speed[] = $this->lerpNullable($p0['speed'], $p1['speed'], $t, 3);
            $gapSpeed[] = $this->lerpNullable($p0['gap_speed'], $p1['gap_speed'], $t, 3);
            $hr[] = $this->lerpNullable($p0['hr'], $p1['hr'], $t, 1);
            $power[] = $this->lerpNullable($p0['power'], $p1['power'], $t, 1);
            $altitude[] = $this->lerpNullable($p0['altitude'], $p1['altitude'], $t, 1);
            $cadence[] = $this->lerpNullable($p0['cadence'], $p1['cadence'], $t, 1);
        }

        return [
            'elapsed_seconds' => $elapsed,
            'distance_meters' => $distance,
            'speed' => $speed,
            'gap_speed' => $gapSpeed,
            'hr' => $hr,
            'power' => $power,
            'altitude' => $altitude,
            'cadence' => $cadence,
        ];
    }

    /**
     * Use mile splits for imperial users when every activity has a usable distance stream,
     * otherwise fall back to the stored kilometer splits for all activities so rows stay comparable.
     *
     * @param  list<Activity>  $activities
     * @param  array<int, list<StreamPoint>>  $distanceStreams
     * @return 'km'|'mi'
     */
    private function resolveSplitUnit(array $activities, array $distanceStreams): string
    {
        if (count($activities) < 2 || ! $this->settings->isImperial()) {
            return 'km';
        }

        foreach ($activities as $activity) {
            if (! $this->hasUsableSplitDistance($distanceStreams[$activity->id] ?? [])) {
                return 'km';
            }
        }

        return 'mi';
    }

    /**
     * @param  list<StreamPoint>  $points
     */
    private function hasUsableSplitDistance(array $points): bool
    {
        $count = count($points);

        if ($count < 2) {
            return false;
        }

        $span = ($points[$count - 1]['distance'] ?? 0.0) - ($points[0]['distance'] ?? 0.0);

        return $span >= self::MIN_TRAILING_SPLIT_METERS;
    }

    /**
     * Align splits by split index (1..maxSplits) with time/HR deltas against Baseline.
     *
     * @param  list<Activity>  $activities
     * @param  array<int, list<StreamPoint>>  $distanceStreams
     * @param  'km'|'mi'  $splitUnit
     * @return list<AlignedSplitRow>
     */
    private function buildAlignedSplits(
        array $activities,
        array $distanceStreams,
        string $splitUnit,
        bool $forceStreamSplits = false,
    ): array {
        if (count($activities) < 2) {
            return [];
        }

        $splitMeters = $splitUnit === 'mi' ? self::METERS_PER_MILE : self::METERS_PER_KM;
        $labelPrefix = $splitUnit === 'mi' ? 'Mi' : 'Km';

        /** @var array<int, array<int, SplitSource>> $splitsByActivity */
        $splitsByActivity = [];
        $maxSplitIndex = 0;

        foreach ($activities as $idx => $activity) {
            $sources = ($splitUnit === 'mi' || $forceStreamSplits)
                ? $this->buildSplitsFromStream($distanceStreams[$activity->id] ?? [], $splitMeters)
                : $this->normalizeStoredSplits($activity->stream?->km_splits);

            $indexed = [];

            foreach ($sources as $source) {
                $indexed[$source['km']] = $source;
                $maxSplitIndex = max($maxSplitIndex, $source['km']);
            }

            $splitsByActivity[$idx] = $indexed;
        }

        if ($maxSplitIndex === 0) {
            return [];
        }

        $rows = [];

        for ($splitIndex = 1; $splitIndex <= $maxSplitIndex; $splitIndex++) {
            $baseSplit = $splitsByActivity[0][$splitIndex] ?? null;
            $entries = [];

            foreach ($activities as $idx => $activity) {
                $split = $splitsByActivity[$idx][$splitIndex] ?? null;

                if ($split === null) {
                    $entries[] = [
                        'activity_id' => $activity->id,
                        'distance_meters' => null,
                        'duration_seconds' => null,
                        'avg_speed' => null,
                        'pace_seconds_per_km' => null,
                        'gap_seconds_per_km' => null,
                        'avg_hr' => null,
                        'avg_power' => null,
                        'elevation_gain' => null,
                        'elevation_loss' => null,
                        'elevation_delta' => null,
                        'time_delta_seconds' => null,
                        'time_delta_basis' => null,
                        'hr_delta' => null,
                        'is_partial' => false,
                    ];

                    continue;
                }

                $elevGain = $split['elevation_gain'];
                $elevLoss = $split['elevation_loss'];

                $elevDelta = ($elevGain !== null || $elevLoss !== null)
                    ? round(($elevGain ?? 0.0) - ($elevLoss ?? 0.0), 1)
                    : null;

                [$timeDelta, $timeDeltaBasis] = ($idx > 0 && $baseSplit !== null)
                    ? $this->splitTimeDelta($split, $baseSplit, $splitMeters)
                    : [null, null];

                $hrDelta = ($idx > 0 && $split['avg_hr'] !== null && $baseSplit !== null && $baseSplit['avg_hr'] !== null)
                    ? $split['avg_hr'] - $baseSplit['avg_hr']
                    : null;

                $entries[] = [
                    'activity_id' => $activity->id,
                    'distance_meters' => $this->roundNullable($split['distance_meters'], 1),
                    'duration_seconds' => $this->roundNullable($split['duration_seconds'], 1),
                    'avg_speed' => $this->roundNullable($split['avg_speed'], 3),
                    'pace_seconds_per_km' => $this->roundNullable($split['pace_seconds_per_km'], 1),
                    'gap_seconds_per_km' => $this->roundNullable($split['gap_seconds_per_km'], 1),
                    'avg_hr' => $split['avg_hr'],
                    'avg_power' => $this->roundNullable($split['avg_power'], 1),
                    'elevation_gain' => $this->roundNullable($elevGain, 1),
                    'elevation_loss' => $this->roundNullable($elevLoss, 1),
                    'elevation_delta' => $elevDelta,
                    'time_delta_seconds' => $timeDelta,
                    'time_delta_basis' => $timeDeltaBasis,
                    'hr_delta' => $hrDelta,
                    'is_partial' => $this->isPartialSplit($split['distance_meters'], $splitMeters),
                ];
            }

            $rows[] = [
                'split_index' => $splitIndex,
                'label' => "{$labelPrefix} {$splitIndex}",
                'entries' => $entries,
            ];
        }

        return $rows;
    }

    /**
     * Compare split durations when both splits cover the full split length. When either is partial
     * (typically the final split, ending at different distances) compare pace per split length instead,
     * since raw durations over different distances are meaningless.
     *
     * @param  SplitSource  $split
     * @param  SplitSource  $baseSplit
     * @return array{0: ?float, 1: 'duration'|'pace'|null}
     */
    private function splitTimeDelta(array $split, array $baseSplit, float $splitMeters): array
    {
        $duration = $split['duration_seconds'];
        $baseDuration = $baseSplit['duration_seconds'];

        if ($duration === null || $baseDuration === null) {
            return [null, null];
        }

        $distance = $split['distance_meters'];
        $baseDistance = $baseSplit['distance_meters'];

        if (! $this->isPartialSplit($distance, $splitMeters) && ! $this->isPartialSplit($baseDistance, $splitMeters)) {
            return [round($duration - $baseDuration, 1), 'duration'];
        }

        if ($distance === null || $baseDistance === null || $distance <= 0.0 || $baseDistance <= 0.0) {
            return [null, null];
        }

        $pace = ($duration / $distance) * $splitMeters;
        $basePace = ($baseDuration / $baseDistance) * $splitMeters;

        return [round($pace - $basePace, 1), 'pace'];
    }

    private function isPartialSplit(?float $distance, float $splitMeters): bool
    {
        return $distance !== null && $distance < $splitMeters * self::PARTIAL_SPLIT_RATIO;
    }

    /**
     * Normalize stored km_splits. Uses each split's `km` number when every split has a unique positive one,
     * otherwise falls back to list position so mixed or duplicate keys never overwrite each other.
     *
     * @return list<SplitSource>
     */
    private function normalizeStoredSplits(mixed $rawSplits): array
    {
        if (! is_array($rawSplits)) {
            return [];
        }

        $rows = array_values(array_filter($rawSplits, 'is_array'));

        if ($rows === []) {
            return [];
        }

        $storedKeys = array_map(
            static fn (array $row): int => isset($row['km']) && is_numeric($row['km']) ? (int) $row['km'] : 0,
            $rows,
        );

        $useStoredKeys = min($storedKeys) > 0 && count(array_unique($storedKeys)) === count($storedKeys);
        $sources = [];

        foreach ($rows as $position => $row) {
            $sources[] = [
                'km' => $useStoredKeys ? $storedKeys[$position] : $position + 1,
                'distance_meters' => $this->toNullableFloat($row['distance_meters'] ?? null),
                'duration_seconds' => $this->toNullableFloat($row['duration_seconds'] ?? null),
                'avg_speed' => $this->toNullableFloat($row['avg_speed'] ?? null),
                'pace_seconds_per_km' => $this->toNullableFloat($row['pace_seconds_per_km'] ?? null),
                'gap_seconds_per_km' => $this->toNullableFloat($row['gap_seconds_per_km'] ?? null),
                'avg_hr' => $this->toNullableInt($row['avg_hr'] ?? null),
                'avg_power' => $this->toNullableFloat($row['avg_power'] ?? null),
                'elevation_gain' => $this->toNullableFloat($row['elevation_gain'] ?? null),
                'elevation_loss' => $this->toNullableFloat($row['elevation_loss'] ?? null),
            ];
        }

        return $sources;
    }

    /**
     * Build fixed-length splits (e.g. miles or effort-window kilometers) from a monotonic distance stream
     * by interpolating boundary crossings and time-weighting HR, power, and GAP across each sub-segment.
     * Pace and GAP are expressed per kilometer to match stored km_splits; the client converts for display.
     *
     * @param  list<StreamPoint>  $points
     * @return list<SplitSource>
     */
    private function buildSplitsFromStream(array $points, float $splitMeters): array
    {
        if (! $this->hasUsableSplitDistance($points)) {
            return [];
        }

        $splits = [];
        $splitIndex = 1;
        $previous = $points[0];
        $splitStartDistance = $previous['distance'] ?? 0.0;
        $splitStartTime = $previous['time'];
        $boundary = $splitStartDistance + $splitMeters;

        $accumulator = $this->newSplitAccumulator();
        $count = count($points);

        for ($i = 1; $i < $count; $i++) {
            $current = $points[$i];
            $currentDistance = $current['distance'] ?? 0.0;

            $segDist = $previous['distance'] ?? 0.0;
            $segTime = $previous['time'];
            $segAlt = $previous['altitude'];
            $segHr = $previous['hr'];
            $segPower = $previous['power'];
            $segGap = $previous['gap_speed'];

            while ($currentDistance >= $boundary && $currentDistance > $segDist) {
                $fraction = ($boundary - $segDist) / ($currentDistance - $segDist);
                $crossTime = $segTime + ($fraction * ($current['time'] - $segTime));
                $crossAlt = $this->lerpNullable($segAlt, $current['altitude'], $fraction, 3);
                $crossHr = $this->lerpNullable($segHr, $current['hr'], $fraction, 3);
                $crossPower = $this->lerpNullable($segPower, $current['power'], $fraction, 3);
                $crossGap = $this->lerpNullable($segGap, $current['gap_speed'], $fraction, 4);

                $this->accumulateSplitElevation($accumulator, $segAlt, $crossAlt);
                $this->accumulateSplitSegment(
                    $accumulator,
                    $crossTime - $segTime,
                    $segHr,
                    $crossHr,
                    $segPower,
                    $crossPower,
                    $segGap,
                    $crossGap,
                );

                $splits[] = $this->finalizeStreamSplit(
                    $splitIndex,
                    $boundary - $splitStartDistance,
                    $crossTime - $splitStartTime,
                    $accumulator,
                );

                $splitIndex++;
                $splitStartDistance = $boundary;
                $splitStartTime = $crossTime;
                $boundary += $splitMeters;

                $segDist = $splitStartDistance;
                $segTime = $crossTime;
                $segAlt = $crossAlt;
                $segHr = $crossHr;
                $segPower = $crossPower;
                $segGap = $crossGap;

                $accumulator = $this->newSplitAccumulator();
            }

            if ($currentDistance > $segDist) {
                $this->accumulateSplitElevation($accumulator, $segAlt, $current['altitude']);
                $this->accumulateSplitSegment(
                    $accumulator,
                    $current['time'] - $segTime,
                    $segHr,
                    $current['hr'],
                    $segPower,
                    $current['power'],
                    $segGap,
                    $current['gap_speed'],
                );
            }

            $previous = $current;
        }

        $remaining = ($previous['distance'] ?? 0.0) - $splitStartDistance;

        if ($remaining >= self::MIN_TRAILING_SPLIT_METERS) {
            $splits[] = $this->finalizeStreamSplit(
                $splitIndex,
                $remaining,
                $previous['time'] - $splitStartTime,
                $accumulator,
            );
        }

        return $splits;
    }

    /**
     * @return array{hr_weighted_sum: float, hr_weight: float, power_weighted_sum: float, power_weight: float, gap_weighted_sum: float, gap_weight: float, gain: float, loss: float}
     */
    private function newSplitAccumulator(): array
    {
        return [
            'hr_weighted_sum' => 0.0,
            'hr_weight' => 0.0,
            'power_weighted_sum' => 0.0,
            'power_weight' => 0.0,
            'gap_weighted_sum' => 0.0,
            'gap_weight' => 0.0,
            'gain' => 0.0,
            'loss' => 0.0,
        ];
    }

    /**
     * Integrate HR, power, and GAP over a sub-segment using elapsed-time weighting (trapezoidal midpoint).
     *
     * @param  array{hr_weighted_sum: float, hr_weight: float, power_weighted_sum: float, power_weight: float, gap_weighted_sum: float, gap_weight: float, gain: float, loss: float}  $accumulator
     */
    private function accumulateSplitSegment(
        array &$accumulator,
        float $dt,
        ?float $fromHr,
        ?float $toHr,
        ?float $fromPower,
        ?float $toPower,
        ?float $fromGap,
        ?float $toGap,
    ): void {
        $weight = $dt > 0.0 ? $dt : 1.0;

        $midHr = $this->midpointNullable($fromHr, $toHr);

        if ($midHr !== null) {
            $accumulator['hr_weighted_sum'] += $midHr * $weight;
            $accumulator['hr_weight'] += $weight;
        }

        $midPower = $this->midpointNullable($fromPower, $toPower);

        if ($midPower !== null) {
            $accumulator['power_weighted_sum'] += $midPower * $weight;
            $accumulator['power_weight'] += $weight;
        }

        $validFromGap = ($fromGap !== null && $fromGap > 0.0) ? $fromGap : null;
        $validToGap = ($toGap !== null && $toGap > 0.0) ? $toGap : null;
        $midGap = $this->midpointNullable($validFromGap, $validToGap);

        if ($midGap !== null && $midGap > 0.0) {
            $accumulator['gap_weighted_sum'] += $midGap * $weight;
            $accumulator['gap_weight'] += $weight;
        }
    }

    private function midpointNullable(?float $a, ?float $b): ?float
    {
        if ($a !== null && $b !== null) {
            return ($a + $b) / 2.0;
        }

        return $a ?? $b;
    }

    /**
     * @param  array{hr_weighted_sum: float, hr_weight: float, power_weighted_sum: float, power_weight: float, gap_weighted_sum: float, gap_weight: float, gain: float, loss: float}  $accumulator
     */
    private function accumulateSplitElevation(array &$accumulator, ?float $fromAltitude, ?float $toAltitude): void
    {
        if ($fromAltitude === null || $toAltitude === null) {
            return;
        }

        $delta = $toAltitude - $fromAltitude;

        if ($delta > 0.0) {
            $accumulator['gain'] += $delta;
        } elseif ($delta < 0.0) {
            $accumulator['loss'] += abs($delta);
        }
    }

    /**
     * @param  array{hr_weighted_sum: float, hr_weight: float, power_weighted_sum: float, power_weight: float, gap_weighted_sum: float, gap_weight: float, gain: float, loss: float}  $accumulator
     * @return SplitSource
     */
    private function finalizeStreamSplit(int $splitIndex, float $distance, float $duration, array $accumulator): array
    {
        $duration = max(0.0, $duration);
        $avgSpeed = $duration > 0.0 ? $distance / $duration : null;
        $avgGapSpeed = $accumulator['gap_weight'] > 0.0 ? $accumulator['gap_weighted_sum'] / $accumulator['gap_weight'] : null;

        return [
            'km' => $splitIndex,
            'distance_meters' => round($distance, 2),
            'duration_seconds' => round($duration, 2),
            'avg_speed' => $avgSpeed !== null ? round($avgSpeed, 3) : null,
            'pace_seconds_per_km' => $avgSpeed !== null && $avgSpeed > 0.0 ? round(self::METERS_PER_KM / $avgSpeed, 2) : null,
            'gap_seconds_per_km' => $avgGapSpeed !== null && $avgGapSpeed > 0.0 ? round(self::METERS_PER_KM / $avgGapSpeed, 2) : null,
            'avg_hr' => $accumulator['hr_weight'] > 0.0 ? (int) round($accumulator['hr_weighted_sum'] / $accumulator['hr_weight']) : null,
            'avg_power' => $accumulator['power_weight'] > 0.0 ? round($accumulator['power_weighted_sum'] / $accumulator['power_weight'], 1) : null,
            'elevation_gain' => round($accumulator['gain'], 1),
            'elevation_loss' => round($accumulator['loss'], 1),
        ];
    }

    private function roundNullable(?float $value, int $precision): ?float
    {
        return $value !== null ? round($value, $precision) : null;
    }

    /**
     * @param  'distance'|'time'|'effort'  $mode
     * @return AlignedTelemetryPayload
     */
    private function emptyAlignedPayload(string $mode, bool $canAlignDistance): array
    {
        return [
            'mode' => $mode,
            'can_align_distance' => $canAlignDistance,
            'axis_max' => 0.0,
            'bins' => [],
            'has_speed' => false,
            'has_gap' => false,
            'has_hr' => false,
            'has_power' => false,
            'has_altitude' => false,
            'has_cadence' => false,
            'series' => [],
        ];
    }

    private function lerpNullable(?float $v0, ?float $v1, float $t, int $precision): ?float
    {
        if ($v0 === null && $v1 === null) {
            return null;
        }

        if ($v0 === null) {
            return round($v1, $precision);
        }

        if ($v1 === null) {
            return round($v0, $precision);
        }

        return round($v0 + ($t * ($v1 - $v0)), $precision);
    }

    private function diffFloat(?float $current, ?float $baseline, int $precision): ?float
    {
        if ($current === null || $baseline === null) {
            return null;
        }

        return round($current - $baseline, $precision);
    }

    private function diffInt(?int $current, ?int $baseline): ?int
    {
        if ($current === null || $baseline === null) {
            return null;
        }

        return $current - $baseline;
    }

    private function toNullableFloat(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $float = (float) $value;

        return is_finite($float) ? $float : null;
    }

    private function toNullableInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        return (int) round((float) $value);
    }

    /**
     * @param  list<?float>  $values
     */
    private function hasAnyNonNullValue(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<?float>  $values
     */
    private function hasAnyPositiveValue(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && $value > 0.0) {
                return true;
            }
        }

        return false;
    }
}
