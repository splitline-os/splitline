<?php

namespace App\Services\Records;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\WeightMeasurement;
use App\Services\Garmin\BestEffortCalculator;
use App\Support\HealthSourceRegistry;
use App\Support\SportRegistry;
use Illuminate\Database\Eloquent\Builder;

/**
 * @phpstan-type RunningPbEntry array{
 *     id: int,
 *     activity_id: int,
 *     activity_name: string,
 *     achieved_at: string,
 *     effective_seconds: float,
 *     override_seconds: ?float,
 *     pace_seconds_per_km: float,
 *     avg_hr: ?int,
 *     is_all_time_pb: bool
 * }
 * @phpstan-type RunningPbRow array{
 *     key: string,
 *     label: string,
 *     distance_meters: float,
 *     best: ?RunningPbEntry
 * }
 * @phpstan-type CyclingPbEntry array{
 *     id: int,
 *     activity_id: int,
 *     activity_name: string,
 *     achieved_at: string,
 *     effective_seconds: float,
 *     override_seconds: ?float,
 *     avg_speed: float,
 *     avg_hr: ?int,
 *     is_all_time_pb: bool
 * }
 * @phpstan-type CyclingPbRow array{
 *     key: string,
 *     label: string,
 *     distance_meters: float,
 *     is_tt: bool,
 *     best: ?CyclingPbEntry
 * }
 * @phpstan-type PowerPbEntry array{
 *     activity_id: int,
 *     activity_name: string,
 *     achieved_at: string,
 *     watts: float,
 *     w_per_kg: ?float,
 *     weight_kg: ?float,
 *     is_all_time_pb: bool
 * }
 * @phpstan-type PowerPbRow array{
 *     seconds: int,
 *     label: string,
 *     effort_name: string,
 *     best: ?PowerPbEntry
 * }
 * @phpstan-type HeadlineRecordItem array{
 *     key: 'longest_run'|'longest_ride'|'longest_distance'|'biggest_climb'|'longest_session',
 *     label: string,
 *     activity_id: int,
 *     activity_name: string,
 *     achieved_at: string,
 *     sport_category: string,
 *     effective_discipline: ?string,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: ?float,
 *     is_all_time_pb: bool
 * }
 * @phpstan-type FilterableSportOption array{
 *     key: string,
 *     label: string,
 *     short_label: string,
 *     accent_hex: string
 * }
 * @phpstan-type PersonalBestsPayload array{
 *     selected_year: ?int,
 *     selected_sport: ?string,
 *     available_years: list<int>,
 *     available_sports: list<FilterableSportOption>,
 *     has_any_records: bool,
 *     summary: array{
 *         running_achieved: int,
 *         running_total: int,
 *         cycling_achieved: int,
 *         cycling_total: int,
 *         power_achieved: int,
 *         headline_count: int
 *     },
 *     running: array{
 *         visible: bool,
 *         board_href: string,
 *         distances: list<RunningPbRow>
 *     },
 *     cycling: array{
 *         visible: bool,
 *         board_href: string,
 *         distances: list<CyclingPbRow>
 *     },
 *     power: array{
 *         visible: bool,
 *         board_href: string,
 *         durations: list<PowerPbRow>
 *     },
 *     headlines: list<HeadlineRecordItem>
 * }
 */
class PersonalBestsService
{
    /**
     * @var array<int, array{label: string, effort_name: string}>
     */
    private const array POWER_PB_DURATIONS = [
        5 => ['label' => '5s', 'effort_name' => 'Sprint'],
        15 => ['label' => '15s', 'effort_name' => 'Neuromuscular'],
        30 => ['label' => '30s', 'effort_name' => 'Anaerobic'],
        60 => ['label' => '1m', 'effort_name' => '1-Min Peak'],
        300 => ['label' => '5m', 'effort_name' => 'VO2 Max'],
        600 => ['label' => '10m', 'effort_name' => 'Sub-Threshold'],
        1200 => ['label' => '20m', 'effort_name' => 'FTP Effort'],
        1800 => ['label' => '30m', 'effort_name' => 'Threshold'],
        3600 => ['label' => '1h', 'effort_name' => 'Hour Power'],
    ];

