<?php

namespace App\Services\Recap;

use App\Models\ActivityWeather;

/**
 * @phpstan-type RecapWeatherExtreme array{
 *     activity_id: int,
 *     activity_name: string,
 *     date: string,
 *     sport_category: string,
 *     accent_hex: string,
 *     condition: string,
 *     temperature_c: ?float,
 *     wind_speed_kmh: ?float,
 *     precipitation_mm: ?float
 * }
 * @phpstan-type RecapWeatherPayload array{
 *     sample_count: int,
 *     precipitation_sample_count: int,
 *     rainy_sessions_count: int,
 *     coldest_activity: ?RecapWeatherExtreme,
 *     hottest_activity: ?RecapWeatherExtreme,
 *     windiest_activity: ?RecapWeatherExtreme,
 *     wettest_activity: ?RecapWeatherExtreme
 * }
 */
class RecapWeatherBuilder
{
    public function __construct(
        private readonly RecapSportMetaResolver $sportMeta,
    ) {}

    /**
     * @return RecapWeatherPayload
     */
    public function build(string $yearStart, string $yearEnd): array
    {
        $rows = ActivityWeather::query()
            ->toBase()
            ->join('activities', 'activities.id', '=', 'activity_weathers.activity_id')
            ->select([
                'activity_weathers.activity_id',
                'activity_weathers.condition',
                'activity_weathers.temperature_c',
                'activity_weathers.wind_speed_kmh',
                'activity_weathers.precipitation_mm',
                'activities.name as activity_name',
                'activities.sport_category',
                'activities.started_at_local',
            ])
            ->whereNull('activities.excluded_at')
            ->where('activities.started_at_local', '>=', $yearStart)
            ->where('activities.started_at_local', '<', $yearEnd)
            ->orderBy('activities.started_at_local')
            ->get();

        $sampleCount = $rows->count();

        if ($sampleCount === 0) {
            return [
                'sample_count' => 0,
                'precipitation_sample_count' => 0,
                'rainy_sessions_count' => 0,
                'coldest_activity' => null,
                'hottest_activity' => null,
                'windiest_activity' => null,
                'wettest_activity' => null,
            ];
        }

        $precipSampleCount = 0;
        $rainySessions = 0;
        $coldest = null;
        $hottest = null;
        $windiest = null;
        $wettest = null;

        foreach ($rows as $row) {
            $activityId = is_numeric($row->activity_id ?? null) ? (int) $row->activity_id : 0;
            $activityName = is_string($row->activity_name ?? null) ? $row->activity_name : '';
            $sportCategory = is_string($row->sport_category ?? null) ? $row->sport_category : 'other';
            $startedAtLocal = is_string($row->started_at_local ?? null) ? $row->started_at_local : '';
            $condition = is_string($row->condition ?? null) ? $row->condition : '';

            $temp = is_numeric($row->temperature_c ?? null) ? (float) $row->temperature_c : null;
            $wind = is_numeric($row->wind_speed_kmh ?? null) ? (float) $row->wind_speed_kmh : null;
            $precip = is_numeric($row->precipitation_mm ?? null) ? (float) $row->precipitation_mm : null;

            if ($precip !== null) {
                $precipSampleCount++;

                if ($precip > 0.0) {
                    $rainySessions++;
                }
            }

            if ($temp !== null && ($coldest === null || $temp < $coldest['temperature_c'])) {
                $coldest = $this->formatExtreme($activityId, $activityName, $startedAtLocal, $sportCategory, $condition, $temp, $wind, $precip);
            }

            if ($temp !== null && ($hottest === null || $temp > $hottest['temperature_c'])) {
                $hottest = $this->formatExtreme($activityId, $activityName, $startedAtLocal, $sportCategory, $condition, $temp, $wind, $precip);
            }

            if ($wind !== null && $wind > 0.0 && ($windiest === null || $wind > $windiest['wind_speed_kmh'])) {
                $windiest = $this->formatExtreme($activityId, $activityName, $startedAtLocal, $sportCategory, $condition, $temp, $wind, $precip);
            }

            if ($precip !== null && $precip > 0.0 && ($wettest === null || $precip > $wettest['precipitation_mm'])) {
                $wettest = $this->formatExtreme($activityId, $activityName, $startedAtLocal, $sportCategory, $condition, $temp, $wind, $precip);
            }
        }

        return [
            'sample_count' => $sampleCount,
            'precipitation_sample_count' => $precipSampleCount,
            'rainy_sessions_count' => $rainySessions,
            'coldest_activity' => $coldest,
            'hottest_activity' => $hottest,
            'windiest_activity' => $windiest,
            'wettest_activity' => $wettest,
        ];
    }

    /**
     * @return RecapWeatherExtreme
     */
    private function formatExtreme(
        int $activityId,
        string $activityName,
        string $startedAtLocal,
        string $sportCategory,
        string $condition,
        ?float $temp,
        ?float $wind,
        ?float $precip,
    ): array {
        $category = $this->sportMeta->normalizeCategory($sportCategory);
        $meta = $this->sportMeta->resolveMeta($category);

        return [
            'activity_id' => $activityId,
            'activity_name' => $activityName !== '' ? $activityName : 'Activity',
            'date' => substr($startedAtLocal, 0, 10),
            'sport_category' => $category,
            'accent_hex' => $meta['accent_hex'],
            'condition' => $condition !== '' ? $condition : 'Unknown',
            'temperature_c' => $temp !== null ? round($temp, 1) : null,
            'wind_speed_kmh' => $wind !== null ? round($wind, 1) : null,
            'precipitation_mm' => $precip !== null ? round($precip, 1) : null,
        ];
    }
}
