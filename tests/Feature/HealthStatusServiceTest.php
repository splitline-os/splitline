<?php

use App\Models\DailyMetric;
use App\Models\HrvRecord;
use App\Models\SleepRecord;
use App\Services\Health\HealthStatusService;
use Carbon\CarbonImmutable;

it('returns an empty health status when no metrics are recorded', function () {
    $date = CarbonImmutable::parse('2026-11-22', 'Pacific/Auckland')->startOfDay();

    $result = app(HealthStatusService::class)->forDate($date, null, null);

    expect($result['status'])->toBeNull()
        ->and($result['checkedCount'])->toBe(0)
        ->and($result['metrics'])->toBe([]);
});

it('reports In Range when all tracked physiological metrics sit within baseline', function () {
    $date = CarbonImmutable::parse('2026-11-22', 'Pacific/Auckland')->startOfDay();

    for ($offset = 1; $offset <= 10; $offset++) {
        DailyMetric::factory()->create([
            'calendar_date' => $date->subDays($offset)->format('Y-m-d'),
            'resting_hr' => 46,
            'avg_respiration' => 13.5,
            'avg_spo2' => 95.0,
        ]);
    }

    $daily = DailyMetric::factory()->create([
        'calendar_date' => '2026-11-22',
        'resting_hr' => 47,
        'seven_day_avg_rhr' => 46,
        'avg_respiration' => 13.0,
        'avg_spo2' => 94.0,
    ]);

    $hrv = HrvRecord::factory()->create([
        'calendar_date' => '2026-11-22',
        'last_night_avg' => 52,
        'status' => 'BALANCED',
        'baseline_balanced_low' => 43,
        'baseline_balanced_upper' => 58,
    ]);

    $result = app(HealthStatusService::class)->forDate($date, $daily, $hrv);

    expect($result['status'])->toBe('In Range')
        ->and($result['tone'])->toBe('positive')
        ->and($result['inRangeCount'])->toBe(4)
        ->and($result['checkedCount'])->toBe(4)
        ->and($result['summary'])->toBe('All your metrics are in range.');
});

it('flags Attention for a single out-of-range metric and Out of Range for multiple', function () {
    $date = CarbonImmutable::parse('2026-11-22', 'Pacific/Auckland')->startOfDay();

    for ($offset = 1; $offset <= 10; $offset++) {
        DailyMetric::factory()->create([
            'calendar_date' => $date->subDays($offset)->format('Y-m-d'),
            'resting_hr' => 46,
            'avg_respiration' => 13.5,
            'avg_spo2' => 96.0,
        ]);
    }

    $dailySingle = DailyMetric::factory()->create([
        'calendar_date' => '2026-11-22',
        'resting_hr' => 47,
        'avg_respiration' => 13.5,
        'avg_spo2' => 96.0,
    ]);

    $unbalancedHrv = HrvRecord::factory()->create([
        'calendar_date' => '2026-11-22',
        'last_night_avg' => 36,
        'status' => 'UNBALANCED',
    ]);

    $single = app(HealthStatusService::class)->forDate($date, $dailySingle, $unbalancedHrv);
    expect($single['status'])->toBe('Attention')
        ->and($single['tone'])->toBe('moderate')
        ->and($single['inRangeCount'])->toBe(3)
        ->and($single['summary'])->toContain('HRV');

    $dailySingle->update(['resting_hr' => 58]);
    $multiple = app(HealthStatusService::class)->forDate($date, $dailySingle->fresh(), $unbalancedHrv);
    expect($multiple['status'])->toBe('Out of Range')
        ->and($multiple['tone'])->toBe('negative')
        ->and($multiple['inRangeCount'])->toBe(2)
        ->and($multiple['summary'])->toContain('HRV')
        ->and($multiple['summary'])->toContain('Resting HR');
});

