<?php

use App\Enums\ConversationOutcome;
use App\Services\SynologySheets\RequestSheetSync;
use App\Support\Sheets\RequestWeek;
use App\Support\Sheets\SheetMonth;
use App\Support\Sheets\SheetRow;

/*
| «ATENCION A SOLICITUDES» (Synology sheet): the team's week number, the
| monthly tab and the values of one request.
*/

test('week 1 runs from January 1st to the first Sunday, then Monday to Sunday', function (string $date, int $week) {
    expect(RequestWeek::of(new DateTimeImmutable($date)))->toBe($week);
})->with([
    '2026 first day' => ['2026-01-01', 1],
    '2026 first Sunday' => ['2026-01-04', 1],
    '2026 week 2 Monday' => ['2026-01-05', 2],
    '2026 week 2 Sunday' => ['2026-01-11', 2],
    '2026 week 5 crosses February' => ['2026-02-01', 5],
    '2026 week 45' => ['2026-11-02', 45],
    '2026 week 45 Sunday' => ['2026-11-08', 45],
    '2026 week 49' => ['2026-12-06', 49],
    '2026 week 53' => ['2026-12-28', 53],
    '2026 last day' => ['2026-12-31', 53],
    '2027 starts on a Friday' => ['2027-01-01', 1],
    '2027 first Sunday' => ['2027-01-03', 1],
    '2027 week 2' => ['2027-01-04', 2],
    '2027 last day' => ['2027-12-31', 53],
    '2028 leap year, Saturday start' => ['2028-01-02', 1],
    '2028 week 2' => ['2028-01-03', 2],
    '2028 leap day' => ['2028-02-29', 10],
    '2023 starts on a Sunday' => ['2023-01-01', 1],
    '2023 week 2 is the next day' => ['2023-01-02', 2],
    '2024 starts on a Monday' => ['2024-01-07', 1],
    '2024 week 2' => ['2024-01-08', 2],
]);

test('the 2026 table of the team matches week by week', function () {
    $start = new DateTimeImmutable('2026-01-05');

    for ($week = 2; $week <= 52; $week++) {
        $monday = $start->modify('+'.(($week - 2) * 7).' days');

        expect(RequestWeek::of($monday))->toBe($week)
            ->and(RequestWeek::of($monday->modify('+6 days')))->toBe($week);
    }
});

test('the monthly tab is named and found however it was typed', function () {
    expect(SheetMonth::title(new DateTimeImmutable('2026-12-09')))->toBe('DICIEMBRE 2026')
        ->and(SheetMonth::title(new DateTimeImmutable('2027-01-01')))->toBe('ENERO 2027')
        ->and(SheetMonth::find(['MAYO', 'OCTUBRE 2026.', ' Diciembre  2026 '], 'DICIEMBRE 2026'))->toBe(' Diciembre  2026 ')
        ->and(SheetMonth::find(['OCTUBRE 2026.'], 'OCTUBRE 2026'))->toBe('OCTUBRE 2026.')
        ->and(SheetMonth::find(['MAYO', 'NOVIEMBRE 2026'], 'ENERO 2027'))->toBeNull();
});

test('a request becomes the values of the columns the app writes, by header', function () {
    $data = [
        'key' => 'CM-15-1',
        'date' => new DateTimeImmutable('2026-11-02 18:30', new DateTimeZone('America/Mexico_City')),
        'sucursal' => 'Córdoba',
        'cliente' => 'EDGAR HUMBERTO LOPEZ ESPINDOLA',
        'tipo' => 'Refinanciamiento',
        'producto' => 'S12',
        'monto' => 6000.0,
        'desembolso' => 4310.4,
        'pago' => null,
        'outcome' => ConversationOutcome::Approved,
        'gestor' => 'LORENZO VAZQUEZ',
        'analista' => 'MARIBEL SOLANO',
        'telefono' => '2714088587',
        'video' => 'RETRO',
        'observaciones' => 'Falta INE',
    ];

    expect(SheetRow::values($data))->toBe([
        'FECHA' => 46328, 'SEM' => 45, 'SUCURSAL' => 'Córdoba', 'NOMBREDELCLIENTE' => 'EDGAR HUMBERTO LOPEZ ESPINDOLA',
        'TIPODESOLICITUD' => 'Refinanciamiento', 'PRODUCTOAUTORIZADO' => 'S12', 'MONTOAUTORIZADO' => 6000.0, 'DESEMBOLSO' => 4310.4,
        'CANTIDADAPAGAR' => '', 'STATUSDELCREDITO' => 'AUTORIZADO',
        'NOR' => 'Refinanciamiento', 'TC' => 'S12', 'MONTO' => 6000.0, 'DIARIOSEMANAL' => '', 'STATUS' => 'AUTORIZADO',
        'NOMBREDELGESTOR' => 'LORENZO VAZQUEZ', 'ANALISTA' => 'MARIBEL SOLANO',
        'TELEFONO' => '2714088587', 'IDCHATMANAGER' => 'CM-15-1',
    ])->and(SheetRow::notes($data))->toBe(['STATUSDEVIDEODESEMBOLSO' => 'RETRO', 'VDESEM' => 'RETRO', 'OBSERVACIONES' => 'Falta INE'])
        ->and(SheetRow::initialValues())->toBe(['FILACERO' => 'FILA CERO']);
});

