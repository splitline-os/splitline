<?php

namespace App\Support;

/**
 * Canonical Efficiency Factor (EF) output-basis helpers.
 *
 * Power-based EF is measured in W/bpm while speed- and GAP-based EF are both measured in
 * (m/min)/bpm. Mixing the two unit families produces invalid averages, so aggregations
 * select a single dominant basis ('power' or 'speed') with ties favouring 'power'.
 */
final class EfficiencyFactor
{
    public const string BASIS_POWER = 'power';

    public const string BASIS_SPEED = 'speed';

    /**
     * Map a derived-metric decoupling_metric value onto its EF unit family ('power' or 'speed').
     *
     * @return 'power'|'speed'|null
     */
    public static function basis(mixed $decouplingMetric): ?string
    {
        return match ($decouplingMetric) {
            'power' => self::BASIS_POWER,
            'speed', 'gap' => self::BASIS_SPEED,
            default => null,
        };
    }

    /**
     * Select the dominant EF basis from power and speed sample counts (ties favour 'power').
     *
     * @return 'power'|'speed'|null
     */
    public static function dominantFromCounts(int $powerCount, int $speedCount): ?string
    {
        if ($powerCount <= 0 && $speedCount <= 0) {
            return null;
        }

        return $powerCount >= $speedCount ? self::BASIS_POWER : self::BASIS_SPEED;
    }

    /**
     * Select the dominant EF basis from an iterable of basis strings (null/unknown values ignored).
     *
     * @param  iterable<int|string, ?string>  $bases
     * @return 'power'|'speed'|null
     */
    public static function dominantBasis(iterable $bases): ?string
    {
        $powerCount = 0;
        $speedCount = 0;

        foreach ($bases as $basis) {
            if ($basis === self::BASIS_POWER) {
                $powerCount++;
            } elseif ($basis === self::BASIS_SPEED) {
                $speedCount++;
            }
        }

        return self::dominantFromCounts($powerCount, $speedCount);
    }

    /**
     * Determine whether an Efficiency Factor value must be nulled out because its basis does not
     * match the selected dominant basis (or no valid dominant basis exists).
     */
    public static function shouldExcludeEf(mixed $efficiencyFactor, mixed $basis, ?string $dominantBasis): bool
    {
        return $efficiencyFactor !== null && ($dominantBasis === null || $basis !== $dominantBasis);
    }

    /**
     * Null out the EF value on rows whose basis does not match the given dominant basis.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public static function filterRowsToBasis(
        array $rows,
        ?string $dominantBasis,
        string $efKey = 'efficiency_factor',
        string $basisKey = 'ef_basis',
    ): array {
        $excluded = 0;

        foreach ($rows as $index => $row) {
            if (self::shouldExcludeEf($row[$efKey] ?? null, $row[$basisKey] ?? null, $dominantBasis)) {
                $rows[$index][$efKey] = null;
                $excluded++;
            }
        }

        return [$rows, $excluded];
    }

    /**
     * Pick the dominant EF basis across a list of rows and null out non-matching EF values.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: 'power'|'speed'|null, 2: int}
     */
    public static function restrictRowsToDominantBasis(
        array $rows,
        string $efKey = 'efficiency_factor',
        string $basisKey = 'ef_basis',
    ): array {
        $bases = [];

        foreach ($rows as $row) {
            if (($row[$efKey] ?? null) !== null && is_string($row[$basisKey] ?? null)) {
                $bases[] = $row[$basisKey];
            }
        }

        $dominant = self::dominantBasis($bases);
        [$filtered, $excluded] = self::filterRowsToBasis($rows, $dominant, $efKey, $basisKey);

        return [$filtered, $dominant, $excluded];
    }
}
