<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Shared geospatial calculations for GNSS polylines, distances, resampling, and bounding boxes.
 */
final class Geo
{
    public const float EARTH_RADIUS_METERS = 6371000.0;

    /**
     * Compute spherical Haversine distance in meters between two latitude/longitude coordinates.
     */
    public static function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $phi1 = deg2rad($lat1);
        $phi2 = deg2rad($lat2);
        $dPhi = deg2rad($lat2 - $lat1);
        $dLambda = deg2rad($lng2 - $lng1);

        $sinHalfPhi = sin($dPhi / 2.0);
        $sinHalfLambda = sin($dLambda / 2.0);

        $a = ($sinHalfPhi * $sinHalfPhi)
            + (cos($phi1) * cos($phi2) * $sinHalfLambda * $sinHalfLambda);

        $clampedA = min(1.0, max(0.0, $a));

        return 2.0 * self::EARTH_RADIUS_METERS * atan2(sqrt($clampedA), sqrt(1.0 - $clampedA));
    }

    /**
     * Normalize a stored polyline into valid, finite [lat, lng] pairs rounded to 1e-5 degrees.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function normalizePolyline(mixed $rawPolyline): array
    {
        if (! is_array($rawPolyline)) {
            return [];
        }

        $points = [];

        foreach ($rawPolyline as $point) {
            if (! is_array($point) || ! array_key_exists(0, $point) || ! array_key_exists(1, $point)) {
                continue;
            }

            $rawLat = $point[0];
            $rawLng = $point[1];

            if (! is_numeric($rawLat) || ! is_numeric($rawLng)) {
                continue;
            }

            $lat = (float) $rawLat;
            $lng = (float) $rawLng;

            if (! is_finite($lat) || ! is_finite($lng)) {
                continue;
            }

            if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
                continue;
            }

            $points[] = [round($lat, 5), round($lng, 5)];
        }

        return $points;
    }

    /**
     * Compute cumulative Haversine distances along a list of [lat, lng] coordinates.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<float>
     */
    public static function computeCumulativeDistances(array $points): array
    {
        $count = count($points);

        if ($count === 0) {
            return [];
        }

        $cumulative = [0.0];
        $running = 0.0;

        for ($i = 1; $i < $count; $i++) {
            $running += self::haversineMeters(
                $points[$i - 1][0],
                $points[$i - 1][1],
                $points[$i][0],
                $points[$i][1],
            );
            $cumulative[] = $running;
        }

        return $cumulative;
    }

    /**
     * Resample a polyline into N evenly spaced [lat, lng] waypoints by cumulative Haversine distance.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @param  list<float>  $cumulativeDistances
     * @return list<array{0: float, 1: float}>
     *
     * @throws InvalidArgumentException When `$cumulativeDistances` has fewer entries than `$points`.
     */
    public static function resampleWaypoints(array $points, array $cumulativeDistances, int $count): array
    {
        $pointCount = count($points);

        if ($pointCount === 0 || $count <= 0) {
            return [];
        }

        if (count($cumulativeDistances) < $pointCount) {
            throw new InvalidArgumentException(
                'Cumulative distances must contain at least as many entries as points.',
            );
        }

        if ($pointCount === 1) {
            $single = [round($points[0][0], 5), round($points[0][1], 5)];

            return array_fill(0, $count, $single);
        }

        $totalDistance = $cumulativeDistances[$pointCount - 1];
        $waypoints = [];
        $segmentIdx = 0;

        for ($k = 0; $k < $count; $k++) {
            $target = $count > 1 ? ($k / ($count - 1)) * $totalDistance : 0.0;

            while ($segmentIdx < $pointCount - 2 && $cumulativeDistances[$segmentIdx + 1] < $target) {
                $segmentIdx++;
            }

            $d0 = $cumulativeDistances[$segmentIdx];
            $d1 = $cumulativeDistances[$segmentIdx + 1];
            $span = $d1 - $d0;
            $fraction = $span > 0.0 ? min(1.0, max(0.0, ($target - $d0) / $span)) : 0.0;

            $lat = $points[$segmentIdx][0] + ($points[$segmentIdx + 1][0] - $points[$segmentIdx][0]) * $fraction;
            $lng = $points[$segmentIdx][1] + ($points[$segmentIdx + 1][1] - $points[$segmentIdx][1]) * $fraction;

            $waypoints[] = [round($lat, 5), round($lng, 5)];
        }

        return $waypoints;
    }

    /**
     * Compute the [minLat, maxLat, minLng, maxLng] bounding box of a list of [lat, lng] coordinates.
     *
     * Returns `[0.0, 0.0, 0.0, 0.0]` when `$points` is empty or contains no finite coordinates.
     * Callers performing spatial overlap checks should validate that `$points` is non-empty first.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public static function computeBoundingBox(array $points): array
    {
        if ($points === []) {
            return [0.0, 0.0, 0.0, 0.0];
        }

        $minLat = INF;
        $maxLat = -INF;
        $minLng = INF;
        $maxLng = -INF;

        foreach ($points as [$lat, $lng]) {
            if (! is_finite($lat) || ! is_finite($lng)) {
                continue;
            }

            if ($lat < $minLat) {
                $minLat = $lat;
            }

            if ($lat > $maxLat) {
                $maxLat = $lat;
            }

            if ($lng < $minLng) {
                $minLng = $lng;
            }

            if ($lng > $maxLng) {
                $maxLng = $lng;
            }
        }

        if (! is_finite($minLat) || ! is_finite($maxLat) || ! is_finite($minLng) || ! is_finite($maxLng)) {
            return [0.0, 0.0, 0.0, 0.0];
        }

        return [$minLat, $maxLat, $minLng, $maxLng];
    }

    /**
     * Downsample a polyline to at most `$maxPoints` points while preserving exact endpoints.
     *
     * Returns `$points` unchanged when its length is already at most `$maxPoints` or when `$maxPoints < 2`,
     * since preserving both start and end coordinates requires at least two points.
     *
     * @param  list<array{0: float, 1: float}>  $points
     * @return list<array{0: float, 1: float}>
     */
    public static function downsamplePolyline(array $points, int $maxPoints): array
    {
        $count = count($points);

        if ($count <= $maxPoints || $maxPoints < 2) {
            return $points;
        }

        $result = [];
        $step = ($count - 1) / ($maxPoints - 1);

        for ($i = 0; $i < $maxPoints; $i++) {
            $idx = (int) round($i * $step);
            $idx = min($count - 1, max(0, $idx));
            $result[] = $points[$idx];
        }

        return $result;
    }
}
