<?php

namespace App\Services\Health;

use App\Models\DailyMetric;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Support\HealthSourceRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

class HealthStatusService
{
    public function __construct(
        private readonly ?HealthSourceRegistry $healthSources = null,
    ) {}

    private function healthSources(): HealthSourceRegistry
    {
        return $this->healthSources ?? app(HealthSourceRegistry::class);
    }

    /**
     * Evaluate whether core overnight & resting physiological metrics are within personal baselines.
     *
     * Prefers overnight sleep vitals (last-night HRV, sleep average HR, sleep respiration,
     * sleep SpO2) against rolling 28-day personal baselines so acute single-night shifts are
     * detected immediately, falling back to daily resting metrics when sleep vitals are unavailable.
     *
     * @return array{
     *     status: ?string,
     *     tone: string,
     *     summary: string,
     *     inRangeCount: int,
     *     checkedCount: int,
     *     metrics: list<array{key: string, label: string, inRange: bool, detail: string}>
     * }
     */
    public function forDate(
        CarbonImmutable $selectedDate,
        ?DailyMetric $dailyMetric,
        ?HrvRecord $hrvRecord,
        ?SleepRecord $sleepRecord = null,
    ): array {
        $baselineStart = $selectedDate->subDays(28)->format('Y-m-d');
        $baselineEnd = $selectedDate->subDay()->format('Y-m-d');

        $dailyHistory = $this->healthSources()->applyScope(DailyMetric::query(), 'daily_metrics')
            ->whereBetween('calendar_date', [$baselineStart, $baselineEnd])
            ->get(['resting_hr', 'avg_respiration', 'avg_spo2']);

        $sleepHr = $sleepRecord?->avgHeartRate();
        $sleepResp = $sleepRecord?->avgRespiration();
        $sleepSpo2 = $sleepRecord?->avgSpo2();

        /** @var Collection<int, SleepRecord> $sleepHistory */
        $sleepHistory = ($sleepHr !== null || $sleepResp !== null)
            ? $this->healthSources()->applyScope(SleepRecord::query(), 'sleep')
                ->whereBetween('calendar_date', [$baselineStart, $baselineEnd])
                ->get(['raw_payload'])
            : new Collection;

        $metrics = [];

        // 1. Overnight HRV vs 28d personal nightly baseline (with Garmin baseline & rolling status fallbacks)
        $effectiveHrv = $hrvRecord;

        if ($effectiveHrv === null || ($effectiveHrv->status === null && $effectiveHrv->last_night_avg === null)) {
            $effectiveHrv = $this->healthSources()->applyScope(HrvRecord::query(), 'hrv')
                ->whereBetween('calendar_date', [
                    $selectedDate->subDays(2)->format('Y-m-d'),
                    $selectedDate->format('Y-m-d'),
                ])
                ->orderByDesc('calendar_date')
                ->first();
        }

        if ($effectiveHrv !== null && ($effectiveHrv->status !== null || $effectiveHrv->last_night_avg !== null)) {
            $statusUpper = strtoupper((string) ($effectiveHrv->status ?? ''));
            $hrvHistory = [];

            if ($effectiveHrv->last_night_avg !== null) {
                $hrvHistoryRecords = $this->healthSources()->applyScope(HrvRecord::query(), 'hrv')
                    ->whereBetween('calendar_date', [$baselineStart, $baselineEnd])
                    ->get(['last_night_avg']);

                $hrvHistory = $this->extractNumericColumn($hrvHistoryRecords, 'last_night_avg');
            }

            if ($effectiveHrv->last_night_avg !== null && count($hrvHistory) >= 5) {
                [$mean, $std] = $this->meanAndStdDev($hrvHistory);
                $tolerance = max(6.0, $std * 2.25);
                $low = max(1.0, $mean - $tolerance);
                $high = $mean + $tolerance;
                $lastNight = (float) $effectiveHrv->last_night_avg;
                $inRange = $lastNight >= $low && $lastNight <= $high;
                $detail = sprintf(
                    '%d ms (typical %d–%d ms)',
                    $effectiveHrv->last_night_avg,
                    (int) round($low),
                    (int) round($high),
                );
            } elseif (
                $effectiveHrv->last_night_avg !== null
                && $effectiveHrv->baseline_balanced_low !== null
                && $effectiveHrv->baseline_balanced_upper !== null
            ) {
                $low = $effectiveHrv->baseline_low_upper !== null
                    ? min($effectiveHrv->baseline_low_upper, $effectiveHrv->baseline_balanced_low)
                    : $effectiveHrv->baseline_balanced_low;
                $high = $effectiveHrv->baseline_balanced_upper;
                $inRange = $effectiveHrv->last_night_avg >= $low && $effectiveHrv->last_night_avg <= $high;
                $detail = sprintf('%d ms (typical %d–%d ms)', $effectiveHrv->last_night_avg, $low, $high);
            } elseif ($statusUpper !== '') {
                $inRange = $statusUpper === 'BALANCED';
                $detail = ucfirst(strtolower($statusUpper));
            } else {
                $inRange = true;
                $detail = "{$effectiveHrv->last_night_avg} ms";
            }

            $metrics[] = [
                'key' => 'hrv',
                'label' => 'HRV',
                'inRange' => $inRange,
                'detail' => $detail,
            ];
        }

        // 2. Heart Rate: prefer overnight sleep HR vs 28d sleep HR baseline, fall back to daily Resting HR
        $sleepHrHistory = $sleepHr !== null
            ? $this->extractSleepValues($sleepHistory, static fn (SleepRecord $record): ?float => $record->avgHeartRate())
            : [];

        if ($sleepHr !== null && (count($sleepHrHistory) >= 5 || $dailyMetric?->resting_hr === null)) {
            if (count($sleepHrHistory) >= 5) {
                [$mean, $std] = $this->meanAndStdDev($sleepHrHistory);
                $tolerance = max(4.5, $std * 2.25);
                $low = max(30.0, $mean - $tolerance);
                $high = $mean + $tolerance;
                $inRange = $sleepHr >= $low && $sleepHr <= $high;
                $detail = sprintf(
                    '%d bpm (typical %d–%d bpm)',
                    (int) round($sleepHr),
                    (int) round($low),
                    (int) round($high),
                );
            } else {
                $inRange = $sleepHr >= 35.0 && $sleepHr <= 90.0;
                $detail = sprintf('%d bpm', (int) round($sleepHr));
            }

            $metrics[] = [
                'key' => 'rhr',
                'label' => 'Sleep HR',
                'inRange' => $inRange,
                'detail' => $detail,
            ];
        } elseif ($dailyMetric?->resting_hr !== null) {
            $rhrHistory = $this->extractNumericColumn($dailyHistory, 'resting_hr');
            $rhr = (float) $dailyMetric->resting_hr;

            if (count($rhrHistory) >= 5) {
                [$mean, $std] = $this->meanAndStdDev($rhrHistory);
                $tolerance = max(3.5, $std * 1.75);
                $low = max(30.0, $mean - $tolerance);
                $high = $mean + $tolerance;
                $inRange = $rhr >= $low && $rhr <= $high;
                $detail = sprintf(
                    '%d bpm (typical %d–%d bpm)',
                    $dailyMetric->resting_hr,
                    (int) round($low),
                    (int) round($high),
                );
            } elseif ($dailyMetric->seven_day_avg_rhr !== null) {
                $inRange = abs($rhr - $dailyMetric->seven_day_avg_rhr) <= 4.0;
                $detail = "{$dailyMetric->resting_hr} bpm";
            } else {
                $inRange = $rhr >= 35.0 && $rhr <= 85.0;
                $detail = "{$dailyMetric->resting_hr} bpm";
            }

            $metrics[] = [
                'key' => 'rhr',
                'label' => 'Resting HR',
                'inRange' => $inRange,
                'detail' => $detail,
            ];
        }

        // 3. Respiration Rate: prefer overnight sleep respiration vs 28d sleep baseline, fall back to waking daily respiration
        $sleepRespHistory = $sleepResp !== null
            ? $this->extractSleepValues($sleepHistory, static fn (SleepRecord $record): ?float => $record->avgRespiration())
            : [];

        if ($sleepResp !== null && (count($sleepRespHistory) >= 5 || $dailyMetric?->avg_respiration === null)) {
            if (count($sleepRespHistory) >= 5) {
                [$mean, $std] = $this->meanAndStdDev($sleepRespHistory);
                $tolerance = max(2.0, $std * 2.25);
                $low = max(6.0, $mean - $tolerance);
                $high = $mean + $tolerance;
                $inRange = $sleepResp >= $low && $sleepResp <= $high;
                $detail = sprintf(
                    '%s brpm (typical %s–%s brpm)',
                    number_format($sleepResp, 1),
                    number_format($low, 1),
                    number_format($high, 1),
                );
            } else {
                $inRange = $sleepResp >= 10.0 && $sleepResp <= 22.0;
                $detail = number_format($sleepResp, 1).' brpm';
            }

            $metrics[] = [
                'key' => 'respiration',
                'label' => 'Respiration',
                'inRange' => $inRange,
                'detail' => $detail,
            ];
        } elseif ($dailyMetric?->avg_respiration !== null) {
            $respHistory = $this->extractNumericColumn($dailyHistory, 'avg_respiration');
            $resp = (float) $dailyMetric->avg_respiration;

            if (count($respHistory) >= 5) {
                [$mean, $std] = $this->meanAndStdDev($respHistory);
                $tolerance = max(2.0, $std * 1.75);
                $low = max(6.0, $mean - $tolerance);
                $high = $mean + $tolerance;
                $inRange = $resp >= $low && $resp <= $high;
                $detail = sprintf(
                    '%s brpm (typical %s–%s brpm)',
                    number_format($resp, 1),
                    number_format($low, 1),
                    number_format($high, 1),
                );
            } else {
                $inRange = $resp >= 10.0 && $resp <= 22.0;
                $detail = number_format($resp, 1).' brpm';
            }

            $metrics[] = [
                'key' => 'respiration',
                'label' => 'Respiration',
                'inRange' => $inRange,
                'detail' => $detail,
            ];
        }

        // 4. Blood Oxygen (SpO2): prefer overnight sleep SpO2, fall back to daily SpO2 (normal >= 90%)
        $spo2 = $sleepSpo2 ?? ($dailyMetric?->avg_spo2 !== null ? (float) $dailyMetric->avg_spo2 : null);

        if ($spo2 !== null) {
            $inRange = $spo2 >= 90.0;

            $metrics[] = [
                'key' => 'spo2',
                'label' => 'SpO2',
                'inRange' => $inRange,
                'detail' => sprintf('%d%% (90–100%%)', (int) round($spo2)),
            ];
        }

        $checkedCount = count($metrics);

        if ($checkedCount === 0) {
            return [
                'status' => null,
                'tone' => 'neutral',
                'summary' => 'No baseline readings yet.',
                'inRangeCount' => 0,
                'checkedCount' => 0,
                'metrics' => [],
            ];
        }

        $outOfRange = array_values(array_filter($metrics, static fn (array $m): bool => ! $m['inRange']));
        $inRangeCount = $checkedCount - count($outOfRange);

        if ($outOfRange === []) {
            return [
                'status' => 'In Range',
                'tone' => 'positive',
                'summary' => 'All your metrics are in range.',
                'inRangeCount' => $inRangeCount,
                'checkedCount' => $checkedCount,
                'metrics' => $metrics,
            ];
        }

        $flaggedNames = implode(', ', array_map(static fn (array $m): string => $m['label'], $outOfRange));

        return [
            'status' => count($outOfRange) === 1 ? 'Attention' : 'Out of Range',
            'tone' => count($outOfRange) === 1 ? 'moderate' : 'negative',
            'summary' => "Outside baseline: {$flaggedNames}.",
            'inRangeCount' => $inRangeCount,
            'checkedCount' => $checkedCount,
            'metrics' => $metrics,
        ];
    }

    /**
     * @param  Collection<int, DailyMetric>|Collection<int, HrvRecord>  $records
     * @return list<float>
     */
    private function extractNumericColumn(Collection $records, string $attribute): array
    {
        $values = [];

        foreach ($records as $record) {
            $raw = $record->getAttribute($attribute);

            if (is_numeric($raw)) {
                $values[] = (float) $raw;
            }
        }

        return $values;
    }

    /**
     * @param  Collection<int, SleepRecord>  $records
     * @param  callable(SleepRecord): ?float  $extractor
     * @return list<float>
     */
    private function extractSleepValues(Collection $records, callable $extractor): array
    {
        $values = [];

        foreach ($records as $record) {
            $value = $extractor($record);

            if ($value !== null) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param  non-empty-list<float>  $values
     * @return array{0: float, 1: float}
     */
    private function meanAndStdDev(array $values): array
    {
        $count = count($values);
        $mean = array_sum($values) / $count;
        $sumSq = 0.0;

        foreach ($values as $value) {
            $diff = $value - $mean;
            $sumSq += $diff * $diff;
        }

        $stdDev = sqrt($sumSq / $count);

        return [$mean, $stdDev];
    }
}
