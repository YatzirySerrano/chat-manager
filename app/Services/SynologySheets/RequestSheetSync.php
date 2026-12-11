<?php

namespace App\Services\SynologySheets;

use App\Models\Conversation;
use App\Models\SynologySheetRow;
use App\Support\Sheets\SheetMonth;
use App\Support\Sheets\SheetRow;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Writes the requests of one conversation to «ATENCION A SOLICITUDES»
 * (RequestSheetRows says what the sheet should hold; this makes it so).
 *
 * Columns are found by their header in row 1 of each tab (SheetRow), so the
 * team may remove or move columns. Each request has a key
 * (CM-{conversation}-{n}) under the «ID CHATMANAGER» header (added after the
 * last header when a tab has none): the row is always found again by it,
 * even after the team sorts or filters the tab, never by its position
 * alone. That makes every write idempotent and safe to repeat after a
 * timeout or an ambiguous answer:
 *
 * - the key is written first, then the values, then the row is read back
 *   and checked (a write that half landed is found and finished next time);
 * - a request already in the tab is updated in place, a new one goes to the
 *   first empty row after the last used one (the tab grows when needed);
 * - a request whose month changed moves to its new tab (the old row is
 *   emptied); one that no longer exists (a split undone, «No es solicitud»)
 *   has its row emptied.
 *
 * The monthly tab («DICIEMBRE 2026») is created when missing with the
 * headers and cell formats of the template tab. Only the app's columns are
 * written; V.DESEM and OBSERVACIONES when they change in ChatManager (what
 * the team typed stays until then); FILA CERO only when the row is created;
 * the rest stay the team's. One writer at a time per document (a cache
 * lock), so two requests never take the same empty row.
 */
class RequestSheetSync
{
    private const LOCK_SECONDS = 600;

    /** Columns read from row 1 (enough for the team's 17–34). */
    private const HEADER_WIDTH = 'AZ';

    /** @var array<string, array{sheetId: string, rowCount: int}>|null */
    private ?array $tabs = null;

    /** Header key => column index, per tab. @var array<string, array<string, int>> */
    private array $columns = [];

    /** Key column of a tab (row number => key), read once per run. @var array<string, array<int, string>> */
    private array $keys = [];

    /** Last used row of a tab, read once per run. @var array<string, int> */
    private array $lastRow = [];

    /** Rows typed by hand (no key), per tab: row number => [date serial|null, client]. @var array<string, array<int, array{0: int|null, 1: string}>> */
    private array $manual = [];

    public function __construct(
        private SpreadsheetClient $client,
        private RequestSheetRows $rows,
    ) {}

