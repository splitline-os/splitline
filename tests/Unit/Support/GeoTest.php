<?php

use App\Support\Geo;

it('computes spherical haversine distances accurately', function () {
    expect(Geo::haversineMeters(-36.8485, 174.7633, -36.8485, 174.7633))->toBe(0.0);

    // 1 degree of latitude is ~111.195 km on a 6,371,000 m sphere.
    $oneDegreeLat = Geo::haversineMeters(0.0, 0.0, 1.0, 0.0);
    expect($oneDegreeLat)->toBeGreaterThan(111_150.0)
        ->and($oneDegreeLat)->toBeLessThan(111_250.0);

    // Antipodal points should return half the Earth's circumference without NaN.
    $expectedHalfCircumference = M_PI * Geo::EARTH_RADIUS_METERS;
    expect(Geo::haversineMeters(0.0, 0.0, 0.0, 180.0))->toEqualWithDelta($expectedHalfCircumference, 1.0)
        ->and(Geo::haversineMeters(90.0, 0.0, -90.0, 0.0))->toEqualWithDelta($expectedHalfCircumference, 1.0);
});

it('normalizes polylines by dropping malformed or out-of-range coordinates and rounding to 1e-5', function () {
    expect(Geo::normalizePolyline('not-an-array'))->toBe([]);

    $raw = [
        [-36.8485123, '174.7633456'],
        ['invalid', 174.76],
        [95.0, 174.76],
        [-36.85, 185.0],
        [NAN, 174.76],
        [INF, 174.76],
        [45.123456],
        [45.123456, -122.654321],
    ];

    expect(Geo::normalizePolyline($raw))->toBe([
        [-36.84851, 174.76335],
        [45.12346, -122.65432],
    ]);
});

it('computes cumulative distances, bounding boxes, resampled waypoints, and downsampled polylines', function () {
    $points = [
        [0.0, 0.0],
        [0.0, 0.01],
        [0.0, 0.02],
        [0.0, 0.04],
    ];

    $cumulative = Geo::computeCumulativeDistances($points);
    expect($cumulative)->toHaveCount(4)
        ->and($cumulative[0])->toBe(0.0)
        ->and($cumulative[1])->toBeGreaterThan(1_100.0)
        ->and($cumulative[2])->toEqualWithDelta($cumulative[1] * 2.0, 0.01)
        ->and($cumulative[3])->toEqualWithDelta($cumulative[1] * 4.0, 0.01);

    expect(Geo::computeCumulativeDistances([]))->toBe([]);

    $waypoints = Geo::resampleWaypoints($points, $cumulative, 5);
    expect($waypoints)->toBe([
        [0.0, 0.0],
        [0.0, 0.01],
        [0.0, 0.02],
        [0.0, 0.03],
        [0.0, 0.04],
    ]);
    expect(Geo::resampleWaypoints([], [], 5))->toBe([])
        ->and(Geo::resampleWaypoints([[1.123456, 2.654321]], [0.0], 2))->toBe([
            [1.12346, 2.65432],
            [1.12346, 2.65432],
        ]);

    expect(Geo::computeBoundingBox([
        [-36.9, 174.8],
        [-36.7, 174.6],
        [-36.8, 174.9],
    ]))->toBe([-36.9, -36.7, 174.6, 174.9])
        ->and(Geo::computeBoundingBox([]))->toBe([0.0, 0.0, 0.0, 0.0])
        ->and(Geo::computeBoundingBox([[NAN, 1.0], [2.0, INF]]))->toBe([0.0, 0.0, 0.0, 0.0])
        ->and(Geo::computeBoundingBox([
            [NAN, 1.0],
            [-36.9, 174.8],
            [2.0, INF],
            [-36.7, 174.6],
        ]))->toBe([-36.9, -36.7, 174.6, 174.8]);

    $dense = [
        [0.0, 0.0],
        [0.0, 1.0],
        [0.0, 2.0],
        [0.0, 3.0],
        [0.0, 4.0],
        [0.0, 5.0],
    ];

    $downsampled = Geo::downsamplePolyline($dense, 3);
    expect($downsampled)->toHaveCount(3)
        ->and($downsampled[0])->toBe([0.0, 0.0])
        ->and($downsampled[1])->toBe([0.0, 3.0])
        ->and($downsampled[2])->toBe([0.0, 5.0])
        ->and(Geo::downsamplePolyline($dense, 10))->toBe($dense)
        ->and(Geo::downsamplePolyline($dense, 1))->toBe($dense);

    $fivePoints = [
        [0.0, 0.0],
        [0.0, 1.0],
        [0.0, 2.0],
        [0.0, 3.0],
        [0.0, 4.0],
    ];
    expect(Geo::downsamplePolyline($fivePoints, 3))->toBe([
        [0.0, 0.0],
        [0.0, 2.0],
        [0.0, 4.0],
    ]);
});

it('handles duplicate-point zero-length polylines and rejects mismatched cumulative distances in resampleWaypoints', function () {
    $coincident = [
        [-36.848512, 174.763345],
        [-36.848512, 174.763345],
        [-36.848512, 174.763345],
    ];
    $cumulative = Geo::computeCumulativeDistances($coincident);

    expect($cumulative)->toBe([0.0, 0.0, 0.0])
        ->and(Geo::resampleWaypoints($coincident, $cumulative, 4))->toBe([
            [-36.84851, 174.76335],
            [-36.84851, 174.76335],
            [-36.84851, 174.76335],
            [-36.84851, 174.76335],
        ]);

    expect(fn () => Geo::resampleWaypoints([[0.0, 0.0], [0.0, 1.0]], [0.0], 3))
        ->toThrow(InvalidArgumentException::class);
});