    /**
     * Gravity/chairlift-assisted Garmin activity types excluded from the All-Sports "Biggest Climb"
     * headline so chairlift vertical does not mask human-powered climbing.
     *
     * @var list<string>
     */
    private const array LIFT_ASSISTED_TYPE_PATTERNS = [
        '%snowboard%',
        '%resort_ski%',
        '%alpine_ski%',
        '%downhill_ski%',
    ];

    /**
     * Top-level sport families eligible for the Personal Bests sport selector (never sub-disciplines or indoor-only buckets).
     *
     * @var list<string>
     */
    private const array TOP_LEVEL_SPORT_KEYS = [
        'running',
        'cycling',
        'hiking',
        'walking',
        'swimming',
        'cardio',
    ];

    public function __construct(
        private readonly SportRegistry $sports,
        private readonly HealthSourceRegistry $healthSources,
    ) {}

    /**
     * Build the consolidated Personal Bests payload for All-Time ($year = null) or a specific calendar year,
     * optionally filtered to a single sport/discipline key.
     *
     * @return PersonalBestsPayload
     */
    public function build(?int $year = null, ?string $sport = null): array
    {
        $selectedYear = ($year !== null && $year >= 1970 && $year <= 2100) ? $year : null;
        $selectedSport = $this->resolveSelectedSport($sport);
        $availableYears = $this->queryAvailableYears();
        $availableSports = $this->buildAvailableTopLevelSports();

        $selectedProfile = $selectedSport !== null
            ? ($this->sports->get($selectedSport)['best_effort_profile'] ?? null)
            : null;

        $showRunning = $selectedSport === null || $selectedProfile === 'running';
        $showCycling = $selectedSport === null || $selectedProfile === 'cycling';

        $runningScopeKey = $selectedSport !== null && $selectedProfile === 'running'
            ? $selectedSport
            : 'running';

        $cyclingScopeKey = $selectedSport !== null && $selectedProfile === 'cycling'
            ? $selectedSport
            : 'cycling';

        $runningRows = $showRunning
            ? $this->buildRunningDistances($runningScopeKey, $selectedYear)
            : [];

        $cyclingRows = $showCycling
            ? $this->buildCyclingDistances($cyclingScopeKey, $selectedYear)
            : [];

        $powerRows = $showCycling
            ? $this->buildPowerRecords($cyclingScopeKey, $selectedYear)
            : [];

        $headlines = $this->buildHeadlines($selectedYear, $selectedSport);

        $runningAchieved = count(array_filter($runningRows, static fn (array $row): bool => $row['best'] !== null));
        $cyclingAchieved = count(array_filter($cyclingRows, static fn (array $row): bool => $row['best'] !== null));
        $powerAchieved = count(array_filter($powerRows, static fn (array $row): bool => $row['best'] !== null));

        return [
            'selected_year' => $selectedYear,
            'selected_sport' => $selectedSport,
            'available_years' => $availableYears,
            'available_sports' => $availableSports,
            'has_any_records' => $runningAchieved > 0 || $cyclingAchieved > 0 || $powerAchieved > 0 || $headlines !== [],
            'summary' => [
                'running_achieved' => $runningAchieved,
                'running_total' => count($runningRows),
                'cycling_achieved' => $cyclingAchieved,
                'cycling_total' => count($cyclingRows),
                'power_achieved' => $powerAchieved,
                'headline_count' => count($headlines),
            ],
            'running' => [
                'visible' => $showRunning,
                'board_href' => $this->resolveRunningBoardHref($runningScopeKey),
                'distances' => $runningRows,
            ],
            'cycling' => [
                'visible' => $showCycling,
                'board_href' => $this->resolveCyclingBoardHref($cyclingScopeKey),
                'distances' => $cyclingRows,
            ],
            'power' => [
                'visible' => $showCycling,
                'board_href' => $this->resolveCyclingPowerHref($cyclingScopeKey),
                'durations' => $powerRows,
            ],
            'headlines' => $headlines,
        ];
    }

