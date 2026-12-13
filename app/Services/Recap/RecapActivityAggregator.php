<?php

namespace App\Services\Recap;

use App\Models\Activity;
use App\Services\Activities\AnnualActivitySummaryService;
use App\Services\Fitness\TrainingLoadService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * @phpstan-import-type AnnualActivitySummaryPayload from AnnualActivitySummaryService
 * @phpstan-import-type AnnualSummaryDayActivity from AnnualActivitySummaryService
 *
 * @phpstan-type RecapTotalsPayload array{
 *     activities: int,
 *     active_days: int,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float,
 *     calories: int,
 *     training_load: float
 * }
 * @phpstan-type RecapYoyPayload array{
 *     previous_year: int,
 *     is_ytd_comparison: bool,
 *     ytd_cutoff_date: ?string,
 *     has_previous_data: bool,
 *     distance_pct: ?float,
 *     duration_pct: ?float,
 *     elevation_pct: ?float,
 *     calories_pct: ?float,
 *     activities_pct: ?float
 * }
 * @phpstan-type RecapSportBreakdownItem array{
 *     key: string,
 *     label: string,
 *     accent_hex: string,
 *     count: int,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float,
 *     share_pct: float,
 *     avg_duration_seconds: float,
 *     yoy_distance_pct: ?float,
 *     yoy_duration_pct: ?float
 * }
 * @phpstan-type RecapActivityHighlight array{
 *     id: int,
 *     name: string,
 *     sport_category: string,
 *     sport_label: string,
 *     accent_hex: string,
 *     date: string,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float
 * }
 * @phpstan-type RecapHighestAltitudeActivity array{
 *     id: int,
 *     name: string,
 *     sport_category: string,
 *     sport_label: string,
 *     accent_hex: string,
 *     date: string,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float,
 *     max_elevation: float
 * }
 * @phpstan-type RecapCaloriesActivity array{
 *     id: int,
 *     name: string,
 *     sport_category: string,
 *     sport_label: string,
 *     accent_hex: string,
 *     date: string,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float,
 *     calories: int
 * }
 * @phpstan-type RecapBiggestWeek array{
 *     week_start: string,
 *     week_end: string,
 *     label: string,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float,
 *     count: int
 * }
 * @phpstan-type RecapBiggestMonth array{
 *     month: int,
 *     label: string,
 *     short_label: string,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float,
 *     count: int
 * }
 * @phpstan-type RecapPeaksPayload array{
 *     biggest_week: ?RecapBiggestWeek,
 *     biggest_month: ?RecapBiggestMonth,
 *     longest_activity: ?RecapActivityHighlight,
 *     longest_duration_activity: ?RecapActivityHighlight,
 *     biggest_climb_activity: ?RecapActivityHighlight,
 *     highest_altitude_activity: ?RecapHighestAltitudeActivity,
 *     most_calories_activity: ?RecapCaloriesActivity
 * }
 * @phpstan-type RecapConsistencyPayload array{
 *     longest_daily_streak: array{days: int, start_date: ?string, end_date: ?string},
 *     longest_weekly_streak: array{weeks: int, start_week: ?string, end_week: ?string},
 *     busiest_weekday: ?array{day: string, count: int, share_pct: float},
 *     favorite_time_of_day: ?array{bucket: string, label: string, count: int, share_pct: float}
 * }
 * @phpstan-type RecapMonthlyBucket array{
 *     month: int,
 *     label: string,
 *     full_label: string,
 *     activities: int,
 *     active_days: int,
 *     days_in_month: int,
 *     distance_meters: float,
 *     duration_seconds: float
 * }
 * @phpstan-type RecapWeeklyBucket array{
 *     week_index: int,
 *     week_start: string,
 *     week_end: string,
 *     label: string,
 *     month: int,
 *     activities: int,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     elevation_gain: float,
 *     training_load: float,
 *     calories: int,
 *     prev_distance_meters: float,
 *     prev_duration_seconds: float,
 *     prev_elevation_gain: float,
 *     prev_training_load: float,
 *     prev_calories: int,
 *     is_future: bool
 * }
 * @phpstan-type RecapQuarterChapter array{
 *     quarter: int,
 *     label: string,
 *     months_label: string,
 *     activities: int,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     top_sport_label: ?string,
 *     top_sport_accent: ?string,
 *     top_sport_share_pct: float
 * }
 * @phpstan-type RecapHourlyBucket array{
 *     hour: int,
 *     label: string,
 *     count: int,
 *     duration_seconds: float
 * }
 * @phpstan-type RecapWeekdayBucket array{
 *     iso_day: int,
 *     short_label: string,
 *     label: string,
 *     count: int,
 *     duration_seconds: float,
 *     distance_meters: float
 * }
 * @phpstan-type RecapDurationBucket array{
 *     key: string,
 *     label: string,
 *     count: int,
 *     share_pct: float
 * }
 * @phpstan-type RecapRhythmPayload array{
 *     hourly: list<RecapHourlyBucket>,
 *     weekdays: list<RecapWeekdayBucket>,
 *     duration_buckets: list<RecapDurationBucket>,
 *     median_duration_seconds: ?float,
 *     avg_duration_seconds: ?float,
 *     early_sessions_count: int,
 *     evening_sessions_count: int,
 *     outdoor_count: int,
 *     indoor_count: int,
 *     outdoor_pct: float
 * }
 * @phpstan-type RecapPlaceItem array{
 *     name: string,
 *     count: int,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     top_sport_accent: string,
 *     first_month: string,
 *     last_month: string,
 *     months_count: int
 * }
 * @phpstan-type RecapPlacesPayload array{
 *     total_places: int,
 *     top_places: list<RecapPlaceItem>
 * }
 * @phpstan-type RecapLifetimePayload array{
 *     years_active: int,
 *     first_year: ?int,
 *     activities: int,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     sports_count: int
 * }
 * @phpstan-type RecapPerspectivePayload array{
 *     days_in_motion: float,
 *     everests_climbed: float,
 *     marathons_covered: float,
 *     total_heartbeats: int,
 *     cycling_kwh: float,
 *     weeks_elapsed: float,
 *     days_in_scope: int,
 *     active_day_pct: float
 * }
 * @phpstan-type RecapActivityAggregationResult array{
 *     totals: RecapTotalsPayload,
 *     yoy: RecapYoyPayload,
 *     sport_breakdown: list<RecapSportBreakdownItem>,
 *     peaks: RecapPeaksPayload,
 *     consistency: RecapConsistencyPayload,
 *     monthly: list<RecapMonthlyBucket>,
 *     weekly: list<RecapWeeklyBucket>,
 *     chapters: list<RecapQuarterChapter>,
 *     rhythm: RecapRhythmPayload,
 *     places: RecapPlacesPayload,
 *     insights: RecapPerspectivePayload,
 *     annual_summary: AnnualActivitySummaryPayload,
 *     training_follow_sleep_dates: array<string, true>,
 *     late_workout_follow_sleep_dates: array<string, true>
 * }
 */
class RecapActivityAggregator
{
    /**
     * @var array<int, array{short: string, full: string}>
     */
    private const array MONTHS = [
        1 => ['short' => 'Jan', 'full' => 'January'],
        2 => ['short' => 'Feb', 'full' => 'February'],
        3 => ['short' => 'Mar', 'full' => 'March'],
        4 => ['short' => 'Apr', 'full' => 'April'],
        5 => ['short' => 'May', 'full' => 'May'],
        6 => ['short' => 'Jun', 'full' => 'June'],
        7 => ['short' => 'Jul', 'full' => 'July'],
        8 => ['short' => 'Aug', 'full' => 'August'],
        9 => ['short' => 'Sep', 'full' => 'September'],
        10 => ['short' => 'Oct', 'full' => 'October'],
        11 => ['short' => 'Nov', 'full' => 'November'],
        12 => ['short' => 'Dec', 'full' => 'December'],
    ];

