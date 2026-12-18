<?php

namespace App\Services\SynologySheets;

use App\Models\Conversation;
use App\Models\SynologySheetRow;
use App\Support\Sheets\SheetLayout;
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
 *   has its row emptied;
 * - a request completed again for another client (the conversation was
 *   reopened and reused) never takes the earlier client's row: that row is
 *   left as it is, detached from the key, and the new client gets a row of
 *   its own. Right before any write the row is read again, and a row that
 *   holds another client is never written over.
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

    /** Whether the cached reads must be read again (always at the start; after any write). */
    private bool $stale = true;

    /** The columns of a prepared row that stay the team's. */
    private const PREPARED = ['FECHA', 'SEM', 'SUCURSAL', 'ANALISTA', 'FILACERO'];

    /** How each tab is laid out (blocks per day, branch and analyst), read once per write. @var array<string, SheetLayout> */
    private array $layouts = [];

    /** Prepared rows a preview already gave to a request. @var array<string, list<int>> */
    private array $planned = [];

    /**
     * The client ChatManager last wrote in the row, kept with the notes (not
     * a header: «_» never survives SheetRow::headerKey, so it is never written).
     */
    private const CLIENT_NOTE = '_client';

    /**
     * The client's name was corrected in ChatManager on a completed request
     * («Corregir solicitud», SaveRequestFields): the row still holds the old
     * name, and it is the same request, so it is updated in place (never
     * detached as another client). Cleared once written.
     */
    private const RENAME_NOTE = '_rename_from';

    /** Separates a request's key from the id of a row left to an earlier client («CM-2601-1~812»). */
    private const DETACHED = '~';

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
        // Rows of earlier clients (detached) are never updated nor emptied again.
        $tracked = SynologySheetRow::query()->where('conversation_id', $conversationId)->get()
            ->reject(fn (SynologySheetRow $row): bool => str_contains($row->row_key, self::DETACHED))
            ->keyBy('row_key');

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
            // Read again only after a write (a batch of unchanged requests costs no reads).
            if ($this->stale) {
                $this->tabs = null;
                $this->columns = [];
                $this->keys = [];
                $this->lastRow = [];
                $this->manual = [];
                $this->layouts = [];
                $this->stale = false;
            }

            $result = ['written' => 0, 'unchanged' => 0, 'cleared' => 0];

            foreach ($desired as $data) {
                $title = $this->tab(SheetMonth::title($data['date']));
                // Analyst and branch as the tab spells them, so each analyst's filter sees her rows.
                $layout = $this->layout($title);
                $data['analista'] = $layout->analyst((string) $data['analista']);
                $data['sucursal'] = $layout->branch((string) $data['sucursal']);
                $values = SheetRow::values($data);
                $notes = SheetRow::notes($data);
                $hash = hash('sha256', $title.'|'.json_encode($values));
                $known = $tracked->get($data['key']);
                $renamed = $known !== null && is_string($known->notes[self::RENAME_NOTE] ?? null) ? $known->notes[self::RENAME_NOTE] : null;

                // Completed again for another client (a conversation reopened and reused for another request):
                // the row holds the earlier client's record, which is never overwritten nor emptied. It stays
                // as it is under a detached key and this request is placed as a new one.
                if ($known !== null && $renamed === null && self::otherClient($known, (string) $data['cliente'])) {
                    $this->detach($known);
                    $tracked->forget($data['key']);
                    $known = null;
                }

                // V.DESEM and OBSERVACIONES: only those that changed in ChatManager since they were last written.
                $notesChanged = $known === null ? $notes : self::changedNotes($notes, $known->notes);
                // Still in its row (its key and its client): someone may have emptied or typed over it in the sheet.
                $cells = $known !== null && $known->sheet_title === $title ? $layout->row($known->row_number) : null;
                $intact = $cells !== null && ($cells['key'] ?? '') === $data['key']
                    && (self::sameName(self::person((string) ($cells['client'] ?? '')), self::person((string) $data['cliente']))
                        || ($renamed !== null && self::sameName(self::person((string) ($cells['client'] ?? '')), $renamed)));

                if ($intact && $known->values_hash === $hash && $notesChanged === []) {
                    // Rows written before the client was kept: the sheet confirms it, so it is kept now.
                    if (! is_string($known->notes[self::CLIENT_NOTE] ?? null)) {
                        $known->update(['notes' => [...($known->notes ?? []), self::CLIENT_NOTE => self::person((string) $data['cliente'])]]);
                    }

                    $result['unchanged']++;

                    continue;
                }

                // Moved to another month: its old row is emptied first.
                if ($known !== null && $known->sheet_title !== $title) {
                    $this->clear($known->sheet_title, $data['key'], $known->row_number);
                }

                // Its row lost its client (emptied or typed over in the sheet): that row is free again for
                // placeholder(), so the request goes back to the prepared row of its block, with the team's format.
                if (! $intact && $known !== null && $known->sheet_title === $title
                    && ($this->keysOf($title)[$known->row_number] ?? null) === $data['key']) {
                    unset($this->keys[$title][$known->row_number], $this->layouts[$title]);
                    $layout = $this->layout($title);
                    $notesChanged = $notes;
                }

                // A corrected name: the same request in the same row, which still shows the old name.
                $row = $renamed !== null && $intact
                    ? $known->row_number
                    : $this->locate($title, $data['key'], $known?->sheet_title === $title ? $known->row_number : null, (string) $data['cliente'], SheetRow::serial($data['date']));

                // A row is never moved or deleted on its own: the team decides (sheets:sync --donde shows it).

                // Typed by hand before ChatManager wrote it (same client and date, no key): taken, never duplicated.
                $adopted = $row === null && ($row = $this->adopt($title, $data)) !== null;

                // Never a second row for the same client and day, nor a «client» that is not a name.
                if ($row === null && ($this->duplicateOf($title, $data) || ! self::validClient($data['cliente']))) {
                    $result['unchanged']++;

                    continue;
                }

                $placed = null;

                if ($row === null) {
                    [$row, $placed] = $this->place($title, $data);
                }

                // Read again right before writing: a row holding another client is never written over.
                $this->ensureFree($title, $row, (string) $data['cliente'], $renamed !== null && $intact ? $renamed : null);

                $this->put($title, $row, $data['key'], match (true) {
                    // A row the team prepared: its date, week, branch, analyst and FILA CERO stay as they are.
                    $placed === 'prepared' => array_diff_key([...$values, ...$notes], array_flip(self::PREPARED)),
                    $placed !== null => [...$values, ...$notes, ...SheetRow::initialValues()],
                    // Only what ChatManager knows: what the team typed and the app lacks stays.
                    $adopted => array_filter([...$values, ...$notes], fn (int|float|string $value): bool => $value !== ''),
                    default => [...$values, ...$notesChanged],
                });
                $this->verify($title, $row, (string) $data['cliente']);
                unset($this->layouts[$title]);

                if (array_key_exists($title, $this->manual)) {
                    $this->manual[$title][$row] = [SheetRow::serial($data['date']), self::person($data['cliente'])];
                }

                SynologySheetRow::query()->updateOrCreate(
                    ['row_key' => $data['key']],
                    ['conversation_id' => $conversationId, 'sheet_title' => $title, 'row_number' => $row, 'values_hash' => $hash, 'notes' => [...$notes, self::CLIENT_NOTE => self::person((string) $data['cliente'])], 'synced_at' => now()],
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

            $this->stale = $result['written'] > 0 || $result['cleared'] > 0;

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Gives a request's row the format of the row above it (same day,
     * branch and analyst): for a row the app inserted before it copied
     * formats. Writes formats only, never values; deletes nothing.
     *
     * @return list<string> what was done
     */
    public function copyFormat(int $conversationId): array
    {
        $done = [];

        foreach (SynologySheetRow::query()->where('conversation_id', $conversationId)->get() as $tracked) {
            $this->copyRowFormat($tracked->sheet_title, $tracked->row_number - 1, $tracked->row_number);
            $done[] = "{$tracked->row_key}: fila {$tracked->row_number} con el formato de la fila ".($tracked->row_number - 1).'.';
        }

        return $done;
    }

    /**
     * One-off repair of the 15/12 Tula block: OXIRIS (CM-2033-1) went into a
     * row the app inserted after LETICIA's rows, and two empty rows the app
     * left behind remain (one under OLGA, one under OXIRIS). Expected, top
     * to bottom: OLGA, empty, 5 × LETICIA prepared, OXIRIS, empty. Anything
     * else and nothing is touched. With $apply: OXIRIS is written into the
     * empty row under OLGA (with OLGA's format), then her old row and the
     * empty one under it are deleted; rows of other analysts keep their
     * content and go back to where they were before the inserts.
     *
     * @return list<string>
     */
    public function repairTulaBlock(bool $apply): array
    {
        $olgaKey = 'CM-2036-1';
        $oxirisKey = 'CM-2033-1';
        $olga = SynologySheetRow::query()->where('row_key', $olgaKey)->first();
        $oxiris = SynologySheetRow::query()->where('row_key', $oxirisKey)->first();

        if ($olga === null || $oxiris === null || $olga->sheet_title !== $oxiris->sheet_title) {
            return ['No encontré el registro de Olga u Oxiris. No se tocó nada.'];
        }

        $title = $olga->sheet_title;
        $columns = $this->columnsOf($title);
        $last = SheetRow::columnLetter(max(array_values($columns)));
        $clientCol = $columns['NOMBREDELCLIENTE'];
        $analystCol = $columns['ANALISTA'] ?? null;
        $o = $olga->row_number;
        $x = $o + 7;
        $grid = $this->client->values($this->range($title, "A{$o}:{$last}".($x + 1)));
        $cell = fn (int $row, ?int $col): string => $col === null ? '' : trim((string) (is_scalar($grid[$row - $o][$col] ?? null) ? $grid[$row - $o][$col] : ''));
        $empty = fn (int $row): bool => array_filter((array) ($grid[$row - $o] ?? []), fn (mixed $v): bool => is_scalar($v) && trim((string) $v) !== '') === [];

        $problems = [];

        if (! self::sameName(self::person($cell($o, $clientCol)), 'OLGA LEOCADIO ABADIA')) {
            $problems[] = "la fila {$o} no es OLGA";
        }

        if (! $empty($o + 1)) {
            $problems[] = 'la fila '.($o + 1).' no está vacía';
        }

        for ($r = $o + 2; $r <= $o + 6; $r++) {
            if ($cell($r, $clientCol) !== '' || ! str_contains(strtoupper($cell($r, $analystCol)), 'LETICIA')) {
                $problems[] = "la fila {$r} no es una fila preparada de LETICIA";
            }
        }

        if (! self::sameName(self::person($cell($x, $clientCol)), 'OXIRIS AGUILAR ROJO') || $oxiris->row_number !== $x) {
            $problems[] = "la fila {$x} no es OXIRIS";
        }

        if (! $empty($x + 1)) {
            $problems[] = 'la fila '.($x + 1).' no está vacía';
        }

        if (SynologySheetRow::query()->where('sheet_title', $title)->whereIn('row_number', [$o + 1, $x + 1])->exists()) {
            $problems[] = 'una de las filas vacías tiene registro de otra solicitud';
        }

        if ($problems !== []) {
            return ['No se tocó nada: '.implode('; ', $problems).'.'];
        }

        $plan = [
            'OXIRIS se escribe en la fila '.($o + 1)." (la vacía bajo OLGA), con el formato de la fila {$o}.",
            "Se borran la fila {$x} (OXIRIS fuera de lugar) y la ".($x + 1).' (vacía). Las filas de abajo suben 2, como estaban antes.',
        ];

        if (! $apply) {
            return [...$plan, 'Vista previa: no se escribió nada. Para aplicarlo: --reparar-tula --aplicar'];
        }

        $data = collect($this->rows->for(Conversation::query()->find($oxiris->conversation_id)) ?? [])->firstWhere('key', $oxirisKey);

        if ($data === null) {
            return ['La conversación de Oxiris ya no tiene datos para la hoja. No se tocó nada.'];
        }

        $lock = Cache::lock('synology-sheets:'.$this->client->spreadsheetId(), self::LOCK_SECONDS);
        $lock->block(120);

        try {
            $layout = $this->layout($title, true);
            $data['analista'] = $layout->analyst((string) $data['analista']);
            $data['sucursal'] = $layout->branch((string) $data['sucursal']);
            $values = SheetRow::values($data);
            $notes = SheetRow::notes($data);
            $target = $o + 1;

            $this->copyRowFormat($title, $o, $target);
            $this->put($title, $target, $oxirisKey, [...$values, ...$notes, ...SheetRow::initialValues()]);
            $this->verify($title, $target, (string) $data['cliente']);

            // Checked again right before deleting: the old OXIRIS row and the empty one under it.
            $check = $this->client->values($this->range($title, "A{$x}:{$last}".($x + 1)));
            $stillOxiris = self::sameName(self::person(trim((string) ($check[0][$clientCol] ?? ''))), 'OXIRIS AGUILAR ROJO');
            $stillEmpty = array_filter((array) ($check[1] ?? []), fn (mixed $v): bool => is_scalar($v) && trim((string) $v) !== '') === [];

            SynologySheetRow::query()->where('row_key', $oxirisKey)->update([
                'row_number' => $target,
                'values_hash' => hash('sha256', $title.'|'.json_encode($values)),
                'notes' => $notes,
                'synced_at' => now(),
            ]);

            if (! $stillOxiris || ! $stillEmpty) {
                return ["OXIRIS ya está en la fila {$target}, pero las filas {$x} y ".($x + 1).' cambiaron: no se borró nada. Mándame la salida.'];
            }

            $this->client->deleteDimension($this->tabs()[$title]['sheetId'], 'ROWS', $x - 1, $x + 1);
            $this->tabs[$title]['rowCount'] -= 2;
            SynologySheetRow::query()->where('sheet_title', $title)->where('row_number', '>', $x + 1)->decrement('row_number', 2);
            unset($this->keys[$title], $this->manual[$title], $this->lastRow[$title], $this->layouts[$title]);
            $this->stale = true;
        } finally {
            $lock->release();
        }

        return ["Listo: OLGA en {$o}, OXIRIS en {$target}, LETICIA de ".($target + 1).' a '.($target + 5).'; borradas las 2 filas sobrantes.'];
    }

    /** The cell formats (fill, borders, number formats) of row $from, written onto row $to. */
    private function copyRowFormat(string $title, int $from, int $to): void
    {
        if ($from < 2) {
            return;
        }

        $last = SheetRow::columnLetter(max(array_values($this->columnsOf($title))));
        $styles = $this->client->styles($this->range($title, "A{$from}:{$last}{$from}"));
        $formats = [];

        foreach ($styles[0]['values'] ?? [] as $cell) {
            $format = is_array($cell) && is_array($cell['userEnteredFormat'] ?? null) ? $cell['userEnteredFormat'] : [];
            $formats[] = $format === [] ? (object) [] : ['userEnteredFormat' => $format];
        }

        if ($formats !== []) {
            $this->client->writeStyles($title, $to - 1, 0, [['values' => $formats]]);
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
            $layout = $this->layout($title);
            $data['analista'] = $layout->analyst((string) $data['analista']);
            $data['sucursal'] = $layout->branch((string) $data['sucursal']);
            $row = $this->locate($title, $data['key'], $known?->sheet_title === $title ? $known->row_number : null, (string) $data['cliente'], SheetRow::serial($data['date']));

            if ($row !== null) {
                $plan[] = [...$base, 'tab' => $title, 'action' => $layout->misplaced($row) ? 'reubicar en su bloque ('.$data['analista'].')' : 'ya está', 'row' => $row];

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
                $day = SheetRow::serial($data['date']);
                $row = $layout->placeholder($day, $data['analista'], $data['sucursal'], $this->planned[$title] ?? []);

                if ($row !== null) {
                    $this->planned[$title][] = $row;
                    $action = 'fila preparada de '.$data['analista'];
                } else {
                    $after = $layout->anchor($day, $data['analista'], $data['sucursal']);
                    $action = $after !== null ? "insertar tras la fila {$after} ({$data['analista']})" : 'nueva al final';
                }
            }

            $plan[] = [...$base, 'tab' => $title, 'action' => $action, 'row' => $row];
        }

        return $plan;
    }

    /**
     * Empties the «ID CHATMANAGER» column the app added to each tab
     * (header and keys); the rows stay where they are.
     *
     * @return array<string, int> tab => cells emptied
     */
    public function removeKeyColumn(): array
    {
        $lock = Cache::lock('synology-sheets:'.$this->client->spreadsheetId(), self::LOCK_SECONDS);
        $lock->block(120);

        try {
            $this->tabs = null;
            $removed = [];

            foreach ($this->tabs() as $title => $tab) {
                $headers = $this->client->values($this->range($title, 'A1:'.self::HEADER_WIDTH.'1'))[0] ?? [];
                $index = null;

                foreach ($headers as $i => $header) {
                    if (is_scalar($header) && SheetRow::headerKey((string) $header) === SheetRow::headerKey(SheetRow::KEY_HEADER)) {
                        $index = $i;
                    }
                }

                if ($index === null) {
                    continue;
                }

                $column = SheetRow::columnLetter($index);
                $rows = max(1, $tab['rowCount']);

                for ($from = 1; $from <= $rows; $from += 2000) {
                    $to = min($rows, $from + 1999);
                    $this->client->write($this->range($title, "{$column}{$from}:{$column}{$to}"), array_fill(0, $to - $from + 1, [null]));
                }

                // The API ignores empty writes: the column (only the app's) is deleted.
                $header = $this->client->values($this->range($title, "{$column}1"))[0][0] ?? null;

                if (is_scalar($header) && trim((string) $header) !== '') {
                    $this->client->deleteDimension($tab['sheetId'], 'COLUMNS', $index, $index + 1);
                }

                $removed[$title] = $rows;
            }

            return $removed;
        } finally {
            $lock->release();
        }
    }

    /**
     * Where each request of a conversation is and where it would go: for
     * checking the placement without writing.
     *
     * @return list<array<string, string|int|null>>
     */
    public function search(string $client): array
    {
        $this->tabs = null;
        $this->layouts = [];
        $this->keys = [];
        $wanted = self::person($client);
        $lines = [];
        $written = SynologySheetRow::query()->distinct()->pluck('sheet_title')->all();

        foreach (array_intersect(array_keys($this->tabs()), $written) as $title) {
            $layout = $this->layout($title);

            foreach ($layout->find($wanted) as $row) {
                $cells = (array) $layout->row($row);
                $day = $cells['day'] ?? null;
                $block = $day === null ? null : $layout->block((int) $day);
                $lines[] = [
                    'pestaña' => $title,
                    'fila' => $row,
                    'cliente' => $cells['client'] ?? '',
                    'fecha leída' => $day === null ? '(no se pudo leer)' : (new \DateTimeImmutable('1899-12-30'))->modify('+'.$day.' days')->format('d/m/Y'),
                    'sucursal' => $cells['branch'] ?? '',
                    'analista' => trim((string) ($cells['analyst'] ?? '')),
                    'bloque del día' => $block === null ? '-' : $block[0].'-'.$block[1],
                    'fuera de bloque' => $layout->misplaced($row) ? 'sí' : 'no',
                    'registrada por la app' => ($cells['key'] ?? '') !== '' ? $cells['key'] : 'no',
                ];
            }

            $lines[] = ['pestaña' => $title, 'fila' => 'filas leídas: '.($this->tabs()[$title]['rowCount'] ?? 0)] + array_fill_keys(['cliente', 'fecha leída', 'sucursal', 'analista', 'bloque del día', 'fuera de bloque', 'registrada por la app'], '');
        }

        return $lines;
    }

    /**
     * @return list<array<string, string|int|null>>
     */
    public function explain(int $conversationId): array
    {
        $tracked = SynologySheetRow::query()->where('conversation_id', $conversationId)->get()->keyBy('row_key');
        $lines = [];

        foreach ($this->rows->for(Conversation::query()->find($conversationId)) ?? [] as $data) {
            $title = SheetMonth::find(array_keys($this->tabs()), SheetMonth::title($data['date']));

            if ($title === null) {
                continue;
            }

            $layout = $this->layout($title);
            $analyst = $layout->analyst((string) $data['analista']);
            $branch = $layout->branch((string) $data['sucursal']);
            $day = SheetRow::serial($data['date']);
            $known = $tracked->get($data['key']);

            $lines[] = [
                'solicitud' => $data['key'],
                'cliente' => $data['cliente'],
                'fecha' => $data['date']->format('d/m/Y'),
                'analista app' => (string) $data['analista'],
                'analista hoja' => $analyst,
                'sucursal hoja' => $branch,
                'fila actual' => $known?->row_number,
                'fuera de bloque' => $known !== null && $layout->misplaced($known->row_number) ? 'sí' : 'no',
                'fila preparada' => $layout->placeholder($day, $analyst, $branch),
                'insertar tras' => $layout->anchor($day, $analyst, $branch),
            ];
        }

        return $lines;
    }

    /**
     * Deletes the copies left at the end of a tab: rows away from their
     * day's block whose client is already written inside it.
     *
     * @return array<string, list<int>> tab => rows deleted
     */
    public function removeStrays(): array
    {
        $lock = Cache::lock('synology-sheets:'.$this->client->spreadsheetId(), self::LOCK_SECONDS);
        $lock->block(120);

        try {
            $this->stale = true;
            $this->tabs = null;
            $this->layouts = [];
            $this->keys = [];
            $deleted = [];

            // Only the tabs ChatManager writes (never AGOSTO and the rest of the team's months).
            $written = SynologySheetRow::query()->distinct()->pluck('sheet_title')->all();

            foreach (array_intersect(array_keys($this->tabs()), $written) as $title) {
                try {
                    $strays = $this->layout($title)->strays();
                } catch (SheetsUnavailable) {
                    continue;
                }

                rsort($strays);

                foreach ($strays as $row) {
                    $this->client->deleteDimension($this->tabs()[$title]['sheetId'], 'ROWS', $row - 1, $row);
                    SynologySheetRow::query()->where('sheet_title', $title)->where('row_number', $row)->delete();
                    SynologySheetRow::query()->where('sheet_title', $title)->where('row_number', '>', $row)->decrement('row_number');
                }

                if ($strays !== []) {
                    $deleted[$title] = $strays;
                }
            }

            return $deleted;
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

        return $this->columns[$title] = $columns;
    }

    /**
     * The row holding that key: where it was last written if the key is
     * still there, else wherever it is now (sorted or filtered), or null.
     */
    private function locate(string $title, string $key, ?int $hint, ?string $client = null, ?int $day = null): ?int
    {
        $keys = $this->keysOf($title);
        $person = $client === null ? null : self::person($client);
        $manual = $person === null ? [] : $this->manualRowsOf($title);

        // Where it was last written, while that row still holds its client.
        if ($hint !== null && ($keys[$hint] ?? null) === $key
            && ($person === null || (isset($manual[$hint]) && self::sameName($manual[$hint][1], $person)))) {
            return $hint;
        }

        // The team moved it (inserted or sorted rows): its client that day, in a row no other request holds.
        foreach ($manual as $row => [$date, $name]) {
            if ($row > 1 && $date === $day && self::sameName($name, (string) $person) && in_array($keys[$row] ?? $key, [$key], true)) {
                $old = array_search($key, $keys, true);

                if ($old !== false) {
                    unset($this->keys[$title][$old]);
                }

                $this->keys[$title][$row] = $key;

                return $row;
            }
        }

        return null;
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
        // Kept in ChatManager, not in the sheet (the team did not want an extra column).
        return $this->keys[$title] ??= SynologySheetRow::query()->where('sheet_title', $title)->pluck('row_key', 'row_number')
            ->mapWithKeys(fn (string $key, int|string $row): array => [(int) $row => $key])->all();
    }

    /**
     * The layout of a tab: FECHA, SUCURSAL, NOMBRE DEL CLIENTE, ANALISTA and
     * the key of every row, in one read.
     */
    private function layout(string $title, bool $fresh = false): SheetLayout
    {
        if (! $fresh && isset($this->layouts[$title])) {
            return $this->layouts[$title];
        }

        $columns = $this->columnsOf($title);
        $wanted = ['day' => 'FECHA', 'branch' => 'SUCURSAL', 'client' => 'NOMBREDELCLIENTE', 'analyst' => 'ANALISTA'];
        $keys = $this->keysOf($title);
        $indexes = array_filter(array_map(fn (string $header): ?int => $columns[$header] ?? null, $wanted), fn (?int $index): bool => $index !== null);
        $rows = max(2, $this->tabs()[$title]['rowCount'] ?? 2);
        $grid = [];

        foreach ($this->client->values($this->range($title, 'A2:'.SheetRow::columnLetter(max($indexes)).$rows)) as $offset => $cells) {
            $cells = is_array($cells) ? $cells : [];
            $text = fn (string $field): string => isset($indexes[$field]) && is_scalar($cells[$indexes[$field]] ?? null) ? trim((string) $cells[$indexes[$field]]) : '';

            $grid[$offset + 2] = [
                'day' => isset($indexes['day']) ? self::daySerial($cells[$indexes['day']] ?? null) : null,
                'branch' => $text('branch'),
                'client' => self::person($text('client')),
                'analyst' => isset($indexes['analyst']) && is_scalar($cells[$indexes['analyst']] ?? null) && trim((string) $cells[$indexes['analyst']]) !== '' ? (string) $cells[$indexes['analyst']] : '',
                'key' => $keys[$offset + 2] ?? '',
            ];
        }

        $aliases = [];

        foreach ((array) config('synology_sheets.analysts', []) as $app => $sheet) {
            $aliases[SheetLayout::name((string) $app)] = (string) $sheet;
        }

        return $this->layouts[$title] = new SheetLayout($grid, $aliases);
    }

    /**
     * Where a new request goes: an empty row the team prepared for its day,
     * branch and analyst («prepared»); else a row inserted right after her
     * last one that day, with its color («inserted»); else, when the tab
     * has nothing of that day, the first empty row at the end («end»).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: string}
     */
    private function place(string $title, array $data): array
    {
        $layout = $this->layout($title);
        $day = SheetRow::serial($data['date']);
        $analyst = (string) $data['analista'];
        $branch = (string) $data['sucursal'];

        $prepared = $layout->placeholder($day, $analyst, $branch);

        if ($prepared !== null) {
            return [$prepared, 'prepared'];
        }

        $after = $layout->anchor($day, $analyst, $branch);

        if ($after !== null) {
            $tab = $this->tabs()[$title];
            // inheritFromBefore: the new row takes the format and color of $after.
            $this->client->insertRows($tab['sheetId'], $after, $after + 1);
            $this->tabs[$title]['rowCount'] = $tab['rowCount'] + 1;
            // Synology does not inherit it: the new row gets the format of the row above (her color, date and money formats).
            $this->copyRowFormat($title, $after, $after + 1);

            SynologySheetRow::query()->where('sheet_title', $title)->where('row_number', '>', $after)->increment('row_number');
            unset($this->keys[$title], $this->manual[$title], $this->lastRow[$title], $this->layouts[$title]);

            return [$after + 1, 'inserted'];
        }

        $row = $this->nextRow($title);
        $this->format($title, $row);

        return [$row, 'end'];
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

    /**
     * The client of a completed request was corrected in ChatManager (not
     * another request reusing it): its row is updated in place on the next
     * sync. Only a conversation without sub-requests has a single row.
     */
    public static function clientCorrected(int $conversationId, string $previous): void
    {
        $row = SynologySheetRow::query()->where('row_key', 'CM-'.$conversationId.'-1')->first();
        $name = self::person($previous);

        if ($row !== null && $name !== '') {
            $row->update(['notes' => [...($row->notes ?? []), self::RENAME_NOTE => $name]]);
        }
    }

    /**
     * Whether ChatManager now has another client for a row it wrote: what it
     * last wrote there (kept since this was added) is a different name, not
     * a typo apart. What the team typed in the sheet does not count: a row
     * they emptied or typed over is handled by sync() as before.
     */
    private static function otherClient(SynologySheetRow $known, string $client): bool
    {
        $written = $known->notes[self::CLIENT_NOTE] ?? null;

        return is_string($written) && $written !== '' && ! self::sameName($written, self::person($client));
    }

    /**
     * Leaves a row to the client it holds: its record is kept under
     * «{key}~{id}» (same conversation, tab and row), so the row stays taken
     * (never a prepared row for another request) and is never updated,
     * moved nor emptied by this conversation again.
     */
    private function detach(SynologySheetRow $known): void
    {
        $known->update(['row_key' => $known->row_key.self::DETACHED.$known->id]);
        unset($this->keys[$known->sheet_title], $this->layouts[$known->sheet_title]);
    }

    /**
     * The row about to be written holds no client, or this one: read from
     * the sheet right then, so a stale read or an insert that did not land
     * never makes the app write over another client's record.
     */
    private function ensureFree(string $title, int $row, string $client, ?string $previous = null): void
    {
        $column = SheetRow::columnLetter($this->columnsOf($title)['NOMBREDELCLIENTE']);
        $cell = $this->client->values($this->range($title, $column.$row))[0][0] ?? null;
        $current = is_scalar($cell) ? self::person((string) $cell) : '';

        if ($current !== '' && ! self::sameName($current, self::person($client)) && ! ($previous !== null && self::sameName($current, $previous))) {
            $this->stale = true;

            throw new SheetsUnavailable("La fila {$row} de «{$title}» ya tiene otro cliente; no se sobrescribe y se reintenta.");
        }
    }

    private function verify(string $title, int $row, string $client): void
    {
        $column = SheetRow::columnLetter($this->columnsOf($title)['NOMBREDELCLIENTE']);
        $cells = $this->client->values($this->range($title, $column.$row))[0] ?? [];

        if (! self::sameName(self::person((string) ($cells[0] ?? '')), self::person($client))) {
            throw new SheetsUnavailable("La fila {$row} de «{$title}» no quedó escrita; se reintenta.");
        }
    }

    /**
     * Empties the request's row (only the app's columns). A row the app
     * added itself away from its day's block ($whole) is deleted instead
     * when the sheet keeps the old values (the API ignores empty writes).
     */
    private function clear(string $title, string $key, int $hint, bool $whole = false): void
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
                $cells[$columns[$header]] = null;
            }
        }

        foreach (SheetRow::runs($cells) as $start => $run) {
            $from = SheetRow::columnLetter($start);
            $to = SheetRow::columnLetter($start + count($run) - 1);
            $this->client->write($this->range($title, "{$from}{$row}:{$to}{$row}"), [$run]);
        }

        $client = $this->client->values($this->range($title, SheetRow::columnLetter($columns['NOMBREDELCLIENTE']).$row))[0][0] ?? null;

        if (is_scalar($client) && trim((string) $client) !== '') {
            if (! $whole) {
                throw new SheetsUnavailable("La fila {$row} de «{$title}» no se pudo vaciar; se reintenta.");
            }

            $this->client->deleteDimension($this->tabs()[$title]['sheetId'], 'ROWS', $row - 1, $row);
            $this->tabs[$title]['rowCount']--;
            SynologySheetRow::query()->where('row_key', $key)->delete();
            SynologySheetRow::query()->where('sheet_title', $title)->where('row_number', '>', $row)->decrement('row_number');
            unset($this->keys[$title], $this->manual[$title], $this->lastRow[$title], $this->layouts[$title]);

            return;
        }

        unset($this->keys[$title][$row], $this->manual[$title][$row], $this->layouts[$title]);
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
