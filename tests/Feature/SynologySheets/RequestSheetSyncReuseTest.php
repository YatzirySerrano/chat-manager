<?php

use App\Models\Conversation;
use App\Models\SynologySheetRow;
use App\Services\SynologySheets\RequestSheetRows;
use App\Services\SynologySheets\RequestSheetSync;
use App\Services\SynologySheets\SheetsUnavailable;
use App\Services\SynologySheets\SpreadsheetClient;
use App\Support\Sheets\SheetRow;
use Carbon\CarbonImmutable;

/**
 * An in-memory monthly tab: row number => column index => value.
 */
class FakeSheetClient extends SpreadsheetClient
{
    /** @var array<string, array<int, array<int, mixed>>> */
    public array $grid = [];

    /** @var array<string, int> */
    public array $rowCount = [];

    public function spreadsheetId(): string
    {
        return 'doc';
    }

    public function spreadsheet(): array
    {
        $sheets = [];

        foreach (array_keys($this->grid) as $i => $title) {
            $sheets[] = ['properties' => ['title' => $title, 'sheetId' => (string) $title], 'rowCount' => $this->rowCount[$title]];
        }

        return ['sheets' => $sheets];
    }

    public function values(string $range): array
    {
        [$title, $from, $to] = $this->parse($range);
        $rows = [];

        for ($r = $from[1]; $r <= $to[1]; $r++) {
            $cells = [];

            for ($c = $from[0]; $c <= $to[0]; $c++) {
                $cells[] = $this->grid[$title][$r][$c] ?? null;
            }

            $rows[] = $cells;
        }

        return $rows;
    }

    public function write(string $range, array $values): void
    {
        [$title, $from] = $this->parse($range);

        foreach ($values as $dr => $cells) {
            foreach ($cells as $dc => $value) {
                $this->grid[$title][$from[1] + $dr][$from[0] + $dc] = $value;
            }
        }
    }

    public function styles(string $range): array
    {
        return [];
    }

    public function writeStyles(string $sheet, int $startRow, int $startCol, array $rows): void {}

    public function addSheet(string $title): string
    {
        throw new RuntimeException('not expected');
    }

    public function insertRows(string $sheetId, int $startIndex, int $endIndex): void
    {
        $shifted = [];

        foreach ($this->grid[$sheetId] as $row => $cells) {
            $shifted[$row > $startIndex ? $row + ($endIndex - $startIndex) : $row] = $cells;
        }

        $this->grid[$sheetId] = $shifted;
        $this->rowCount[$sheetId] += $endIndex - $startIndex;
    }

    public function deleteDimension(string $sheetId, string $dimension, int $startIndex, int $endIndex): void
    {
        throw new RuntimeException('a row was deleted');
    }

    /** Client in NOMBRE DEL CLIENTE of a row. */
    public function client(string $title, int $row): string
    {
        return (string) ($this->grid[$title][$row][3] ?? '');
    }

    /** @return array{0: string, 1: array{0: int, 1: int}, 2: array{0: int, 1: int}} */
    private function parse(string $range): array
    {
        [$title, $cells] = explode('!', $range, 2);
        $parts = explode(':', $cells);
        $point = function (string $cell): array {
            preg_match('/^([A-Z]+)(\d+)$/', $cell, $m);

            return [SheetRow::columnIndex($m[1]), (int) $m[2]];
        };

        return [$title, $point($parts[0]), $point($parts[1] ?? $parts[0])];
    }
}

/**
 * What the database says the sheet should hold, set by each test.
 */
class FakeRequestRows extends RequestSheetRows
{
    /** @var list<array<string, mixed>> */
    public array $desired = [];

    public function __construct() {}

    public function for(?Conversation $conversation): ?array
    {
        return $this->desired;
    }
}

beforeEach(function () {
    config(['synology_sheets.template_sheet' => '', 'synology_sheets.analysts' => []]);

    $this->title = 'DICIEMBRE 2026';
    $this->day = CarbonImmutable::parse('2026-12-17 12:00', 'America/Mexico_City');
    $serial = SheetRow::serial($this->day);

    $this->sheet = new FakeSheetClient;
    $this->sheet->grid[$this->title][1] = SheetRow::HEADERS;

    // Rows prepared by the team: 2-3 for ANA, 4-5 for BETY, same day and branch.
    foreach ([2 => 'ANA LOPEZ', 3 => 'ANA LOPEZ', 4 => 'BETY RUIZ', 5 => 'BETY RUIZ'] as $row => $analyst) {
        $this->sheet->grid[$this->title][$row] = [$serial, 51, 'Tula', '', '', '', '', '', '', '', '', '', '', $analyst, '', 'FILA CERO'];
    }

    $this->sheet->rowCount[$this->title] = 20;
    $this->rows = new FakeRequestRows;
    $this->conversation = Conversation::factory()->create();

    $this->request = fn (string $client, string $analyst, string $phone = '5511112222'): array => [
        'key' => 'CM-'.$this->conversation->id.'-1', 'date' => $this->day, 'sucursal' => 'Tula', 'cliente' => $client,
        'tipo' => 'NUEVO', 'producto' => 'SEMANAL', 'monto' => 5000.0, 'desembolso' => 4500.0, 'pago' => 700.0,
        'outcome' => null, 'gestor' => 'GESTOR', 'analista' => $analyst, 'telefono' => $phone, 'video' => '', 'observaciones' => '',
    ];

    $this->sync = fn (): ?array => (new RequestSheetSync($this->sheet, $this->rows))->sync($this->conversation->id);
});

