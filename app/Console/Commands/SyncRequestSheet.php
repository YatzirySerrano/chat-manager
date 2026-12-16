<?php

namespace App\Console\Commands;

use App\Jobs\SyncRequestToSheet;
use App\Models\Conversation;
use App\Models\SynologySheetRow;
use App\Models\SynologySheetSync;
use App\Services\SynologySheets\RequestSheetSync;
use App\Services\SynologySheets\SheetSyncQueue;
use App\Services\SynologySheets\SpreadsheetClient;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * «ATENCION A SOLICITUDES» in Synology Spreadsheet (config/synology_sheets.php):
 *
 * - no option (scheduler, every five minutes): queues the conversations
 *   whose write is due: failed ones once their backoff elapsed, pending ones
 *   whose job was lost;
 * - --status: the figures and the last errors, nothing changes;
 * - --check: logs in and lists the tabs of the document (reads only);
 * - --conversation=ID: writes that conversation now, here (no queue);
 * - --since=Y-m-d: queues every completed request since that day (catch up
 *   after enabling it; never before synology_sheets.since).
 */
class SyncRequestSheet extends Command
{
    protected $signature = 'sheets:sync
        {--status : Only print the figures}
        {--check : Log in and list the tabs of the document}
        {--conversation= : Write this conversation now}
        {--since= : Queue every request completed since this day (Y-m-d)}
        {--preview : With --since, only show what would be written (nothing is written)}
        {--now : With --since, write right here, without the queue}
        {--buscar= : List every row of that client in the tabs the app writes, as the API reads them (writes nothing)}
        {--donde= : Show where the requests of that conversation are and would go (writes nothing)}
        {--formato= : Give the rows of that conversation the format of the row above (writes formats only)}
        {--reparar-tula : Vista previa del arreglo de OLGA/OXIRIS 15/12 Tula (no escribe nada)}
        {--aplicar : Con --reparar-tula, aplica el arreglo}
        {--limpiar : Delete the copies left at the end of a tab (client already in the block of its day)}
        {--quitar-id : Empty the «ID CHATMANAGER» column the app added to each tab}';

    protected $description = 'Write the completed requests to the Synology sheet «ATENCION A SOLICITUDES»';

