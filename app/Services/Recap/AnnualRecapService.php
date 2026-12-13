<?php

namespace App\Services\Recap;

use App\Services\Activities\AnnualActivitySummaryService;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;

/**
 * Builds the Year in Sport recap payload.
 *
 * @phpstan-import-type AnnualActivitySummaryPayload from AnnualActivitySummaryService
 * @phpstan-import-type RecapTotalsPayload from RecapActivityAggregator
 * @phpstan-import-type RecapYoyPayload from RecapActivityAggregator
 * @phpstan-import-type RecapSportBreakdownItem from RecapActivityAggregator
 * @phpstan-import-type RecapPeaksPayload from RecapActivityAggregator
 * @phpstan-import-type RecapConsistencyPayload from RecapActivityAggregator
 * @phpstan-import-type RecapMonthlyBucket from RecapActivityAggregator
 * @phpstan-import-type RecapWeeklyBucket from RecapActivityAggregator
 * @phpstan-import-type RecapQuarterChapter from RecapActivityAggregator
 * @phpstan-import-type RecapRhythmPayload from RecapActivityAggregator
 * @phpstan-import-type RecapPlacesPayload from RecapActivityAggregator
 * @phpstan-import-type RecapLifetimePayload from RecapActivityAggregator
 * @phpstan-import-type RecapPerspectivePayload from RecapActivityAggregator
 * @phpstan-import-type RecapMilestonesPayload from RecapMilestoneBuilder
 * @phpstan-import-type RecapWeatherPayload from RecapWeatherBuilder
 * @phpstan-import-type RecapHealthPayload from RecapRecoveryBuilder
 * @phpstan-import-type RecapRecoveryPayload from RecapRecoveryBuilder
 * @phpstan-import-type RecapPersonaPayload from RecapPersonaResolver
 *
 * @phpstan-type AnnualRecapPayload array{
 *     selected_year: int,
 *     available_years: list<int>,
 *     today: string,
 *     is_current_year: bool,
 *     has_data: bool,
 *     totals: RecapTotalsPayload,
 *     yoy: RecapYoyPayload,
 *     sport_breakdown: list<RecapSportBreakdownItem>,
 *     peaks: RecapPeaksPayload,
 *     consistency: RecapConsistencyPayload,
 *     milestones: RecapMilestonesPayload,
 *     weather: RecapWeatherPayload,
 *     health: RecapHealthPayload,
 *     monthly: list<RecapMonthlyBucket>,
 *     weekly: list<RecapWeeklyBucket>,
 *     chapters: list<RecapQuarterChapter>,
 *     persona: ?RecapPersonaPayload,
 *     rhythm: RecapRhythmPayload,
 *     places: RecapPlacesPayload,
 *     lifetime: RecapLifetimePayload,
 *     insights: RecapPerspectivePayload,
 *     recovery: RecapRecoveryPayload,
 *     annual_summary: AnnualActivitySummaryPayload
 * }
 */
class AnnualRecapService
{
    public function __construct(
        private readonly RecapActivityAggregator $activityAggregator,
        private readonly RecapMilestoneBuilder $milestoneBuilder,
        private readonly RecapWeatherBuilder $weatherBuilder,
        private readonly RecapRecoveryBuilder $recoveryBuilder,
        private readonly RecapPersonaResolver $personaResolver,
        private readonly ?AppSettings $settings = null,
    ) {}

    private function settings(): AppSettings
    {
        return $this->settings ?? app(AppSettings::class);
    }

    /**
     * @return AnnualRecapPayload
     */
    public function build(?int $year = null, ?CarbonImmutable $today = null): array
    {
        $timezone = $this->settings()->displayTimezone();
        $resolvedToday = ($today ?? CarbonImmutable::now($timezone))->setTimezone($timezone);
        $currentYear = $resolvedToday->year;
        $todayDate = $resolvedToday->format('Y-m-d');
        $todayEndExclusive = $this->nextDayStart($todayDate);

        $availableYears = $this->activityAggregator->queryAvailableYears($todayEndExclusive);
        $selectedYear = $this->resolveYear($year, $availableYears, $currentYear);
        $isCurrentYear = $selectedYear === $currentYear;

        $yearStartDate = sprintf('%04d-01-01', $selectedYear);
        $yearEndDate = $isCurrentYear ? $todayDate : sprintf('%04d-12-31', $selectedYear);
        $yearStart = $yearStartDate.' 00:00:00';
        $yearEnd = $this->nextDayStart($yearEndDate);

        $activityData = $this->activityAggregator->aggregateYear(
            $selectedYear,
            $isCurrentYear,
            $todayDate,
            $yearStartDate,
            $yearEndDate,
            $yearStart,
            $yearEnd,
            $availableYears,
        );

        $milestones = $this->milestoneBuilder->build($yearStart, $yearEnd);
        $weather = $this->weatherBuilder->build($yearStart, $yearEnd);
        [$health, $recovery] = $this->recoveryBuilder->build(
            $yearStartDate,
            $yearEndDate,
            $activityData['training_follow_sleep_dates'],
            $activityData['late_workout_follow_sleep_dates'],
        );
        $lifetime = $this->activityAggregator->buildLifetimeTotals($todayEndExclusive, $availableYears);

        $persona = $this->personaResolver->resolve(
            $activityData['totals']['activities'],
            $activityData['totals']['distance_meters'],
            $activityData['totals']['elevation_gain'],
            $activityData['insights'],
            $milestones,
            $activityData['consistency'],
            $activityData['places'],
            $activityData['rhythm'],
            $weather,
            $activityData['sport_breakdown'],
        );

        return [
            'selected_year' => $selectedYear,
            'available_years' => $availableYears,
            'today' => $todayDate,
            'is_current_year' => $isCurrentYear,
            'has_data' => $activityData['totals']['activities'] > 0,
            'totals' => $activityData['totals'],
            'yoy' => $activityData['yoy'],
            'sport_breakdown' => $activityData['sport_breakdown'],
            'peaks' => $activityData['peaks'],
            'consistency' => $activityData['consistency'],
            'milestones' => $milestones,
            'weather' => $weather,
            'health' => $health,
            'monthly' => $activityData['monthly'],
            'weekly' => $activityData['weekly'],
            'chapters' => $activityData['chapters'],
            'persona' => $persona,
            'rhythm' => $activityData['rhythm'],
            'places' => $activityData['places'],
            'lifetime' => $lifetime,
            'insights' => $activityData['insights'],
            'recovery' => $recovery,
            'annual_summary' => $activityData['annual_summary'],
        ];
    }

    private function nextDayStart(string $date): string
    {
        return CarbonImmutable::parse($date, 'UTC')->addDay()->format('Y-m-d').' 00:00:00';
    }

    /**
     * @param  list<int>  $availableYears
     */
    private function resolveYear(?int $requestedYear, array $availableYears, int $currentYear): int
    {
        if ($requestedYear !== null && $requestedYear >= 1970 && $requestedYear <= $currentYear) {
            return $requestedYear;
        }

        if ($availableYears !== []) {
            return $availableYears[0];
        }

        return $currentYear;
    }
}
