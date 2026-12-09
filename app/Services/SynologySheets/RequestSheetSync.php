<?php

namespace App\Services\SynologySheets;

use App\Models\Conversation;
use App\Models\SynologySheetRow;
use App\Support\Sheets\SheetMonth;
use App\Support\Sheets\SheetRow;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Writes the requests of one conversation to «ATENCION A SOLICITUDES»
 * (RequestSheetRows says what the sheet should hold; this makes it so).
 *
 * Each request has a key (CM-{conversation}-{n}) written in column X: the
 * row is always found again by it, even after the team sorts or filters the
 * tab, never by its position alone. That makes every write idempotent and
 * safe to repeat after a timeout or an ambiguous answer:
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
 * headers and cell formats of the template tab. Only the columns
 * ChatManager owns are written (SheetRow::RANGES): what the team types in
 * the others stays. One writer at a time per document (a cache lock), so
 * two requests never take the same empty row.
 */
class RequestSheetSync
{
    private const LOCK_SECONDS = 600;

    /** @var array<string, array{sheetId: string, rowCount: int}>|null */
    private ?array $tabs = null;

    /** Column X of a tab (row number => key), read once per run. @var array<string, array<int, string>> */
    private array $keys = [];

    /** Last used row of a tab, read once per run. @var array<string, int> */
    private array $lastRow = [];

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
            $this->keys = [];
            $this->lastRow = [];
            $result = ['written' => 0, 'unchanged' => 0, 'cleared' => 0];

