<?php

namespace App\Actions\Conversations;

use App\Enums\AuditAction;
use App\Enums\ReprocessCause;
use App\Models\Conversation;
use App\Models\RequestReprocess;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Conversations\ConversationLifecycle;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * «Registrar reproceso» (Mesa de Control): a request had to be reworked,
 * for a cause (the analyst, the branch, the customer or a system). The
 * conversation row is locked and the actor authorized again with fresh
 * data (ConversationPolicy::recordReprocess()); it changes neither the
 * status nor the version (it is not an operational decision). Audited, and
 * undone the same way.
 */
class RecordRequestReprocess
{
    public function __construct(
        private ConversationLifecycle $lifecycle,
        private AuditLogger $audit,
    ) {}

    /**
     * @throws AuthorizationException
     */
    public function handle(Conversation $conversation, User $actor, ReprocessCause $cause, ?string $note = null): RequestReprocess
    {
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        return DB::transaction(function () use ($conversation, $actor, $cause, $note): RequestReprocess {
            $conversation = $this->authorize($conversation, $actor);

            $reprocess = new RequestReprocess;
            $reprocess->forceFill([
                'conversation_id' => $conversation->id,
                'cause' => $cause,
                'note' => $note,
                'user_id' => $actor->id,
                'created_at' => now(),
            ])->save();

            $this->audit->record(AuditAction::ConversationReprocessRecorded, $conversation, [
                'reprocess_id' => $reprocess->id,
                'cause' => $cause->value,
                'cause_label' => $cause->label(),
                'note' => $note,
            ], $actor);

            return $reprocess;
        });
    }

    /**
     * @throws AuthorizationException
     */
    public function undo(Conversation $conversation, RequestReprocess $reprocess, User $actor): void
    {
        DB::transaction(function () use ($conversation, $reprocess, $actor): void {
            $conversation = $this->authorize($conversation, $actor);
            $reprocess = RequestReprocess::query()->where('conversation_id', $conversation->id)->lockForUpdate()->findOrFail($reprocess->id);

            $reprocess->delete();

            $this->audit->record(AuditAction::ConversationReprocessRemoved, $conversation, [
                'reprocess_id' => $reprocess->id,
                'cause' => $reprocess->cause->value,
                'cause_label' => $reprocess->cause->label(),
                'note' => $reprocess->note,
                'recorded_by_user_id' => $reprocess->user_id,
                'recorded_at' => $reprocess->created_at?->toIso8601String(),
            ], $actor);
        });
    }

    private function authorize(Conversation $conversation, User $actor): Conversation
    {
        $conversation = $this->lifecycle->lock($conversation);
        $actor = $this->lifecycle->freshUser($actor->id, lock: false);

        if (Gate::forUser($actor)->denies('recordReprocess', $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        return $conversation;
    }
}