test('V.DESEM and OBSERVACIONES are written only when they change in ChatManager', function () {
    $notes = ['VDESEM' => 'SI', 'OBSERVACIONES' => ''];

    expect(RequestSheetSync::changedNotes($notes, $notes))->toBe([])
        ->and(RequestSheetSync::changedNotes(['VDESEM' => 'RETRO', 'OBSERVACIONES' => ''], $notes))->toBe(['VDESEM' => 'RETRO'])
        ->and(RequestSheetSync::changedNotes(['VDESEM' => 'SI', 'OBSERVACIONES' => ''], ['VDESEM' => 'SI', 'OBSERVACIONES' => 'algo']))->toBe(['OBSERVACIONES' => ''])
        // A row written before notes were kept: only what has a value, never emptying the team's.
        ->and(RequestSheetSync::changedNotes($notes, null))->toBe(['VDESEM' => 'SI']);
});

test('headers are compared without case, accents, spaces nor punctuation', function () {
    expect(SheetRow::headerKey('DIARIO / SEMANAL'))->toBe('DIARIOSEMANAL')
        ->and(SheetRow::headerKey('Sem.'))->toBe('SEM')
        ->and(SheetRow::headerKey('N.O.R.'))->toBe('NOR')
        ->and(SheetRow::headerKey(' Teléfono '))->toBe('TELEFONO')
        ->and(SheetRow::headerKey('V. DESEM'))->toBe('VDESEM')
        ->and(SheetRow::headerKey('STATUS DE VIDEO DESEMBOLSO'))->toBe('STATUSDEVIDEODESEMBOLSO')
        ->and(SheetRow::headerKey('Cantidad a pagar'))->toBe('CANTIDADAPAGAR');
});

test('consecutive columns are written together', function () {
    expect(SheetRow::runs([3 => 'd', 0 => 'a', 1 => 'b', 9 => 'j']))->toBe([0 => ['a', 'b'], 3 => ['d'], 9 => ['j']]);
});

test('status and columns read as the team writes them', function () {
    expect(SheetRow::status(ConversationOutcome::Rejected))->toBe('RECHAZADO')
        ->and(SheetRow::status(ConversationOutcome::Cancelled))->toBe('CANCELADO')
        ->and(SheetRow::status(null))->toBe('')
        ->and(SheetRow::columnIndex('A'))->toBe(0)
        ->and(SheetRow::columnIndex('X'))->toBe(23)
        ->and(SheetRow::columnIndex('AA'))->toBe(26)
        ->and(SheetRow::columnLetter(0))->toBe('A')
        ->and(SheetRow::columnLetter(23))->toBe('X')
        ->and(SheetRow::columnLetter(26))->toBe('AA')
        ->and(SheetRow::columnLetter(51))->toBe('AZ');
});

test('a row typed by hand is recognized by client and date', function () {
    expect(RequestSheetSync::person('  Ana  Leticia Pérez '))->toBe('ANA LETICIA PEREZ')
        ->and(RequestSheetSync::person('MARIA DE LOS ANGELES BONILLA LOERA'))->toBe('MARIA DE LOS ANGELES BONILLA LOERA')
        ->and(RequestSheetSync::daySerial('30/11/2026'))->toBe(SheetRow::serial(new DateTimeImmutable('2026-11-30')))
        ->and(RequestSheetSync::daySerial('30/11-2026'))->toBe(SheetRow::serial(new DateTimeImmutable('2026-11-30')))
        ->and(RequestSheetSync::daySerial(46356))->toBe(46356)
        ->and(RequestSheetSync::daySerial('46356'))->toBe(46356)
        ->and(RequestSheetSync::daySerial(''))->toBeNull()
        ->and(RequestSheetSync::daySerial('31/02/2026'))->toBeNull();
});
