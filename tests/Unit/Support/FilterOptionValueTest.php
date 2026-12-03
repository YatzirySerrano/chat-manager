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

/*
| Products: short codes («S12») are options, and the disbursement day field
| managers append does not split one product into one option per weekday.
*/

test('a product keeps its short code where the generic key would drop it', function () {
    expect(FilterOptionValue::key('S12'))->toBeNull()
        ->and(FilterOptionValue::productKey('S12'))->toBe('S12')
        ->and(FilterOptionValue::productKey('s6'))->toBe('S6')
        ->and(FilterOptionValue::productKey('PG'))->toBe('PG');
});

test('a product with a trailing weekday shares the key and label of the bare product', function () {
    $key = FilterOptionValue::productKey('S12');

    expect(FilterOptionValue::productKey('S12 JUEVES'))->toBe($key)
        ->and(FilterOptionValue::productKey('S12 viernes'))->toBe($key)
        ->and(FilterOptionValue::productKey('*S12* miércoles'))->toBe($key)
        ->and(FilterOptionValue::productKey('S12 jue'))->toBe($key)
        ->and(FilterOptionValue::productLabel('S12 JUEVES'))->toBe('S12')
        ->and(FilterOptionValue::productLabel('S12 viernes'))->toBe('S12');
});

test('product noise is not an option', function (string $value) {
    expect(FilterOptionValue::productKey($value))->toBeNull();
})->with(['0', '30', '12345', 'x', '...', '  ']);

test('a product that is only a weekday is kept, not emptied', function () {
    // The single word is never dropped: nothing else identifies the product.
    expect(FilterOptionValue::withoutTrailingWeekday('jueves'))->toBe('jueves')
        ->and(FilterOptionValue::withoutTrailingWeekday('S12 jueves viernes'))->toBe('S12');
});
