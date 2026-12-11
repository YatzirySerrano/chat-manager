<?php

namespace App\Providers;

use App\Models\Conversation;
use App\Models\ConversationRequest;
use App\Services\SynologySheets\SheetSyncQueue;
use Illuminate\Support\ServiceProvider;

/**
 * «ATENCION A SOLICITUDES» in Synology Spreadsheet: a request completed,
 * corrected, split, reopened or marked «No es solicitud» queues its write to
 * the sheet (SheetSyncQueue), from wherever it changed. Only the changes
 * that alter what the sheet shows count; a new message on an open
 * conversation does not.
 */
class SynologySheetsServiceProvider extends ServiceProvider
{
    /** Columns of a conversation the sheet reads. */
    private const WATCHED = ['completed_at', 'outcome', 'outcome_amount', 'outcome_at', 'request_fields', 'not_request_at', 'merged_at', 'closed_by_user_id', 'contact_id'];

    public function boot(): void
    {
        if (! config('synology_sheets.enabled')) {
            return;
        }

        Conversation::saved(function (Conversation $conversation): void {
            if (! $conversation->wasChanged(self::WATCHED)) {
                return;
            }

            // Open requests capture data all the time: only a completed one (or one just reopened or discarded) matters.
            if ($conversation->completed_at !== null || $conversation->wasChanged(['completed_at', 'not_request_at', 'merged_at'])) {
                app(SheetSyncQueue::class)->request($conversation->id);
            }
        });

        $split = fn (ConversationRequest $request) => app(SheetSyncQueue::class)->request($request->conversation_id);
        ConversationRequest::saved($split);
        ConversationRequest::deleted($split);
    }
}
