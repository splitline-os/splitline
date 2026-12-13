<?php

namespace App\Services\Recap;

use App\Models\DailyMetric;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Models\Vo2MaxRecord;
use App\Support\HealthSourceRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type RecapHealthPayload array{
 *     has_data: bool,
 *     avg_sleep_hours: ?float,
 *     avg_sleep_score: ?float,
 *     sleep_nights: int,
 *     avg_resting_hr: ?float,
 *     avg_hrv: ?float,
 *     total_steps: int,
 *     avg_daily_steps: ?int,
 *     peak_vo2_max: ?float,
 *     peak_vo2_max_sport: ?string,
 *     peak_vo2_max_date: ?string
 * }
 * @phpstan-type RecapMonthlySleepBucket array{
 *     month: int,
 *     avg_hours: ?float,
 *     deep_hours: ?float,
 *     light_hours: ?float,
 *     rem_hours: ?float,
 *     stage_nights: int,
 *     avg_score: ?float,
 *     nights: int
 * }
 * @phpstan-type RecapBodyBatterySummary array{
 *     avg_peak: ?float,
 *     avg_low: ?float,
 *     avg_drain: ?float,
 *     avg_sleep_charge: ?float,
 *     sample_days: int
 * }
 * @phpstan-type RecapStepsSummary array{
 *     goal_tracked_days: int,
 *     goal_hit_pct: ?float,
 *     biggest_day_steps: ?int,
 *     biggest_day_date: ?string,
 *     tier_under_8k_pct: float,
 *     tier_8k_10k_pct: float,
 *     tier_10k_15k_pct: float,
 *     tier_15k_plus_pct: float
 * }
 * @phpstan-type RecapRecoveryPayload array{
 *     has_data: bool,
 *     monthly_sleep: list<RecapMonthlySleepBucket>,
 *     usual_bedtime: ?string,
 *     usual_wake_time: ?string,
 *     longest_sleep_hours: ?float,
 *     longest_sleep_date: ?string,
 *     nights_over_7h_pct: ?float,
 *     body_battery: RecapBodyBatterySummary,
 *     avg_stress: ?float,
 *     steps: RecapStepsSummary,
 *     sleep_after_late_workout_diff_minutes: ?int,
 *     training_day_avg_sleep_hours: ?float,
 *     rest_day_avg_sleep_hours: ?float
 * }
 */
class RecapRecoveryBuilder
{
    public function __construct(
        private readonly HealthSourceRegistry $healthSourceRegistry,
    ) {}

