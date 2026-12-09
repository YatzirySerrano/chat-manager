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
        {--since= : Queue every request completed since this day (Y-m-d)}';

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
