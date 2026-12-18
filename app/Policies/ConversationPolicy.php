<?php

namespace App\Policies;

use App\Enums\ConnectionChannel;
use App\Enums\ConversationStatus;
use App\Enums\Permission;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Conversations\ConversationAccess;
use App\Services\Conversations\ConversationStateGuard;
use App\Services\Messaging\ConnectionModality;

/**
 * Authorization of the conversation engine. Every ability combines the
 * permission of the action with the reach rules of ConversationAccess
 * (scope, departments and assignment). Read abilities (view, viewHistory,
 * supervise) use the read reach, widened by read-only supervision; every
 * mutating ability uses the operational reach (canOperate()). Personal,
 * non-operational items of the viewer (contact alias, chat appearance) only
 * require view.
 *
 * Each operation has two halves: permits() (permission and reach, whatever
 * the state: refused, it is a 403) and ConversationStateGuard (whether the
 * conversation as it is now admits it: refused, it is a 409). The abilities
 * combine both, for the interface and background checks; the engine checks
 * them apart, under lock (ConversationLifecycle::authorize()).
 */
class ConversationPolicy
{
    /** @var array<int, bool> */
    private array $templateChannels = [];

    public function __construct(
        private ConversationAccess $access,
        private ConversationStateGuard $state,
    ) {}

    public function viewAny(User $actor): bool
    {
        return $actor->holdsPermission(Permission::ViewConversations);
    }

    public function view(User $actor, Conversation $conversation): bool
    {
        return $this->access->canView($actor, $conversation);
    }

    /**
     * Read only, to look up a request («Conversación completa», «Solicitudes
     * del contacto», the chat itself): what the actor sees plus, for whoever
     * attends conversations, those of their departments that a colleague
     * attends or that are closed. Never an operation.
     */
    public function consult(User $actor, Conversation $conversation): bool
    {
        return $this->access->canConsult($actor, $conversation);
    }

    /**
     * The operational timeline (assignments, transfers, closings): with the
     * history permission, or supervising (read-only) the viewer's reach.
     */
    public function viewHistory(User $actor, Conversation $conversation): bool
    {
        return $this->access->readsClosedConversations($actor) && $this->view($actor, $conversation);
    }