test('a conversation completed again for another client keeps the first client\'s row and writes the new one apart', function () {
    $this->rows->desired = [($this->request)('RENE TZOMPOLE XOCUA', 'ANA LOPEZ')];
    ($this->sync)();

    expect($this->sheet->client($this->title, 2))->toBe('RENE TZOMPOLE XOCUA');

    // Reopened and completed again by another analyst, for another client.
    $this->rows->desired = [($this->request)('MARIA CONCEPCION DE JESUS PELLICO', 'BETY RUIZ')];
    ($this->sync)();

    expect($this->sheet->client($this->title, 2))->toBe('RENE TZOMPOLE XOCUA')
        ->and($this->sheet->grid[$this->title][2][13])->toBe('ANA LOPEZ')
        ->and($this->sheet->client($this->title, 4))->toBe('MARIA CONCEPCION DE JESUS PELLICO')
        ->and(SynologySheetRow::query()->where('row_key', 'CM-'.$this->conversation->id.'-1')->value('row_number'))->toBe(4);

    // Later syncs (or the request disappearing) never touch RENE's row.
    $this->rows->desired = [];
    ($this->sync)();

    expect($this->sheet->client($this->title, 2))->toBe('RENE TZOMPOLE XOCUA')
        ->and($this->sheet->client($this->title, 4))->toBe('')
        ->and(SynologySheetRow::query()->where('row_number', 2)->value('row_key'))->toStartWith('CM-'.$this->conversation->id.'-1~');
});

test('the earlier client\'s row stays taken even when the sheet reads it empty', function () {
    $this->rows->desired = [($this->request)('RENE TZOMPOLE XOCUA', 'ANA LOPEZ')];
    ($this->sync)();

    // ChatManager wrote RENE; the sheet answers that row empty this time (a bad read, or emptied).
    $this->sheet->grid[$this->title][2][3] = '';
    $this->rows->desired = [($this->request)('MARIA CONCEPCION DE JESUS PELLICO', 'ANA LOPEZ')];
    ($this->sync)();

    expect($this->sheet->client($this->title, 2))->toBe('')
        ->and($this->sheet->client($this->title, 3))->toBe('MARIA CONCEPCION DE JESUS PELLICO');
});

test('a row that holds another client is never written over, even when the app thinks it is free', function () {
    // BETY has no prepared row left: the app inserts one after her last row, but the insert does not land.
    $sheet = new class extends FakeSheetClient
    {
        public function insertRows(string $sheetId, int $startIndex, int $endIndex): void {}
    };
    $sheet->grid = $this->sheet->grid;
    $sheet->rowCount = $this->sheet->rowCount;
    $sheet->grid[$this->title][4][3] = 'OTRA CLIENTA';
    $sheet->grid[$this->title][5][3] = 'CLIENTA DE ANA';
    $sheet->grid[$this->title][5][13] = 'ANA LOPEZ';

    $this->rows->desired = [($this->request)('MARIA CONCEPCION DE JESUS PELLICO', 'BETY RUIZ')];

    expect(fn () => (new RequestSheetSync($sheet, $this->rows))->sync($this->conversation->id))
        ->toThrow(SheetsUnavailable::class);

    expect($sheet->client($this->title, 5))->toBe('CLIENTA DE ANA')
        ->and($sheet->client($this->title, 4))->toBe('OTRA CLIENTA');
});

test('the same analyst completing again for another client does not overwrite the first client', function () {
    $this->rows->desired = [($this->request)('RENE TZOMPOLE XOCUA', 'ANA LOPEZ')];
    ($this->sync)();

    $this->rows->desired = [($this->request)('MARIA CONCEPCION DE JESUS PELLICO', 'ANA LOPEZ')];
    ($this->sync)();

    expect($this->sheet->client($this->title, 2))->toBe('RENE TZOMPOLE XOCUA')
        ->and($this->sheet->client($this->title, 3))->toBe('MARIA CONCEPCION DE JESUS PELLICO');
});

test('a correction of the same client updates its row in place', function () {
    $this->rows->desired = [($this->request)('RENE TZOMPOLE XOCUA', 'ANA LOPEZ')];
    ($this->sync)();

    $this->rows->desired = [($this->request)('RENE TZOMPOLE XOCUA', 'ANA LOPEZ', '5599998888')];
    ($this->sync)();

    expect($this->sheet->client($this->title, 2))->toBe('RENE TZOMPOLE XOCUA')
        ->and($this->sheet->grid[$this->title][2][14])->toBe('5599998888')
        ->and($this->sheet->client($this->title, 3))->toBe('')
        ->and(SynologySheetRow::query()->where('row_key', 'CM-'.$this->conversation->id.'-1')->value('row_number'))->toBe(2);
});

test('the client name corrected on a completed request updates the same row, not a new one', function () {
    $this->rows->desired = [($this->request)('ANA PRUEBA', 'ANA LOPEZ')];
    ($this->sync)();

    expect($this->sheet->client($this->title, 2))->toBe('ANA PRUEBA');

    // «Corregir» in ChatManager: the same request, another spelling of the client.
    RequestSheetSync::clientCorrected($this->conversation->id, 'ANA PRUEBA');
    $this->rows->desired = [($this->request)('ANA MARIA PRUEBA LOPEZ', 'ANA LOPEZ')];
    ($this->sync)();

    $tracked = SynologySheetRow::query()->where('conversation_id', $this->conversation->id)->get();

    expect($this->sheet->client($this->title, 2))->toBe('ANA MARIA PRUEBA LOPEZ')
        ->and($this->sheet->client($this->title, 3))->toBe('')
        ->and($tracked)->toHaveCount(1)
        ->and($tracked->first()->row_number)->toBe(2)
        ->and($tracked->first()->notes)->not->toHaveKey('_rename_from');
});
