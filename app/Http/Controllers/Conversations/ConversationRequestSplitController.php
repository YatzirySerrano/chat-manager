<?php

namespace App\Http\Controllers\Conversations;

use App\Actions\Conversations\SaveConversationRequestSplit;
use App\Enums\ConversationOutcome;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\ConversationRequest;
use App\Models\Message;
use App\Models\User;
use App\Policies\ConversationPolicy;
use App\Services\Conversations\ConversationLifecycle;
use App\Services\PlatformSettings;
use App\Support\RequestFields\RequestFieldCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Aquí hay más de una solicitud»: when a field manager (volante) sent the
 * request template several times in one conversation, for different clients,
 * the analyst assigns the messages of each client and its credit result. The
 * conversation is split into its sub-requests (conversation_requests), which
 * the weekly volante report reads as separate rows.
 *
 * Authorized like recording the credit result (ConversationPolicy::permitsOutcome).
 */
class ConversationRequestSplitController extends ConversationOperationController
{
    public function edit(Request $request, Conversation $conversation, ConversationPolicy $policy): Response
    {
        $this->ensureVisible($conversation);

        /** @var User $actor */
        $actor = $request->user();

        if (! $policy->permitsOutcome($actor, $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        $conversation->loadMissing('contact:id,name');

        $messages = $conversation->messages()
            ->where('direction', MessageDirection::Inbound->value)
            ->where('type', MessageType::Text->value)
            ->orderBy('id')
            ->get(['id', 'body', 'created_at'])
            ->map(fn (Message $message): array => [
                'id' => $message->id,
                'at' => $message->created_at?->toIso8601String(),
                'body' => (string) $message->body,
            ])
            ->all();

        return Inertia::render('conversations/RequestSplit', [
            'conversation' => [
                'id' => $conversation->id,
                'folio' => (string) $conversation->id,
                'volante' => $conversation->contact->name,
                'completed_at' => $conversation->completed_at?->toIso8601String(),
            ],
            'messages' => $messages,
            'requests' => $conversation->creditRequests->map(fn (ConversationRequest $sub): array => $this->toGroup($sub))->all(),
            'typeOptions' => array_values(array_unique(array_values(RequestFieldCatalog::TYPES))),
            'outcomeOptions' => ConversationOutcome::options(),
        ]);
    }

    public function update(Request $request, Conversation $conversation, SaveConversationRequestSplit $action, ConversationPolicy $policy, PlatformSettings $settings): RedirectResponse
    {
        $this->ensureVisible($conversation);

        /** @var User $actor */
        $actor = $request->user();

        if (! $policy->permitsOutcome($actor, $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        $validated = $request->validate([
            'groups' => ['present', 'array', 'max:50'],
            'groups.*.client' => ['nullable', 'string', 'max:255'],
            'groups.*.branch' => ['nullable', 'string', 'max:255'],
            'groups.*.type' => ['nullable', 'string', 'max:255'],
            'groups.*.product' => ['nullable', 'string', 'max:255'],
            'groups.*.outcome' => ['nullable', Rule::in(array_map(fn (ConversationOutcome $o): string => $o->value, ConversationOutcome::cases()))],
            'groups.*.amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'groups.*.date' => ['nullable', 'date_format:Y-m-d'],
            'groups.*.message_ids' => ['nullable', 'array', 'max:500'],
            'groups.*.message_ids.*' => ['integer'],
        ], [], [
            'groups.*.client' => 'cliente',
            'groups.*.amount' => 'monto',
        ]);

        /** @var list<array<string, mixed>> $groups */
        $groups = array_values($validated['groups'] ?? []);
        $timezone = (string) $settings->get('general.timezone', config('app.timezone', 'UTC'));

        $saved = $action->handle($conversation, $actor, $groups, $timezone);

        $message = $saved === 0
            ? 'Se quitó la división: la conversación vuelve a ser una sola solicitud.'
            : 'Se guardó la división en '.$saved.' '.($saved === 1 ? 'solicitud' : 'solicitudes').'.';

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return redirect()->route('conversations.show', $conversation->id);
    }

    /**
     * An existing sub-request as the editor's group shape.
     *
     * @return array<string, mixed>
     */
    private function toGroup(ConversationRequest $sub): array
    {
        $fields = RequestFieldCatalog::values($sub->request_fields);

        return [
            'client' => $fields['cliente'] ?? '',
            'branch' => $fields['sucursal'] ?? '',
            'type' => $fields['tipo'] ?? '',
            'product' => $fields['producto'] ?? '',
            'outcome' => $sub->outcome?->value,
            'amount' => $sub->outcome_amount !== null ? (string) $sub->outcome_amount : '',
            'date' => $sub->outcome_at?->toDateString(),
            'message_ids' => array_map('intval', $sub->message_ids ?? []),
        ];
    }
}
