<?php

namespace App\Jobs;

use App\Models\SynologySheetSync;
use App\Services\SynologySheets\RequestSheetSync;
use App\Services\SynologySheets\SheetsUnavailable;
use App\Support\Queues;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one conversation's requests to «ATENCION A SOLICITUDES» on its own
 * queue (sheets), so a slow or absent NAS never delays messages.
 *
 * The database is the source of truth: the job reads the conversation as it
 * is now, so a later change only needs another run. One per conversation
 * waits at a time (unique until it starts: a change while it runs queues the
 * next). A failure leaves the state row «failed» with when to try again
 * (backoff up to an hour); `sheets:sync` queues it then. Nothing reaches
 * failed_jobs, and logs carry the conversation id only, never client data.
 */
class SyncRequestToSheet implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $conversationId)
    {
        $this->onQueue(Queues::name(Queues::SHEETS));
    }

    public function uniqueId(): string
    {
        return (string) $this->conversationId;
    }

    public function handle(RequestSheetSync $sheet): void
    {
        if (! config('synology_sheets.enabled')) {
            return;
        }

        $state = SynologySheetSync::query()->where('conversation_id', $this->conversationId)->first();
        $started = now();

        try {
            $sheet->sync($this->conversationId);
        } catch (Throwable $exception) {
            $attempts = ($state?->attempts ?? 0) + 1;
            $message = $exception instanceof SheetsUnavailable
                ? $exception->getMessage()
                : 'Error inesperado ('.class_basename($exception).').';

            SynologySheetSync::query()->updateOrCreate(['conversation_id' => $this->conversationId], [
                'state' => SynologySheetSync::FAILED,
                'attempts' => $attempts,
                'last_error' => mb_substr($message, 0, 500),
                'next_attempt_at' => now()->addSeconds(min(3600, 30 * (2 ** min($attempts - 1, 7)))),
            ]);

            Log::warning('Hoja de Synology: no se escribió la solicitud.', [
                'conversation_id' => $this->conversationId,
                'attempt' => $attempts,
                'error' => $message,
            ]);

            if (! $exception instanceof SheetsUnavailable) {
                report($exception);
            }

            return;
        }

        // A change that arrived while this ran keeps it pending (its own job is queued).
        SynologySheetSync::query()
            ->where('conversation_id', $this->conversationId)
            ->where(fn ($query) => $query->whereNull('requested_at')->orWhere('requested_at', '<=', $started))
            ->update(['state' => SynologySheetSync::SYNCED, 'attempts' => 0, 'last_error' => null, 'next_attempt_at' => null, 'synced_at' => now(), 'updated_at' => now()]);
    }
}