    private function resolveSelectedSport(?string $sport): ?string
    {
        if ($sport === null) {
            return null;
        }

        $trimmed = trim($sport);

        if ($trimmed === '' || strtolower($trimmed) === 'all') {
            return null;
        }

        $normalized = $this->sports->normalizeKey($trimmed);

        if ($normalized === 'other' || $this->sports->get($normalized) !== null) {
            return $normalized;
        }

        return null;
    }

    /**
     * Build clean top-level sport filter pills (Running, Cycling, Hiking, etc.) for sports with recorded activities.
     *
     * @return list<FilterableSportOption>
     */
    private function buildAvailableTopLevelSports(): array
    {
        $categories = Activity::query()
            ->toBase()
            ->whereNotNull('sport_category')
            ->distinct()
            ->pluck('sport_category')
            ->all();

        /** @var array<string, true> $presentTopKeys */
        $presentTopKeys = [];

        foreach ($categories as $category) {
            if (! is_string($category)) {
                continue;
            }

            $topKey = $category === 'biking' ? 'cycling' : $this->sports->normalizeKey($category);

            if (in_array($topKey, self::TOP_LEVEL_SPORT_KEYS, true)) {
                $presentTopKeys[$topKey] = true;
            }
        }

        if ($presentTopKeys === []) {
            return [];
        }

        $config = $this->sports->resolvedConfig();
        $orderedKeys = array_values(array_unique([
            ...$config['order'],
            ...self::TOP_LEVEL_SPORT_KEYS,
        ]));

        $options = [];

        foreach ($orderedKeys as $key) {
            if (! isset($presentTopKeys[$key])) {
                continue;
            }

            if ($key === 'cycling' && $config['rollups']['ebike_cycling'] === 'exclude') {
                $hasQualifyingCycling = $this->sports->applyScope(Activity::query(), 'cycling')->exists();

                if (! $hasQualifyingCycling) {
                    continue;
                }
            }

            $entry = $this->sports->get($key);

            if ($entry === null) {
                continue;
            }

            $options[] = [
                'key' => $entry['key'],
                'label' => $entry['label'],
                'short_label' => $entry['short_label'],
                'accent_hex' => $entry['accent_hex'],
            ];
        }

        return $options;
    }

    /**
     * @return list<int>
     */
    private function queryAvailableYears(): array
    {
        $activityYears = Activity::query()
            ->toBase()
            ->whereNotNull('started_at_local')
            ->selectRaw('DISTINCT substr(started_at_local, 1, 4) AS year')
            ->pluck('year');

        $effortYears = BestEffort::query()
            ->where('is_excluded', false)
            ->whereHas('activity')
            ->toBase()
            ->whereNotNull('achieved_at')
            ->selectRaw('DISTINCT substr(achieved_at, 1, 4) AS year')
            ->pluck('year');

        /** @var array<int, true> $yearMap */
        $yearMap = [];

        foreach ($activityYears->merge($effortYears) as $rawYear) {
            if (! is_numeric($rawYear)) {
                continue;
            }

            $parsed = (int) $rawYear;

            if ($parsed >= 1970 && $parsed <= 2100) {
                $yearMap[$parsed] = true;
            }
        }

        krsort($yearMap);

        return array_keys($yearMap);
    }