    /**
     * Sleep `calendar_date` is the wake-up date, so Jan 1 reflects the Dec 31 night.
     *
     * @param  array<string, true>  $trainingFollowSleepDates
     * @param  array<string, true>  $lateWorkoutFollowSleepDates
     * @return array{0: RecapHealthPayload, 1: RecapRecoveryPayload}
     */
    public function build(
        string $startDate,
        string $endDate,
        array $trainingFollowSleepDates,
        array $lateWorkoutFollowSleepDates,
    ): array {
        $sleepRecords = $this->healthSourceRegistry
            ->applyScope(SleepRecord::query(), 'sleep')
            ->toBase()
            ->select([
                'calendar_date',
                'sleep_seconds',
                'deep_seconds',
                'light_seconds',
                'rem_seconds',
                'sleep_score',
                'sleep_start_local',
                'sleep_end_local',
            ])
            ->whereBetween('calendar_date', [$startDate, $endDate])
            ->orderBy('calendar_date')
            ->get();

        /** @var array<int, array{sleep_sum: float, sleep_count: int, deep_sum: float, light_sum: float, rem_sum: float, stage_count: int, score_sum: float, score_count: int}> $monthlySleepAcc */
        $monthlySleepAcc = [];

        for ($m = 1; $m <= 12; $m++) {
            $monthlySleepAcc[$m] = [
                'sleep_sum' => 0.0,
                'sleep_count' => 0,
                'deep_sum' => 0.0,
                'light_sum' => 0.0,
                'rem_sum' => 0.0,
                'stage_count' => 0,
                'score_sum' => 0.0,
                'score_count' => 0,
            ];
        }

        $totalSleepSeconds = 0.0;
        $sleepNights = 0;
        $totalSleepScore = 0.0;
        $sleepScoreCount = 0;
        $nightsOver7h = 0;
        $longestSleepSeconds = 0;
        $longestSleepDate = null;

        /** @var list<float> $bedtimeMinutes */
        $bedtimeMinutes = [];
        /** @var list<float> $wakeMinutes */
        $wakeMinutes = [];
        /** @var list<int> $lateWorkoutNightSleep */
        $lateWorkoutNightSleep = [];
        /** @var list<int> $otherNightSleep */
        $otherNightSleep = [];
        /** @var list<int> $trainingNightSleep */
        $trainingNightSleep = [];
        /** @var list<int> $restNightSleep */
        $restNightSleep = [];

        foreach ($sleepRecords as $record) {
            $calDate = is_string($record->calendar_date ?? null) ? $record->calendar_date : '';
            $monthIndex = strlen($calDate) >= 7 ? (int) substr($calDate, 5, 2) : 0;
            $secs = is_numeric($record->sleep_seconds ?? null) ? (int) $record->sleep_seconds : 0;

            if ($secs > 0) {
                $totalSleepSeconds += $secs;
                $sleepNights++;

                if ($secs >= 25200) {
                    $nightsOver7h++;
                }

                if ($secs > $longestSleepSeconds) {
                    $longestSleepSeconds = $secs;
                    $longestSleepDate = $calDate !== '' ? $calDate : null;
                }

                if (isset($monthlySleepAcc[$monthIndex])) {
                    $monthlySleepAcc[$monthIndex]['sleep_sum'] += $secs;
                    $monthlySleepAcc[$monthIndex]['sleep_count']++;

                    $hasAllStages = is_numeric($record->deep_seconds ?? null)
                        && is_numeric($record->light_seconds ?? null)
                        && is_numeric($record->rem_seconds ?? null);

                    if ($hasAllStages) {
                        $deep = max(0, (int) $record->deep_seconds);
                        $light = max(0, (int) $record->light_seconds);
                        $rem = max(0, (int) $record->rem_seconds);

                        if (($deep + $light + $rem) > 0) {
                            $monthlySleepAcc[$monthIndex]['deep_sum'] += $deep;
                            $monthlySleepAcc[$monthIndex]['light_sum'] += $light;
                            $monthlySleepAcc[$monthIndex]['rem_sum'] += $rem;
                            $monthlySleepAcc[$monthIndex]['stage_count']++;
                        }
                    }
                }

                if (isset($lateWorkoutFollowSleepDates[$calDate])) {
                    $lateWorkoutNightSleep[] = $secs;
                } else {
                    $otherNightSleep[] = $secs;
                }

                if (isset($trainingFollowSleepDates[$calDate])) {
                    $trainingNightSleep[] = $secs;
                } else {
                    $restNightSleep[] = $secs;
                }

                $startMins = $this->parseClockMinutes($record->sleep_start_local ?? null);

                if ($startMins !== null) {
                    $bedtimeMinutes[] = $startMins;
                }

                $endMins = $this->parseClockMinutes($record->sleep_end_local ?? null);

                if ($endMins !== null) {
                    $wakeMinutes[] = $endMins;
                }
            }

            if (is_numeric($record->sleep_score ?? null) && (int) $record->sleep_score > 0) {
                $score = (float) $record->sleep_score;
                $totalSleepScore += $score;
                $sleepScoreCount++;

                if (isset($monthlySleepAcc[$monthIndex])) {
                    $monthlySleepAcc[$monthIndex]['score_sum'] += $score;
                    $monthlySleepAcc[$monthIndex]['score_count']++;
                }
            }
        }

        $monthlySleep = [];

        for ($m = 1; $m <= 12; $m++) {
            $acc = $monthlySleepAcc[$m];
            $stageCount = $acc['stage_count'];

            $monthlySleep[] = [
                'month' => $m,
                'avg_hours' => $acc['sleep_count'] > 0 ? round(($acc['sleep_sum'] / $acc['sleep_count']) / 3600.0, 2) : null,
                'deep_hours' => $stageCount > 0 ? round(($acc['deep_sum'] / $stageCount) / 3600.0, 2) : null,
                'light_hours' => $stageCount > 0 ? round(($acc['light_sum'] / $stageCount) / 3600.0, 2) : null,
                'rem_hours' => $stageCount > 0 ? round(($acc['rem_sum'] / $stageCount) / 3600.0, 2) : null,
                'stage_nights' => $stageCount,
                'avg_score' => $acc['score_count'] > 0 ? round($acc['score_sum'] / $acc['score_count'], 1) : null,
                'nights' => $acc['sleep_count'],
            ];
        }

        $avgSleepHours = $sleepNights > 0 ? round(($totalSleepSeconds / $sleepNights) / 3600.0, 2) : null;
        $avgSleepScore = $sleepScoreCount > 0 ? round($totalSleepScore / $sleepScoreCount, 1) : null;

        $sleepAfterLateWorkoutDiff = null;

        if (count($lateWorkoutNightSleep) >= 3 && count($otherNightSleep) >= 3) {
            $lateAvg = array_sum($lateWorkoutNightSleep) / count($lateWorkoutNightSleep);
            $otherAvg = array_sum($otherNightSleep) / count($otherNightSleep);
            $sleepAfterLateWorkoutDiff = (int) round(($lateAvg - $otherAvg) / 60.0);
        }

        $trainingDayAvgSleep = count($trainingNightSleep) >= 2
            ? round((array_sum($trainingNightSleep) / count($trainingNightSleep)) / 3600.0, 2)
            : null;
        $restDayAvgSleep = count($restNightSleep) >= 2
            ? round((array_sum($restNightSleep) / count($restNightSleep)) / 3600.0, 2)
            : null;

        $dailyRows = $this->healthSourceRegistry
            ->applyScope(DailyMetric::query(), 'daily_metrics')
            ->toBase()
            ->select([
                'calendar_date',
                'resting_hr',
                'steps',
                'step_goal',
                'avg_stress',
                'body_battery_high',
                'body_battery_low',
                'body_battery_drained',
                'body_battery_sleep',
            ])
            ->whereBetween('calendar_date', [$startDate, $endDate])
            ->orderBy('calendar_date')
            ->get();

        $rhrSum = 0.0;
        $rhrCount = 0;
        $totalSteps = 0;
        $stepDaysCount = 0;
        $goalTrackedDays = 0;
        $goalHitDays = 0;
        $biggestDaySteps = null;
        $biggestDayDate = null;
        $tierUnder8k = 0;
        $tier8k10k = 0;
        $tier10k15k = 0;
        $tier15kPlus = 0;

        $stressSum = 0.0;
        $stressCount = 0;

        $bbHighSum = 0.0;
        $bbHighCount = 0;
        $bbLowSum = 0.0;
        $bbLowCount = 0;
        $bbDrainSum = 0.0;
        $bbDrainCount = 0;
        $bbSleepSum = 0.0;
        $bbSleepCount = 0;
        $bbSampleDays = 0;

        foreach ($dailyRows as $row) {
            $calDate = is_string($row->calendar_date ?? null) ? $row->calendar_date : '';

            if (is_numeric($row->resting_hr ?? null) && (int) $row->resting_hr > 0) {
                $rhrSum += (int) $row->resting_hr;
                $rhrCount++;
            }

            if (is_numeric($row->steps ?? null) && (int) $row->steps >= 0) {
                $steps = (int) $row->steps;
                $totalSteps += $steps;
                $stepDaysCount++;

                if ($steps > 0 && ($biggestDaySteps === null || $steps > $biggestDaySteps)) {
                    $biggestDaySteps = $steps;
                    $biggestDayDate = $calDate !== '' ? $calDate : null;
                }

                if (is_numeric($row->step_goal ?? null) && (int) $row->step_goal > 0) {
                    $goalTrackedDays++;

                    if ($steps >= (int) $row->step_goal) {
                        $goalHitDays++;
                    }
                }

                if ($steps < 8000) {
                    $tierUnder8k++;
                } elseif ($steps < 10000) {
                    $tier8k10k++;
                } elseif ($steps < 15000) {
                    $tier10k15k++;
                } else {
                    $tier15kPlus++;
                }
            }

            if (is_numeric($row->avg_stress ?? null) && (int) $row->avg_stress >= 0) {
                $stressSum += (int) $row->avg_stress;
                $stressCount++;
            }

            $hasBb = false;

            if (is_numeric($row->body_battery_high ?? null) && (int) $row->body_battery_high >= 0) {
                $bbHighSum += (int) $row->body_battery_high;
                $bbHighCount++;
                $hasBb = true;
            }

            if (is_numeric($row->body_battery_low ?? null) && (int) $row->body_battery_low >= 0) {
                $bbLowSum += (int) $row->body_battery_low;
                $bbLowCount++;
                $hasBb = true;
            }

            if (is_numeric($row->body_battery_drained ?? null) && (int) $row->body_battery_drained >= 0) {
                $bbDrainSum += (int) $row->body_battery_drained;
                $bbDrainCount++;
                $hasBb = true;
            }

            if (is_numeric($row->body_battery_sleep ?? null)) {
                $bbSleepSum += (int) $row->body_battery_sleep;
                $bbSleepCount++;
                $hasBb = true;
            }

            if ($hasBb) {
                $bbSampleDays++;
            }
        }

        $avgRestingHr = $rhrCount > 0 ? round($rhrSum / $rhrCount, 1) : null;
        $avgDailySteps = $stepDaysCount > 0 ? (int) round($totalSteps / $stepDaysCount) : null;
        $avgStress = $stressCount > 0 ? round($stressSum / $stressCount, 1) : null;

        $hrvAgg = $this->healthSourceRegistry
            ->applyScope(HrvRecord::query(), 'hrv')
            ->toBase()
            ->selectRaw('AVG(CASE WHEN last_night_avg > 0 THEN last_night_avg END) as avg_hrv')
            ->whereBetween('calendar_date', [$startDate, $endDate])
            ->first();

        $avgHrv = is_numeric($hrvAgg->avg_hrv ?? null)
            ? round((float) $hrvAgg->avg_hrv, 1)
            : null;

        $vo2Peak = $this->healthSourceRegistry
            ->applyScope(Vo2MaxRecord::query(), 'vo2_max')
            ->toBase()
            ->select(['calendar_date', 'sport', DB::raw('COALESCE(vo2_max_precise, vo2_max) as effective_vo2')])
            ->whereBetween('calendar_date', [$startDate, $endDate])
            ->whereRaw('COALESCE(vo2_max_precise, vo2_max) > 0')
            ->orderByDesc('effective_vo2')
            ->orderByDesc('calendar_date')
            ->first();

        $peakVo2Max = $vo2Peak !== null && is_numeric($vo2Peak->effective_vo2 ?? null)
            ? round((float) $vo2Peak->effective_vo2, 1)
            : null;
        $peakVo2Sport = $vo2Peak !== null && is_string($vo2Peak->sport ?? null) && $vo2Peak->sport !== ''
            ? $vo2Peak->sport
            : null;
        $peakVo2Date = $vo2Peak !== null && is_string($vo2Peak->calendar_date ?? null) && $vo2Peak->calendar_date !== ''
            ? $vo2Peak->calendar_date
            : null;

        $hasHealthData = $avgSleepHours !== null
            || $avgSleepScore !== null
            || $avgRestingHr !== null
            || $avgHrv !== null
            || $totalSteps > 0
            || $peakVo2Max !== null;

        $health = [
            'has_data' => $hasHealthData,
            'avg_sleep_hours' => $avgSleepHours,
            'avg_sleep_score' => $avgSleepScore,
            'sleep_nights' => $sleepNights,
            'avg_resting_hr' => $avgRestingHr,
            'avg_hrv' => $avgHrv,
            'total_steps' => $totalSteps,
            'avg_daily_steps' => $avgDailySteps,
            'peak_vo2_max' => $peakVo2Max,
            'peak_vo2_max_sport' => $peakVo2Sport,
            'peak_vo2_max_date' => $peakVo2Date,
        ];

        $hasRecoveryData = $sleepNights > 0
            || $bbSampleDays > 0
            || $avgStress !== null
            || $stepDaysCount > 0;

        $recovery = [
            'has_data' => $hasRecoveryData,
            'monthly_sleep' => $monthlySleep,
            'usual_bedtime' => $this->computeCircularMeanTime($bedtimeMinutes),
            'usual_wake_time' => $this->computeCircularMeanTime($wakeMinutes),
            'longest_sleep_hours' => $longestSleepSeconds > 0 ? round($longestSleepSeconds / 3600.0, 2) : null,
            'longest_sleep_date' => $longestSleepDate,
            'nights_over_7h_pct' => $sleepNights > 0 ? round(($nightsOver7h / $sleepNights) * 100.0, 1) : null,
            'body_battery' => [
                'avg_peak' => $bbHighCount > 0 ? round($bbHighSum / $bbHighCount, 1) : null,
                'avg_low' => $bbLowCount > 0 ? round($bbLowSum / $bbLowCount, 1) : null,
                'avg_drain' => $bbDrainCount > 0 ? round($bbDrainSum / $bbDrainCount, 1) : null,
                'avg_sleep_charge' => $bbSleepCount > 0 ? round($bbSleepSum / $bbSleepCount, 1) : null,
                'sample_days' => $bbSampleDays,
            ],
            'avg_stress' => $avgStress,
            'steps' => [
                'goal_tracked_days' => $goalTrackedDays,
                'goal_hit_pct' => $goalTrackedDays > 0 ? round(($goalHitDays / $goalTrackedDays) * 100.0, 1) : null,
                'biggest_day_steps' => $biggestDaySteps,
                'biggest_day_date' => $biggestDayDate,
                'tier_under_8k_pct' => $stepDaysCount > 0 ? round(($tierUnder8k / $stepDaysCount) * 100.0, 1) : 0.0,
                'tier_8k_10k_pct' => $stepDaysCount > 0 ? round(($tier8k10k / $stepDaysCount) * 100.0, 1) : 0.0,
                'tier_10k_15k_pct' => $stepDaysCount > 0 ? round(($tier10k15k / $stepDaysCount) * 100.0, 1) : 0.0,
                'tier_15k_plus_pct' => $stepDaysCount > 0 ? round(($tier15kPlus / $stepDaysCount) * 100.0, 1) : 0.0,
            ],
            'sleep_after_late_workout_diff_minutes' => $sleepAfterLateWorkoutDiff,
            'training_day_avg_sleep_hours' => $trainingDayAvgSleep,
            'rest_day_avg_sleep_hours' => $restDayAvgSleep,
        ];

        return [$health, $recovery];
    }

