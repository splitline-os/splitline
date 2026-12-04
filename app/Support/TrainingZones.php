<?php

namespace App\Support;

use App\Models\Activity;
use Illuminate\Database\Eloquent\Builder;

/**
 * Canonical HR and power zone labels and query-level zone aggregations shared by sport hubs
 * and activity detail services.
 *
 * @phpstan-type ZoneAggregate array{zone: int, label: string, seconds: float, pct: float}
 * @phpstan-type HrZoneSummary array{
 *     range: string,
 *     total_seconds: float,
 *     zones: list<ZoneAggregate>,
 *     polarization: array{easy_pct: float, moderate_pct: float, hard_pct: float}
 * }
 */
final class TrainingZones
{
    /** @var array<int, string> */
    public const array HR_ZONE_LABELS = [
        1 => 'Warm Up',
        2 => 'Easy',
        3 => 'Aerobic',
        4 => 'Threshold',
        5 => 'Maximum',
    ];

    /** @var array<int, string> */
    public const array POWER_ZONE_LABELS = [
        1 => 'Active Recovery',
        2 => 'Endurance',
        3 => 'Tempo',
        4 => 'Lactate Threshold',
        5 => 'VO2 Max',
        6 => 'Anaerobic Capacity',
        7 => 'Neuromuscular',
    ];

    /** @var array<int, string> */
    public const array RUNNING_POWER_ZONE_LABELS = [
        1 => 'Easy',
        2 => 'Moderate',
        3 => 'Threshold',
        4 => 'Interval',
        5 => 'Repetition',
    ];

    /**
     * Aggregate HR zone durations and 3-tier polarization across activities in a resolved date window.
     *
     * @param  Builder<Activity>  $baseQuery
     * @param  array{
     *     range: string,
     *     start: ?string,
     *     end: string,
     *     from: ?string,
     *     to: ?string
     * }  $zoneWindow
     * @return HrZoneSummary
     */
    public static function aggregateHrZones(Builder $baseQuery, array $zoneWindow): array
    {
        $query = clone $baseQuery;
        $zoneRange = $zoneWindow['range'];

        if ($zoneRange === 'custom') {
            if ($zoneWindow['from'] !== null) {
                $query->where('started_at_local', '>=', $zoneWindow['from'].' 00:00:00');
            }

            if ($zoneWindow['to'] !== null) {
                $query->where('started_at_local', '<=', $zoneWindow['to'].' 23:59:59');
            }
        } elseif ($zoneRange !== 'all' && $zoneWindow['start'] !== null) {
            $query->whereBetween('started_at_local', [
                $zoneWindow['start'].' 00:00:00',
                $zoneWindow['end'].' 23:59:59',
            ]);
        }

        $row = $query
            ->toBase()
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(hr_zone_1_seconds, 0))), 0) as z1')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(hr_zone_2_seconds, 0))), 0) as z2')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(hr_zone_3_seconds, 0))), 0) as z3')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(hr_zone_4_seconds, 0))), 0) as z4')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(hr_zone_5_seconds, 0))), 0) as z5')
            ->first();

        $secondsByZone = [
            1 => self::rowFloat($row, 'z1'),
            2 => self::rowFloat($row, 'z2'),
            3 => self::rowFloat($row, 'z3'),
            4 => self::rowFloat($row, 'z4'),
            5 => self::rowFloat($row, 'z5'),
        ];

        $totalSeconds = array_sum($secondsByZone);
        $zones = [];

        foreach ($secondsByZone as $zone => $seconds) {
            $zones[] = [
                'zone' => $zone,
                'label' => self::HR_ZONE_LABELS[$zone],
                'seconds' => round($seconds, 1),
                'pct' => $totalSeconds > 0.0 ? round(($seconds / $totalSeconds) * 100.0, 1) : 0.0,
            ];
        }

        return [
            'range' => $zoneRange,
            'total_seconds' => round($totalSeconds, 1),
            'zones' => $zones,
            'polarization' => [
                'easy_pct' => $totalSeconds > 0.0
                    ? round((($secondsByZone[1] + $secondsByZone[2]) / $totalSeconds) * 100.0, 1)
                    : 0.0,
                'moderate_pct' => $totalSeconds > 0.0
                    ? round(($secondsByZone[3] / $totalSeconds) * 100.0, 1)
                    : 0.0,
                'hard_pct' => $totalSeconds > 0.0
                    ? round((($secondsByZone[4] + $secondsByZone[5]) / $totalSeconds) * 100.0, 1)
                    : 0.0,
            ],
        ];
    }

    /**
     * Aggregate 7-zone cycling power durations across a scoped Activity query.
     *
     * @param  Builder<Activity>  $query
     * @return list<ZoneAggregate>
     */
    public static function aggregatePowerZones(Builder $query): array
    {
        $row = (clone $query)
            ->toBase()
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(power_zone_1_seconds, 0))), 0) as z1')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(power_zone_2_seconds, 0))), 0) as z2')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(power_zone_3_seconds, 0))), 0) as z3')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(power_zone_4_seconds, 0))), 0) as z4')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(power_zone_5_seconds, 0))), 0) as z5')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(power_zone_6_seconds, 0))), 0) as z6')
            ->selectRaw('COALESCE(SUM(MAX(0, COALESCE(power_zone_7_seconds, 0))), 0) as z7')
            ->first();

        $secondsByZone = [
            1 => self::rowFloat($row, 'z1'),
            2 => self::rowFloat($row, 'z2'),
            3 => self::rowFloat($row, 'z3'),
            4 => self::rowFloat($row, 'z4'),
            5 => self::rowFloat($row, 'z5'),
            6 => self::rowFloat($row, 'z6'),
            7 => self::rowFloat($row, 'z7'),
        ];

        $total = array_sum($secondsByZone);

        if ($total <= 0.0) {
            return [];
        }

        $result = [];

        foreach ($secondsByZone as $zone => $seconds) {
            $result[] = [
                'zone' => $zone,
                'label' => self::POWER_ZONE_LABELS[$zone],
                'seconds' => round($seconds, 1),
                'pct' => round(($seconds / $total) * 100.0, 1),
            ];
        }

        return $result;
    }

    private static function rowFloat(?object $row, string $property): float
    {
        if ($row === null || ! property_exists($row, $property)) {
            return 0.0;
        }

        $value = $row->{$property};

        return is_numeric($value) ? (float) $value : 0.0;
    }
}