    /**
     * @return list<RunningPbRow>
     */
    private function buildRunningDistances(string $sportScopeKey, ?int $selectedYear): array
    {
        $beSports = $this->sports->bestEffortSportsFor($sportScopeKey);
        $distanceKeys = array_keys(BestEffortCalculator::RUNNING_DISTANCES);

        [$allTimeByKey, $periodByKey] = $beSports !== []
            ? $this->resolveBestEffortsByDistance($sportScopeKey, $beSports, $distanceKeys, $selectedYear)
            : [[], []];

        $rows = [];

        foreach (BestEffortCalculator::RUNNING_DISTANCES as $key => $distanceMeters) {
            $best = $periodByKey[$key] ?? null;
            $allTime = $allTimeByKey[$key] ?? null;

            if ($best === null) {
                $rows[] = [
                    'key' => $key,
                    'label' => BestEffort::distanceLabel($key),
                    'distance_meters' => $distanceMeters,
                    'best' => null,
                ];

                continue;
            }

            $effectiveSeconds = $best->effectiveSeconds();
            $pacePerKm = round($effectiveSeconds / ($distanceMeters / 1000.0), 1);

            $isAllTimePb = $allTime !== null
                && $effectiveSeconds <= $allTime->effectiveSeconds() + 0.001;

            $rows[] = [
                'key' => $key,
                'label' => BestEffort::distanceLabel($key),
                'distance_meters' => $distanceMeters,
                'best' => [
                    'id' => $best->id,
                    'activity_id' => $best->activity_id,
                    'activity_name' => $best->activity->name,
                    'achieved_at' => $best->achieved_at->format('Y-m-d'),
                    'effective_seconds' => round($effectiveSeconds, 2),
                    'override_seconds' => $best->override_seconds !== null ? round($best->override_seconds, 2) : null,
                    'pace_seconds_per_km' => $pacePerKm,
                    'avg_hr' => $best->avg_hr,
                    'is_all_time_pb' => $isAllTimePb,
                ],
            ];
        }

        return $rows;
    }

    /**
     * @return list<CyclingPbRow>
     */
    private function buildCyclingDistances(string $sportScopeKey, ?int $selectedYear): array
    {
        $beSports = $this->sports->bestEffortSportsFor($sportScopeKey);
        $distanceKeys = array_keys(BestEffortCalculator::ROAD_BIKING_DISTANCES);

        [$allTimeByKey, $periodByKey] = $beSports !== []
            ? $this->resolveBestEffortsByDistance($sportScopeKey, $beSports, $distanceKeys, $selectedYear)
            : [[], []];

        $rows = [];

        foreach (BestEffortCalculator::ROAD_BIKING_DISTANCES as $key => $distanceMeters) {
            $best = $periodByKey[$key] ?? null;
            $allTime = $allTimeByKey[$key] ?? null;

            if ($best === null) {
                $rows[] = [
                    'key' => $key,
                    'label' => BestEffort::distanceLabel($key),
                    'distance_meters' => $distanceMeters,
                    'is_tt' => $key === '40k',
                    'best' => null,
                ];

                continue;
            }

            $effectiveSeconds = $best->effectiveSeconds();
            $avgSpeed = $effectiveSeconds > 0.0
                ? round($best->distance_meters / $effectiveSeconds, 3)
                : 0.0;

            $isAllTimePb = $allTime !== null
                && $effectiveSeconds <= $allTime->effectiveSeconds() + 0.001;

            $rows[] = [
                'key' => $key,
                'label' => BestEffort::distanceLabel($key),
                'distance_meters' => $distanceMeters,
                'is_tt' => $key === '40k',
                'best' => [
                    'id' => $best->id,
                    'activity_id' => $best->activity_id,
                    'activity_name' => $best->activity->name,
                    'achieved_at' => $best->achieved_at->format('Y-m-d'),
                    'effective_seconds' => round($effectiveSeconds, 1),
                    'override_seconds' => $best->override_seconds !== null ? round($best->override_seconds, 2) : null,
                    'avg_speed' => $avgSpeed,
                    'avg_hr' => $best->avg_hr,
                    'is_all_time_pb' => $isAllTimePb,
                ],
            ];
        }

        return $rows;
    }

