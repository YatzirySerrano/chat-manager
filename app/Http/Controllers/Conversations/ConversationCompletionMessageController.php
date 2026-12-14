<?php

namespace App\Http\Controllers\Conversations;

use App\Enums\ConversationOutcome;
use App\Http\Requests\Conversations\CloseConversationRequest;
use App\Models\Conversation;
use App\Models\QuickReply;
use App\Models\User;
use App\Policies\ConversationPolicy;
use App\Services\Conversations\CompletionMessage;
use App\Services\Conversations\ConversationLifecycle;
use App\Services\Conversations\RequestOutcomeSuggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Mensaje al asesor» of the completion form: the quick replies marked
 * «Usar al completar solicitud», the one that fits the result and
 * type chosen, and its text filled with what the form holds so far.
 */
class ConversationCompletionMessageController extends ConversationOperationController
{
    public function __invoke(Request $request, Conversation $conversation, CompletionMessage $message, ConversationPolicy $policy, RequestOutcomeSuggestions $suggestions): JsonResponse
    {
        $this->ensureVisible($conversation);

        /** @var User $actor */
        $actor = $request->user();

        if (! $policy->permits($actor, 'close', $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        $input = $request->validate([
            'quick_reply_id' => ['nullable', 'integer'],
            'outcome' => ['nullable', 'string', Rule::enum(ConversationOutcome::class)],
            'fields' => ['nullable', 'array'],
            'fields.*' => ['nullable', 'string', 'max:255'],
        ]);

        $outcome = isset($input['outcome']) ? ConversationOutcome::from($input['outcome']) : null;
        $fields = array_intersect_key($input['fields'] ?? [], array_flip([...CloseConversationRequest::FORM_FIELDS, 'monto_autorizado']));
        $options = $message->options($actor, $conversation);

        $chosen = isset($input['quick_reply_id'])
            ? $options->first(fn (QuickReply $reply): bool => $reply->id === (int) $input['quick_reply_id'])
            : $message->suggest($options, $outcome, $fields['tipo'] ?? null);

        return response()->json([
            'options' => $options->map(fn (QuickReply $reply): array => [
                'id' => $reply->id,
                'title' => $reply->title,
                'shortcut' => $reply->shortcut,
                'outcome' => $reply->completion_outcome?->value,
                'types' => $reply->completion_types ?? [],
            ])->values(),
            'selected_id' => $chosen?->id,
            // Never empty: without a marked reply the system's standard text, which is what it sends.
            'text' => $chosen instanceof QuickReply ? $message->render($chosen, $actor, $conversation, $fields) : $message->standard($conversation, $outcome, $fields),
            // The result was already sent in the chat («Se autoriza …»): no need to send it again.
            'already_sent' => ($suggestions->for($conversation)['source'] ?? null) === 'message',
        ]);
    }
}