    /**
     * @return array{written: int, unchanged: int, cleared: int}|null null: nothing to do yet (still open or reopened).
     */
    public function sync(int $conversationId): ?array
    {
        $conversation = Conversation::query()->find($conversationId);
        $desired = $this->rows->for($conversation);
        $tracked = SynologySheetRow::query()->where('conversation_id', $conversationId)->get()->keyBy('row_key');

        if ($desired === null || ($desired === [] && $tracked->isEmpty())) {
            return $desired === null ? null : ['written' => 0, 'unchanged' => 0, 'cleared' => 0];
        }

        $lock = Cache::lock('synology-sheets:'.$this->client->spreadsheetId(), self::LOCK_SECONDS);

        try {
            $lock->block(120);
        } catch (LockTimeoutException) {
            throw new SheetsUnavailable('La hoja está ocupada con otra escritura; se reintenta.');
        }

        try {
            $this->tabs = null;
            $this->columns = [];
            $this->keys = [];
            $this->lastRow = [];
            $this->manual = [];
            $result = ['written' => 0, 'unchanged' => 0, 'cleared' => 0];

            foreach ($desired as $data) {
                $values = SheetRow::values($data);
                $notes = SheetRow::notes($data);
                $title = $this->tab(SheetMonth::title($data['date']));
                $hash = hash('sha256', $title.'|'.json_encode($values));
                $known = $tracked->get($data['key']);
                // V.DESEM and OBSERVACIONES: only those that changed in ChatManager since they were last written.
                $notesChanged = $known === null ? $notes : self::changedNotes($notes, $known->notes);

                if ($known !== null && $known->sheet_title === $title && $known->values_hash === $hash && $notesChanged === []) {
                    $result['unchanged']++;

                    continue;
                }

                // Moved to another month: its old row is emptied first.
                if ($known !== null && $known->sheet_title !== $title) {
                    $this->clear($known->sheet_title, $data['key'], $known->row_number);
                }

                $row = $this->locate($title, $data['key'], $known?->sheet_title === $title ? $known->row_number : null);
                // Typed by hand before ChatManager wrote it (same client and date, no key): taken, never duplicated.
                $adopted = $row === null && ($row = $this->adopt($title, $data)) !== null;

                // Never a second row for the same client and day, nor a «client» that is not a name.
                if ($row === null && ($this->duplicateOf($title, $data) || ! self::validClient($data['cliente']))) {
                    $result['unchanged']++;

                    continue;
                }

                $new = $row === null;
                $row ??= $this->nextRow($title);

                if ($new) {
                    $this->format($title, $row);
                }

                $this->put($title, $row, $data['key'], match (true) {
                    $new => [...$values, ...$notes, ...SheetRow::initialValues()],
                    // Only what ChatManager knows: what the team typed and the app lacks stays.
                    $adopted => array_filter([...$values, ...$notes], fn (int|float|string $value): bool => $value !== ''),
                    default => [...$values, ...$notesChanged],
                });
                $this->verify($title, $row, $data['key']);

                SynologySheetRow::query()->updateOrCreate(
                    ['row_key' => $data['key']],
                    ['conversation_id' => $conversationId, 'sheet_title' => $title, 'row_number' => $row, 'values_hash' => $hash, 'notes' => $notes, 'synced_at' => now()],
                );
                $result['written']++;
            }

            $wanted = array_column($desired, 'key');

            foreach ($tracked as $key => $gone) {
                if (! in_array($key, $wanted, true)) {
                    $this->clear($gone->sheet_title, $key, $gone->row_number);
                    $gone->delete();
                    $result['cleared']++;
                }
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * What sync() would do with a conversation, without writing a row: per
     * row, «ya está» (its key is in the sheet), «tomar fila» (typed by hand,
     * same client and date), «nueva» or «nueva pestaña». Rows planned in the
     * same run are reserved, so two requests never take the same row.
     *
     * @return list<array{key: string, tab: string, action: string, row: int|null, client: string}>
     */
    public function preview(int $conversationId): array
    {
        $desired = $this->rows->for(Conversation::query()->find($conversationId)) ?? [];
        $tracked = SynologySheetRow::query()->where('conversation_id', $conversationId)->get()->keyBy('row_key');
        $plan = [];

        foreach ($desired as $data) {
            $title = SheetMonth::find(array_keys($this->tabs()), SheetMonth::title($data['date']));
            $base = ['key' => $data['key'], 'client' => $data['cliente']];

            if ($title === null) {
                $plan[] = [...$base, 'tab' => SheetMonth::title($data['date']), 'action' => 'nueva pestaña', 'row' => null];

                continue;
            }

            $known = $tracked->get($data['key']);
            $row = $this->locate($title, $data['key'], $known?->sheet_title === $title ? $known->row_number : null);

            if ($row !== null) {
                $plan[] = [...$base, 'tab' => $title, 'action' => 'ya está', 'row' => $row];

                continue;
            }

            $row = $this->adopt($title, $data);

            if ($row !== null) {
                $this->keys[$title][$row] = $data['key'];
            }

            $action = match (true) {
                $row !== null => 'tomar fila',
                ! self::validClient($data['cliente']) => 'no se escribe: cliente inválido',
                $this->duplicateOf($title, $data) => 'no se escribe: ya está ese cliente ese día',
                default => 'nueva',
            };

            if ($action === 'nueva') {
                $this->manual[$title][-count($plan) - 1] = [SheetRow::serial($data['date']), self::person($data['cliente'])];
            }

            $plan[] = [...$base, 'tab' => $title, 'action' => $action, 'row' => $row];
        }

        return $plan;
    }

    /**
     * The tabs of the document, read once per run.
     *
     * @return array<string, array{sheetId: string, rowCount: int}>
     */
    public function tabs(): array
    {
        if ($this->tabs !== null) {
            return $this->tabs;
        }

        $this->tabs = [];

        foreach ($this->client->spreadsheet()['sheets'] ?? [] as $sheet) {
            $title = $sheet['properties']['title'] ?? null;

            if (is_string($title)) {
                $this->tabs[$title] = ['sheetId' => (string) ($sheet['properties']['sheetId'] ?? ''), 'rowCount' => (int) ($sheet['rowCount'] ?? 0)];
            }
        }

        return $this->tabs;
    }

    /**
     * The existing tab of that month (however it was typed), or a new one
     * with the template's headers and formats.
     */
    private function tab(string $month): string
    {
        $existing = SheetMonth::find(array_keys($this->tabs()), $month);

        if ($existing !== null) {
            return $existing;
        }

        if ($this->client->addSheet($month) === '') {
            throw new SheetsUnavailable('La API de Synology no devolvió la pestaña nueva.');
        }

        $this->tabs = null;

        if (! array_key_exists($month, $this->tabs())) {
            throw new SheetsUnavailable("La pestaña «{$month}» no aparece después de crearla.");
        }

        $template = $this->template();
        $headers = $template['headers'] !== [] ? $template['headers'] : SheetRow::HEADERS;
        $this->client->write($this->range($month, 'A1:'.SheetRow::columnLetter(count($headers) - 1).'1'), [$headers]);

        if ($template['header_formats'] !== []) {
            $this->client->writeStyles($month, 0, 0, [['values' => $template['header_formats']]]);
        }

        $this->lastRow[$month] = 1;
        $this->keys[$month] = [];
        unset($this->columns[$month]);

        return $month;
    }

    /**
     * Header key => column index of a tab; «ID CHATMANAGER» added after the last header when missing.
     *
     * @return array<string, int>
     */
    private function columnsOf(string $title): array
    {
        if (array_key_exists($title, $this->columns)) {
            return $this->columns[$title];
        }

        $headers = $this->client->values($this->range($title, 'A1:'.self::HEADER_WIDTH.'1'))[0] ?? [];
        $columns = [];
        $last = -1;

        foreach ($headers as $index => $header) {
            if (is_scalar($header) && trim((string) $header) !== '') {
                $columns[SheetRow::headerKey((string) $header)] ??= $index;
                $last = $index;
            }
        }

        // A tab without the team's headers (renamed or emptied) is not written blindly.
        // «STATUS DEL CREDITO» in the current format, «STATUS» in the earlier one.
        foreach (['FECHA', 'NOMBREDELCLIENTE', ['STATUSDELCREDITO', 'STATUS']] as $required) {
            if (array_intersect((array) $required, array_keys($columns)) === []) {
                throw new SheetsUnavailable("La pestaña «{$title}» no tiene los encabezados de la hoja (FECHA, NOMBRE DEL CLIENTE, STATUS DEL CREDITO); revisa la fila 1.");
            }
        }

        $keyHeader = SheetRow::headerKey(SheetRow::KEY_HEADER);

        if (! isset($columns[$keyHeader])) {
            $columns[$keyHeader] = $last + 1;
            $this->client->write($this->range($title, SheetRow::columnLetter($last + 1).'1'), [[SheetRow::KEY_HEADER]]);
        }

        return $this->columns[$title] = $columns;
    }

    private function keyColumn(string $title): string
    {
        return SheetRow::columnLetter($this->columnsOf($title)[SheetRow::headerKey(SheetRow::KEY_HEADER)]);
    }

    /**
     * The row holding that key: where it was last written if the key is
     * still there, else wherever it is now (sorted or filtered), or null.
     */
    private function locate(string $title, string $key, ?int $hint): ?int
    {
        $keys = $this->keysOf($title);

        if ($hint !== null && ($keys[$hint] ?? null) === $key) {
            return $hint;
        }

        $found = array_search($key, $keys, true);

        return $found === false ? null : (int) $found;
    }

    /**
     * A row the team typed by hand for this request: no key, the same
     * client (case, accents and spaces aside) and the same date. Null when
     * there is none, or the tab has no date or client column.
     *
     * @param  array{cliente: string, date: \DateTimeInterface}  $data
     */
    private function adopt(string $title, array $data): ?int
    {
        $client = self::person($data['cliente']);

        if ($client === '') {
            return null;
        }

        $day = SheetRow::serial($data['date']);
        $keys = $this->keysOf($title);

        foreach ($this->manualRowsOf($title) as $row => [$date, $name]) {
            if ($row > 1 && ! isset($keys[$row]) && $name === $client && $date === $day) {
                return $row;
            }
        }

        // A typo in the sheet («MICHELL» / «MICHELLE»): the closest name of that day.
        foreach ($this->manualRowsOf($title) as $row => [$date, $name]) {
            if ($row > 1 && ! isset($keys[$row]) && $date === $day && self::sameName($name, $client)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Whether the tab already has a row of that client and day (typed by
     * hand or written for another conversation): a request completed twice.
     *
     * @param  array{cliente: string, date: \DateTimeInterface}  $data
     */
    private function duplicateOf(string $title, array $data): bool
    {
        $client = self::person($data['cliente']);
        $day = SheetRow::serial($data['date']);

        foreach ($this->manualRowsOf($title) as [$date, $name]) {
            if ($date === $day && self::sameName($name, $client)) {
                return true;
            }
        }

        return false;
    }

    /** Equal names, or a typo apart (two letters at most, in names of 8 or more). */
    public static function sameName(string $a, string $b): bool
    {
        return $a === $b || (min(strlen($a), strlen($b)) >= 8 && levenshtein($a, $b) <= 2);
    }

    /** A client is a name: letters, without digits («35 CICLO, REFINANCIAMIENTO» is not). */
    public static function validClient(string $client): bool
    {
        $client = self::person($client);

        return $client !== '' && preg_match('/\d/', $client) !== 1;
    }

    /**
     * FECHA and NOMBRE DEL CLIENTE of the rows of a tab that have a client.
     *
     * @return array<int, array{0: int|null, 1: string}>
     */
    private function manualRowsOf(string $title): array
    {
        if (array_key_exists($title, $this->manual)) {
            return $this->manual[$title];
        }

        $columns = $this->columnsOf($title);
        $rows = max(1, $this->tabs()[$title]['rowCount'] ?? 1);

        if (! isset($columns['FECHA'], $columns['NOMBREDELCLIENTE'])) {
            return $this->manual[$title] = [];
        }

        $read = function (int $index) use ($title, $rows): array {
            $column = SheetRow::columnLetter($index);
            $cells = [];

            foreach ($this->client->values($this->range($title, "{$column}2:{$column}{$rows}")) as $offset => $row) {
                $cells[$offset + 2] = is_array($row) ? ($row[0] ?? null) : null;
            }

            return $cells;
        };

        $dates = $read($columns['FECHA']);
        $manual = [];

        foreach ($read($columns['NOMBREDELCLIENTE']) as $row => $name) {
            $name = self::person((string) $name);

            if ($name !== '') {
                $manual[$row] = [self::daySerial($dates[$row] ?? null), $name];
            }
        }

        return $this->manual[$title] = $manual;
    }

    /** «  Ana  Leticia Pérez » → «ANA LETICIA PEREZ». */
    public static function person(string $name): string
    {
        return trim((string) preg_replace('/[^A-Z0-9]+/', ' ', Str::upper(Str::ascii($name))));
    }

    /** A FECHA cell as a date serial: a number (the serial itself) or «30/11/2026», «30/11-2026». */
    public static function daySerial(mixed $cell): ?int
    {
        if (is_int($cell) || is_float($cell) || (is_string($cell) && is_numeric(trim($cell)))) {
            $serial = (int) floor((float) $cell);

            return $serial > 0 ? $serial : null;
        }

        if (is_string($cell) && preg_match('/^\s*(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})/', $cell, $match) === 1 && checkdate((int) $match[2], (int) $match[1], (int) $match[3])) {
            return SheetRow::serial(new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $match[3], $match[2], $match[1])));
        }

        return null;
    }

    /**
     * The key column of a tab: row number => key.
     *
     * @return array<int, string>
     */
    private function keysOf(string $title): array
    {
        if (! array_key_exists($title, $this->keys)) {
            $rows = max(1, $this->tabs()[$title]['rowCount'] ?? 1);
            $column = $this->keyColumn($title);
            $keys = [];

            foreach ($this->client->values($this->range($title, "{$column}2:{$column}{$rows}")) as $index => $cells) {
                $value = is_array($cells) ? ($cells[0] ?? null) : null;

                if (is_string($value) && trim($value) !== '') {
                    $keys[$index + 2] = trim($value);
                }
            }

            $this->keys[$title] = $keys;
        }

        return $this->keys[$title];
    }

    /**
     * The first empty row after the last used one (in A–D or the key), the tab grown when it has no more rows.
     */
    private function nextRow(string $title): int
    {
        if (! array_key_exists($title, $this->lastRow)) {
            $rows = max(1, $this->tabs()[$title]['rowCount'] ?? 1);
            $last = 1;

            foreach ($this->client->values($this->range($title, "A1:D{$rows}")) as $index => $cells) {
                if (is_array($cells) && array_filter($cells, fn (mixed $cell): bool => $cell !== null && trim((string) $cell) !== '') !== []) {
                    $last = $index + 1;
                }
            }

            $keys = $this->keysOf($title);
            $this->lastRow[$title] = max($last, $keys === [] ? 1 : max(array_keys($keys)));
        }

        $row = $this->lastRow[$title] + 1;
        $tab = $this->tabs()[$title];

        if ($row > $tab['rowCount']) {
            $grow = max(50, (int) config('synology_sheets.grow_rows', 500));
            $this->client->insertRows($tab['sheetId'], $tab['rowCount'], $tab['rowCount'] + $grow);
            $this->tabs[$title]['rowCount'] = $tab['rowCount'] + $grow;
        }

        $this->lastRow[$title] = $row;

        return $row;
    }

    /**
     * The key first (so a half write is found again), then the other
     * columns, in runs of consecutive columns. A header the tab does not
     * have is skipped.
     *
     * @param  array<string, int|float|string>  $values  header key => value
     */
    private function put(string $title, int $row, string $key, array $values): void
    {
        $columns = $this->columnsOf($title);
        $keyHeader = SheetRow::headerKey(SheetRow::KEY_HEADER);

        $this->client->write($this->range($title, $this->keyColumn($title).$row), [[$key]]);
        $this->keys[$title][$row] = $key;

        // Written now: the next request of this run sees its client and day.
        if (isset($values['NOMBREDELCLIENTE'], $values['FECHA']) && array_key_exists($title, $this->manual)) {
            $this->manual[$title][$row] = [(int) $values['FECHA'], self::person((string) $values['NOMBREDELCLIENTE'])];
        }

        $cells = [];

        foreach ($values as $header => $value) {
            if ($header !== $keyHeader && isset($columns[$header])) {
                $cells[$columns[$header]] = $value;
            }
        }

        foreach (SheetRow::runs($cells) as $start => $run) {
            $from = SheetRow::columnLetter($start);
            $to = SheetRow::columnLetter($start + count($run) - 1);
            $this->client->write($this->range($title, "{$from}{$row}:{$to}{$row}"), [$run]);
        }
    }

    /** A new row takes the template's cell formats (date, money; no fill colors). */
    private function format(string $title, int $row): void
    {
        $formats = $this->template()['row_formats'];

        if ($formats !== []) {
            $this->client->writeStyles($title, $row - 1, 0, [['values' => $formats]]);
        }
    }

    private function verify(string $title, int $row, string $key): void
    {
        $cells = $this->client->values($this->range($title, $this->keyColumn($title).$row))[0] ?? [];

        if (trim((string) ($cells[0] ?? '')) !== $key) {
            throw new SheetsUnavailable("La fila {$row} de «{$title}» no quedó escrita; se reintenta.");
        }
    }

    /** Empties the request's row (only the app's columns), wherever its key is now. */
    private function clear(string $title, string $key, int $hint): void
    {
        if (! array_key_exists($title, $this->tabs())) {
            return;
        }

        $row = $this->locate($title, $key, $hint);

        if ($row === null) {
            return;
        }

        $columns = $this->columnsOf($title);
        $owned = array_keys([...SheetRow::values(self::blank()), ...SheetRow::notes(self::blank()), ...SheetRow::initialValues()]);
        $cells = [];

        foreach ($owned as $header) {
            if (isset($columns[$header])) {
                $cells[$columns[$header]] = '';
            }
        }

        foreach (SheetRow::runs($cells) as $start => $run) {
            $from = SheetRow::columnLetter($start);
            $to = SheetRow::columnLetter($start + count($run) - 1);
            $this->client->write($this->range($title, "{$from}{$row}:{$to}{$row}"), [$run]);
        }

        unset($this->keys[$title][$row]);
    }

    /**
     * Headers and cell formats of the template tab (cached for a day): the
     * header row as is, the first data row without its fill color.
     *
     * @return array{headers: list<string>, header_formats: list<mixed>, row_formats: list<mixed>}
     */
    private function template(): array
    {
        $template = (string) config('synology_sheets.template_sheet', '');
        $title = $template === '' ? null : SheetMonth::find(array_keys($this->tabs()), $template);

        if ($title === null) {
            return ['headers' => [], 'header_formats' => [], 'row_formats' => []];
        }

        return Cache::remember('synology-sheets:template:'.md5($title), now()->addDay(), function () use ($title): array {
            $headers = array_map(fn (mixed $cell): string => trim((string) $cell), $this->client->values($this->range($title, 'A1:'.self::HEADER_WIDTH.'1'))[0] ?? []);

            while ($headers !== [] && end($headers) === '') {
                array_pop($headers);
            }

            // The key column goes right after the team's headers.
            $headers = array_values(array_filter($headers, fn (string $header): bool => SheetRow::headerKey($header) !== SheetRow::headerKey(SheetRow::KEY_HEADER)));
            $headers[] = SheetRow::KEY_HEADER;

            $styles = $this->client->styles($this->range($title, 'A1:'.SheetRow::columnLetter(count($headers) - 1).'2'));

            $cells = function (int $row, bool $fill) use ($styles): array {
                $formats = [];

                foreach ($styles[$row]['values'] ?? [] as $cell) {
                    $format = is_array($cell['userEnteredFormat'] ?? null) ? $cell['userEnteredFormat'] : [];

                    if (! $fill) {
                        unset($format['bg']);
                    }

                    $formats[] = $format === [] ? (object) [] : ['userEnteredFormat' => $format];
                }

                return $formats;
            };

            return ['headers' => $headers, 'header_formats' => $cells(0, true), 'row_formats' => $cells(1, false)];
        });
    }

    /**
     * A request with nothing in it: the shape of the columns to empty.
     *
     * @return array<string, mixed>
     */
    private static function blank(): array
    {
        return [
            'key' => '', 'date' => now(), 'sucursal' => '', 'cliente' => '', 'tipo' => '', 'producto' => '',
            'monto' => null, 'desembolso' => null, 'pago' => null, 'outcome' => null, 'gestor' => '',
            'analista' => '', 'telefono' => '', 'video' => '', 'observaciones' => '',
        ];
    }

    /**
     * The notes that differ from those last written. A row written before
     * notes were kept writes only the notes that have a value, so it never
     * empties what the team typed.
     *
     * @param  array<string, string>  $notes
     * @param  array<string, string>|null  $written
     * @return array<string, string>
     */
    public static function changedNotes(array $notes, ?array $written): array
    {
        return array_filter(
            $notes,
            fn (string $value, string $header): bool => $written === null || ! array_key_exists($header, $written)
                ? $value !== ''
                : $written[$header] !== $value,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function range(string $title, string $cells): string
    {
        return $title.'!'.$cells;
    }
}