    /**
     * Load all qualifying non-excluded best efforts for a sport scope once, deduplicate per activity,
     * and return both the all-time fastest and selected-period fastest effort per distance key.
     *
     * @param  list<string>  $bestEffortSports
     * @param  list<string>  $distanceKeys
     * @return array{0: array<string, BestEffort>, 1: array<string, BestEffort>}
     */
    private function resolveBestEffortsByDistance(
        string $sportKey,
        array $bestEffortSports,
        array $distanceKeys,
        ?int $selectedYear,
    ): array {
        $efforts = BestEffort::query()
            ->with('activity:id,name,sport_category,sport_discipline,discipline_override,is_indoor')
            ->where('is_excluded', false)
            ->whereIn('sport', $bestEffortSports)
            ->whereIn('distance_key', $distanceKeys)
            ->whereHas('activity', function (Builder $query) use ($sportKey): void {
                $this->sports->applyBestEffortScope($query, $sportKey);
            })
            ->orderByRaw('COALESCE(override_seconds, elapsed_seconds) ASC')
            ->orderBy('achieved_at')
            ->orderBy('id')
            ->get();

        $deduped = $this->sports->deduplicateBestEfforts($efforts->all(), $sportKey, $bestEffortSports);

        usort($deduped, static function (BestEffort $a, BestEffort $b): int {
            $cmp = $a->effectiveSeconds() <=> $b->effectiveSeconds();

            if ($cmp !== 0) {
                return $cmp;
            }

            $dateCmp = $a->achieved_at->getTimestamp() <=> $b->achieved_at->getTimestamp();

            if ($dateCmp !== 0) {
                return $dateCmp;
            }

            return $a->id <=> $b->id;
        });

        /** @var array<string, BestEffort> $allTimeByKey */
        $allTimeByKey = [];
        /** @var array<string, BestEffort> $periodByKey */
        $periodByKey = [];

        foreach ($deduped as $effort) {
            if (! isset($allTimeByKey[$effort->distance_key])) {
                $allTimeByKey[$effort->distance_key] = $effort;
            }

            if ($selectedYear === null) {
                if (! isset($periodByKey[$effort->distance_key])) {
                    $periodByKey[$effort->distance_key] = $effort;
                }
            } elseif ((int) $effort->achieved_at->year === $selectedYear && ! isset($periodByKey[$effort->distance_key])) {
                $periodByKey[$effort->distance_key] = $effort;
            }
        }

        return [$allTimeByKey, $periodByKey];
    }

    /**
     * Compute peak power records (watts and historical W/kg at the date of each ride) with source activity links.
     *
     * @return list<PowerPbRow>
     */
    private function buildPowerRecords(string $sportScopeKey, ?int $selectedYear): array
    {
        $query = Activity::query()
            ->select(['id', 'name', 'started_at_local', 'power_curve'])
            ->whereNotNull('power_curve')
            ->orderBy('started_at_local')
            ->orderBy('id');

        $this->sports->applyScope($query, $sportScopeKey);

        $rides = $query->get();

        /** @var array<int, array{watts: float, activity: Activity}> $allTimeBest */
        $allTimeBest = [];
        /** @var array<int, array{watts: float, activity: Activity}> $periodBest */
        $periodBest = [];

        foreach ($rides as $ride) {
            $curve = $ride->power_curve;

            if (! is_array($curve) || $curve === []) {
                continue;
            }

            $matchesPeriod = $selectedYear === null || (int) $ride->started_at_local->year === $selectedYear;

            foreach (array_keys(self::POWER_PB_DURATIONS) as $seconds) {
                $rawWatts = $curve[$seconds] ?? $curve[(string) $seconds] ?? null;

                if (! is_numeric($rawWatts)) {
                    continue;
                }

                $watts = (float) $rawWatts;

                if ($watts <= 0.0) {
                    continue;
                }

                if (! isset($allTimeBest[$seconds]) || $watts > $allTimeBest[$seconds]['watts']) {
                    $allTimeBest[$seconds] = ['watts' => $watts, 'activity' => $ride];
                }

                if ($matchesPeriod && (! isset($periodBest[$seconds]) || $watts > $periodBest[$seconds]['watts'])) {
                    $periodBest[$seconds] = ['watts' => $watts, 'activity' => $ride];
                }
            }
        }

        /** @var array<string, ?float> $weightByDate */
        $weightByDate = [];
        $rows = [];

        foreach (self::POWER_PB_DURATIONS as $seconds => $meta) {
            $best = $periodBest[$seconds] ?? null;
            $allTime = $allTimeBest[$seconds] ?? null;

            if ($best === null) {
                $rows[] = [
                    'seconds' => $seconds,
                    'label' => $meta['label'],
                    'effort_name' => $meta['effort_name'],
                    'best' => null,
                ];

                continue;
            }

            $achievedDate = $best['activity']->started_at_local->format('Y-m-d');

            if (! array_key_exists($achievedDate, $weightByDate)) {
                $weightByDate[$achievedDate] = $this->resolveWeightKgOnOrBefore($achievedDate);
            }

            $weightKg = $weightByDate[$achievedDate];
            $watts = round($best['watts'], 1);
            $wPerKg = ($weightKg !== null && $weightKg > 0.0)
                ? round($best['watts'] / $weightKg, 2)
                : null;
            $isAllTimePb = $allTime !== null && $best['watts'] >= $allTime['watts'] - 0.001;

            $rows[] = [
                'seconds' => $seconds,
                'label' => $meta['label'],
                'effort_name' => $meta['effort_name'],
                'best' => [
                    'activity_id' => $best['activity']->id,
                    'activity_name' => $best['activity']->name,
                    'achieved_at' => $achievedDate,
                    'watts' => $watts,
                    'w_per_kg' => $wPerKg,
                    'weight_kg' => $weightKg,
                    'is_all_time_pb' => $isAllTimePb,
                ],
            ];
        }

        return $rows;
    }

