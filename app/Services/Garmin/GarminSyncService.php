<?php

namespace App\Services\Garmin;

use App\Jobs\SyncActivityStreamJob;
use App\Jobs\SyncActivityWeatherJob;
use App\Models\Activity;
use App\Models\SyncRun;
use App\Services\Ingestion\TelemetryPersistenceService;
use App\Support\AppSettings;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Splitline\Core\Data\NormalizedActivity;
use Splitline\Core\Data\ProviderContext;
use Splitline\ProviderGarminPersonal\GarminPersonalProvider;
use Throwable;

class GarminSyncService
{
    public const int SCHEDULED_INCREMENTAL_DAYS = 2;

    public const int DEFAULT_INCREMENTAL_DAYS = 7;

    public const int INCREMENTAL_WEIGHT_MIN_DAYS = 31;

    private const int INCREMENTAL_ACTIVITY_PAGE_SIZE = 50;

    private const int INITIAL_ACTIVITY_LIMIT = 100;

    private const int BACKFILL_ACTIVITY_PAGE_SIZE = 100;

    private const int BACKFILL_WINDOW_DAYS = 28;

    private const int WEIGHT_WINDOW_DAYS = 31;

    private const int MAX_CONSECUTIVE_EMPTY_WINDOWS = 4;

    private const string ALL_HISTORY_FLOOR_DATE = '2008-01-01';

    /**
     * @var (Closure(float, string): void)|null
     */
    private ?Closure $activeRateLimitWait = null;

    public function __construct(
        private readonly GarminPersonalProvider $provider,
        private readonly TelemetryPersistenceService $persistence,
        private readonly ?AppSettings $settings = null,
    ) {}

    private function settings(): AppSettings
    {
        return $this->settings ?? app(AppSettings::class);
    }

    public static function isConfigured(): bool
    {
        return trim((string) config('services.garmin.key', '')) !== '';
    }

