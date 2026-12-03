<?php

namespace App\Services\Mcp;

use App\Models\Activity;
use App\Services\Fitness\TrainingLoadService;
use App\Support\AppSettings;
use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Wraps TrainingLoadService for MCP responses: PMC snapshot, weekly cross-sport volume/load
 * with week-over-week % ramp rates (computed only across complete 7-day weeks), auto-weekly
 * timeline compaction (>90d), and forward taper/race-form projection anchored at today (up to 120 days).
 */
class TrainingLoadSummaryService
{
    private const int AUTO_WEEKLY_THRESHOLD_DAYS = 90;

    private const int MAX_RANGE_DAYS = 1825;

    public function __construct(
        private readonly TrainingLoadService $trainingLoad,
        private readonly AppSettings $settings,
        private readonly SportRegistry $sports,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(
        string $from,
        string $to,
        ?string $sport = null,
        ?string $targetDate = null,
    ): array {
        $timezone = $this->settings->displayTimezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $fromDate = McpTelemetryHelper::parseDate($from, $timezone, 'from');
        $toDate = McpTelemetryHelper::parseDate($to, $timezone, 'to');

        if ($fromDate->greaterThan($toDate)) {
            throw new InvalidArgumentException('from must be on or before to.');
        }

        if ($fromDate->greaterThan($today)) {
            throw new InvalidArgumentException(
                "from cannot be in the future (today is {$today->format('Y-m-d')}). Use target_date for forward projections."
            );
        }

        $spanDays = (int) $fromDate->diffInDays($toDate) + 1;

        if ($spanDays > self::MAX_RANGE_DAYS) {
            throw new InvalidArgumentException('Date range cannot exceed '.self::MAX_RANGE_DAYS.' days.');
        }

        $normalizedSport = McpTelemetryHelper::resolveSportFilter($sport, $this->sports);

        $pmc = $this->trainingLoad->build(
            sport: $normalizedSport,
            range: 'custom',
            from: $fromDate->format('Y-m-d'),
            to: $toDate->format('Y-m-d'),
        );

        $granularity = $spanDays > self::AUTO_WEEKLY_THRESHOLD_DAYS ? 'weekly' : 'daily';

        $pmcSeries = $granularity === 'weekly'
            ? $this->compactPmcWeekly($pmc['daily'], $timezone)
            : $this->compactPmcDaily($pmc['daily']);

        $effectiveEnd = $toDate->greaterThan($today) ? $today : $toDate;

        $weeklyVolumeAndLoad = $this->buildWeeklyVolumeAndLoad(
            $fromDate,
            $effectiveEnd,
            $today,
            $normalizedSport,
            $pmc['daily'],
            $timezone,
        );

        $projection = null;

        if ($targetDate !== null && trim($targetDate) !== '') {
            $parsedTarget = McpTelemetryHelper::parseDate($targetDate, $timezone, 'target_date');

            // Always anchor forward race/taper projections on today's true fitness & fatigue,
            // even when the caller inspected an earlier historical window.
            $anchorPmc = $pmc['dateWindow']['end'] === $today->format('Y-m-d')
                ? $pmc
                : $this->trainingLoad->build(
                    sport: $normalizedSport,
                    range: '90d',
                    end: $today->format('Y-m-d'),
                );

            $currentPmcSummary = $anchorPmc['summary'];

            $projection = $this->buildTargetProjection(
                anchorDate: $today,
                targetDate: $parsedTarget,
                hasData: $anchorPmc['has_data'],
                startingCtl: $currentPmcSummary['ctl'],
                startingAtl: $currentPmcSummary['atl'],
                maintenanceDailyLoad: $currentPmcSummary['maintenance_daily_load'],
                currentDailyLoad: round($currentPmcSummary['load_28d'] / 28.0, 2),
            );
        }

        return [
            'units' => 'metric',
            'today' => $today->format('Y-m-d'),
            'filters' => [
                'from' => $fromDate->format('Y-m-d'),
                'to' => $toDate->format('Y-m-d'),
                'sport' => $normalizedSport,
                'target_date' => $targetDate,
            ],
            'granularity' => $granularity,
            'has_data' => $pmc['has_data'],
            'snapshot' => [
                'as_of' => $pmc['dateWindow']['end'],
                'ctl' => $pmc['summary']['ctl'],
                'atl' => $pmc['summary']['atl'],
                'tsb' => $pmc['summary']['tsb'],
                'acwr' => $pmc['summary']['acwr'],
                'ramp_rate_7d' => $pmc['summary']['ramp_rate_7d'],
                'load_7d' => $pmc['summary']['load_7d'],
                'load_28d' => $pmc['summary']['load_28d'],
                'maintenance_daily_load' => $pmc['summary']['maintenance_daily_load'],
                'form_zone' => $pmc['summary']['form_zone'],
                'acwr_status' => $pmc['summary']['acwr_status'],
                'load_source_mix' => $pmc['summary']['load_source_mix'],
            ],
            'weekly_volume_and_load' => $weeklyVolumeAndLoad,
            'pmc_series' => $pmcSeries,
            'target_projection' => $projection,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $daily
     * @return list<array<string, mixed>>
     */
    private function compactPmcDaily(array $daily): array
    {
        $points = [];

        foreach ($daily as $day) {
            $points[] = [
                'date' => (string) $day['date'],
                'load' => (float) $day['load'],
                'activity_count' => (int) $day['activity_count'],
                'ctl' => (float) $day['ctl'],
                'atl' => (float) $day['atl'],
                'tsb' => (float) $day['tsb'],
                'acwr' => $day['acwr'],
                'ramp_rate' => (float) $day['ramp_rate'],
            ];
        }

        return $points;
    }

    /**
     * @param  list<array<string, mixed>>  $daily
     * @return list<array<string, mixed>>
     */
    private function compactPmcWeekly(array $daily, string $timezone): array
    {
        /** @var array<string, array{week_start: string, week_end: string, load: float, activity_count: int, end_ctl: float, end_atl: float, end_tsb: float, end_acwr: ?float, end_ramp_rate: float}> $weeks */
        $weeks = [];

        foreach ($daily as $day) {
            $dateStr = (string) $day['date'];
            $weekStart = CarbonImmutable::parse($dateStr, $timezone)
                ->startOfWeek(CarbonInterface::MONDAY)
                ->format('Y-m-d');

            if (! isset($weeks[$weekStart])) {
                $weeks[$weekStart] = [
                    'week_start' => $weekStart,
                    'week_end' => $dateStr,
                    'load' => 0.0,
                    'activity_count' => 0,
                    'end_ctl' => (float) $day['ctl'],
                    'end_atl' => (float) $day['atl'],
                    'end_tsb' => (float) $day['tsb'],
                    'end_acwr' => is_numeric($day['acwr'] ?? null) ? (float) $day['acwr'] : null,
                    'end_ramp_rate' => (float) $day['ramp_rate'],
                ];
            }

            $weeks[$weekStart]['week_end'] = $dateStr;
            $weeks[$weekStart]['load'] = round($weeks[$weekStart]['load'] + (float) $day['load'], 1);
            $weeks[$weekStart]['activity_count'] += (int) $day['activity_count'];
            $weeks[$weekStart]['end_ctl'] = (float) $day['ctl'];
            $weeks[$weekStart]['end_atl'] = (float) $day['atl'];
            $weeks[$weekStart]['end_tsb'] = (float) $day['tsb'];
            $weeks[$weekStart]['end_acwr'] = is_numeric($day['acwr'] ?? null) ? (float) $day['acwr'] : null;
            $weeks[$weekStart]['end_ramp_rate'] = (float) $day['ramp_rate'];
        }

        return array_values($weeks);
    }

    /**
     * Build weekly cross-sport volume & load buckets with WoW % ramp rates.
     * WoW % is computed only when both the current and prior week are complete 7-day weeks.
     *
     * @param  list<array<string, mixed>>  $pmcDaily
     * @return list<array<string, mixed>>
     */
    private function buildWeeklyVolumeAndLoad(
        CarbonImmutable $fromDate,
        CarbonImmutable $effectiveEnd,
        CarbonImmutable $today,
        string $sport,
        array $pmcDaily,
        string $timezone,
    ): array {
        $startWeek = $fromDate->startOfWeek(CarbonInterface::MONDAY);
        $endWeek = $effectiveEnd->startOfWeek(CarbonInterface::MONDAY);

        /** @var array<string, array{week_start: string, covered_days: int, is_partial: bool, includes_today: bool, activity_count: int, distance_meters: float, duration_seconds: float, elevation_gain: float, load_running: float, load_cycling: float, load_other: float, load_total: float}> $buckets */
        $buckets = [];
        $cursor = $startWeek;

        while ($cursor->lessThanOrEqualTo($endWeek)) {
            $weekEnd = $cursor->addDays(6);
            $coveredStart = $cursor->lessThan($fromDate) ? $fromDate : $cursor;
            $coveredEnd = $weekEnd->greaterThan($effectiveEnd) ? $effectiveEnd : $weekEnd;
            $coveredDays = (int) $coveredStart->diffInDays($coveredEnd) + 1;
            $includesToday = $coveredStart->lessThanOrEqualTo($today) && $coveredEnd->greaterThanOrEqualTo($today);

            $key = $cursor->format('Y-m-d');
            $buckets[$key] = [
                'week_start' => $key,
                'covered_days' => $coveredDays,
                'is_partial' => $coveredDays < 7,
                'includes_today' => $includesToday,
                'activity_count' => 0,
                'distance_meters' => 0.0,
                'duration_seconds' => 0.0,
                'elevation_gain' => 0.0,
                'load_running' => 0.0,
                'load_cycling' => 0.0,
                'load_other' => 0.0,
                'load_total' => 0.0,
            ];
            $cursor = $cursor->addWeek();
        }

        $activities = $this->sports->applyScope(Activity::query(), $sport)
            ->whereBetween('started_at_local', [
                $fromDate->format('Y-m-d').' 00:00:00',
                $effectiveEnd->format('Y-m-d').' 23:59:59',
            ])
            ->get([
                'started_at_local',
                'distance_meters',
                'duration_seconds',
                'elevation_gain',
            ]);

        foreach ($activities as $activity) {
            $weekKey = $activity->started_at_local->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d');

            if (! isset($buckets[$weekKey])) {
                continue;
            }

            $buckets[$weekKey]['activity_count']++;
            $buckets[$weekKey]['distance_meters'] += $activity->distance_meters;
            $buckets[$weekKey]['duration_seconds'] += $activity->duration_seconds;
            $buckets[$weekKey]['elevation_gain'] += $activity->elevation_gain ?? 0.0;
        }

        foreach ($pmcDaily as $day) {
            $dateStr = (string) $day['date'];
            $weekKey = CarbonImmutable::parse($dateStr, $timezone)
                ->startOfWeek(CarbonInterface::MONDAY)
                ->format('Y-m-d');

            if (! isset($buckets[$weekKey])) {
                continue;
            }

            $bySport = is_array($day['by_sport'] ?? null) ? $day['by_sport'] : [];
            $buckets[$weekKey]['load_running'] += (float) ($bySport['running'] ?? 0.0);
            $buckets[$weekKey]['load_cycling'] += (float) ($bySport['cycling'] ?? 0.0);
            $buckets[$weekKey]['load_other'] += (float) ($bySport['other'] ?? 0.0);
            $buckets[$weekKey]['load_total'] += (float) ($day['load'] ?? 0.0);
        }

        $result = [];
        $prevDistanceMeters = null;
        $prevDurationSeconds = null;
        $prevRawLoad = null;
        $prevWasPartial = true;

        foreach ($buckets as $bucket) {
            $distanceKm = round($bucket['distance_meters'] / 1000.0, 2);
            $durationHours = round($bucket['duration_seconds'] / 3600.0, 2);
            $elevationM = round($bucket['elevation_gain'], 1);
            $loadTotal = round($bucket['load_total'], 1);
            $canCompareWow = ! $bucket['is_partial'] && ! $prevWasPartial;

            $result[] = [
                'week_start' => $bucket['week_start'],
                'covered_days' => $bucket['covered_days'],
                'is_partial' => $bucket['is_partial'],
                'includes_today' => $bucket['includes_today'],
                'activity_count' => $bucket['activity_count'],
                'distance_km' => $distanceKm,
                'duration_hours' => $durationHours,
                'elevation_m' => $elevationM,
                'load_total' => $loadTotal,
                'load_by_sport' => [
                    'running' => round($bucket['load_running'], 1),
                    'cycling' => round($bucket['load_cycling'], 1),
                    'other' => round($bucket['load_other'], 1),
                ],
                'wow_ramp_pct' => [
                    'distance' => $canCompareWow ? $this->wowPct($prevDistanceMeters, $bucket['distance_meters']) : null,
                    'duration' => $canCompareWow ? $this->wowPct($prevDurationSeconds, $bucket['duration_seconds']) : null,
                    'load' => $canCompareWow ? $this->wowPct($prevRawLoad, $bucket['load_total']) : null,
                ],
            ];

            $prevDistanceMeters = $bucket['distance_meters'];
            $prevDurationSeconds = $bucket['duration_seconds'];
            $prevRawLoad = $bucket['load_total'];
            $prevWasPartial = $bucket['is_partial'];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTargetProjection(
        CarbonImmutable $anchorDate,
        CarbonImmutable $targetDate,
        bool $hasData,
        float $startingCtl,
        float $startingAtl,
        float $maintenanceDailyLoad,
        float $currentDailyLoad,
    ): array {
        $daysRemaining = (int) $anchorDate->diffInDays($targetDate, absolute: false);
        $weeksRemaining = round($daysRemaining / 7.0, 1);

        if ($daysRemaining <= 0) {
            return [
                'anchor_date' => $anchorDate->format('Y-m-d'),
                'target_date' => $targetDate->format('Y-m-d'),
                'days_remaining' => $daysRemaining,
                'weeks_remaining' => $weeksRemaining,
                'projected_days' => 0,
                'capped_at_max_days' => false,
                'scenarios' => null,
                'note' => 'target_date is on or before today; no forward projection needed.',
            ];
        }

        if (! $hasData) {
            return [
                'anchor_date' => $anchorDate->format('Y-m-d'),
                'target_date' => $targetDate->format('Y-m-d'),
                'days_remaining' => $daysRemaining,
                'weeks_remaining' => $weeksRemaining,
                'projected_days' => 0,
                'capped_at_max_days' => false,
                'scenarios' => null,
                'note' => 'No training load history is available at the anchor date to project forward.',
            ];
        }

        $maxDays = TrainingLoadService::MAX_FORWARD_PROJECTION_DAYS;
        $projectedDays = min($maxDays, $daysRemaining);
        $capped = $daysRemaining > $maxDays;

        $restSeries = $this->trainingLoad->projectForward($anchorDate, $startingCtl, $startingAtl, 0.0, $projectedDays);
        $maintenanceSeries = $this->trainingLoad->projectForward($anchorDate, $startingCtl, $startingAtl, $maintenanceDailyLoad, $projectedDays);
        $currentPaceSeries = $this->trainingLoad->projectForward($anchorDate, $startingCtl, $startingAtl, $currentDailyLoad, $projectedDays);

        return [
            'anchor_date' => $anchorDate->format('Y-m-d'),
            'target_date' => $targetDate->format('Y-m-d'),
            'days_remaining' => $daysRemaining,
            'weeks_remaining' => $weeksRemaining,
            'projected_days' => $projectedDays,
            'capped_at_max_days' => $capped,
            'scenarios' => [
                'rest' => $this->summarizeScenario($restSeries, 0.0),
                'maintenance' => $this->summarizeScenario($maintenanceSeries, $maintenanceDailyLoad),
                'current_pace' => $this->summarizeScenario($currentPaceSeries, $currentDailyLoad),
            ],
        ];
    }

    /**
     * @param  list<array{date: string, load: float, ctl: float, atl: float, tsb: float, acwr: ?float}>  $series
     * @return array<string, mixed>
     */
    private function summarizeScenario(array $series, float $dailyLoad): array
    {
        $final = $series !== [] ? $series[count($series) - 1] : null;
        $peakFreshDate = $this->trainingLoad->findProjectedPeakDate($series);

        $milestones = [];
        $count = count($series);

        for ($i = 0; $i < $count; $i++) {
            $dayNumber = $i + 1;

            if ($dayNumber % 7 === 0 || $dayNumber === $count) {
                $milestones[] = $series[$i];
            }
        }

        return [
            'assumed_daily_load' => round($dailyLoad, 1),
            'projected_at_horizon' => $final !== null ? [
                ...$final,
                'form_zone' => $this->trainingLoad->classifyFormZone($final['tsb']),
                'acwr_status' => $this->trainingLoad->classifyAcwrStatus($final['acwr']),
            ] : null,
            'peak_fresh_date' => $peakFreshDate,
            'weekly_milestones' => $milestones,
        ];
    }

    private function wowPct(?float $previous, float $current): ?float
    {
        if ($previous === null || $previous <= 0.0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100.0, 1);
    }
}
