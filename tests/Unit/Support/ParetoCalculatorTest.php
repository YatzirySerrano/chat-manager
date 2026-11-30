<?php

use App\Support\Pareto\ParetoCalculator;

/*
| The single Pareto method (docs/mesa-de-control.md, section 4): ordered
| positives with stable ties, the cut at the first cumulative share of 80 %
| with full precision, group and rest, losses apart, and no base without a
| positive total.
*/

/**
 * @param  list<int|float>  $values
 * @return list<array{key: string, label: string, value: int|float}>
 */
function paretoItems(array $values): array
{
    return array_map(fn (int $index, int|float $value): array => ['key' => (string) ($index + 1), 'label' => 'A'.($index + 1), 'value' => $value], array_keys($values), $values);
}

test('the didactic case: 2 of 10 analysts (20 %) concentrate 80 %', function () {
    $result = ParetoCalculator::calculate(paretoItems([450, 350, 50, 40, 30, 25, 20, 15, 12, 8]));

    expect($result['no_base'])->toBeFalse()
        ->and($result['total'])->toBe(1000)
        ->and($result['cut_position'])->toBe(2)
        ->and($result['group'])->toEqual(['count' => 2, 'categories_pct' => 20.0, 'value' => 800, 'value_pct' => 80.0])
        ->and($result['rest'])->toEqual(['count' => 8, 'categories_pct' => 80.0, 'value' => 200, 'value_pct' => 20.0])
        ->and($result['items'][1])->toMatchArray(['key' => '2', 'share' => 35.0, 'cumulative' => 80.0, 'in_group' => true, 'position' => 2])
        ->and($result['items'][2]['in_group'])->toBeFalse()
        ->and($result['reading'])->toBe('2 de 10 analistas (20%) concentran el 80% de las solicitudes procesadas; las 8 restantes concentran el 20%');
});

test('seven analysts: six accumulate 592 of 666 (88.89 %), 85.71 % of the team', function () {
    $result = ParetoCalculator::calculate(paretoItems([74, 120, 92, 110, 75, 100, 95]));

    expect($result['cut_position'])->toBe(6)
        ->and($result['group']['value'])->toBe(592)
        ->and(round($result['group']['value_pct'], 2))->toBe(88.89)
        ->and(round($result['group']['categories_pct'], 2))->toBe(85.71)
        ->and(array_column($result['items'], 'value'))->toBe([120, 110, 100, 95, 92, 75, 74]);
});

test('ties are ordered by key ascending, so the result is stable', function () {
    $result = ParetoCalculator::calculate([
        ['key' => '10', 'label' => 'Diez', 'value' => 5],
        ['key' => '2', 'label' => 'Dos', 'value' => 5],
        ['key' => '1', 'label' => 'Uno', 'value' => 9],
    ]);

    expect(array_column($result['items'], 'key'))->toBe(['1', '2', '10']);
});

test('a single item concentrates everything', function () {
    $result = ParetoCalculator::calculate(paretoItems([7]));

    expect($result['cut_position'])->toBe(1)
        ->and($result['group'])->toEqual(['count' => 1, 'categories_pct' => 100.0, 'value' => 7, 'value_pct' => 100.0])
        ->and($result['rest']['count'])->toBe(0)
        ->and($result['reading'])->toBe('1 de 1 analistas (100%) concentra el 100% de las solicitudes procesadas');
});

test('all equal: the cut falls where the cumulative share reaches exactly 80 %', function () {
    $result = ParetoCalculator::calculate(paretoItems([10, 10, 10, 10, 10]));

    expect($result['cut_position'])->toBe(4)
        ->and($result['items'][3]['cumulative'])->toEqual(80.0);
});

test('a zero total has no base', function () {
    $result = ParetoCalculator::calculate(paretoItems([0, 0, 0]));

    expect($result['no_base'])->toBeTrue()
        ->and($result['cut_position'])->toBeNull()
        ->and($result['items'])->toBe([])
        ->and($result['reading'])->toBe('Sin base para calcular la concentración')
        ->and($result['reconciliation'])->toBe(['positive' => 0, 'negative' => 0, 'net' => 0, 'zero_count' => 3]);

    expect(ParetoCalculator::calculate([])['no_base'])->toBeTrue();
});

test('negative values form a separate Pareto of losses and the reconciliation adds up', function () {
    $result = ParetoCalculator::calculate(paretoItems([100, -30, 50, 0, -10]));

    expect(array_column($result['items'], 'value'))->toBe([100, 50])
        ->and(array_column($result['losses'], 'value'))->toBe([-30, -10])
        ->and($result['losses'][0])->toMatchArray(['share' => 75.0, 'cumulative' => 75.0, 'in_group' => true])
        ->and($result['losses'][1])->toMatchArray(['cumulative' => 100.0, 'in_group' => true])
        ->and($result['reconciliation'])->toBe(['positive' => 150, 'negative' => -40, 'net' => 110, 'zero_count' => 1]);
});