it('flags acute overnight outliers from sleep vitals and last-night HRV even when 7-day HRV status and daytime metrics look normal', function () {
    $date = CarbonImmutable::parse('2026-12-27', 'Pacific/Auckland')->startOfDay();

    for ($offset = 1; $offset <= 20; $offset++) {
        $day = $date->subDays($offset)->format('Y-m-d');

        DailyMetric::factory()->create([
            'calendar_date' => $day,
            'resting_hr' => 47 + ($offset % 2),
            'avg_respiration' => 13.5,
            'avg_spo2' => 95.0,
        ]);

        SleepRecord::factory()->create([
            'calendar_date' => $day,
            'raw_payload' => [
                'avgHeartRate' => 51 + ($offset % 3),
                'averageRespirationValue' => 13 + ($offset % 2),
                'averageSpO2Value' => 95,
            ],
        ]);

        HrvRecord::factory()->create([
            'calendar_date' => $day,
            'last_night_avg' => 46 + ($offset % 5),
            'weekly_avg' => 47,
            'status' => 'BALANCED',
            'baseline_low_upper' => 40,
            'baseline_balanced_low' => 43,
            'baseline_balanced_upper' => 59,
        ]);
    }

    // Daytime resting HR and waking respiration still look normal,
    // and 7-day rolling HRV status is still BALANCED,
    // while overnight vitals all spiked/dropped outside 28-day personal ranges.
    $daily = DailyMetric::factory()->create([
        'calendar_date' => '2026-12-27',
        'resting_hr' => 50,
        'seven_day_avg_rhr' => 48,
        'avg_respiration' => 13.0,
        'avg_spo2' => 93.0,
    ]);

    $sleep = SleepRecord::factory()->create([
        'calendar_date' => '2026-12-27',
        'raw_payload' => [
            'avgHeartRate' => 62,
            'averageRespirationValue' => 16,
            'averageSpO2Value' => 93,
        ],
    ]);

    $hrv = HrvRecord::factory()->create([
        'calendar_date' => '2026-12-27',
        'last_night_avg' => 34,
        'weekly_avg' => 46,
        'status' => 'BALANCED',
        'baseline_low_upper' => 40,
        'baseline_balanced_low' => 43,
        'baseline_balanced_upper' => 59,
    ]);

    $result = app(HealthStatusService::class)->forDate($date, $daily, $hrv, $sleep);

    expect($result['status'])->toBe('Out of Range')
        ->and($result['tone'])->toBe('negative')
        ->and($result['inRangeCount'])->toBe(1)
        ->and($result['checkedCount'])->toBe(4)
        ->and($result['summary'])->toBe('Outside baseline: HRV, Sleep HR, Respiration.');

    $byKey = collect($result['metrics'])->keyBy('key');

    expect($byKey['hrv']['inRange'])->toBeFalse()
        ->and($byKey['hrv']['detail'])->toContain('34 ms')
        ->and($byKey['rhr']['label'])->toBe('Sleep HR')
        ->and($byKey['rhr']['inRange'])->toBeFalse()
        ->and($byKey['rhr']['detail'])->toContain('62 bpm')
        ->and($byKey['respiration']['inRange'])->toBeFalse()
        ->and($byKey['respiration']['detail'])->toContain('16.0 brpm')
        ->and($byKey['spo2']['inRange'])->toBeTrue()
        ->and($byKey['spo2']['detail'])->toBe('93% (90–100%)');
});

it('treats a recovery night as in range when last-night HRV returns to personal baseline despite lagging 7-day status', function () {
    $date = CarbonImmutable::parse('2026-11-02', 'Pacific/Auckland')->startOfDay();

    for ($offset = 1; $offset <= 10; $offset++) {
        $day = $date->subDays($offset)->format('Y-m-d');

        HrvRecord::factory()->create([
            'calendar_date' => $day,
            'last_night_avg' => 48,
            'status' => 'BALANCED',
        ]);

        SleepRecord::factory()->create([
            'calendar_date' => $day,
            'raw_payload' => [
                'dailySleepDTO' => [
                    'avgHeartRate' => 50,
                    'averageRespirationValue' => 13.5,
                    'averageSpO2Value' => 96,
                ],
            ],
        ]);
    }

    $hrv = HrvRecord::factory()->create([
        'calendar_date' => '2026-11-02',
        'last_night_avg' => 52,
        'weekly_avg' => 42,
        'status' => 'UNBALANCED',
        'baseline_low_upper' => 40,
        'baseline_balanced_low' => 43,
        'baseline_balanced_upper' => 55,
    ]);

    $sleep = SleepRecord::factory()->create([
        'calendar_date' => '2026-11-02',
        'raw_payload' => [
            'dailySleepDTO' => [
                'avgHeartRate' => 49,
                'averageRespirationValue' => 13.0,
                'averageSpO2Value' => 97,
            ],
        ],
    ]);

    $result = app(HealthStatusService::class)->forDate($date, null, $hrv, $sleep);

    expect($result['status'])->toBe('In Range')
        ->and($result['tone'])->toBe('positive')
        ->and($result['inRangeCount'])->toBe(4)
        ->and($result['checkedCount'])->toBe(4);
});

it('flags SpO2 below 90 percent as out of range', function () {
    $date = CarbonImmutable::parse('2026-11-22', 'Pacific/Auckland')->startOfDay();

    $sleep = SleepRecord::factory()->create([
        'calendar_date' => '2026-11-22',
        'raw_payload' => [
            'averageSpO2Value' => 88,
        ],
    ]);

    $result = app(HealthStatusService::class)->forDate($date, null, null, $sleep);

    expect($result['status'])->toBe('Attention')
        ->and($result['tone'])->toBe('moderate')
        ->and($result['inRangeCount'])->toBe(0)
        ->and($result['checkedCount'])->toBe(1)
        ->and($result['summary'])->toBe('Outside baseline: SpO2.');
});