    /**
     * Build headline endurance records, scoped to the selected sport (or All Sports when null).
     *
     * @return list<HeadlineRecordItem>
     */
    private function buildHeadlines(?int $selectedYear, ?string $selectedSport): array
    {
        $headlines = [];

        if ($selectedSport === null) {
            $candidates = [
                ['longest_run', 'Longest Run', 'distance_meters', 'running', false],
                ['longest_ride', 'Longest Ride', 'distance_meters', 'cycling', false],
                ['biggest_climb', 'Biggest Climb', 'elevation_gain', null, true],
                ['longest_session', 'Longest Session', 'duration_seconds', null, false],
            ];
        } else {
            $sportEntry = $this->sports->get($selectedSport);
            $profile = $sportEntry['best_effort_profile'] ?? null;

            $distanceKey = match ($profile) {
                'running' => 'longest_run',
                'cycling' => 'longest_ride',
                default => 'longest_distance',
            };

            $distanceLabel = match ($profile) {
                'running' => 'Longest Run',
                'cycling' => 'Longest Ride',
                default => 'Longest Distance',
            };

            $candidates = [
                [$distanceKey, $distanceLabel, 'distance_meters', $selectedSport, false],
                ['biggest_climb', 'Biggest Climb', 'elevation_gain', $selectedSport, false],
                ['longest_session', 'Longest Session', 'duration_seconds', $selectedSport, false],
            ];
        }

        foreach ($candidates as [$key, $label, $metricColumn, $sportScopeKey, $excludeLiftAssisted]) {
            $record = $this->resolveHeadlineRecord(
                key: $key,
                label: $label,
                metricColumn: $metricColumn,
                sportScopeKey: $sportScopeKey,
                selectedYear: $selectedYear,
                excludeLiftAssisted: $excludeLiftAssisted,
            );

            if ($record !== null) {
                $headlines[] = $record;
            }
        }

        return $headlines;
    }

