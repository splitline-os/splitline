<?php

use App\Support\EfficiencyFactor;

it('maps decoupling metrics onto canonical EF output bases', function () {
    expect(EfficiencyFactor::basis('power'))->toBe('power')
        ->and(EfficiencyFactor::basis('speed'))->toBe('speed')
        ->and(EfficiencyFactor::basis('gap'))->toBe('speed')
        ->and(EfficiencyFactor::basis(null))->toBeNull()
        ->and(EfficiencyFactor::basis('unknown'))->toBeNull();
});

it('selects dominant EF basis from counts and iterables with ties favouring power', function () {
    expect(EfficiencyFactor::dominantFromCounts(0, 0))->toBeNull()
        ->and(EfficiencyFactor::dominantFromCounts(3, 2))->toBe('power')
        ->and(EfficiencyFactor::dominantFromCounts(2, 3))->toBe('speed')
        ->and(EfficiencyFactor::dominantFromCounts(2, 2))->toBe('power')
        ->and(EfficiencyFactor::dominantBasis([null, 'unknown', 'speed', 'speed', 'power']))->toBe('speed')
        ->and(EfficiencyFactor::dominantBasis([null, 'unknown']))->toBeNull();
});

it('filters rows directly to an explicit EF basis including null dominant basis and custom keys', function () {
    $rows = [
        ['id' => 1, 'ef' => 1.50, 'basis' => 'power'],
        ['id' => 2, 'ef' => 1.45, 'basis' => 'speed'],
        ['id' => 3, 'ef' => 1.30, 'basis' => null],
        ['id' => 4, 'ef' => null, 'basis' => 'speed'],
    ];

    [$speedFiltered, $speedExcluded] = EfficiencyFactor::filterRowsToBasis($rows, EfficiencyFactor::BASIS_SPEED, 'ef', 'basis');

    expect($speedExcluded)->toBe(2)
        ->and($speedFiltered[0]['ef'])->toBeNull()
        ->and($speedFiltered[1]['ef'])->toBe(1.45)
        ->and($speedFiltered[2]['ef'])->toBeNull()
        ->and($speedFiltered[3]['ef'])->toBeNull();

    [$nullBasisFiltered, $nullBasisExcluded] = EfficiencyFactor::filterRowsToBasis($rows, null, 'ef', 'basis');

    expect($nullBasisExcluded)->toBe(3)
        ->and($nullBasisFiltered[0]['ef'])->toBeNull()
        ->and($nullBasisFiltered[1]['ef'])->toBeNull()
        ->and($nullBasisFiltered[2]['ef'])->toBeNull()
        ->and($nullBasisFiltered[3]['ef'])->toBeNull();
});

it('restricts rows to the dominant EF basis across power-winning, speed-winning, and tie-breaking cases', function () {
    $powerWins = [
        ['id' => 1, 'efficiency_factor' => 1.50, 'ef_basis' => 'power'],
        ['id' => 2, 'efficiency_factor' => 1.62, 'ef_basis' => 'power'],
        ['id' => 3, 'efficiency_factor' => 1.45, 'ef_basis' => 'speed'],
        ['id' => 4, 'efficiency_factor' => null, 'ef_basis' => 'speed'],
    ];

    [$filtered, $dominant, $excluded] = EfficiencyFactor::restrictRowsToDominantBasis($powerWins);

    expect($dominant)->toBe('power')
        ->and($excluded)->toBe(1)
        ->and($filtered[0]['efficiency_factor'])->toBe(1.50)
        ->and($filtered[1]['efficiency_factor'])->toBe(1.62)
        ->and($filtered[2]['efficiency_factor'])->toBeNull()
        ->and($filtered[3]['efficiency_factor'])->toBeNull();

    $speedWins = [
        ['id' => 1, 'efficiency_factor' => 1.50, 'ef_basis' => 'power'],
        ['id' => 2, 'efficiency_factor' => 1.40, 'ef_basis' => 'speed'],
        ['id' => 3, 'efficiency_factor' => 1.45, 'ef_basis' => 'speed'],
    ];

    [$speedFiltered, $speedDominant, $speedExcluded] = EfficiencyFactor::restrictRowsToDominantBasis($speedWins);

    expect($speedDominant)->toBe('speed')
        ->and($speedExcluded)->toBe(1)
        ->and($speedFiltered[0]['efficiency_factor'])->toBeNull()
        ->and($speedFiltered[1]['efficiency_factor'])->toBe(1.40)
        ->and($speedFiltered[2]['efficiency_factor'])->toBe(1.45);

    $tied = [
        ['id' => 1, 'efficiency_factor' => 1.50, 'ef_basis' => 'power'],
        ['id' => 2, 'efficiency_factor' => 1.45, 'ef_basis' => 'speed'],
    ];

    [$tiedFiltered, $tiedDominant, $tiedExcluded] = EfficiencyFactor::restrictRowsToDominantBasis($tied);

    expect($tiedDominant)->toBe('power')
        ->and($tiedExcluded)->toBe(1)
        ->and($tiedFiltered[0]['efficiency_factor'])->toBe(1.50)
        ->and($tiedFiltered[1]['efficiency_factor'])->toBeNull();
});

it('nulls out and counts unknown or null basis EF rows when no valid dominant basis exists', function () {
    $rows = [
        ['id' => 1, 'efficiency_factor' => 1.55, 'ef_basis' => null],
        ['id' => 2, 'efficiency_factor' => 1.60, 'ef_basis' => 'unknown'],
        ['id' => 3, 'efficiency_factor' => null, 'ef_basis' => null],
    ];

    [$filtered, $dominant, $excluded] = EfficiencyFactor::restrictRowsToDominantBasis($rows);

    expect($dominant)->toBeNull()
        ->and($excluded)->toBe(2)
        ->and($filtered[0]['efficiency_factor'])->toBeNull()
        ->and($filtered[1]['efficiency_factor'])->toBeNull()
        ->and($filtered[2]['efficiency_factor'])->toBeNull();
});