    /**
     * Run an incremental sync of recent health metrics, HR zones, and new activities.
     *
     * @param  (callable(string): void)|null  $onProgress
     */
    public function syncIncremental(
        int $days = self::DEFAULT_INCREMENTAL_DAYS,
        ?callable $onProgress = null,
        ?SyncRun $existingRun = null,
    ): SyncRun {
        $days = max(1, $days);

        if ($existingRun !== null) {
            if (! $this->updateActiveRun($existingRun, [
                'provider' => GarminPersonalProvider::ID,
                'type' => 'incremental',
                'status' => 'running',
                'finished_at' => null,
                'error_message' => null,
            ])) {
                return $existingRun->refresh();
            }

            $syncRun = $existingRun;
        } else {
            $syncRun = SyncRun::query()->create([
                'provider' => GarminPersonalProvider::ID,
                'type' => 'incremental',
                'status' => 'running',
                'started_at' => CarbonImmutable::now(),
                'items_synced' => 0,
            ]);
        }

        $itemsSynced = 0;

        $this->activeRateLimitWait = function (float $waitSeconds, string $reason) use ($onProgress, $syncRun): void {
            $this->updateActiveRun($syncRun, []);

            if ($onProgress !== null) {
                $seconds = (int) ceil($waitSeconds);
                $this->report($onProgress, "Rate limited ({$reason}) — waiting {$seconds}s");
            }
        };

        try {
            $today = $this->today();
            $todayStr = $today->format('Y-m-d');
            $startStr = $today->subDays($days - 1)->format('Y-m-d');
            $weightDays = max($days, self::INCREMENTAL_WEIGHT_MIN_DAYS);
            $weightStartStr = $today->subDays($weightDays - 1)->format('Y-m-d');

            $this->report($onProgress, 'Syncing heart rate zones');
            $itemsSynced += $this->syncHeartRateZones();

            if (! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                return $syncRun->refresh();
            }

            $this->report($onProgress, "Syncing daily summaries and heart rate ({$startStr} to {$todayStr})");

            $dayIndex = 0;

            foreach ($this->eachDate($startStr, $todayStr) as $dateStr) {
                if ($dayIndex > 0 && $dayIndex % 7 === 0 && ! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                    return $syncRun->refresh();
                }

                $itemsSynced += $this->syncDailySummary($dateStr);
                $itemsSynced += $this->syncDailyHeartRate($dateStr);
                $dayIndex++;
            }

            if (! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                return $syncRun->refresh();
            }

            $this->report($onProgress, "Syncing body battery and hydration ({$startStr} to {$todayStr})");

            foreach ($this->eachWindow($startStr, $todayStr) as $window) {
                if (! $this->isRunStillActive($syncRun)) {
                    return $syncRun->refresh();
                }

                $itemsSynced += $this->syncDailyBodyBattery($window['start'], $window['end']);
                $itemsSynced += $this->syncDailyHydration($window['start'], $window['end']);
            }

            if (! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                return $syncRun->refresh();
            }

            $this->report($onProgress, "Syncing sleep ({$startStr} to {$todayStr})");

            foreach ($this->eachWindow($startStr, $todayStr) as $window) {
                if (! $this->isRunStillActive($syncRun)) {
                    return $syncRun->refresh();
                }

                $itemsSynced += $this->syncDailySleepSummaries($window['start'], $window['end']);
            }

            $dayIndex = 0;

            foreach ($this->eachDate($startStr, $todayStr) as $dateStr) {
                if ($dayIndex > 0 && $dayIndex % 7 === 0 && ! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                    return $syncRun->refresh();
                }

                $itemsSynced += $this->syncDailySleep($dateStr);
                $dayIndex++;
            }

            if (! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                return $syncRun->refresh();
            }

            $this->report($onProgress, "Syncing HRV and VO2 max ({$startStr} to {$todayStr})");

            foreach ($this->eachWindow($startStr, $todayStr) as $window) {
                if (! $this->isRunStillActive($syncRun)) {
                    return $syncRun->refresh();
                }

                $itemsSynced += $this->syncDailyHrvSummaries($window['start'], $window['end']);
                $itemsSynced += $this->syncDailyVo2Max($window['start'], $window['end']);
            }

            if (! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                return $syncRun->refresh();
            }

            $this->report($onProgress, "Syncing weight measurements ({$weightStartStr} to {$todayStr})");

            foreach ($this->eachWindow($weightStartStr, $todayStr, self::WEIGHT_WINDOW_DAYS) as $window) {
                if (! $this->isRunStillActive($syncRun)) {
                    return $syncRun->refresh();
                }

                $itemsSynced += $this->syncWeightMeasurements($window['start'], $window['end']);
                $itemsSynced += $this->syncWeightGoals($window['start'], $window['end']);
            }

            if (! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                return $syncRun->refresh();
            }

            $this->report($onProgress, "Syncing fitness age ({$startStr} to {$todayStr})");

            $dayIndex = 0;

            foreach ($this->eachDate($startStr, $todayStr) as $dateStr) {
                if ($dayIndex > 0 && $dayIndex % 7 === 0 && ! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                    return $syncRun->refresh();
                }

                $itemsSynced += $this->syncFitnessAge($dateStr);
                $dayIndex++;
            }

            if (! $this->updateActiveRun($syncRun, ['items_synced' => $itemsSynced])) {
                return $syncRun->refresh();
            }

            $this->report($onProgress, 'Syncing recent activities');
            $itemsSynced += $this->syncRecentActivities($syncRun);

            $this->updateActiveRun($syncRun, [
                'status' => 'completed',
                'finished_at' => CarbonImmutable::now(),
                'items_synced' => $itemsSynced,
            ]);

            return $syncRun->refresh();
        } catch (Throwable $exception) {
            $this->updateActiveRun($syncRun, [
                'status' => 'failed',
                'finished_at' => CarbonImmutable::now(),
                'items_synced' => $itemsSynced,
                'error_message' => $exception->getMessage(),
            ]);

            throw $exception;
        } finally {
            $this->activeRateLimitWait = null;
        }
    }