    public function handle(SheetSyncQueue $queue, SpreadsheetClient $client, RequestSheetSync $sheet): int
    {
        if ($this->option('status')) {
            return $this->status();
        }

        if (! $queue->enabled()) {
            $this->warn('La hoja de Synology está apagada (SYNOLOGY_SHEETS_ENABLED=false).');

            return self::SUCCESS;
        }

        if (is_string($name = $this->option('buscar')) && $name !== '') {
            $lines = $sheet->search($name);
            $this->table(array_keys($lines[0] ?? ['resultado' => '']), array_map('array_values', $lines));

            return self::SUCCESS;
        }

        if (is_string($where = $this->option('donde')) && $where !== '') {
            $lines = $sheet->explain((int) $where);

            if ($lines === []) {
                $this->warn('Esa conversación no tiene solicitudes para la hoja.');
            } else {
                $this->table(array_keys($lines[0]), array_map('array_values', $lines));
            }

            return self::SUCCESS;
        }

        if ($this->option('reparar-tula')) {
            foreach ($sheet->repairTulaBlock((bool) $this->option('aplicar')) as $line) {
                $this->line($line);
            }

            return self::SUCCESS;
        }

        if (is_string($format = $this->option('formato')) && $format !== '') {
            try {
                foreach ($sheet->copyFormat((int) $format) as $line) {
                    $this->line($line);
                }
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        if ($this->option('limpiar')) {
            try {
                $deleted = $sheet->removeStrays();

                foreach ($deleted as $title => $rows) {
                    $this->line("«{$title}»: borradas ".count($rows).' filas sobrantes ('.implode(', ', array_reverse($rows)).').');
                }

                $this->info($deleted === [] ? 'No hay filas sobrantes.' : 'Listo.');
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        if ($this->option('quitar-id')) {
            try {
                foreach ($sheet->removeKeyColumn() as $title => $rows) {
                    $this->line("«{$title}»: columna ID CHATMANAGER vaciada ({$rows} filas).");
                }
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        if ($this->option('check')) {
            try {
                $client->login();
                $this->info('Sesión iniciada en la API de Synology.');
                $this->table(['Pestaña', 'Filas'], array_map(
                    fn (string $title, array $tab): array => [$title, $tab['rowCount']],
                    array_keys($tabs = $sheet->tabs()),
                    $tabs,
                ));
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        if (is_string($id = $this->option('conversation')) && $id !== '') {
            try {
                $result = $sheet->sync((int) $id);
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->info($result === null
                ? 'Nada que escribir: la solicitud no está completada (o es anterior a SYNOLOGY_SHEETS_SINCE).'
                : "Escritas: {$result['written']}, sin cambios: {$result['unchanged']}, vaciadas: {$result['cleared']}.");

            return self::SUCCESS;
        }

        if (is_string($since = $this->option('since')) && $since !== '') {
            $from = CarbonImmutable::parse($since, (string) config('synology_sheets.timezone'))->startOfDay()->utc();

            if ($this->option('preview')) {
                return $this->preview($sheet, $from);
            }

            if ($this->option('now')) {
                $ids = Conversation::query()->whereNotNull('completed_at')->where('completed_at', '>=', $from)->orderBy('id')->pluck('id');
                $bar = $this->output->createProgressBar($ids->count());

                foreach ($ids as $id) {
                    // The job itself: same state rows and retries as the queue.
                    (new SyncRequestToSheet((int) $id))->handle($sheet);
                    $bar->advance();
                }

                $bar->finish();
                $this->newLine();

                return $this->status();
            }
            $count = 0;

            Conversation::query()->whereNotNull('completed_at')->where('completed_at', '>=', $from)
                ->select('id')->orderBy('id')
                ->chunkById(500, function ($conversations) use ($queue, &$count): void {
                    foreach ($conversations as $conversation) {
                        $queue->request($conversation->id);
                        $count++;
                    }
                });

            $this->info("Solicitudes en cola para la hoja: {$count}.");

            return self::SUCCESS;
        }

        $due = SynologySheetSync::query()
            ->where(fn ($query) => $query
                ->where(fn ($failed) => $failed->where('state', SynologySheetSync::FAILED)->where('next_attempt_at', '<=', now()))
                ->orWhere(fn ($lost) => $lost->where('state', SynologySheetSync::PENDING)->where('updated_at', '<=', now()->subMinutes(10))))
            ->orderBy('next_attempt_at')
            ->limit(200)
            ->pluck('conversation_id');

        foreach ($due as $conversationId) {
            SyncRequestToSheet::dispatch((int) $conversationId);
        }

        if ($due->isNotEmpty()) {
            $this->info("Solicitudes que vuelven a intentarse en la hoja: {$due->count()}.");
        }

        return self::SUCCESS;
    }

    /**
     * Per completed request since $from: already in the sheet, a row typed
     * by hand that would be taken (same client and date) or a new row.
     */
    private function preview(RequestSheetSync $sheet, CarbonImmutable $from): int
    {
        $totals = ['ya está' => 0, 'reubicar en su bloque' => 0, 'tomar fila' => 0, 'fila preparada' => 0, 'insertar en su bloque' => 0, 'nueva al final' => 0, 'nueva pestaña' => 0, 'no se escribe: ya está ese cliente ese día' => 0, 'no se escribe: cliente inválido' => 0];
        $listed = [];

        try {
            Conversation::query()->whereNotNull('completed_at')->where('completed_at', '>=', $from)
                ->select('id')->orderBy('id')
                ->chunkById(200, function ($conversations) use ($sheet, &$totals, &$listed): void {
                    foreach ($conversations as $conversation) {
                        foreach ($sheet->preview($conversation->id) as $row) {
                            $group = match (true) {
                                str_starts_with($row['action'], 'reubicar') => 'reubicar en su bloque',
                                str_starts_with($row['action'], 'fila preparada') => 'fila preparada',
                                str_starts_with($row['action'], 'insertar') => 'insertar en su bloque',
                                default => $row['action'],
                            };
                            $totals[$group] = ($totals[$group] ?? 0) + 1;

                            if ($row['action'] !== 'ya está') {
                                $listed[] = [$conversation->id, $row['client'], $row['tab'], $row['action'], $row['row'] ?? ''];
                            }
                        }
                    }
                });
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($listed !== []) {
            $this->table(['Conversación', 'Cliente', 'Pestaña', 'Qué haría', 'Fila'], $listed);
        }

        $this->table(['Qué haría', 'Filas'], array_map(fn (string $action, int $count): array => [$action, $count], array_keys($totals), $totals));
        $this->line('Nada se escribió. «tomar fila»: ya la capturaron a mano (mismo cliente y fecha); se completa sin duplicarla.');

        return self::SUCCESS;
    }

    private function status(): int
    {
        $counts = SynologySheetSync::query()->selectRaw('state, COUNT(*) AS total')->groupBy('state')->pluck('total', 'state');

        $this->table(['Estado', 'Conversaciones'], [
            ['Escritas', (int) ($counts[SynologySheetSync::SYNCED] ?? 0)],
            ['Pendientes', (int) ($counts[SynologySheetSync::PENDING] ?? 0)],
            ['Con error', (int) ($counts[SynologySheetSync::FAILED] ?? 0)],
            ['Filas en la hoja', SynologySheetRow::query()->count()],
        ]);

        $last = SynologySheetSync::query()->whereNotNull('synced_at')->max('synced_at');
        $this->line('Última escritura: '.($last ?? 'nunca'));

        $failed = SynologySheetSync::query()->where('state', SynologySheetSync::FAILED)->latest('updated_at')->limit(10)->get();

        if ($failed->isNotEmpty()) {
            $this->table(['Conversación', 'Intentos', 'Error', 'Siguiente intento'], $failed->map(fn (SynologySheetSync $sync): array => [
                $sync->conversation_id, $sync->attempts, $sync->last_error, $sync->next_attempt_at?->toDateTimeString(),
            ])->all());
        }

        return self::SUCCESS;
    }
}
