<?php

namespace App\Services\SynologySheets;

use App\Jobs\SyncRequestToSheet;
use App\Models\SynologySheetSync;
use Throwable;

/**
 * Marks a conversation as due for «ATENCION A SOLICITUDES» and queues its
 * write once the transaction that changed it commits. The state row is what
 * guarantees the write: a job lost with a worker, or one that failed while
 * the NAS was down, is queued again by `sheets:sync`.
 */
class SheetSyncQueue
{
    public function enabled(): bool
    {
        return (bool) config('synology_sheets.enabled');
    }

    public function request(int $conversationId): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            SynologySheetSync::query()->updateOrCreate(
                ['conversation_id' => $conversationId],
                ['state' => SynologySheetSync::PENDING, 'requested_at' => now(), 'next_attempt_at' => now()],
            );

            SyncRequestToSheet::dispatch($conversationId)->afterCommit();
        } catch (Throwable $exception) {
            // Never in the way of completing a request: sheets:sync catches up.
            report($exception);
        }
    }
}
