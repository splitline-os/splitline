<?php

namespace App\Services\Mcp;

use App\Support\SportRegistry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Shared pure helpers for MCP read services and tools: canonical EF basis mapping,
 * strict date and sport validation, best-effort sport resolution, and metric unit conversions.
 */
final class McpTelemetryHelper
{
    /**
     * Map a derived-metric decoupling_metric onto its Efficiency Factor unit family:
     * power-based EF is W/bpm while speed/GAP-based EF is (m/min)/bpm.
     */
    public static function efBasis(mixed $decouplingMetric): ?string
    {
        return match ($decouplingMetric) {
            'power' => 'power',
            'speed', 'gap' => 'speed',
            default => null,
        };
    }

    public static function parseDate(string $value, string $timezone, string $field): CarbonImmutable
    {
        $trimmed = trim($value);
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, $timezone);

        if (! $parsed instanceof CarbonImmutable || $parsed->format('Y-m-d') !== $trimmed) {
            throw new InvalidArgumentException("{$field} must be a valid YYYY-MM-DD date.");
        }

        return $parsed;
    }

    /**
     * Strictly normalize and validate an optional sport filter against the SportRegistry catalog,
     * the set of keys every downstream domain service (training load, correlations) understands.
     * Throws InvalidArgumentException on unknown values instead of silently falling back to 'all'.
     */
    public static function resolveSportFilter(?string $sport, SportRegistry $sports): string
    {
        if ($sport === null || trim($sport) === '') {
            return 'all';
        }

        $normalized = $sports->normalizeKey($sport);

        if ($normalized === 'all' || $sports->get($normalized) !== null) {
            return $normalized;
        }

        $validKeys = implode(', ', ['all', ...array_keys($sports->catalog())]);

        throw new InvalidArgumentException("Unknown sport '{$sport}'. Valid values: {$validKeys}.");
    }

    /**
     * Resolve a best-effort sport filter into its SportRegistry key and stored best_efforts.sport keys,
     * honoring the user's trail-in-running-PRs and enabled cycling discipline settings.
     *
     * @return array{sport_key: string, best_effort_sports: list<string>}
     */
    public static function resolveBestEffortSelection(string $sport, SportRegistry $sports): array
    {
        $key = $sports->normalizeKey($sport);
        $bestEffortSports = $sports->bestEffortSportsFor($key);

        if ($bestEffortSports === []) {
            $enabledKeys = array_values(array_filter(
                array_keys($sports->catalog()),
                static fn (string $catalogKey): bool => $sports->bestEffortSportsFor($catalogKey) !== [],
            ));

            throw new InvalidArgumentException(
                "Best efforts are not tracked for sport '{$sport}' under the current sport settings. Valid values: ".implode(', ', $enabledKeys).'.'
            );
        }

        return [
            'sport_key' => $key,
            'best_effort_sports' => $bestEffortSports,
        ];
    }

    /**
     * Sport keys that get their own best-effort leaderboard under the current sport settings.
     *
     * @return list<string>
     */
    public static function bestEffortBoardKeys(SportRegistry $sports): array
    {
        $keys = ['running'];

        if (! $sports->resolvedConfig()['best_efforts']['trail_in_running_prs']) {
            $keys[] = 'trail_running';
        }

        if ($sports->bestEffortSportsFor('cycling') !== []) {
            $keys[] = 'cycling';
        }

        return $keys;
    }

    public static function mpsToKmh(?float $mps): ?float
    {
        return ($mps !== null && $mps > 0.0) ? round($mps * 3.6, 2) : null;
    }

    public static function mpsToSecPerKm(?float $mps): ?float
    {
        return ($mps !== null && $mps > 0.0) ? round(1000.0 / $mps, 1) : null;
    }

    /**
     * Normalize stored stride length to meters. Garmin Personal API persists centimeters (e.g. 126.4),
     * whereas FIT file imports and factories persist meters (e.g. 1.264).
     */
    public static function normalizeStrideLengthMeters(?float $raw): ?float
    {
        if ($raw === null || ! is_finite($raw) || $raw <= 0.0) {
            return null;
        }

        return $raw > 10.0 ? round($raw / 100.0, 3) : round($raw, 3);
    }
}