    /**
     * Run a full, resumable all-time backfill of activities and historical health metrics.
     *
     * @param  (callable(string): void)|null  $onProgress
     */
    public function syncBackfill(
        ?string $resumeFromDate = null,
        ?callable $onProgress = null,
        ?string $untilDate = null,
        bool $includeIntradayHr = false,
    ): SyncRun {
        $resumable = ($resumeFromDate === null || trim($resumeFromDate) === '')
            ? $this->findResumableBackfillRun()
            : null;

        $cursorDate = $resumable !== null && is_string($resumable->cursor_date)
            ? CarbonImmutable::parse($resumable->cursor_date, $this->timezone())->startOfDay()
            : $this->resolveBackfillCursorDate($resumeFromDate);

        $effectiveUntilDate = ($untilDate !== null && trim($untilDate) !== '')
            ? trim($untilDate)
            : $resumable?->until_date;

        $initialSetupCompleted = $resumable !== null && $resumable->initial_setup_completed;
        $effectiveIncludeIntradayHr = $includeIntradayHr || ($resumable !== null && $resumable->include_intraday_hr);

        SyncRun::supersedePendingBackfills();

        $syncRun = SyncRun::query()->create([
            'provider' => GarminPersonalProvider::ID,
            'type' => 'backfill',
            'status' => 'running',
            'started_at' => CarbonImmutable::now(),
            'cursor_date' => $cursorDate->format('Y-m-d'),
            'until_date' => $effectiveUntilDate,
            'initial_setup_completed' => $initialSetupCompleted,
            'include_intraday_hr' => $effectiveIncludeIntradayHr,
            'items_synced' => 0,
        ]);

        $this->syncBackfillChunk(
            syncRun: $syncRun,
            maxWindows: PHP_INT_MAX,
            untilDate: $effectiveUntilDate,
            includeInitialSetup: ! $initialSetupCompleted,
            onProgress: $onProgress,
            queueEnrichment: true,
            includeIntradayHr: $effectiveIncludeIntradayHr,
        );

        return $syncRun->refresh();
    }