    private function parseClockMinutes(mixed $raw): ?float
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        if (preg_match('/(\d{2}):(\d{2})(?::(\d{2}))?/', $raw, $m) === 1) {
            return ((int) $m[1] * 60.0) + (int) $m[2] + (isset($m[3]) ? ((int) $m[3] / 60.0) : 0.0);
        }

        try {
            $dt = CarbonImmutable::parse($raw);

            return ($dt->hour * 60.0) + $dt->minute + ($dt->second / 60.0);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Circular mean of wall-clock times (HH:MM) across midnight wraparound.
     *
     * @param  list<float>  $minutesPastMidnight
     */
    private function computeCircularMeanTime(array $minutesPastMidnight): ?string
    {
        if ($minutesPastMidnight === []) {
            return null;
        }

        $sinSum = 0.0;
        $cosSum = 0.0;

        foreach ($minutesPastMidnight as $minutes) {
            $angle = ($minutes / 1440.0) * 2.0 * M_PI;
            $sinSum += sin($angle);
            $cosSum += cos($angle);
        }

        if (abs($sinSum) < 1e-9 && abs($cosSum) < 1e-9) {
            return null;
        }

        $meanAngle = atan2($sinSum, $cosSum);

        if ($meanAngle < 0.0) {
            $meanAngle += 2.0 * M_PI;
        }

        $meanMinutes = ((int) round(($meanAngle / (2.0 * M_PI)) * 1440.0)) % 1440;

        return sprintf('%02d:%02d', intdiv($meanMinutes, 60), $meanMinutes % 60);
    }
}
