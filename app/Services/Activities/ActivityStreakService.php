<?php

namespace App\Services\Activities;

use App\Models\Activity;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * @phpstan-type StreaksPayload array{
 *     current_daily_streak: int,
 *     longest_daily_streak: int,
 *     current_weekly_streak: int,
 *     longest_weekly_streak: int
 * }
 */
class ActivityStreakService
{
    public function __construct(
        private readonly ?AppSettings $settings = null,
    ) {}

    private function settings(): AppSettings
    {
        return $this->settings ?? app(AppSettings::class);
    }

    /**
     * Compute overall daily and Monday-aligned weekly activity streaks.
     *
     * @return StreaksPayload
     */
    public function streaks(?CarbonImmutable $referenceDate = null): array
    {
        $reference = $this->resolveReferenceDate($referenceDate);
        $todayUtc = $this->toUtcDate($reference);

        $activityDates = Activity::query()
            ->where('started_at_local', '<=', $reference->format('Y-m-d').' 23:59:59')
            ->selectRaw('DISTINCT DATE(started_at_local) as activity_date')
            ->pluck('activity_date');

        /** @var array<string, bool> $allDays */
        $allDays = [];
        /** @var array<string, bool> $allWeeks */
        $allWeeks = [];

        foreach ($activityDates as $dayKey) {
            if (! is_string($dayKey) || $dayKey === '') {
                continue;
            }

            $dayUtc = $this->parseUtcDate($dayKey);
            $weekKey = $dayUtc->startOfWeek(CarbonInterface::MONDAY)->format('Y-m-d');

            $allDays[$dayKey] = true;
            $allWeeks[$weekKey] = true;
        }

        $daily = $this->computeDailyStreaks($allDays, $todayUtc);
        $weekly = $this->computeWeeklyStreaks($allWeeks, $todayUtc);

        return [
            'current_daily_streak' => $daily['current'],
            'longest_daily_streak' => $daily['longest'],
            'current_weekly_streak' => $weekly['current'],
            'longest_weekly_streak' => $weekly['longest'],
        ];
    }

    private function resolveReferenceDate(?CarbonImmutable $referenceDate): CarbonImmutable
    {
        $timezone = $this->settings()->displayTimezone();

        if ($referenceDate === null) {
            return CarbonImmutable::now($timezone)->startOfDay();
        }

        return $referenceDate->setTimezone($timezone)->startOfDay();
    }

    private function toUtcDate(CarbonImmutable $date): CarbonImmutable
    {
        return $this->parseUtcDate($date->format('Y-m-d'));
    }

    private function parseUtcDate(string $ymd): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $ymd, 'UTC');

        return $parsed instanceof CarbonImmutable
            ? $parsed
            : CarbonImmutable::parse($ymd, 'UTC')->startOfDay();
    }

    /**
     * @param  array<string, bool>  $dayMap
     * @return array{current: int, longest: int}
     */
    private function computeDailyStreaks(array $dayMap, CarbonImmutable $todayUtc): array
    {
        if ($dayMap === []) {
            return ['current' => 0, 'longest' => 0];
        }

        $current = 0;
        $cursor = null;

        if (isset($dayMap[$todayUtc->format('Y-m-d')])) {
            $cursor = $todayUtc;
        } elseif (isset($dayMap[$todayUtc->subDay()->format('Y-m-d')])) {
            $cursor = $todayUtc->subDay();
        }

        while ($cursor !== null && isset($dayMap[$cursor->format('Y-m-d')])) {
            $current++;
            $cursor = $cursor->subDay();
        }

        ksort($dayMap);

        $longest = 0;
        $run = 0;
        $previous = null;

        foreach (array_keys($dayMap) as $dayKey) {
            $date = $this->parseUtcDate($dayKey);

            if ($previous !== null && $previous->addDay()->format('Y-m-d') === $dayKey) {
                $run++;
            } else {
                $run = 1;
            }

            if ($run > $longest) {
                $longest = $run;
            }

            $previous = $date;
        }

        return ['current' => $current, 'longest' => $longest];
    }

    /**
     * @param  array<string, bool>  $weekMap
     * @return array{current: int, longest: int}
     */
    private function computeWeeklyStreaks(array $weekMap, CarbonImmutable $todayUtc): array
    {
        if ($weekMap === []) {
            return ['current' => 0, 'longest' => 0];
        }

        $thisWeekMonday = $todayUtc->startOfWeek(CarbonInterface::MONDAY);
        $current = 0;
        $cursor = null;

        if (isset($weekMap[$thisWeekMonday->format('Y-m-d')])) {
            $cursor = $thisWeekMonday;
        } elseif (isset($weekMap[$thisWeekMonday->subWeek()->format('Y-m-d')])) {
            $cursor = $thisWeekMonday->subWeek();
        }

        while ($cursor !== null && isset($weekMap[$cursor->format('Y-m-d')])) {
            $current++;
            $cursor = $cursor->subWeek();
        }

        ksort($weekMap);

        $longest = 0;
        $run = 0;
        $previous = null;

        foreach (array_keys($weekMap) as $weekKey) {
            $weekStart = $this->parseUtcDate($weekKey);

            if ($previous !== null && $previous->addWeek()->format('Y-m-d') === $weekKey) {
                $run++;
            } else {
                $run = 1;
            }

            if ($run > $longest) {
                $longest = $run;
            }

            $previous = $weekStart;
        }

        return ['current' => $current, 'longest' => $longest];
    }
}