    /**
     * Advance a resumable backfill run by up to $maxWindows 28-day windows.
     *
     * @param  (callable(string): void)|null  $onProgress
     * @return array{
     *     completed: bool,
     *     consecutiveEmptyWindows: int
     * }
     */
    public function syncBackfillChunk(
        SyncRun $syncRun,
        int $maxWindows = 2,
        ?string $untilDate = null,
        bool $includeInitialSetup = true,
        int $consecutiveEmptyWindows = 0,
        ?callable $onProgress = null,
        bool $queueEnrichment = true,
        bool $includeIntradayHr = false,
    ): array {
        $itemsSynced = (int) $syncRun->items_synced;
        $windowLimit = max(1, $maxWindows);
        $effectiveUntilDate = ($untilDate !== null && trim($untilDate) !== '')
            ? trim($untilDate)
            : $syncRun->until_date;

        $this->activeRateLimitWait = function (float $waitSeconds, string $reason) use ($onProgress, $syncRun): void {
            $this->updateActiveRun($syncRun, []);

            if ($onProgress !== null) {
                $seconds = (int) ceil($waitSeconds);
                $this->report($onProgress, "Rate limited ({$reason}) — waiting {$seconds}s");
            }
        };

        try {
            if (! $this->isRunStillActive($syncRun)) {
                return [
                    'completed' => true,
                    'consecutiveEmptyWindows' => $consecutiveEmptyWindows,
                ];
            }

            if ($includeInitialSetup && ! $syncRun->initial_setup_completed) {
                $this->report($onProgress, 'Syncing heart rate zones');
                $itemsSynced += $this->syncHeartRateZones();

                $this->report(
                    $onProgress,
                    $effectiveUntilDate !== null
                        ? "Backfilling activities through {$effectiveUntilDate}"
                        : 'Backfilling all activities',
                );
                $itemsSynced += $this->syncAllActivities($onProgress, $syncRun, $itemsSynced, $effectiveUntilDate);

                if (! $this->updateActiveRun($syncRun, [
                    'initial_setup_completed' => true,
                    'items_synced' => $itemsSynced,
                ])) {
                    return [
                        'completed' => true,
                        'consecutiveEmptyWindows' => $consecutiveEmptyWindows,
                    ];
                }
            }

            if ($queueEnrichment) {
                if (! $this->isRunStillActive($syncRun)) {
                    return [
                        'completed' => true,
                        'consecutiveEmptyWindows' => $consecutiveEmptyWindows,
                    ];
                }

                $this->queueMissingActivityEnrichments($effectiveUntilDate);
            }

            $hasExplicitUntilDate = $effectiveUntilDate !== null && trim($effectiveUntilDate) !== '';
            $earliestActivityDate = $hasExplicitUntilDate ? null : $this->resolveEarliestGarminActivityDate();
            $earliestDate = $hasExplicitUntilDate
                ? CarbonImmutable::parse(trim($effectiveUntilDate), $this->timezone())->startOfDay()
                : CarbonImmutable::parse(self::ALL_HISTORY_FLOOR_DATE, $this->timezone())->startOfDay();
            $windowEnd = is_string($syncRun->cursor_date) && $syncRun->cursor_date !== ''
                ? CarbonImmutable::parse($syncRun->cursor_date, $this->timezone())->startOfDay()
                : $this->today();
            $windowsProcessed = 0;

            while (
                $windowsProcessed < $windowLimit
                && $windowEnd->greaterThanOrEqualTo($earliestDate)
                && ! ($this->canEarlyStopBackfill($hasExplicitUntilDate, $earliestActivityDate, $windowEnd)
                    && $consecutiveEmptyWindows >= self::MAX_CONSECUTIVE_EMPTY_WINDOWS)
            ) {
                if (! $this->isRunStillActive($syncRun)) {
                    return [
                        'completed' => true,
                        'consecutiveEmptyWindows' => $consecutiveEmptyWindows,
                    ];
                }

                $windowStart = $windowEnd->subDays(self::BACKFILL_WINDOW_DAYS - 1);

                if ($windowStart->lessThan($earliestDate)) {
                    $windowStart = $earliestDate;
                }

                $startStr = $windowStart->format('Y-m-d');
                $endStr = $windowEnd->format('Y-m-d');

                $this->report($onProgress, "Backfilling health window {$startStr} to {$endStr}");

                $windowRealReadings = 0;
                $windowRealReadings += $this->syncDailySummaries($startStr, $endStr);
                $windowRealReadings += $this->syncDailyBodyBattery($startStr, $endStr);
                $windowRealReadings += $this->syncDailyHydration($startStr, $endStr);
                $windowRealReadings += $this->syncDailySleepSummaries($startStr, $endStr);
                $windowRealReadings += $this->syncDailyHrvSummaries($startStr, $endStr);
                $windowRealReadings += $this->syncDailyVo2Max($startStr, $endStr);
                $windowRealReadings += $this->syncWeightMeasurements($startStr, $endStr);

                $windowGoalOrDerivedItems = $this->syncWeightGoals($startStr, $endStr);

                $dayIndex = 0;

                foreach ($this->eachDate($startStr, $endStr) as $dateStr) {
                    if ($dayIndex > 0 && $dayIndex % 7 === 0 && ! $this->updateActiveRun($syncRun, [])) {
                        return [
                            'completed' => true,
                            'consecutiveEmptyWindows' => $consecutiveEmptyWindows,
                        ];
                    }

                    if ($includeIntradayHr) {
                        $windowRealReadings += $this->syncDailyHeartRate($dateStr);
                    }

                    // Detailed sleep can return calculated sleepNeed without recorded sleep;
                    // recorded sleep is already counted via syncDailySleepSummaries() above.
                    $windowGoalOrDerivedItems += $this->syncDailySleep($dateStr);
                    $windowRealReadings += $this->syncFitnessAge($dateStr);
                    $dayIndex++;
                }

                $itemsSynced += $windowRealReadings + $windowGoalOrDerivedItems;
                $pastActivityFloor = $this->canEarlyStopBackfill($hasExplicitUntilDate, $earliestActivityDate, $windowEnd);
                $consecutiveEmptyWindows = $pastActivityFloor
                    ? ($windowRealReadings > 0 ? 0 : $consecutiveEmptyWindows + 1)
                    : 0;

                $nextCursor = $windowStart->subDay();

                if (! $this->updateActiveRun($syncRun, [
                    'cursor_date' => $nextCursor->format('Y-m-d'),
                    'items_synced' => $itemsSynced,
                ])) {
                    return [
                        'completed' => true,
                        'consecutiveEmptyWindows' => $consecutiveEmptyWindows,
                    ];
                }

                $windowEnd = $nextCursor;
                $windowsProcessed++;
            }

            $completed = $windowEnd->lessThan($earliestDate)
                || ($this->canEarlyStopBackfill($hasExplicitUntilDate, $earliestActivityDate, $windowEnd)
                    && $consecutiveEmptyWindows >= self::MAX_CONSECUTIVE_EMPTY_WINDOWS);

            if ($completed) {
                $this->updateActiveRun($syncRun, [
                    'status' => 'completed',
                    'finished_at' => CarbonImmutable::now(),
                    'cursor_date' => null,
                    'items_synced' => $itemsSynced,
                ]);
            }

            return [
                'completed' => $completed,
                'consecutiveEmptyWindows' => $consecutiveEmptyWindows,
            ];
        } catch (Throwable $exception) {
            $this->updateActiveRun($syncRun, [
                'status' => 'failed',
                'finished_at' => CarbonImmutable::now(),
                'items_synced' => $itemsSynced,
                'error_message' => $exception->getMessage(),
            ]);

            throw $exception;
        } finally {
            $this->activeRateLimitWait = null;
        }
    }