    public function accept(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'accept', $conversation) && $this->state->allows($actor, 'accept', $conversation);
    }

    public function assign(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'assign', $conversation) && $this->state->allows($actor, 'assign', $conversation);
    }

    /**
     * The responsible agent transfers their own conversation; users who can
     * assign transfer any conversation they see.
     */
    public function transfer(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'transfer', $conversation) && $this->state->allows($actor, 'transfer', $conversation);
    }

    public function release(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'release', $conversation) && $this->state->allows($actor, 'release', $conversation);
    }

    public function close(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'close', $conversation) && $this->state->allows($actor, 'close', $conversation);
    }

    /**
     * «No es solicitud» (a «gracias», an emoji, an «ok» after a finished
     * request): whoever could accept the conversation from its queue, or
     * whoever could close it (its responsible agent, or someone who assigns
     * within their reach). Taking it first is not needed, and the queue
     * rules (chronological order, «Necesita información», minimum wait)
     * never block it: it is not a request.
     */
    public function markNotRequest(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'markNotRequest', $conversation) && $this->state->allows($actor, 'markNotRequest', $conversation);
    }

    /**
     * «Deshacer» right after «No es solicitud» (UndoNotRequest::WINDOW_MINUTES):
     * who marked it, or someone who assigns within their reach.
     */
    public function undoNotRequest(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'undoNotRequest', $conversation) && $this->state->allows($actor, 'undoNotRequest', $conversation);
    }

    /**
     * «Corregir tamaño de la solicitud»: moving messages between this request
     * and the one next to it, or joining them (AdjustRequestBoundary). Only
     * for whoever manages conversations (assigns them, or supervises them)
     * within the operational reach, whatever their state: it is a correction
     * of the record, checked on both requests.
     */
    public function adjustBoundary(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'adjustBoundary', $conversation);
    }

    /**
     * Recording or correcting the credit result of a completed request
     * («Crédito aprobado» / «Rechazada»): permitsOutcome() and a request that
     * is still completed (closed as «Solicitud completada»).
     */
    public function recordOutcome(User $actor, Conversation $conversation): bool
    {
        return $conversation->status === ConversationStatus::Closed
            && $conversation->completed_at !== null
            && $this->permitsOutcome($actor, $conversation);
    }

    /**
     * Permission and reach of the result, whatever the state (a refusal is a
     * 403): the closing permission, and being who completed or attended it
     * (while they can still see it) or managing the conversation (assigning or
     * supervising it within the operational reach). Imported history has no
     * result.
     */
    public function permitsOutcome(User $actor, Conversation $conversation): bool
    {
        if ($conversation->isImported() || ! $actor->holdsPermission(Permission::CloseConversations) || ! $this->view($actor, $conversation)) {
            return false;
        }

        return ($conversation->closed_by_user_id !== null && $conversation->closed_by_user_id === $actor->id)
            || ($conversation->assigned_user_id !== null && $conversation->assigned_user_id === $actor->id)
            || (($actor->holdsPermission(Permission::AssignConversations) || $actor->holdsPermission(Permission::SuperviseConversations))
                && $this->operates($actor, $conversation));
    }

    /**
     * «Registrar reproceso» (Mesa de Control): a rework of the request with
     * its cause, and its undo. Whoever completed or attends it (while they
     * can still see it) or manages it (assigning or supervising it within the
     * operational reach). Never on imported history nor on a request absorbed
     * by the one next to it.
     */
    public function recordReprocess(User $actor, Conversation $conversation): bool
    {
        if ($conversation->isImported() || $conversation->isMerged() || ! $this->view($actor, $conversation)) {
            return false;
        }

        return ($conversation->closed_by_user_id !== null && $conversation->closed_by_user_id === $actor->id)
            || ($conversation->assigned_user_id !== null && $conversation->assigned_user_id === $actor->id)
            || (($actor->holdsPermission(Permission::AssignConversations) || $actor->holdsPermission(Permission::SuperviseConversations))
                && $this->operates($actor, $conversation));
    }

    /**
     * Correcting the resolution amounts («Monto autorizado», «Desembolso»,
     * «Cantidad a pagar») of a request already completed, a typo included:
     * whoever may record its result (recordOutcome), even when the closed
     * conversation no longer admits keeping the rest of its request data
     * (categorize). Never on imported history.
     */
    public function correctResolution(User $actor, Conversation $conversation): bool
    {
        return $this->recordOutcome($actor, $conversation);
    }

    public function reopen(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'reopen', $conversation) && $this->state->allows($actor, 'reopen', $conversation);
    }

    /**
     * «Reabrir» on imported history (Whaticket): the history stays read-only,
     * but whoever may reopen conversations continues with that customer in a
     * live conversation of the same connection (ContinueImportedConversation),
     * as long as the connection still exists.
     */
    public function continueImported(User $actor, Conversation $conversation): bool
    {
        if (! $conversation->isImported() || ! $actor->holdsPermission(Permission::ReopenConversations) || ! $this->view($actor, $conversation)) {
            return false;
        }

        $connection = $conversation->channelConnection;

        return $connection instanceof Connection && ! $connection->isDeleted();
    }

    public function addNote(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'addNote', $conversation);
    }

    /**
     * Tags classify the conversation: its responsible agent or whoever
     * manages conversations they see, with the tag assignment permission.
     */
    public function tag(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'tag', $conversation) && $this->state->allows($actor, 'tag', $conversation);
    }

    /**
     * Confirming a request as complete, or returning it to «Necesita
     * información»: the dedicated permission over a conversation within the
     * operational reach, while it is not closed.
     */
    public function confirmReadiness(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'confirmReadiness', $conversation) && $this->state->allows($actor, 'confirmReadiness', $conversation);
    }

    /**
     * The request category: its responsible agent, or whoever assigns
     * conversations or confirms requests within their reach.
     */
    public function categorize(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'categorize', $conversation) && $this->state->allows($actor, 'categorize', $conversation);
    }

    /**
     * Whether the actor may justify an exception to the queue rules when
     * taking or handing over this conversation. Never implied by a role
     * name: only the permission, on a conversation they could take or assign.
     */
    public function overrideQueueRules(User $actor, Conversation $conversation): bool
    {
        return $actor->holdsPermission(Permission::OverrideQueueRules)
            && ($this->permits($actor, 'accept', $conversation) || $this->permits($actor, 'assign', $conversation) || $this->permits($actor, 'transfer', $conversation));
    }

    /**
     * The responsible agent writes to the customer while attending; holders
     * of conversations.intervene too, within their reach, without taking it
     * (ConversationStateGuard).
     */
    /**
     * «Mensaje sobre esta solicitud»: a completed request is written to
     * again (a correction, a missing document) without reopening it, so
     * nobody reopens a finished request, or reuses it for another one, just
     * to send a message. The field manager's answer arrives as usual.
     */
    public function replyAboutRequest(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'replyAboutRequest', $conversation) && $this->state->allows($actor, 'replyAboutRequest', $conversation);
    }

    public function reply(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'reply', $conversation) && $this->state->allows($actor, 'reply', $conversation);
    }

    /**
     * Whether the actor holds the permission of the operation and reaches
     * the conversation operationally, whatever its current state. A refusal
     * here is a real authorization failure (403); with it granted, a state
     * that does not admit the operation is a conflict (409,
     * ConversationStateGuard). The abilities above combine both halves, so
     * the interface only offers what can be done right now. Notes are refused
     * on imported conversations too: they are follow-up of an attention, and
     * an imported conversation is a closed record that nobody attends.
     */
    public function permits(User $actor, string $ability, Conversation $conversation): bool
    {
        // Imported history is read-only for good: it is never accepted,
        // assigned, transferred, released, closed, reopened, tagged, noted
        // or answered (ConversationLifecycle::IMPORTED_MESSAGE).
        if ($conversation->isImported()) {
            return false;
        }

        return match ($ability) {
            'accept' => $this->permitsAccept($actor, $conversation),
            'assign' => $actor->holdsPermission(Permission::AssignConversations) && $this->operates($actor, $conversation),
            'transfer' => $actor->holdsPermission(Permission::TransferConversations) && $this->operates($actor, $conversation),
            'release' => ($actor->holdsPermission(Permission::ReplyConversations) || $actor->holdsPermission(Permission::AssignConversations))
                && $this->attendsOrOperates($actor, $conversation),
            'close' => $actor->holdsPermission(Permission::CloseConversations) && $this->attendsOrOperates($actor, $conversation),
            'markNotRequest' => $this->permitsAccept($actor, $conversation) || $this->permits($actor, 'close', $conversation),
            'undoNotRequest' => $this->permits($actor, 'markNotRequest', $conversation)
                && (($conversation->not_request_by_user_id !== null && $conversation->not_request_by_user_id === $actor->id)
                    || $actor->holdsPermission(Permission::AssignConversations)),
            'reopen' => $actor->holdsPermission(Permission::ReopenConversations) && $this->operates($actor, $conversation),
            'adjustBoundary' => ($actor->holdsPermission(Permission::AssignConversations) || $actor->holdsPermission(Permission::SuperviseConversations))
                && $this->operates($actor, $conversation),
            'addNote' => $actor->holdsPermission(Permission::AddConversationNotes) && $this->operates($actor, $conversation),
            'tag' => $actor->holdsPermission(Permission::AssignTags) && $this->operates($actor, $conversation),
            'confirmReadiness' => $actor->holdsPermission(Permission::ConfirmConversationReady) && $this->operates($actor, $conversation),
            'categorize' => ($actor->holdsPermission(Permission::ReplyConversations)
                || $actor->holdsPermission(Permission::AssignConversations)
                || $actor->holdsStoredPermission(Permission::ConfirmConversationReady))
                && $this->attendsOrOperates($actor, $conversation),
            'reply' => $actor->holdsPermission(Permission::ReplyConversations) && $this->attendsOrOperates($actor, $conversation),
            // A message about a completed request, without reopening it: whoever may record its result.
            'replyAboutRequest' => $actor->holdsPermission(Permission::ReplyConversations) && $this->permitsOutcome($actor, $conversation),
            'sendTemplate' => $actor->holdsPermission(Permission::SendTemplates) && $this->permits($actor, 'reply', $conversation)
                && $this->channelSupportsTemplates($conversation),
            default => false,
        };
    }

    /**
     * «Eliminar chat definitivamente»: erasing a conversation with all its
     * messages and files. The permission is reserved to the root authority
     * (User::holdsPermission() refuses it to anyone else) and reaches what
     * the viewer can open: the inbox, or the archived Whaticket history.
     * Unlike every other operation it also covers imported conversations.
     */
    public function deletePermanently(User $actor, Conversation $conversation): bool
    {
        if (! $actor->holdsPermission(Permission::PurgeConversations)) {
            return false;
        }

        return $this->view($actor, $conversation)
            || ($conversation->isImported() && $actor->holdsPermission(Permission::ViewArchivedHistory));
    }

    /**
     * Read-only supervision within the viewer's reach: it widens what they
     * see (ConversationAccess::canView()) and the operational details shown,
     * never what they may do. Every operation checks its own permission.
     */
    public function supervise(User $actor, Conversation $conversation): bool
    {
        return $actor->holdsPermission(Permission::SuperviseConversations) && $this->view($actor, $conversation);
    }

    /**
     * WhatsApp templates are an administrative send: on top of being able to
     * reply, the dedicated (global only) permission is required.
     */
    public function sendTemplate(User $actor, Conversation $conversation): bool
    {
        return $this->permits($actor, 'sendTemplate', $conversation) && $this->state->allows($actor, 'sendTemplate', $conversation);
    }

    /**
     * Only WhatsApp has templates: they never open a Messenger, Instagram or
     * web chat conversation. The channel comes from the loaded connection or
     * one memoized query per connection (it never changes).
     */
    private function channelSupportsTemplates(Conversation $conversation): bool
    {
        if ($conversation->relationLoaded('channelConnection') && $conversation->channelConnection !== null
            && array_key_exists('channel', $conversation->channelConnection->getAttributes())) {
            return $conversation->channelConnection->channel->supportsTemplates() && ! app(ConnectionModality::class)->isWhatsAppWeb($conversation);
        }

        $connectionId = (int) $conversation->connection_id;

        if (! array_key_exists($connectionId, $this->templateChannels)) {
            $value = Connection::query()->whereKey($connectionId)->toBase()->value('channel');
            $this->templateChannels[$connectionId] = is_string($value) && (ConnectionChannel::tryFrom($value)?->supportsTemplates() ?? false);
        }

        return $this->templateChannels[$connectionId] && ! app(ConnectionModality::class)->isWhatsAppWeb($conversation);
    }

    /**
     * The accept permission and a queue the actor may take conversations
     * from (conversations without a department, only global attendants).
     */
    private function permitsAccept(User $actor, Conversation $conversation): bool
    {
        if (! $actor->holdsPermission(Permission::AcceptConversations)) {
            return false;
        }

        return $conversation->department_id === null
            ? $this->access->acceptsUnroutedConversations($actor)
            : in_array($conversation->department_id, $this->access->acceptableDepartmentIds($actor), true);
    }

    /**
     * Reach of the operations the responsible agent performs on their own
     * conversation (reply, close, release): being its assignee is enough, as
     * it always was; anyone else needs the operational reach. Whether the
     * assignee still attends it (open, not closed) is the state guard's call.
     */
    private function attendsOrOperates(User $actor, Conversation $conversation): bool
    {
        return ($conversation->assigned_user_id !== null && $conversation->assigned_user_id === $actor->id)
            || $this->operates($actor, $conversation);
    }

    /**
     * Operational reach for every mutating ability: the read-only
     * supervision widening (closed without history, passage through the
     * supervisor's departments) never lets anyone act on a conversation.
     */
    private function operates(User $actor, Conversation $conversation): bool
    {
        return $this->access->canOperate($actor, $conversation);
    }
}
