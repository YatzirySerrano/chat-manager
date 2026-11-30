<?php

namespace App\Http\Controllers\Conversations;

use App\Actions\Conversations\RecordRequestReprocess;
use App\Enums\ReprocessCause;
use App\Models\Conversation;
use App\Models\RequestReprocess;
use App\Models\User;
use App\Policies\ConversationPolicy;
use App\Services\Conversations\ConversationLifecycle;
use App\Support\ProtectedAccounts;
use App\Support\SaveToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Registrar reproceso» on a request (Mesa de Control): the rework with its
 * cause, and its undo. Feeds the FPY and the reprocess rate of the boards.
 */
class ConversationReprocessController extends ConversationOperationController
{
    public function store(Request $request, Conversation $conversation, RecordRequestReprocess $record, ConversationPolicy $policy): RedirectResponse
    {
        $this->ensureVisible($conversation);

        /** @var User $actor */
        $actor = $request->user();

        // Permission before validation: a refusal is a 403, never a 422.
        if (! $policy->recordReprocess($actor, $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        $validated = $request->validate([
            'cause' => ['required', Rule::enum(ReprocessCause::class)],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], ['cause' => 'causa', 'note' => 'nota']);

        $cause = ReprocessCause::from((string) $validated['cause']);
        $record->handle($conversation, $actor, $cause, $validated['note'] ?? null);

        SaveToast::flash(true, "Reproceso registrado (causa: {$cause->label()}).");

        return back();
    }

    public function destroy(Request $request, Conversation $conversation, RequestReprocess $reprocess, RecordRequestReprocess $record, ConversationPolicy $policy): RedirectResponse
    {
        $this->ensureVisible($conversation);
        abort_unless($reprocess->conversation_id === $conversation->id, 404);

        /** @var User $actor */
        $actor = $request->user();

        if (! $policy->recordReprocess($actor, $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        $record->undo($conversation, $reprocess, $actor);

        SaveToast::flash(true, 'Reproceso eliminado.');

        return back();
    }

    /**
     * The reworks of a request, newest first, as the details panel lists
     * them.
     *
     * @return list<array{id: int, cause: string, cause_label: string, note: string|null, author: string|null, created_at: string|null}>
     */
    public static function items(Conversation $conversation, User $viewer): array
    {
        $accounts = app(ProtectedAccounts::class);

        return array_values($conversation->reprocesses()
            ->with('author:id,name')
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (RequestReprocess $reprocess): array => [
                'id' => $reprocess->id,
                'cause' => $reprocess->cause->value,
                'cause_label' => $reprocess->cause->label(),
                'note' => $reprocess->note,
                'author' => $accounts->nameFor($reprocess->author, $viewer),
                'created_at' => $reprocess->created_at?->toIso8601String(),
            ])
            ->all());
    }
}