    /**
     * @var array<int, string>
     */
    private const array WEEKDAYS = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    ];

    /**
     * @var array<int, string>
     */
    private const array WEEKDAY_SHORT = [
        1 => 'Mon',
        2 => 'Tue',
        3 => 'Wed',
        4 => 'Thu',
        5 => 'Fri',
        6 => 'Sat',
        7 => 'Sun',
    ];

    /**
     * @var array<int, array{label: string, months_label: string}>
     */
    private const array QUARTERS = [
        1 => ['label' => 'Q1', 'months_label' => 'Jan-Mar'],
        2 => ['label' => 'Q2', 'months_label' => 'Apr-Jun'],
        3 => ['label' => 'Q3', 'months_label' => 'Jul-Sep'],
        4 => ['label' => 'Q4', 'months_label' => 'Oct-Dec'],
    ];

    /**
     * @var list<array{key: string, label: string}>
     */
    private const array DURATION_BUCKETS = [
        ['key' => 'under_30m', 'label' => '<30m'],
        ['key' => '30_45m', 'label' => '30-45m'],
        ['key' => '45_60m', 'label' => '45-60m'],
        ['key' => '60_90m', 'label' => '60-90m'],
        ['key' => '90m_plus', 'label' => '90m+'],
    ];

    public function __construct(
        private readonly RecapSportMetaResolver $sportMeta,
    ) {}

    /**
     * @return list<int>
     */
    public function queryAvailableYears(string $todayEndExclusive): array
    {
        return array_values(
            Activity::query()
                ->toBase()
                ->where('started_at_local', '<', $todayEndExclusive)
                ->selectRaw('DISTINCT CAST(substr(started_at_local, 1, 4) AS INTEGER) AS year')
                ->orderByDesc('year')
                ->pluck('year')
                ->filter(static fn (mixed $yr): bool => is_numeric($yr) && (int) $yr >= 1970 && (int) $yr <= 2100)
                ->map(static fn (mixed $yr): int => (int) $yr)
                ->all(),
        );
    }

    /**
     * @param  list<int>  $availableYears
     * @return RecapLifetimePayload
     */
    public function buildLifetimeTotals(string $todayEndExclusive, array $availableYears): array
    {
        $agg = Activity::query()
            ->toBase()
            ->where('started_at_local', '<', $todayEndExclusive)
            ->selectRaw('
                COUNT(*) as activities,
                COALESCE(SUM(CASE WHEN distance_meters > 0 THEN distance_meters ELSE 0 END), 0) as distance_meters,
                COALESCE(SUM(CASE WHEN duration_seconds > 0 THEN duration_seconds ELSE 0 END), 0) as duration_seconds
            ')
            ->first();

        $activities = is_numeric($agg->activities ?? null) ? (int) $agg->activities : 0;

        if ($activities === 0) {
            return [
                'years_active' => 0,
                'first_year' => null,
                'activities' => 0,
                'distance_meters' => 0.0,
                'duration_seconds' => 0.0,
                'sports_count' => 0,
            ];
        }

        $rawSports = Activity::query()
            ->toBase()
            ->where('started_at_local', '<', $todayEndExclusive)
            ->distinct()
            ->pluck('sport_category');

        /** @var array<string, true> $sportsMap */
        $sportsMap = [];

        foreach ($rawSports as $rawCategory) {
            $sportsMap[$this->sportMeta->normalizeCategory(is_string($rawCategory) ? $rawCategory : null)] = true;
        }

        return [
            'years_active' => count($availableYears),
            'first_year' => $availableYears !== [] ? min($availableYears) : null,
            'activities' => $activities,
            'distance_meters' => round(is_numeric($agg->distance_meters ?? null) ? (float) $agg->distance_meters : 0.0, 1),
            'duration_seconds' => round(is_numeric($agg->duration_seconds ?? null) ? (float) $agg->duration_seconds : 0.0, 1),
            'sports_count' => count($sportsMap),
        ];
    }

    /**
     * @param  list<int>  $availableYears
     * @return RecapActivityAggregationResult
     */
    public function aggregateYear(
        int $selectedYear,
        bool $isCurrentYear,
        string $todayDate,
        string $yearStartDate,
        string $yearEndDate,
        string $yearStart,
        string $yearEnd,
        array $availableYears,
    ): array {
        $previousYear = $selectedYear - 1;
        $prevStart = sprintf('%04d-01-01 00:00:00', $previousYear);
        $prevFullYearEnd = sprintf('%04d-01-01 00:00:00', $selectedYear);

        if ($isCurrentYear) {
            $todayCarbon = CarbonImmutable::createFromFormat('!Y-m-d', $todayDate, 'UTC') ?? CarbonImmutable::parse($todayDate, 'UTC');
            $daysInPrevMonth = CarbonImmutable::create($previousYear, $todayCarbon->month, 1)->daysInMonth;
            $prevCutoffDay = min($todayCarbon->day, $daysInPrevMonth);
            $prevEndDate = sprintf('%04d-%02d-%02d', $previousYear, $todayCarbon->month, $prevCutoffDay);
            $prevEnd = $this->nextDayStart($prevEndDate);
            $ytdCutoffDate = $todayDate;
        } else {
            $prevEnd = $prevFullYearEnd;
            $ytdCutoffDate = null;
        }

        $weekCalendar = $this->buildYearWeekCalendar($selectedYear);
        $weekCount = count($weekCalendar);
        $previousAgg = $this->aggregatePreviousYear($previousYear, $prevStart, $prevEnd, $prevFullYearEnd, $weekCount);
        $previousStats = $previousAgg['yoy_totals'];

        $activities = Activity::query()
            ->select([
                'id',
                'name',
                'sport_category',
                'sport_discipline',
                'discipline_override',
                'is_indoor',
                'started_at_local',
                'location_name',
                'distance_meters',
                'duration_seconds',
                'elevation_gain',
                'max_elevation',
                'calories',
                'avg_hr',
                'total_work',
                'tss',
                'training_load',
            ])
            ->where('started_at_local', '>=', $yearStart)
            ->where('started_at_local', '<', $yearEnd)
            ->orderBy('started_at_local')
            ->orderBy('id')
            ->get();

        $monthly = $this->initMonthlyBuckets($selectedYear);
        $weekly = $this->initWeeklyBuckets($weekCalendar, $isCurrentYear, $todayDate, $previousAgg['weekly']);
        $chapters = $this->initQuarterChapters();

        /** @var array<string, int> $weekIndexByStart */
        $weekIndexByStart = [];

        foreach ($weekCalendar as $idx => $meta) {
            $weekIndexByStart[$meta['iso_week_start']] = $idx;
        }

        /** @var array<int, array<string, true>> $monthActiveDates */
        $monthActiveDates = [];
        /** @var array<int, float> $monthElevationGain */
        $monthElevationGain = [];
        /** @var array<int, array<string, array{count: int, distance_meters: float, duration_seconds: float}>> $quarterSports */
        $quarterSports = [];
        /** @var array<string, array{count: int, distance_meters: float, duration_seconds: float, elevation_gain: float}> $sportBuckets */
        $sportBuckets = [];
        /** @var array<string, true> $activeWeekStarts */
        $activeWeekStarts = [];
        /** @var array<string, true> $activeDatesMap */
        $activeDatesMap = [];
        /** @var array<string, true> $trainingFollowSleepDates */
        $trainingFollowSleepDates = $previousAgg['jan1_training_follow'] ? [$yearStartDate => true] : [];
        /** @var array<string, true> $lateWorkoutFollowSleepDates */
        $lateWorkoutFollowSleepDates = $previousAgg['jan1_late_follow'] ? [$yearStartDate => true] : [];
        /** @var array<int, array{count: int, duration: float, distance: float}> $weekdayBuckets */
        $weekdayBuckets = [];
        /** @var array<int, array{count: int, duration_seconds: float}> $hourlyBuckets */
        $hourlyBuckets = [];
        /** @var array<string, int> $durationBucketCounts */
        $durationBucketCounts = [];
        /** @var list<float> $durations */
        $durations = [];
        /** @var array<string, array{label: string, count: int, duration: float}> $timeOfDayBuckets */
        $timeOfDayBuckets = [];
        /** @var array<string, array{variants: array<string, array{name: string, count: int}>, count: int, distance_meters: float, duration_seconds: float, sports: array<string, array{count: int, duration_seconds: float}>, first_month: int, last_month: int, months: array<int, true>}> $placeBuckets */
        $placeBuckets = [];
        /** @var array<string, array{activities: int, distance_meters: float, elevation_gain: float, duration_seconds: float, calories: int, training_load: float, items: list<AnnualSummaryDayActivity>}> $dailySummaryMap */
        $dailySummaryMap = [];

        for ($h = 0; $h < 24; $h++) {
            $hourlyBuckets[$h] = ['count' => 0, 'duration_seconds' => 0.0];
        }

        foreach (self::DURATION_BUCKETS as $bucketMeta) {
            $durationBucketCounts[$bucketMeta['key']] = 0;
        }

        $totalActivities = 0;
        $totalDistance = 0.0;
        $totalDuration = 0.0;
        $totalElevation = 0.0;
        $totalCalories = 0;
        $totalLoad = 0.0;
        $totalHeartbeats = 0;
        $cyclingWorkKj = 0.0;

        $earlySessionsCount = 0;
        $eveningSessionsCount = 0;
        $outdoorCount = 0;
        $indoorCount = 0;

        $longestActivity = null;
        $longestDistance = 0.0;
        $longestDurationActivity = null;
        $longestDuration = 0.0;
        $biggestClimbActivity = null;
        $biggestClimb = 0.0;
        $highestAltitudeActivity = null;
        $highestAltitude = null;
        $mostCaloriesActivity = null;
        $mostCalories = 0;

        foreach ($activities as $activity) {
            $startedAt = $activity->started_at_local;
            $dateStr = $startedAt->format('Y-m-d');
            $monthIndex = $startedAt->month;
            $quarterIndex = intdiv($monthIndex - 1, 3) + 1;
            $isoDay = $startedAt->dayOfWeekIso;
            $hour = $startedAt->hour;
            $isoWeekStart = $startedAt->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d');
            $weekIdx = $weekIndexByStart[$isoWeekStart] ?? ($weekCount - 1);

            $distance = max(0.0, (float) $activity->distance_meters);
            $duration = max(0.0, (float) $activity->duration_seconds);
            $elevation = max(0.0, (float) ($activity->elevation_gain ?? 0.0));
            $maxElevation = $activity->max_elevation !== null ? (float) $activity->max_elevation : null;
            $calories = max(0, (int) ($activity->calories ?? 0));
            $load = TrainingLoadService::primaryLoad($activity);
            $category = $this->sportMeta->normalizeCategory($activity->sport_category);

            $totalActivities++;
            $totalDistance += $distance;
            $totalDuration += $duration;
            $totalElevation += $elevation;
            $totalCalories += $calories;
            $totalLoad += $load;

            if ($activity->avg_hr !== null && $activity->avg_hr > 0 && $duration > 0.0) {
                $totalHeartbeats += (int) round(($activity->avg_hr * $duration) / 60.0);
            }

            if ($category === 'biking') {
                $workKj = Activity::normalizeWorkKj($activity->total_work);

                if ($workKj !== null) {
                    $cyclingWorkKj += $workKj;
                }
            }

            $activeDatesMap[$dateStr] = true;
            $activeWeekStarts[$isoWeekStart] = true;
            $followNightDate = $startedAt->addDay()->format('Y-m-d');
            $trainingFollowSleepDates[$followNightDate] = true;

            if ($hour >= 4 && $hour < 7) {
                $earlySessionsCount++;
            }

            if ($hour >= 19) {
                $eveningSessionsCount++;
                $lateWorkoutFollowSleepDates[$followNightDate] = true;
            }

            if ($activity->is_indoor) {
                $indoorCount++;
            } else {
                $outdoorCount++;
            }

            if (! isset($dailySummaryMap[$dateStr])) {
                $dailySummaryMap[$dateStr] = [
                    'activities' => 0,
                    'distance_meters' => 0.0,
                    'elevation_gain' => 0.0,
                    'duration_seconds' => 0.0,
                    'calories' => 0,
                    'training_load' => 0.0,
                    'items' => [],
                ];
            }

            $dailySummaryMap[$dateStr]['activities']++;
            $dailySummaryMap[$dateStr]['distance_meters'] += $distance;
            $dailySummaryMap[$dateStr]['elevation_gain'] += $elevation;
            $dailySummaryMap[$dateStr]['duration_seconds'] += $duration;
            $dailySummaryMap[$dateStr]['calories'] += $calories;
            $dailySummaryMap[$dateStr]['training_load'] += $load;
            $dailySummaryMap[$dateStr]['items'][] = [
                'id' => $activity->id,
                'name' => $activity->name !== '' ? $activity->name : 'Activity',
                'sport_category' => $activity->sport_category !== '' ? $activity->sport_category : 'other',
                'effective_discipline' => $activity->effectiveDiscipline(),
                'distance_meters' => round($distance, 1),
                'duration_seconds' => round($duration, 1),
            ];

            if (isset($monthly[$monthIndex])) {
                $monthly[$monthIndex]['activities']++;
                $monthly[$monthIndex]['distance_meters'] += $distance;
                $monthly[$monthIndex]['duration_seconds'] += $duration;
                $monthElevationGain[$monthIndex] = ($monthElevationGain[$monthIndex] ?? 0.0) + $elevation;
                $monthActiveDates[$monthIndex][$dateStr] = true;
            }

            if (isset($weekly[$weekIdx])) {
                $weekly[$weekIdx]['activities']++;
                $weekly[$weekIdx]['distance_meters'] += $distance;
                $weekly[$weekIdx]['duration_seconds'] += $duration;
                $weekly[$weekIdx]['elevation_gain'] += $elevation;
                $weekly[$weekIdx]['training_load'] += $load;
                $weekly[$weekIdx]['calories'] += $calories;
            }

            if (! isset($sportBuckets[$category])) {
                $sportBuckets[$category] = [
                    'count' => 0,
                    'distance_meters' => 0.0,
                    'duration_seconds' => 0.0,
                    'elevation_gain' => 0.0,
                ];
            }

            $sportBuckets[$category]['count']++;
            $sportBuckets[$category]['distance_meters'] += $distance;
            $sportBuckets[$category]['duration_seconds'] += $duration;
            $sportBuckets[$category]['elevation_gain'] += $elevation;

            if (isset($chapters[$quarterIndex])) {
                $chapters[$quarterIndex]['activities']++;
                $chapters[$quarterIndex]['distance_meters'] += $distance;
                $chapters[$quarterIndex]['duration_seconds'] += $duration;

                if (! isset($quarterSports[$quarterIndex][$category])) {
                    $quarterSports[$quarterIndex][$category] = [
                        'count' => 0,
                        'distance_meters' => 0.0,
                        'duration_seconds' => 0.0,
                    ];
                }

                $quarterSports[$quarterIndex][$category]['count']++;
                $quarterSports[$quarterIndex][$category]['distance_meters'] += $distance;
                $quarterSports[$quarterIndex][$category]['duration_seconds'] += $duration;
            }

            if (! isset($weekdayBuckets[$isoDay])) {
                $weekdayBuckets[$isoDay] = ['count' => 0, 'duration' => 0.0, 'distance' => 0.0];
            }
            $weekdayBuckets[$isoDay]['count']++;
            $weekdayBuckets[$isoDay]['duration'] += $duration;
            $weekdayBuckets[$isoDay]['distance'] += $distance;

            if (isset($hourlyBuckets[$hour])) {
                $hourlyBuckets[$hour]['count']++;
                $hourlyBuckets[$hour]['duration_seconds'] += $duration;
            }

            $durations[] = $duration;
            $durationBucketCounts[$this->classifyDurationBucket($duration)]++;

            [$todKey, $todLabel] = $this->classifyTimeOfDay($hour);

            if (! isset($timeOfDayBuckets[$todKey])) {
                $timeOfDayBuckets[$todKey] = ['label' => $todLabel, 'count' => 0, 'duration' => 0.0];
            }
            $timeOfDayBuckets[$todKey]['count']++;
            $timeOfDayBuckets[$todKey]['duration'] += $duration;

            if (is_string($activity->location_name)) {
                $trimmedLocation = preg_replace('/\s+/', ' ', trim($activity->location_name)) ?? trim($activity->location_name);

                if ($trimmedLocation !== '') {
                    $placeKey = 'p:'.mb_strtolower($trimmedLocation);
                    $variantKey = 'v:'.$trimmedLocation;

                    if (! isset($placeBuckets[$placeKey])) {
                        $placeBuckets[$placeKey] = [
                            'variants' => [],
                            'count' => 0,
                            'distance_meters' => 0.0,
                            'duration_seconds' => 0.0,
                            'sports' => [],
                            'first_month' => $monthIndex,
                            'last_month' => $monthIndex,
                            'months' => [],
                        ];
                    }

                    if (! isset($placeBuckets[$placeKey]['variants'][$variantKey])) {
                        $placeBuckets[$placeKey]['variants'][$variantKey] = [
                            'name' => $trimmedLocation,
                            'count' => 0,
                        ];
                    }

                    $placeBuckets[$placeKey]['variants'][$variantKey]['count']++;
                    $placeBuckets[$placeKey]['count']++;
                    $placeBuckets[$placeKey]['distance_meters'] += $distance;
                    $placeBuckets[$placeKey]['duration_seconds'] += $duration;
                    $placeBuckets[$placeKey]['first_month'] = min($placeBuckets[$placeKey]['first_month'], $monthIndex);
                    $placeBuckets[$placeKey]['last_month'] = max($placeBuckets[$placeKey]['last_month'], $monthIndex);
                    $placeBuckets[$placeKey]['months'][$monthIndex] = true;

                    if (! isset($placeBuckets[$placeKey]['sports'][$category])) {
                        $placeBuckets[$placeKey]['sports'][$category] = ['count' => 0, 'duration_seconds' => 0.0];
                    }

                    $placeBuckets[$placeKey]['sports'][$category]['count']++;
                    $placeBuckets[$placeKey]['sports'][$category]['duration_seconds'] += $duration;
                }
            }

            if ($distance > 0.0 && ($longestActivity === null || $distance > $longestDistance)) {
                $longestDistance = $distance;
                $longestActivity = $this->formatActivityHighlight($activity);
            }

            if ($duration > 0.0 && ($longestDurationActivity === null || $duration > $longestDuration)) {
                $longestDuration = $duration;
                $longestDurationActivity = $this->formatActivityHighlight($activity);
            }

            if ($elevation > 0.0 && ($biggestClimbActivity === null || $elevation > $biggestClimb)) {
                $biggestClimb = $elevation;
                $biggestClimbActivity = $this->formatActivityHighlight($activity);
            }

            if ($maxElevation !== null && ($highestAltitude === null || $maxElevation > $highestAltitude)) {
                $highestAltitude = $maxElevation;
                $highestAltitudeActivity = [
                    ...$this->formatActivityHighlight($activity),
                    'max_elevation' => round($maxElevation, 1),
                ];
            }

            if ($calories > 0 && ($mostCaloriesActivity === null || $calories > $mostCalories)) {
                $mostCalories = $calories;
                $mostCaloriesActivity = [
                    ...$this->formatActivityHighlight($activity),
                    'calories' => $calories,
                ];
            }
        }

        $activeDaysCount = count($activeDatesMap);

        $totals = [
            'activities' => $totalActivities,
            'active_days' => $activeDaysCount,
            'distance_meters' => round($totalDistance, 1),
            'duration_seconds' => round($totalDuration, 1),
            'elevation_gain' => round($totalElevation, 1),
            'calories' => $totalCalories,
            'training_load' => round($totalLoad, 1),
        ];

        $yoy = [
            'previous_year' => $previousYear,
            'is_ytd_comparison' => $isCurrentYear,
            'ytd_cutoff_date' => $ytdCutoffDate,
            'has_previous_data' => $previousStats['activities'] > 0,
            'distance_pct' => $this->percentDelta($totals['distance_meters'], $previousStats['distance_meters']),
            'duration_pct' => $this->percentDelta($totals['duration_seconds'], $previousStats['duration_seconds']),
            'elevation_pct' => $this->percentDelta($totals['elevation_gain'], $previousStats['elevation_gain']),
            'calories_pct' => $this->percentDelta((float) $totals['calories'], (float) $previousStats['calories']),
            'activities_pct' => $this->percentDelta((float) $totals['activities'], (float) $previousStats['activities']),
        ];

        $sports = $this->finalizeSportBreakdown($sportBuckets, $previousAgg['yoy_sports'], $totalDuration, $totalActivities);
        $monthlyList = $this->finalizeMonthlyBuckets($monthly, $monthActiveDates);
        $weeklyList = $this->finalizeWeeklyBuckets($weekly);
        $chaptersList = $this->finalizeQuarterChapters($chapters, $quarterSports);

        $activeDates = array_keys($activeDatesMap);
        sort($activeDates);

        $dailyStreak = $this->computeLongestConsecutiveStreak($activeDates, 1);
        $weeklyStreak = $this->computeLongestConsecutiveStreak(array_keys($activeWeekStarts), 7);

        $peaks = [
            'biggest_week' => $this->pickBiggestWeek($weeklyList),
            'biggest_month' => $this->pickBiggestMonth($monthlyList, $monthElevationGain),
            'longest_activity' => $longestActivity,
            'longest_duration_activity' => $longestDurationActivity,
            'biggest_climb_activity' => $biggestClimbActivity,
            'highest_altitude_activity' => $highestAltitudeActivity,
            'most_calories_activity' => $mostCaloriesActivity,
        ];

        $consistency = [
            'longest_daily_streak' => [
                'days' => $dailyStreak['length'],
                'start_date' => $dailyStreak['start'],
                'end_date' => $dailyStreak['end'],
            ],
            'longest_weekly_streak' => [
                'weeks' => $weeklyStreak['length'],
                'start_week' => $weeklyStreak['start'],
                'end_week' => $weeklyStreak['end'],
            ],
            'busiest_weekday' => $this->pickBusiestWeekday($weekdayBuckets, $totalActivities),
            'favorite_time_of_day' => $this->pickFavoriteTimeOfDay($timeOfDayBuckets, $totalActivities),
        ];

        $rhythm = $this->buildRhythm(
            $hourlyBuckets,
            $weekdayBuckets,
            $durationBucketCounts,
            $durations,
            $totalDuration,
            $totalActivities,
            $earlySessionsCount,
            $eveningSessionsCount,
            $outdoorCount,
            $indoorCount,
        );

        $places = $this->finalizePlaces($placeBuckets);
        $insights = $this->buildPerspectiveInsights(
            $yearStartDate,
            $yearEndDate,
            $activeDaysCount,
            $totalDistance,
            $totalDuration,
            $totalElevation,
            $totalHeartbeats,
            $cyclingWorkKj,
        );

        return [
            'totals' => $totals,
            'yoy' => $yoy,
            'sport_breakdown' => $sports,
            'peaks' => $peaks,
            'consistency' => $consistency,
            'monthly' => $monthlyList,
            'weekly' => $weeklyList,
            'chapters' => $chaptersList,
            'rhythm' => $rhythm,
            'places' => $places,
            'insights' => $insights,
            'annual_summary' => $this->finalizeAnnualSummary($todayDate, $availableYears, $dailySummaryMap),
            'training_follow_sleep_dates' => $trainingFollowSleepDates,
            'late_workout_follow_sleep_dates' => $lateWorkoutFollowSleepDates,
        ];
    }

    /**
     * Build Monday-Sunday calendar weeks clipped to [Jan 1, Dec 31] of the given year.
     *
     * @return list<array{iso_week_start: string, week_start: string, week_end: string, label: string, month: int}>
     */
    private function buildYearWeekCalendar(int $year): array
    {
        $yearStart = CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'UTC');
        $yearEnd = CarbonImmutable::create($year, 12, 31, 0, 0, 0, 'UTC');

        $weeks = [];
        $cursor = $yearStart->startOfWeek(CarbonInterface::MONDAY);

        while ($cursor->lessThanOrEqualTo($yearEnd)) {
            $clampedStart = $cursor->lessThan($yearStart) ? $yearStart : $cursor;
            $weekEndRaw = $cursor->addDays(6);
            $clampedEnd = $weekEndRaw->greaterThan($yearEnd) ? $yearEnd : $weekEndRaw;

            $weeks[] = [
                'iso_week_start' => $cursor->format('Y-m-d'),
                'week_start' => $clampedStart->format('Y-m-d'),
                'week_end' => $clampedEnd->format('Y-m-d'),
                'label' => $clampedStart->format('M j'),
                'month' => $clampedStart->month,
            ];

            $cursor = $cursor->addDays(7);
        }

        return $weeks;
    }

    /**
     * @return array{
     *     yoy_totals: array{activities: int, distance_meters: float, duration_seconds: float, elevation_gain: float, calories: int},
     *     yoy_sports: array<string, array{distance_meters: float, duration_seconds: float}>,
     *     weekly: array<int, array{distance_meters: float, duration_seconds: float, elevation_gain: float, training_load: float, calories: int}>,
     *     jan1_training_follow: bool,
     *     jan1_late_follow: bool
     * }
     */
    private function aggregatePreviousYear(
        int $previousYear,
        string $prevStart,
        string $prevEndExclusive,
        string $prevFullYearEndExclusive,
        int $targetWeekCount,
    ): array {
        $rows = Activity::query()
            ->toBase()
            ->select([
                'sport_category',
                'started_at_local',
                'distance_meters',
                'duration_seconds',
                'elevation_gain',
                'calories',
                'tss',
                'training_load',
            ])
            ->where('started_at_local', '>=', $prevStart)
            ->where('started_at_local', '<', $prevFullYearEndExclusive)
            ->get();

        $prevWeekCalendar = $this->buildYearWeekCalendar($previousYear);
        /** @var array<string, int> $prevWeekIndexByStart */
        $prevWeekIndexByStart = [];

        foreach ($prevWeekCalendar as $idx => $meta) {
            $prevWeekIndexByStart[$meta['iso_week_start']] = min($targetWeekCount - 1, $idx);
        }

        $yoyActivities = 0;
        $yoyDistance = 0.0;
        $yoyDuration = 0.0;
        $yoyElevation = 0.0;
        $yoyCalories = 0;
        $jan1TrainingFollow = false;
        $jan1LateFollow = false;
        $dec31Date = sprintf('%04d-12-31', $previousYear);

        /** @var array<string, array{distance_meters: float, duration_seconds: float}> $yoySports */
        $yoySports = [];
        /** @var array<int, array{distance_meters: float, duration_seconds: float, elevation_gain: float, training_load: float, calories: int}> $weekly */
        $weekly = [];

        for ($w = 0; $w < $targetWeekCount; $w++) {
            $weekly[$w] = [
                'distance_meters' => 0.0,
                'duration_seconds' => 0.0,
                'elevation_gain' => 0.0,
                'training_load' => 0.0,
                'calories' => 0,
            ];
        }

        foreach ($rows as $row) {
            $startedAtStr = is_string($row->started_at_local ?? null) ? $row->started_at_local : '';

            if (strlen($startedAtStr) < 10) {
                continue;
            }

            $dateStr = substr($startedAtStr, 0, 10);
            $startedAt = CarbonImmutable::parse($startedAtStr, 'UTC');
            $isoWeekStart = $startedAt->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d');
            $weekIdx = $prevWeekIndexByStart[$isoWeekStart] ?? ($targetWeekCount - 1);

            $distance = is_numeric($row->distance_meters ?? null) ? max(0.0, (float) $row->distance_meters) : 0.0;
            $duration = is_numeric($row->duration_seconds ?? null) ? max(0.0, (float) $row->duration_seconds) : 0.0;
            $elevation = is_numeric($row->elevation_gain ?? null) ? max(0.0, (float) $row->elevation_gain) : 0.0;
            $calories = is_numeric($row->calories ?? null) ? max(0, (int) round((float) $row->calories)) : 0;
            $tss = is_numeric($row->tss ?? null) ? (float) $row->tss : null;
            $trainingLoad = is_numeric($row->training_load ?? null) ? (float) $row->training_load : null;
            $load = TrainingLoadService::primaryLoadFromValues($tss, $trainingLoad);

            if (isset($weekly[$weekIdx])) {
                $weekly[$weekIdx]['distance_meters'] += $distance;
                $weekly[$weekIdx]['duration_seconds'] += $duration;
                $weekly[$weekIdx]['elevation_gain'] += $elevation;
                $weekly[$weekIdx]['training_load'] += $load;
                $weekly[$weekIdx]['calories'] += $calories;
            }

            if ($dateStr === $dec31Date) {
                $jan1TrainingFollow = true;

                if ($startedAt->hour >= 19) {
                    $jan1LateFollow = true;
                }
            }

            if ($startedAt->format('Y-m-d H:i:s') < $prevEndExclusive) {
                $yoyActivities++;
                $yoyDistance += $distance;
                $yoyDuration += $duration;
                $yoyElevation += $elevation;
                $yoyCalories += $calories;

                $category = $this->sportMeta->normalizeCategory(is_string($row->sport_category ?? null) ? $row->sport_category : null);

                if (! isset($yoySports[$category])) {
                    $yoySports[$category] = [
                        'distance_meters' => 0.0,
                        'duration_seconds' => 0.0,
                    ];
                }

                $yoySports[$category]['distance_meters'] += $distance;
                $yoySports[$category]['duration_seconds'] += $duration;
            }
        }

        return [
            'yoy_totals' => [
                'activities' => $yoyActivities,
                'distance_meters' => round($yoyDistance, 1),
                'duration_seconds' => round($yoyDuration, 1),
                'elevation_gain' => round($yoyElevation, 1),
                'calories' => $yoyCalories,
            ],
            'yoy_sports' => $yoySports,
            'weekly' => $weekly,
            'jan1_training_follow' => $jan1TrainingFollow,
            'jan1_late_follow' => $jan1LateFollow,
        ];
    }

    private function nextDayStart(string $date): string
    {
        return CarbonImmutable::parse($date, 'UTC')->addDay()->format('Y-m-d').' 00:00:00';
    }

    private function percentDelta(float $current, float $previous): ?float
    {
        if ($previous <= 0.0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100.0, 1);
    }

    /**
     * @param  array<string, array{count: int, distance_meters: float, duration_seconds: float, elevation_gain: float}>  $buckets
     * @param  array<string, array{distance_meters: float, duration_seconds: float}>  $prevSportBuckets
     * @return list<RecapSportBreakdownItem>
     */
    private function finalizeSportBreakdown(
        array $buckets,
        array $prevSportBuckets,
        float $totalDuration,
        int $totalActivities,
    ): array {
        $items = [];

        foreach ($buckets as $key => $bucket) {
            $meta = $this->sportMeta->resolveMeta($key);
            $sharePct = $totalDuration > 0.0
                ? round(($bucket['duration_seconds'] / $totalDuration) * 100.0, 1)
                : ($totalActivities > 0 ? round(($bucket['count'] / $totalActivities) * 100.0, 1) : 0.0);

            $distanceRounded = round($bucket['distance_meters'], 1);
            $durationRounded = round($bucket['duration_seconds'], 1);
            $prevSport = $prevSportBuckets[$key] ?? null;

            $items[] = [
                'key' => $key,
                'label' => $meta['label'],
                'accent_hex' => $meta['accent_hex'],
                'count' => $bucket['count'],
                'distance_meters' => $distanceRounded,
                'duration_seconds' => $durationRounded,
                'elevation_gain' => round($bucket['elevation_gain'], 1),
                'share_pct' => $sharePct,
                'avg_duration_seconds' => $bucket['count'] > 0 ? round($bucket['duration_seconds'] / $bucket['count'], 1) : 0.0,
                'yoy_distance_pct' => $this->percentDelta($distanceRounded, round($prevSport['distance_meters'] ?? 0.0, 1)),
                'yoy_duration_pct' => $this->percentDelta($durationRounded, round($prevSport['duration_seconds'] ?? 0.0, 1)),
            ];
        }

        usort($items, static function (array $a, array $b): int {
            $durationCmp = $b['duration_seconds'] <=> $a['duration_seconds'];

            if ($durationCmp !== 0) {
                return $durationCmp;
            }

            $distanceCmp = $b['distance_meters'] <=> $a['distance_meters'];

            if ($distanceCmp !== 0) {
                return $distanceCmp;
            }

            return $b['count'] <=> $a['count'];
        });

        return $items;
    }

    /**
     * @return RecapActivityHighlight
     */
    private function formatActivityHighlight(Activity $activity): array
    {
        $registry = $this->sportMeta->registry();
        $sportKey = $registry->resolveActivitySportKey($activity);
        $entry = $registry->get($sportKey) ?? $registry->get($activity->sport_category);

        return [
            'id' => $activity->id,
            'name' => $activity->name !== '' ? $activity->name : 'Activity',
            'sport_category' => $activity->sport_category,
            'sport_label' => $entry['label'] ?? 'Other',
            'accent_hex' => $entry['accent_hex'] ?? '#71717a',
            'date' => $activity->started_at_local->format('Y-m-d'),
            'distance_meters' => round(max(0.0, (float) $activity->distance_meters), 1),
            'duration_seconds' => round(max(0.0, (float) $activity->duration_seconds), 1),
            'elevation_gain' => round(max(0.0, (float) ($activity->elevation_gain ?? 0.0)), 1),
        ];
    }

    /**
     * @return array<int, RecapMonthlyBucket>
     */
    private function initMonthlyBuckets(int $selectedYear): array
    {
        $buckets = [];

        foreach (self::MONTHS as $month => $labels) {
            $buckets[$month] = [
                'month' => $month,
                'label' => $labels['short'],
                'full_label' => $labels['full'],
                'activities' => 0,
                'active_days' => 0,
                'days_in_month' => CarbonImmutable::create($selectedYear, $month, 1)->daysInMonth,
                'distance_meters' => 0.0,
                'duration_seconds' => 0.0,
            ];
        }

        return $buckets;
    }

    /**
     * @param  array<int, RecapMonthlyBucket>  $monthly
     * @param  array<int, array<string, true>>  $monthActiveDates
     * @return list<RecapMonthlyBucket>
     */
    private function finalizeMonthlyBuckets(array $monthly, array $monthActiveDates): array
    {
        $result = [];

        foreach ($monthly as $monthIndex => $bucket) {
            $result[] = [
                'month' => $bucket['month'],
                'label' => $bucket['label'],
                'full_label' => $bucket['full_label'],
                'activities' => $bucket['activities'],
                'active_days' => count($monthActiveDates[$monthIndex] ?? []),
                'days_in_month' => $bucket['days_in_month'],
                'distance_meters' => round($bucket['distance_meters'], 1),
                'duration_seconds' => round($bucket['duration_seconds'], 1),
            ];
        }

        return $result;
    }

    /**
     * @param  list<array{iso_week_start: string, week_start: string, week_end: string, label: string, month: int}>  $weekCalendar
     * @param  array<int, array{distance_meters: float, duration_seconds: float, elevation_gain: float, training_load: float, calories: int}>  $prevWeekly
     * @return array<int, RecapWeeklyBucket>
     */
    private function initWeeklyBuckets(
        array $weekCalendar,
        bool $isCurrentYear,
        string $todayDate,
        array $prevWeekly,
    ): array {
        $buckets = [];

        foreach ($weekCalendar as $i => $meta) {
            $prev = $prevWeekly[$i] ?? [
                'distance_meters' => 0.0,
                'duration_seconds' => 0.0,
                'elevation_gain' => 0.0,
                'training_load' => 0.0,
                'calories' => 0,
            ];

            $buckets[$i] = [
                'week_index' => $i + 1,
                'week_start' => $meta['week_start'],
                'week_end' => $meta['week_end'],
                'label' => $meta['label'],
                'month' => $meta['month'],
                'activities' => 0,
                'distance_meters' => 0.0,
                'duration_seconds' => 0.0,
                'elevation_gain' => 0.0,
                'training_load' => 0.0,
                'calories' => 0,
                'prev_distance_meters' => $prev['distance_meters'],
                'prev_duration_seconds' => $prev['duration_seconds'],
                'prev_elevation_gain' => $prev['elevation_gain'],
                'prev_training_load' => $prev['training_load'],
                'prev_calories' => $prev['calories'],
                'is_future' => $isCurrentYear && $meta['week_start'] > $todayDate,
            ];
        }

        return $buckets;
    }

    /**
     * @param  array<int, RecapWeeklyBucket>  $weekly
     * @return list<RecapWeeklyBucket>
     */
    private function finalizeWeeklyBuckets(array $weekly): array
    {
        $result = [];

        foreach ($weekly as $bucket) {
            $result[] = [
                'week_index' => $bucket['week_index'],
                'week_start' => $bucket['week_start'],
                'week_end' => $bucket['week_end'],
                'label' => $bucket['label'],
                'month' => $bucket['month'],
                'activities' => $bucket['activities'],
                'distance_meters' => round($bucket['distance_meters'], 1),
                'duration_seconds' => round($bucket['duration_seconds'], 1),
                'elevation_gain' => round($bucket['elevation_gain'], 1),
                'training_load' => round($bucket['training_load'], 1),
                'calories' => $bucket['calories'],
                'prev_distance_meters' => round($bucket['prev_distance_meters'], 1),
                'prev_duration_seconds' => round($bucket['prev_duration_seconds'], 1),
                'prev_elevation_gain' => round($bucket['prev_elevation_gain'], 1),
                'prev_training_load' => round($bucket['prev_training_load'], 1),
                'prev_calories' => $bucket['prev_calories'],
                'is_future' => $bucket['is_future'],
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array{quarter: int, label: string, months_label: string, activities: int, distance_meters: float, duration_seconds: float}>
     */
    private function initQuarterChapters(): array
    {
        $chapters = [];

        foreach (self::QUARTERS as $quarter => $meta) {
            $chapters[$quarter] = [
                'quarter' => $quarter,
                'label' => $meta['label'],
                'months_label' => $meta['months_label'],
                'activities' => 0,
                'distance_meters' => 0.0,
                'duration_seconds' => 0.0,
            ];
        }

        return $chapters;
    }

    /**
     * @param  array<int, array{quarter: int, label: string, months_label: string, activities: int, distance_meters: float, duration_seconds: float}>  $chapters
     * @param  array<int, array<string, array{count: int, distance_meters: float, duration_seconds: float}>>  $quarterSports
     * @return list<RecapQuarterChapter>
     */
    private function finalizeQuarterChapters(array $chapters, array $quarterSports): array
    {
        $result = [];

        foreach ($chapters as $quarter => $chapter) {
            $topSportLabel = null;
            $topSportAccent = null;
            $topSportSharePct = 0.0;

            $sportsInQuarter = $quarterSports[$quarter] ?? [];

            if ($sportsInQuarter !== [] && $chapter['activities'] > 0) {
                $bestKey = null;
                $bestDuration = -1.0;
                $bestDistance = -1.0;
                $bestCount = -1;

                foreach ($sportsInQuarter as $sportKey => $stats) {
                    if (
                        $stats['duration_seconds'] > $bestDuration
                        || ($stats['duration_seconds'] === $bestDuration && $stats['distance_meters'] > $bestDistance)
                        || ($stats['duration_seconds'] === $bestDuration && $stats['distance_meters'] === $bestDistance && $stats['count'] > $bestCount)
                    ) {
                        $bestKey = $sportKey;
                        $bestDuration = $stats['duration_seconds'];
                        $bestDistance = $stats['distance_meters'];
                        $bestCount = $stats['count'];
                    }
                }

                if ($bestKey !== null) {
                    $meta = $this->sportMeta->resolveMeta($bestKey);
                    $topSportLabel = $meta['label'];
                    $topSportAccent = $meta['accent_hex'];
                    $topSportSharePct = $chapter['duration_seconds'] > 0.0
                        ? round(($bestDuration / $chapter['duration_seconds']) * 100.0, 1)
                        : round(($bestCount / $chapter['activities']) * 100.0, 1);
                }
            }

            $result[] = [
                'quarter' => $chapter['quarter'],
                'label' => $chapter['label'],
                'months_label' => $chapter['months_label'],
                'activities' => $chapter['activities'],
                'distance_meters' => round($chapter['distance_meters'], 1),
                'duration_seconds' => round($chapter['duration_seconds'], 1),
                'top_sport_label' => $topSportLabel,
                'top_sport_accent' => $topSportAccent,
                'top_sport_share_pct' => $topSportSharePct,
            ];
        }

        return $result;
    }

    /**
     * @param  list<RecapWeeklyBucket>  $weekly
     * @return ?RecapBiggestWeek
     */
    private function pickBiggestWeek(array $weekly): ?array
    {
        $activeWeeks = array_values(array_filter(
            $weekly,
            static fn (array $bucket): bool => $bucket['activities'] > 0,
        ));

        if ($activeWeeks === []) {
            return null;
        }

        usort($activeWeeks, static function (array $a, array $b): int {
            $distanceCmp = $b['distance_meters'] <=> $a['distance_meters'];

            if ($distanceCmp !== 0) {
                return $distanceCmp;
            }

            $durationCmp = $b['duration_seconds'] <=> $a['duration_seconds'];

            if ($durationCmp !== 0) {
                return $durationCmp;
            }

            $countCmp = $b['activities'] <=> $a['activities'];

            if ($countCmp !== 0) {
                return $countCmp;
            }

            return strcmp($a['week_start'], $b['week_start']);
        });

        $best = $activeWeeks[0];
        $startCarbon = CarbonImmutable::parse($best['week_start'], 'UTC');
        $endCarbon = CarbonImmutable::parse($best['week_end'], 'UTC');

        return [
            'week_start' => $best['week_start'],
            'week_end' => $best['week_end'],
            'label' => $startCarbon->format('j M').' – '.$endCarbon->format('j M'),
            'distance_meters' => $best['distance_meters'],
            'duration_seconds' => $best['duration_seconds'],
            'elevation_gain' => $best['elevation_gain'],
            'count' => $best['activities'],
        ];
    }

    /**
     * @param  list<RecapMonthlyBucket>  $monthly
     * @param  array<int, float>  $monthElevationGain
     * @return ?RecapBiggestMonth
     */
    private function pickBiggestMonth(array $monthly, array $monthElevationGain): ?array
    {
        $activeMonths = array_values(array_filter(
            $monthly,
            static fn (array $bucket): bool => $bucket['activities'] > 0,
        ));

        if ($activeMonths === []) {
            return null;
        }

        usort($activeMonths, static function (array $a, array $b): int {
            $distanceCmp = $b['distance_meters'] <=> $a['distance_meters'];

            if ($distanceCmp !== 0) {
                return $distanceCmp;
            }

            $durationCmp = $b['duration_seconds'] <=> $a['duration_seconds'];

            if ($durationCmp !== 0) {
                return $durationCmp;
            }

            return $b['activities'] <=> $a['activities'];
        });

        $best = $activeMonths[0];

        return [
            'month' => $best['month'],
            'label' => $best['full_label'],
            'short_label' => $best['label'],
            'distance_meters' => $best['distance_meters'],
            'duration_seconds' => $best['duration_seconds'],
            'elevation_gain' => round($monthElevationGain[$best['month']] ?? 0.0, 1),
            'count' => $best['activities'],
        ];
    }

    /**
     * @param  list<string>  $dates
     * @return array{length: int, start: ?string, end: ?string}
     */
    private function computeLongestConsecutiveStreak(array $dates, int $stepDays): array
    {
        if ($dates === []) {
            return ['length' => 0, 'start' => null, 'end' => null];
        }

        sort($dates);

        $bestLen = 1;
        $bestStart = $dates[0];
        $bestEnd = $dates[0];

        $currentLen = 1;
        $currentStart = $dates[0];
        $prev = CarbonImmutable::createFromFormat('!Y-m-d', $dates[0], 'UTC');
        $count = count($dates);

        for ($i = 1; $i < $count; $i++) {
            $dateStr = $dates[$i];
            $curr = CarbonImmutable::createFromFormat('!Y-m-d', $dateStr, 'UTC');

            if ($prev !== null && $curr !== null && $prev->addDays($stepDays)->format('Y-m-d') === $dateStr) {
                $currentLen++;
            } else {
                $currentLen = 1;
                $currentStart = $dateStr;
            }

            if ($currentLen > $bestLen) {
                $bestLen = $currentLen;
                $bestStart = $currentStart;
                $bestEnd = $dateStr;
            }

            $prev = $curr;
        }

        return [
            'length' => $bestLen,
            'start' => $bestStart,
            'end' => $bestEnd,
        ];
    }

    /**
     * @param  array<int, array{count: int, duration: float, distance: float}>  $weekdayBuckets
     * @return ?array{day: string, count: int, share_pct: float}
     */
    private function pickBusiestWeekday(array $weekdayBuckets, int $totalActivities): ?array
    {
        if ($weekdayBuckets === [] || $totalActivities <= 0) {
            return null;
        }

        $bestIso = null;
        $bestCount = -1;
        $bestDuration = -1.0;

        foreach ($weekdayBuckets as $isoDay => $bucket) {
            if (
                $bucket['count'] > $bestCount
                || ($bucket['count'] === $bestCount && $bucket['duration'] > $bestDuration)
            ) {
                $bestIso = $isoDay;
                $bestCount = $bucket['count'];
                $bestDuration = $bucket['duration'];
            }
        }

        if ($bestIso === null) {
            return null;
        }

        return [
            'day' => self::WEEKDAYS[$bestIso] ?? 'Monday',
            'count' => $bestCount,
            'share_pct' => round(($bestCount / $totalActivities) * 100.0, 1),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function classifyTimeOfDay(int $hour): array
    {
        return match (true) {
            $hour >= 5 && $hour <= 7 => ['early_morning', 'Early Morning (05:00-08:00)'],
            $hour >= 8 && $hour <= 11 => ['morning', 'Morning (08:00-12:00)'],
            $hour >= 12 && $hour <= 16 => ['afternoon', 'Afternoon (12:00-17:00)'],
            $hour >= 17 && $hour <= 20 => ['evening', 'Evening (17:00-21:00)'],
            default => ['night', 'Night (21:00-05:00)'],
        };
    }

    /**
     * @param  array<string, array{label: string, count: int, duration: float}>  $buckets
     * @return ?array{bucket: string, label: string, count: int, share_pct: float}
     */
    private function pickFavoriteTimeOfDay(array $buckets, int $totalActivities): ?array
    {
        if ($buckets === [] || $totalActivities <= 0) {
            return null;
        }

        $bestKey = null;
        $bestLabel = '';
        $bestCount = -1;
        $bestDuration = -1.0;

        foreach ($buckets as $key => $bucket) {
            if (
                $bucket['count'] > $bestCount
                || ($bucket['count'] === $bestCount && $bucket['duration'] > $bestDuration)
            ) {
                $bestKey = $key;
                $bestLabel = $bucket['label'];
                $bestCount = $bucket['count'];
                $bestDuration = $bucket['duration'];
            }
        }

        if ($bestKey === null) {
            return null;
        }

        return [
            'bucket' => $bestKey,
            'label' => $bestLabel,
            'count' => $bestCount,
            'share_pct' => round(($bestCount / $totalActivities) * 100.0, 1),
        ];
    }

    private function classifyDurationBucket(float $durationSeconds): string
    {
        return match (true) {
            $durationSeconds < 1800.0 => 'under_30m',
            $durationSeconds < 2700.0 => '30_45m',
            $durationSeconds < 3600.0 => '45_60m',
            $durationSeconds < 5400.0 => '60_90m',
            default => '90m_plus',
        };
    }

    /**
     * @param  array<int, array{count: int, duration_seconds: float}>  $hourlyBuckets
     * @param  array<int, array{count: int, duration: float, distance: float}>  $weekdayBuckets
     * @param  array<string, int>  $durationBucketCounts
     * @param  list<float>  $durations
     * @return RecapRhythmPayload
     */
    private function buildRhythm(
        array $hourlyBuckets,
        array $weekdayBuckets,
        array $durationBucketCounts,
        array $durations,
        float $totalDuration,
        int $totalActivities,
        int $earlySessionsCount,
        int $eveningSessionsCount,
        int $outdoorCount,
        int $indoorCount,
    ): array {
        $hourly = [];

        for ($h = 0; $h < 24; $h++) {
            $bucket = $hourlyBuckets[$h] ?? ['count' => 0, 'duration_seconds' => 0.0];
            $hourly[] = [
                'hour' => $h,
                'label' => sprintf('%02d', $h),
                'count' => $bucket['count'],
                'duration_seconds' => round($bucket['duration_seconds'], 1),
            ];
        }

        $weekdays = [];

        for ($isoDay = 1; $isoDay <= 7; $isoDay++) {
            $bucket = $weekdayBuckets[$isoDay] ?? ['count' => 0, 'duration' => 0.0, 'distance' => 0.0];
            $weekdays[] = [
                'iso_day' => $isoDay,
                'short_label' => self::WEEKDAY_SHORT[$isoDay],
                'label' => self::WEEKDAYS[$isoDay],
                'count' => $bucket['count'],
                'duration_seconds' => round($bucket['duration'], 1),
                'distance_meters' => round($bucket['distance'], 1),
            ];
        }

        $durationBuckets = [];

        foreach (self::DURATION_BUCKETS as $meta) {
            $count = $durationBucketCounts[$meta['key']] ?? 0;
            $durationBuckets[] = [
                'key' => $meta['key'],
                'label' => $meta['label'],
                'count' => $count,
                'share_pct' => $totalActivities > 0 ? round(($count / $totalActivities) * 100.0, 1) : 0.0,
            ];
        }

        $medianDuration = null;

        if ($durations !== []) {
            sort($durations);
            $count = count($durations);
            $mid = intdiv($count, 2);
            $rawMedian = ($count % 2 === 1)
                ? $durations[$mid]
                : ($durations[$mid - 1] + $durations[$mid]) / 2.0;
            $medianDuration = round($rawMedian, 1);
        }

        return [
            'hourly' => $hourly,
            'weekdays' => $weekdays,
            'duration_buckets' => $durationBuckets,
            'median_duration_seconds' => $medianDuration,
            'avg_duration_seconds' => $totalActivities > 0 ? round($totalDuration / $totalActivities, 1) : null,
            'early_sessions_count' => $earlySessionsCount,
            'evening_sessions_count' => $eveningSessionsCount,
            'outdoor_count' => $outdoorCount,
            'indoor_count' => $indoorCount,
            'outdoor_pct' => $totalActivities > 0 ? round(($outdoorCount / $totalActivities) * 100.0, 1) : 0.0,
        ];
    }

    /**
     * @param  array<string, array{variants: array<string, array{name: string, count: int}>, count: int, distance_meters: float, duration_seconds: float, sports: array<string, array{count: int, duration_seconds: float}>, first_month: int, last_month: int, months: array<int, true>}>  $placeBuckets
     * @return RecapPlacesPayload
     */
    private function finalizePlaces(array $placeBuckets): array
    {
        if ($placeBuckets === []) {
            return [
                'total_places' => 0,
                'top_places' => [],
            ];
        }

        $items = [];

        foreach ($placeBuckets as $bucket) {
            $displayName = '';
            $bestVariantCount = -1;

            foreach ($bucket['variants'] as $variant) {
                if ($variant['count'] > $bestVariantCount) {
                    $bestVariantCount = $variant['count'];
                    $displayName = $variant['name'];
                }
            }

            $topCategory = 'other';
            $topSportDuration = -1.0;
            $topSportCount = -1;

            foreach ($bucket['sports'] as $sportKey => $stats) {
                if (
                    $stats['duration_seconds'] > $topSportDuration
                    || ($stats['duration_seconds'] === $topSportDuration && $stats['count'] > $topSportCount)
                ) {
                    $topCategory = $sportKey;
                    $topSportDuration = $stats['duration_seconds'];
                    $topSportCount = $stats['count'];
                }
            }

            $meta = $this->sportMeta->resolveMeta($topCategory);

            $items[] = [
                'name' => $displayName,
                'count' => $bucket['count'],
                'distance_meters' => round($bucket['distance_meters'], 1),
                'duration_seconds' => round($bucket['duration_seconds'], 1),
                'top_sport_accent' => $meta['accent_hex'],
                'first_month' => self::MONTHS[$bucket['first_month']]['short'] ?? 'Jan',
                'last_month' => self::MONTHS[$bucket['last_month']]['short'] ?? 'Jan',
                'months_count' => count($bucket['months']),
            ];
        }

        usort($items, static function (array $a, array $b): int {
            $countCmp = $b['count'] <=> $a['count'];

            if ($countCmp !== 0) {
                return $countCmp;
            }

            $distCmp = $b['distance_meters'] <=> $a['distance_meters'];

            if ($distCmp !== 0) {
                return $distCmp;
            }

            return strcmp($a['name'], $b['name']);
        });

        return [
            'total_places' => count($items),
            'top_places' => array_slice($items, 0, 6),
        ];
    }

    /**
     * @return RecapPerspectivePayload
     */
    private function buildPerspectiveInsights(
        string $yearStartDate,
        string $yearEndDate,
        int $activeDays,
        float $totalDistance,
        float $totalDuration,
        float $totalElevation,
        int $totalHeartbeats,
        float $cyclingWorkKj,
    ): array {
        $scopeStart = CarbonImmutable::createFromFormat('!Y-m-d', $yearStartDate, 'UTC');
        $scopeEnd = CarbonImmutable::createFromFormat('!Y-m-d', $yearEndDate, 'UTC');
        $daysInScope = ($scopeStart !== null && $scopeEnd !== null)
            ? max(1, (int) $scopeStart->diffInDays($scopeEnd) + 1)
            : 365;

        return [
            'days_in_motion' => round($totalDuration / 86400.0, 1),
            'everests_climbed' => round($totalElevation / 8848.86, 1),
            'marathons_covered' => round($totalDistance / 42195.0, 1),
            'total_heartbeats' => $totalHeartbeats,
            'cycling_kwh' => round($cyclingWorkKj / 3600.0, 1),
            'weeks_elapsed' => max(1.0, round($daysInScope / 7.0, 2)),
            'days_in_scope' => $daysInScope,
            'active_day_pct' => round(($activeDays / $daysInScope) * 100.0, 1),
        ];
    }

    /**
     * @param  list<int>  $availableYears
     * @param  array<string, array{activities: int, distance_meters: float, elevation_gain: float, duration_seconds: float, calories: int, training_load: float, items: list<AnnualSummaryDayActivity>}>  $dailySummaryMap
     * @return AnnualActivitySummaryPayload
     */
    private function finalizeAnnualSummary(string $todayDate, array $availableYears, array $dailySummaryMap): array
    {
        ksort($dailySummaryMap);

        $daily = [];

        foreach ($dailySummaryMap as $date => $bucket) {
            $daily[] = [
                'date' => $date,
                'activities' => $bucket['activities'],
                'distance_meters' => round($bucket['distance_meters'], 1),
                'elevation_gain' => round($bucket['elevation_gain'], 1),
                'duration_seconds' => round($bucket['duration_seconds'], 1),
                'calories' => $bucket['calories'],
                'training_load' => round($bucket['training_load'], 1),
                'items' => $bucket['items'],
            ];
        }

        return [
            'today' => $todayDate,
            'years' => $availableYears,
            'daily' => $daily,
        ];
    }
}