    /**
     * @param  'longest_run'|'longest_ride'|'longest_distance'|'biggest_climb'|'longest_session'  $key
     * @param  'distance_meters'|'elevation_gain'|'duration_seconds'  $metricColumn
     * @return ?HeadlineRecordItem
     */
    private function resolveHeadlineRecord(
        string $key,
        string $label,
        string $metricColumn,
        ?string $sportScopeKey,
        ?int $selectedYear,
        bool $excludeLiftAssisted = false,
    ): ?array {
        $baseQuery = Activity::query()
            ->select([
                'id',
                'name',
                'started_at_local',
                'sport_category',
                'sport_discipline',
                'discipline_override',
                'distance_meters',
                'duration_seconds',
                'elevation_gain',
            ])
            ->whereNotNull($metricColumn)
            ->where($metricColumn, '>', 0);

        if ($sportScopeKey !== null) {
            $this->sports->applyScope($baseQuery, $sportScopeKey);
        }

        if ($excludeLiftAssisted) {
            $baseQuery->where(function (Builder $query): void {
                foreach (self::LIFT_ASSISTED_TYPE_PATTERNS as $pattern) {
                    $query->whereRaw('LOWER(COALESCE(activity_type_key, \'\')) NOT LIKE ?', [$pattern]);
                }
            });
        }

        $allTime = (clone $baseQuery)
            ->orderByDesc($metricColumn)
            ->orderBy('started_at_local')
            ->orderBy('id')
            ->first();

        if ($allTime === null) {
            return null;
        }

        if ($selectedYear !== null) {
            $yearStart = sprintf('%04d-01-01 00:00:00', $selectedYear);
            $yearEnd = sprintf('%04d-12-31 23:59:59', $selectedYear);

            $period = (clone $baseQuery)
                ->where('started_at_local', '>=', $yearStart)
                ->where('started_at_local', '<=', $yearEnd)
                ->orderByDesc($metricColumn)
                ->orderBy('started_at_local')
                ->orderBy('id')
                ->first();

            if ($period === null) {
                return null;
            }
        } else {
            $period = $allTime;
        }

        $periodMetric = (float) ($period->{$metricColumn} ?? 0.0);
        $allTimeMetric = (float) ($allTime->{$metricColumn} ?? 0.0);

        return [
            'key' => $key,
            'label' => $label,
            'activity_id' => $period->id,
            'activity_name' => $period->name,
            'achieved_at' => $period->started_at_local->format('Y-m-d'),
            'sport_category' => $period->sport_category,
            'effective_discipline' => $period->discipline_override ?? $period->sport_discipline,
            'distance_meters' => round((float) $period->distance_meters, 1),
            'duration_seconds' => round((float) $period->duration_seconds, 1),
            'elevation_gain' => $period->elevation_gain !== null ? round((float) $period->elevation_gain, 1) : null,
            'is_all_time_pb' => $periodMetric >= $allTimeMetric - 0.001,
        ];
    }

    /**
     * Resolve the athlete's latest weight in kg on or before the given local date (YYYY-MM-DD).
     */
    private function resolveWeightKgOnOrBefore(string $date): ?float
    {
        $measurement = $this->healthSources->applyScope(WeightMeasurement::query(), 'weight')
            ->where('calendar_date', '<=', $date)
            ->orderByDesc('calendar_date')
            ->orderByDesc('measured_at')
            ->orderByDesc('id')
            ->first();

        if ($measurement === null || $measurement->weight_grams <= 0) {
            return null;
        }

        return round($measurement->weight_grams / 1000.0, 2);
    }

    private function resolveRunningBoardHref(string $sportScopeKey): string
    {
        $config = $this->sports->resolvedConfig();
        $boardKey = ($sportScopeKey === 'running' && $config['families']['running']['mode'] === 'split')
            ? 'road_running'
            : $sportScopeKey;
        $entry = $this->sports->get($boardKey);

        return ($entry['href'] ?? route('running.index')).'#best-efforts-board';
    }

    private function resolveCyclingBoardHref(string $sportScopeKey): string
    {
        $config = $this->sports->resolvedConfig();
        $boardKey = ($sportScopeKey === 'cycling' && $config['families']['cycling']['mode'] === 'split')
            ? 'road_cycling'
            : $sportScopeKey;
        $entry = $this->sports->get($boardKey);

        return ($entry['href'] ?? route('cycling.index')).'#cycling-best-efforts';
    }

    private function resolveCyclingPowerHref(string $sportScopeKey): string
    {
        $config = $this->sports->resolvedConfig();
        $boardKey = ($sportScopeKey === 'cycling' && $config['families']['cycling']['mode'] === 'split')
            ? 'road_cycling'
            : $sportScopeKey;
        $entry = $this->sports->get($boardKey);

        return ($entry['href'] ?? route('cycling.index')).'#power-curve';
    }
}