            foreach ($desired as $data) {
                $values = SheetRow::values($data);
                $title = $this->tab(SheetMonth::title($data['date']));
                $hash = hash('sha256', $title.'|'.json_encode($values));
                $known = $tracked->get($data['key']);

                if ($known !== null && $known->sheet_title === $title && $known->values_hash === $hash) {
                    $result['unchanged']++;

                    continue;
                }

                // Moved to another month: its old row is emptied first.
                if ($known !== null && $known->sheet_title !== $title) {
                    $this->clear($known->sheet_title, $data['key'], $known->row_number);
                }

                $row = $this->locate($title, $data['key'], $known?->sheet_title === $title ? $known->row_number : null);
                $new = $row === null;
                $row ??= $this->nextRow($title);

                $this->put($title, $row, $values);

                if ($new) {
                    $this->format($title, $row);
                }

                $this->verify($title, $row, $data['key']);

                SynologySheetRow::query()->updateOrCreate(
                    ['row_key' => $data['key']],
                    ['conversation_id' => $conversationId, 'sheet_title' => $title, 'row_number' => $row, 'values_hash' => $hash, 'synced_at' => now()],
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
     * with the template's headers and formats. Its column X gets its header.
     */
    private function tab(string $month): string
    {
        $existing = SheetMonth::find(array_keys($this->tabs()), $month);

        if ($existing !== null) {
            $this->ensureKeyHeader($existing);

            return $existing;
        }

        $sheetId = $this->client->addSheet($month);

        if ($sheetId === '') {
            throw new SheetsUnavailable('La API de Synology no devolvió la pestaña nueva.');
        }

        $this->tabs[$month] = ['sheetId' => $sheetId, 'rowCount' => 0];
        $this->tabs = null;
        $this->tabs();
        $this->writeHeader($month);

        return $month;
    }

    private function writeHeader(string $title): void
    {
        $template = $this->template();
        $headers = $template['headers'] ?: array_values(SheetRow::HEADERS);
        $headers = array_pad($headers, SheetRow::columnIndex(SheetRow::KEY_COLUMN) + 1, '');
        $headers[SheetRow::columnIndex(SheetRow::KEY_COLUMN)] = SheetRow::KEY_HEADER;

        $this->client->write($this->range($title, 'A1:'.SheetRow::KEY_COLUMN.'1'), [$headers]);

        if ($template['header_formats'] !== []) {
            $this->client->writeStyles($title, 0, 0, [['values' => $template['header_formats']]]);
        }

        $this->keys[$title] = [1 => SheetRow::KEY_HEADER];
        $this->lastRow[$title] = 1;
    }

    private function ensureKeyHeader(string $title): void
    {
        $keys = $this->keysOf($title);

        if (($keys[1] ?? '') !== SheetRow::KEY_HEADER) {
            $this->client->write($this->range($title, SheetRow::KEY_COLUMN.'1'), [[SheetRow::KEY_HEADER]]);
            $this->keys[$title][1] = SheetRow::KEY_HEADER;
        }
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
     * Column X of a tab: row number => key.
     *
     * @return array<int, string>
     */
    private function keysOf(string $title): array
    {
        if (! array_key_exists($title, $this->keys)) {
            $rows = max(1, $this->tabs()[$title]['rowCount'] ?? 1);
            $column = SheetRow::KEY_COLUMN;
            $keys = [];

            foreach ($this->client->values($this->range($title, "{$column}1:{$column}{$rows}")) as $index => $cells) {
                $value = is_array($cells) ? ($cells[0] ?? null) : null;

                if (is_string($value) && trim($value) !== '') {
                    $keys[$index + 1] = trim($value);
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
            $last = 0;

            foreach ($this->client->values($this->range($title, "A1:D{$rows}")) as $index => $cells) {
                if (is_array($cells) && array_filter($cells, fn (mixed $cell): bool => $cell !== null && trim((string) $cell) !== '') !== []) {
                    $last = $index + 1;
                }
            }

            $keys = $this->keysOf($title);
            $this->lastRow[$title] = max($last, $keys === [] ? 0 : max(array_keys($keys)));
        }

        $row = max(2, $this->lastRow[$title] + 1);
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
     * The key first (so a half write is found again), then the values.
     *
     * @param  array<string, list<int|float|string>>  $values
     */
    private function put(string $title, int $row, array $values): void
    {
        $key = SheetRow::KEY_COLUMN;
        $this->client->write($this->range($title, "{$key}{$row}"), [$values[$key]]);
        $this->keys[$title][$row] = (string) $values[$key][0];

        foreach (SheetRow::RANGES as $from => $to) {
            if ($from !== $key) {
                $this->client->write($this->range($title, "{$from}{$row}:{$to}{$row}"), [$values[$from]]);
            }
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
        $cells = $this->client->values($this->range($title, SheetRow::KEY_COLUMN.$row))[0] ?? [];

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

        foreach (SheetRow::RANGES as $from => $to) {
            $width = SheetRow::columnIndex($to) - SheetRow::columnIndex($from) + 1;
            $this->client->write($this->range($title, "{$from}{$row}:{$to}{$row}"), [array_fill(0, $width, '')]);
        }

        unset($this->keys[$title][$row]);
    }

    /**
     * Headers and cell formats of the template tab (cached for a day): the
     * header row as is, the first data row without its fill color.
     *
     * @return array{headers: list<string>, header_formats: list<array<string, mixed>>, row_formats: list<array<string, mixed>>}
     */
    private function template(): array
    {
        $template = (string) config('synology_sheets.template_sheet', '');
        $title = $template === '' ? null : SheetMonth::find(array_keys($this->tabs()), $template);

        if ($title === null) {
            return ['headers' => [], 'header_formats' => [], 'row_formats' => []];
        }

        return Cache::remember('synology-sheets:template:'.md5($title), now()->addDay(), function () use ($title): array {
            $last = SheetRow::KEY_COLUMN;
            $headers = array_map(fn (mixed $cell): string => trim((string) $cell), $this->client->values($this->range($title, "A1:{$last}1"))[0] ?? []);
            $styles = $this->client->styles($this->range($title, "A1:{$last}2"));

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

    private function range(string $title, string $cells): string
    {
        return $title.'!'.$cells;
    }
}
