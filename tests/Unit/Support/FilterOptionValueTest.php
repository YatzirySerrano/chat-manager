<?php

use App\Support\RequestFields\FilterOptionValue;

/*
| Values typed freely by field managers as options of the Mesa de Control
| filters: spellings that differ only in case, accents, spaces, WhatsApp
| markers or trailing punctuation are one option; noise is no option.
*/

test('spellings of the same value share one key', function () {
    $key = FilterOptionValue::key('Grupal');

    expect($key)->toBe('GRUPAL')
        ->and(FilterOptionValue::key('  grupal. '))->toBe($key)
        ->and(FilterOptionValue::key('*GRÚPAL*'))->toBe($key)
        ->and(FilterOptionValue::key('Grupal!!'))->toBe($key)
        ->and(FilterOptionValue::key('San   Juan  del Río'))->toBe('SAN JUAN DEL RIO')
        ->and(FilterOptionValue::key('Crédito 2x1'))->toBe('CREDITO 2X1');
});

test('noise is not an option', function (string $value) {
    expect(FilterOptionValue::key($value))->toBeNull();
})->with(['0', 'o0', '30!', 'sl2', '...', '  ', '12345', 'x']);

test('the label keeps the accents, in uppercase and without the noise around it', function () {
    expect(FilterOptionValue::label(' renovación. '))->toBe('RENOVACIÓN')
        ->and(FilterOptionValue::label('*Grupal*'))->toBe('GRUPAL')
        ->and(FilterOptionValue::label('Centro   Norte'))->toBe('CENTRO NORTE');
});
