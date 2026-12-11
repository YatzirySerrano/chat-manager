<?php

use App\Support\Sheets\SheetLayout;

function layoutRow(?int $day, string $branch, string $client, string $analyst, string $key = ''): array
{
    return ['day' => $day, 'branch' => $branch, 'client' => $client, 'analyst' => $analyst, 'key' => $key];
}

function sampleLayout(): SheetLayout
{
    return new SheetLayout([
        2 => layoutRow(100, 'Tula', 'ANA', 'MARIBEL SOLANO MARTINEZ'),
        3 => layoutRow(100, 'Tula', '', 'MARIBEL SOLANO MARTINEZ'),
        4 => layoutRow(100, 'Tula', 'LUIS', 'WENDY J FLORES TELLEZ'),
        5 => layoutRow(100, 'Tula', '', 'WENDY J FLORES TELLEZ'),
        6 => layoutRow(100, 'Orizaba', '', 'WENDY J FLORES TELLEZ'),
        7 => layoutRow(100, 'Orizaba', 'PEPE', 'ALEJANDRA ROSAS '),
        8 => layoutRow(101, 'Tula', '', 'WENDY J FLORES TELLEZ'),
        9 => layoutRow(null, '', '', ''),
        10 => layoutRow(100, 'TULA', 'MARIANNE', 'Wendy💕', 'CM-1892-1'),
    ], ['LETICIA C' => 'LETICIA CABALLERO GONZALEZ']);
}

it('writes the analyst as the tab spells her', function (string $app, string $sheet) {
    expect(sampleLayout()->analyst($app))->toBe($sheet);
})->with([
    ['Wendy💕', 'WENDY J FLORES TELLEZ'],
    ['Maribel Solano', 'MARIBEL SOLANO MARTINEZ'],
    ['Alejandra', 'ALEJANDRA ROSAS '],
    ['Otra Persona', 'Otra Persona'],
]);

it('writes the branch as the tab spells it', function () {
    expect(sampleLayout()->branch('TULA'))->toBe('Tula')
        ->and(sampleLayout()->branch('ORIZABA'))->toBe('Orizaba');
});

it('fills the prepared row of that day, branch and analyst', function () {
    $layout = sampleLayout();

    expect($layout->placeholder(100, 'WENDY J FLORES TELLEZ', 'Orizaba'))->toBe(6)
        ->and($layout->placeholder(100, 'WENDY J FLORES TELLEZ', 'Tula'))->toBe(5)
        ->and($layout->placeholder(100, 'WENDY J FLORES TELLEZ', 'Tula', [5]))->toBeNull()
        ->and($layout->placeholder(100, 'MARIBEL SOLANO MARTINEZ', 'Orizaba'))->toBeNull();
});

it('adds a row right after the analyst\'s block, never at the end', function () {
    $layout = sampleLayout();

    expect($layout->anchor(100, 'WENDY J FLORES TELLEZ', 'Tula'))->toBe(5)
        ->and($layout->anchor(100, 'MARIBEL SOLANO MARTINEZ', 'Orizaba'))->toBe(7)
        ->and($layout->anchor(300, 'WENDY J FLORES TELLEZ', 'Tula'))->toBeNull();
});

it('sees a row written at the end of the tab as out of its day\'s block', function () {
    $layout = sampleLayout();

    expect($layout->misplaced(10))->toBeTrue()
        ->and($layout->misplaced(4))->toBeFalse()
        ->and($layout->misplaced(8))->toBeFalse();
});

it('finds the copies left at the end of the tab whose client is already in its block', function () {
    $layout = new SheetLayout([
        2 => layoutRow(100, 'Tula', 'MARIANNE ALEXA ALPIZAR MARTINEZ', 'WENDY J FLORES TELLEZ'),
        3 => layoutRow(100, 'Tula', '', 'WENDY J FLORES TELLEZ'),
        4 => layoutRow(101, 'Tula', '', 'MARIBEL SOLANO MARTINEZ'),
        5 => layoutRow(100, 'TULA', 'MARIANNE ALEXA ALPIZAR MARTINEZ', 'Wendy💕'),
        6 => layoutRow(100, 'TULA', 'OTRA CLIENTA NUEVA', 'Wendy💕'),
    ]);

    expect($layout->strays())->toBe([5]);
});