    public function syncHeartRateZones(): int
    {
        $synced = 0;

        foreach ($this->provider->fetchHeartRateZones($this->context()) as $zone) {
            if ($this->persistence->upsertHeartRateZone($zone)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncDailySummary(string $date): int
    {
        $metric = $this->provider->fetchDailySummary($this->context(), $date);

        if ($metric === null) {
            return 0;
        }

        return $this->persistence->upsertDailyMetric($metric) ? 1 : 0;
    }

    /**
     * Sync a multi-day range of daily summaries in a single v2 API request.
     */
    public function syncDailySummaries(string $startDate, string $endDate): int
    {
        $synced = 0;

        foreach ($this->provider->fetchDailySummariesV2($this->context(), $startDate, $endDate) as $metric) {
            if ($this->persistence->upsertDailyMetric($metric)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncDailyHeartRate(string $date): int
    {
        $metric = $this->provider->fetchDailyHeartRate($this->context(), $date);

        if ($metric === null) {
            return 0;
        }

        return $this->persistence->upsertDailyMetric($metric) ? 1 : 0;
    }

    public function syncDailyBodyBattery(string $startDate, string $endDate): int
    {
        $synced = 0;

        foreach ($this->provider->fetchDailyBodyBattery($this->context(), $startDate, $endDate) as $metric) {
            if ($this->persistence->upsertDailyMetric($metric)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncDailyHydration(string $startDate, string $endDate): int
    {
        $synced = 0;

        foreach ($this->provider->fetchDailyHydration($this->context(), $startDate, $endDate) as $metric) {
            if ($this->persistence->upsertDailyMetric($metric)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncDailySleepSummaries(string $startDate, string $endDate): int
    {
        $synced = 0;

        foreach ($this->provider->fetchSleepSummaries($this->context(), $startDate, $endDate) as $sleep) {
            if ($this->persistence->upsertSleep($sleep)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncDailySleep(string $date): int
    {
        $sleep = $this->provider->fetchSleepForDate($this->context(), $date);

        if ($sleep === null) {
            return 0;
        }

        return $this->persistence->upsertSleep($sleep) ? 1 : 0;
    }

    public function syncDailyHrvSummaries(string $startDate, string $endDate): int
    {
        $synced = 0;

        foreach ($this->provider->fetchHrv($this->context(), $startDate, $endDate) as $hrv) {
            if ($this->persistence->upsertHrv($hrv)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncDailyVo2Max(string $startDate, string $endDate): int
    {
        $synced = 0;

        foreach ($this->provider->fetchVo2Max($this->context(), $startDate, $endDate) as $vo2Max) {
            if ($this->persistence->upsertVo2Max($vo2Max)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncFitnessAge(string $date): int
    {
        $record = $this->provider->fetchFitnessAgeForDate($this->context(), $date);

        if ($record === null) {
            return 0;
        }

        $persisted = $this->persistence->upsertFitnessAge($record);

        return $persisted && $record->fitnessAge !== null ? 1 : 0;
    }

    public function syncWeightMeasurements(string $startDate, string $endDate): int
    {
        $synced = 0;

        foreach ($this->provider->fetchWeightMeasurements($this->context(), $startDate, $endDate) as $measurement) {
            if ($this->persistence->upsertWeightMeasurement($measurement)) {
                $synced++;
            }
        }

        return $synced;
    }

    public function syncWeightGoals(string $startDate, string $endDate): int
    {
        $synced = 0;

        foreach ($this->provider->fetchWeightGoals($this->context(), $startDate, $endDate) as $goal) {
            if ($this->persistence->upsertWeightGoal($goal)) {
                $synced++;
            }
        }

        return $synced;
    }

    /**
     * Upsert a single Garmin activity summary and seed its split-based Best Efforts.
     *
     * @param  array<string, mixed>  $raw
     */
    public function upsertActivity(array $raw, bool $dispatchEnrichments = true): ?Activity
    {
        $normalized = $this->mapRawActivity($raw);

        if ($normalized === null) {
            return null;
        }

        return $this->persistNormalizedActivity($normalized, $dispatchEnrichments);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function mapRawActivity(array $raw): ?NormalizedActivity
    {
        return $this->provider->mapper()->mapActivity($raw, $this->timezone());
    }

    private function persistNormalizedActivity(NormalizedActivity $normalized, bool $dispatchEnrichments): Activity
    {
        return $this->persistence->upsertActivity($normalized, $dispatchEnrichments);
    }

    private function syncRecentActivities(?SyncRun $syncRun = null): int
    {
        $latestStartedAtUtc = Activity::withExcluded()
            ->where('provider', GarminPersonalProvider::ID)
            ->max('started_at_utc');
        $cutoffUtc = is_string($latestStartedAtUtc) && $latestStartedAtUtc !== ''
            ? CarbonImmutable::parse($latestStartedAtUtc, 'UTC')->subDay()
            : null;

        $synced = 0;
        $offset = 0;

        while (true) {
            if ($syncRun !== null && ! $this->isRunStillActive($syncRun)) {
                break;
            }

            $batch = $this->provider->searchActivitiesRaw($this->context(), [
                'start' => $offset,
                'limit' => self::INCREMENTAL_ACTIVITY_PAGE_SIZE,
            ]);

            if ($batch === []) {
                break;
            }

            $reachedCutoff = false;

            foreach ($batch as $raw) {
                $activity = $this->upsertActivity($raw);

                if ($activity === null) {
                    continue;
                }

                $synced++;

                if ($cutoffUtc !== null && $activity->started_at_utc->lessThan($cutoffUtc)) {
                    $reachedCutoff = true;
                }
            }

            $batchCount = count($batch);
            $offset += $batchCount;

            if ($batchCount < self::INCREMENTAL_ACTIVITY_PAGE_SIZE) {
                break;
            }

            if ($cutoffUtc !== null && $reachedCutoff) {
                break;
            }

            if ($cutoffUtc === null && $offset >= self::INITIAL_ACTIVITY_LIMIT) {
                break;
            }
        }

        return $synced;
    }

    /**
     * @param  (callable(string): void)|null  $onProgress
     */
    private function syncAllActivities(
        ?callable $onProgress = null,
        ?SyncRun $syncRun = null,
        int $baseItemsSynced = 0,
        ?string $untilDate = null,
    ): int {
        $untilCutoffLocal = ($untilDate !== null && trim($untilDate) !== '')
            ? CarbonImmutable::parse(trim($untilDate), $this->timezone())->startOfDay()
            : null;

        $synced = 0;
        $offset = 0;

        while (true) {
            if ($syncRun !== null && ! $this->isRunStillActive($syncRun)) {
                break;
            }

            $batch = $this->provider->searchActivitiesRaw($this->context(), [
                'start' => $offset,
                'limit' => self::BACKFILL_ACTIVITY_PAGE_SIZE,
            ]);

            if ($batch === []) {
                break;
            }

            $reachedCutoff = false;

            foreach ($batch as $raw) {
                $normalized = $this->mapRawActivity($raw);

                if ($normalized === null) {
                    continue;
                }

                if ($untilCutoffLocal !== null && $normalized->startedAtLocal->lessThan($untilCutoffLocal)) {
                    $reachedCutoff = true;

                    continue;
                }

                $this->persistNormalizedActivity($normalized, dispatchEnrichments: false);
                $synced++;
            }

            $batchCount = count($batch);
            $offset += $batchCount;

            $this->report($onProgress, "Synced {$synced} activities so far");

            if ($syncRun !== null && ! $this->updateActiveRun($syncRun, [
                'items_synced' => $baseItemsSynced + $synced,
            ])) {
                break;
            }

            if ($batchCount < self::BACKFILL_ACTIVITY_PAGE_SIZE) {
                break;
            }

            if ($untilCutoffLocal !== null && $reachedCutoff) {
                break;
            }
        }

        return $synced;
    }

    /**
     * Update a SyncRun only while it is still running or queued (not superseded).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function updateActiveRun(SyncRun $syncRun, array $attributes): bool
    {
        $now = CarbonImmutable::now();

        $updated = SyncRun::query()
            ->whereKey($syncRun->id)
            ->whereIn('status', ['running', 'queued'])
            ->update([
                ...$attributes,
                'updated_at' => $now,
            ]);

        if ($updated > 0) {
            $syncRun->forceFill([
                ...$attributes,
                'updated_at' => $now,
            ]);

            return true;
        }

        return false;
    }

    private function isRunStillActive(SyncRun $syncRun): bool
    {
        return SyncRun::query()
            ->whereKey($syncRun->id)
            ->whereIn('status', ['running', 'queued'])
            ->exists();
    }

    /**
     * Queue missing FIT stream and historical weather enrichment jobs for existing activities in range.
     */
    private function queueMissingActivityEnrichments(?string $untilDate): void
    {
        $cutoffLocal = $untilDate !== null && trim($untilDate) !== ''
            ? trim($untilDate).' 00:00:00'
            : null;

        if ((bool) config('services.garmin.auto_sync_streams', true)) {
            $streamQuery = Activity::query()
                ->where('is_manual', false)
                ->awaitingStreams()
                ->orderByDesc('started_at_local')
                ->orderByDesc('id');

            if ($cutoffLocal !== null) {
                $streamQuery->where('started_at_local', '>=', $cutoffLocal);
            }

            /** @var list<int> $streamIds */
            $streamIds = array_values(array_map('intval', $streamQuery->pluck('id')->all()));

            if ($streamIds !== []) {
                DB::transaction(function () use ($streamIds): void {
                    foreach ($streamIds as $activityId) {
                        SyncActivityStreamJob::dispatch($activityId);
                    }
                });
            }
        }

        if (
            (bool) config('services.open_meteo.enabled', true)
            && (bool) config('services.open_meteo.auto_sync', true)
        ) {
            $weatherQuery = Activity::query()
                ->awaitingWeather()
                ->orderByDesc('started_at_local')
                ->orderByDesc('id');

            if ($cutoffLocal !== null) {
                $weatherQuery->where('started_at_local', '>=', $cutoffLocal);
            }

            /** @var list<int> $weatherIds */
            $weatherIds = array_values(array_map('intval', $weatherQuery->pluck('id')->all()));

            if ($weatherIds !== []) {
                DB::transaction(function () use ($weatherIds): void {
                    foreach ($weatherIds as $activityId) {
                        SyncActivityWeatherJob::dispatch($activityId);
                    }
                });
            }
        }
    }

    private function context(): ProviderContext
    {
        return new ProviderContext(
            scopeKey: 'default',
            timezone: $this->timezone(),
            credentials: [
                'api_key' => (string) config('services.garmin.key', ''),
            ],
            onRateLimitWait: $this->activeRateLimitWait,
        );
    }

    private function findResumableBackfillRun(): ?SyncRun
    {
        $latestBackfill = SyncRun::query()
            ->where('type', 'backfill')
            ->orderByDesc('id')
            ->first();

        if ($latestBackfill !== null && $latestBackfill->isResumableBackfill()) {
            return $latestBackfill;
        }

        return null;
    }

    private function resolveBackfillCursorDate(?string $resumeFromDate): CarbonImmutable
    {
        $timezone = $this->timezone();

        if ($resumeFromDate !== null && trim($resumeFromDate) !== '') {
            return CarbonImmutable::parse($resumeFromDate, $timezone)->startOfDay();
        }

        $resumable = $this->findResumableBackfillRun();

        if ($resumable !== null && is_string($resumable->cursor_date)) {
            return CarbonImmutable::parse($resumable->cursor_date, $timezone)->startOfDay();
        }

        return $this->today();
    }

    private function resolveEarliestGarminActivityDate(): ?CarbonImmutable
    {
        $earliestLocal = Activity::withExcluded()
            ->where('provider', GarminPersonalProvider::ID)
            ->min('started_at_local');

        if (is_string($earliestLocal) && $earliestLocal !== '') {
            return CarbonImmutable::parse($earliestLocal, $this->timezone())->startOfDay();
        }

        return null;
    }

    private function canEarlyStopBackfill(
        bool $hasExplicitUntilDate,
        ?CarbonImmutable $earliestActivityDate,
        CarbonImmutable $windowEnd,
    ): bool {
        if ($hasExplicitUntilDate) {
            return false;
        }

        return $earliestActivityDate === null || $windowEnd->lessThan($earliestActivityDate);
    }

    /**
     * Build a newest-first list of YYYY-MM-DD dates covering [$startDate, $endDate].
     *
     * @return list<string>
     */
    private function eachDate(string $startDate, string $endDate): array
    {
        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $cursor = CarbonImmutable::parse($endDate)->startOfDay();

        /** @var list<string> $dates */
        $dates = [];

        while ($cursor->greaterThanOrEqualTo($start)) {
            $dates[] = $cursor->format('Y-m-d');
            $cursor = $cursor->subDay();
        }

        return $dates;
    }

    /**
     * Split [$startDate, $endDate] into newest-first windows of at most $windowDays calendar days.
     *
     * @return list<array{start: string, end: string}>
     */
    private function eachWindow(
        string $startDate,
        string $endDate,
        int $windowDays = self::BACKFILL_WINDOW_DAYS,
    ): array {
        $span = max(1, $windowDays);
        $start = CarbonImmutable::parse($startDate)->startOfDay();
        $cursor = CarbonImmutable::parse($endDate)->startOfDay();

        /** @var list<array{start: string, end: string}> $windows */
        $windows = [];

        while ($cursor->greaterThanOrEqualTo($start)) {
            $windowStart = $cursor->subDays($span - 1);

            if ($windowStart->lessThan($start)) {
                $windowStart = $start;
            }

            $windows[] = [
                'start' => $windowStart->format('Y-m-d'),
                'end' => $cursor->format('Y-m-d'),
            ];

            $cursor = $windowStart->subDay();
        }

        return $windows;
    }

    /**
     * @param  (callable(string): void)|null  $onProgress
     */
    private function report(?callable $onProgress, string $message): void
    {
        if ($onProgress !== null) {
            $onProgress($message);
        }
    }

    private function timezone(): string
    {
        return $this->settings()->displayTimezone();
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone())->startOfDay();
    }
}
