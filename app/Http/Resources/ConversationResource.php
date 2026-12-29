<?php

namespace App\Http\Resources;

use App\Actions\Conversations\ResumeAwaitingInformation;
use App\Enums\ConnectionProvider;
use App\Enums\ConversationReadiness;
use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tag;
use App\Models\User;
use App\Services\ControlDesk\RequestCompleteness;
use App\Services\Conversations\QueueRules;
use App\Services\Conversations\ServiceBlocks;
use App\Services\Sla\SlaSnapshot;
use App\Services\WhatsAppWeb\WhatsAppWebContactProfiles;
use App\Support\Features;
use App\Support\Personalization\ViewerAlias;
use App\Support\ProtectedAccounts;
use App\Support\RequestFields\RequestFieldCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A conversation ("ticket") as listed and shown in the operational view,
 * with the operations the viewer may perform on it (resolved by the policy).
 *
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    /** Characters of the latest message shown in the list. */
    private const PREVIEW_LENGTH = 120;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $viewer */
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'version' => $this->version,
            'contact' => $this->whenLoaded('contact', fn (): array => [
                'id' => $this->contact->id,
                'name' => $this->contact->name,
                'profile_name' => $this->contact->profile_name,
                'phone_e164' => $this->contact->phone_e164,
                // Private alias of the viewer only (null when none or not loaded) and the name shown to them; `name` stays official.
                'alias' => $alias = ViewerAlias::of($this->contact, $viewer),
                'display_name' => ViewerAlias::displayName($this->contact, $alias),
                // False while the customer is only a provisional contact (not saved into the directory).
                'is_saved' => $this->contact->isSaved(),
                // Private copy of the WhatsApp profile picture (WhatsApp Web only), or null: the initials are shown.
                'avatar_url' => WhatsAppWebContactProfiles::conversationAvatarUrl($this->resource),
            ]),
            'connection' => $this->whenLoaded('channelConnection', fn (): array => [
                'id' => $this->channelConnection->id,
                'name' => $this->channelConnection->name,
                'phone' => $this->channelConnection->display_phone_number,
                // Channel of the receiving connection, for the list indicator.
                'channel' => $this->channelConnection->channel->value,
                'channel_label' => $this->channelConnection->channel->label(),
                // Modality inside the channel: WhatsApp Cloud API or WhatsApp Web (QR).
                'provider' => $this->channelConnection->provider->value,
                'provider_label' => $this->channelConnection->provider->label(),
                // Operational state for the composer; the server checks it again on every send.
                'state' => match (true) {
                    $this->channelConnection->isDeleted() => 'deleted',
                    ! $this->channelConnection->is_active => 'inactive',
                    default => 'active',
                },
                // Whether closing sends the connection's farewell («Completar y despedir»).
                'farewell' => (bool) $this->channelConnection->farewell_enabled && trim((string) $this->channelConnection->farewell_message) !== '',
                'can_send' => ($sendBlockReason = $this->channelConnection->sendingBlockReason()) === null,
                'send_block_reason' => $sendBlockReason,
                // Only the official Meta API has credentials Meta verifies: a
                // WhatsApp Web (QR) number never shows «aún no se han verificado con Meta».
                'credentials_verified' => $this->channelConnection->provider !== ConnectionProvider::MetaCloudApi
                    || $this->channelConnection->credentials_verified_at !== null,
            ]),
            'department' => $this->whenLoaded('department', fn (): ?array => $this->department === null ? null : [
                'id' => $this->department->id,
                'name' => $this->department->name,
                'color' => $this->department->color->value,
                'is_active' => $this->department->is_active,
            ]),
            'assignee' => $this->whenLoaded('assignee', fn (): ?array => $this->assignee === null ? null : [
                'id' => app(ProtectedAccounts::class)->idFor($this->assignee, $viewer),
                'name' => app(ProtectedAccounts::class)->nameFor($this->assignee, $viewer),
                'is_active' => $this->assignee->is_active,
            ]),
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'last_inbound_at' => $this->last_inbound_at?->toIso8601String(),
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            // Closed as «Solicitud completada».
            'completed_at' => $this->completed_at?->toIso8601String(),
            // Credit result of a completed request (null without one): «Crédito aprobado» with its amount, or «Rechazada».
            'outcome' => $this->completed_at !== null && $this->outcome !== null ? [
                'value' => $this->outcome->value,
                'label' => $this->outcome->label(),
                'amount' => $this->outcome_amount,
                'at' => $this->outcome_at?->toIso8601String(),
            ] : null,
            // Closed as «No es solicitud» (outside the reports): the «Cerradas» row shows a badge.
            'not_request_at' => $this->not_request_at?->toIso8601String(),
            'reopen_count' => $this->reopen_count,
            'created_at' => $this->created_at?->toIso8601String(),
            // Request type (kept as history when the category was deleted).
            'category' => $this->whenLoaded('category', fn (): ?array => $this->category === null ? null : [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'color' => $this->category->color->value,
                'is_active' => $this->category->is_active,
            ]),
            // «Datos de la solicitud» taken from the messages: list of {key, label, value, message_id, captured_at}.
            'request_fields' => RequestFieldCatalog::fromStored($this->request_fields),
            // Basic data missing to complete it as a request (Cliente, Producto): without it, «No es solicitud» (RequestCompleteness).
            'request_missing' => $this->status === ConversationStatus::Closed ? [] : app(RequestCompleteness::class)->missing($this->resource),
            // Mesa de Control: completing it takes the completion form (request data, result, «¿Fue reproceso?»), all mandatory.
            'request_form' => app(RequestCompleteness::class)->applies($this->resource),
            // Preparation state, independent of the status: it only restrains the queue where the confirmation rule applies.
            // `tracked`: the confirmation rule applies to it right now, or a person marked it as needing information (otherwise the state is only informative).
            'readiness' => [
                // Phase one (FEATURE_PHASE_TWO off): every request is «Lista para atención».
                'value' => ($readiness = Features::phaseTwo() ? ($this->readiness ?? ConversationReadiness::Ready) : ConversationReadiness::Ready)->value,
                'label' => $readiness->label(),
                'tracked' => app(QueueRules::class)->rulesFor($this->resource)->confirmationRequired() || app(QueueRules::class)->needsInformation($this->resource),
            ],
            // When it entered the ready queue: clock of the minimum wait and of the chronological order.
            // Masked while phase two is off (still written and used for the distribution order).
            'queued_at' => Features::phaseTwo() ? $this->queued_at?->toIso8601String() : null,
            // «Esperando información del cliente»: since when a request returned for missing information waits
            // for the customer, outside «Pendientes» (ResumeAwaitingInformation); null otherwise.
            'awaiting_info_at' => Features::phaseTwo() && ResumeAwaitingInformation::applies($this->resource) && app(QueueRules::class)->inQueue($this->resource)
                ? $this->awaiting_info_at?->toIso8601String()
                : null,
            // Pending rows only: whether the viewer can take it now and, if not, why (QueueRules::acceptance()).
            'acceptance' => app(QueueRules::class)->acceptance($this->resource, $viewer, $viewer?->can('accept', $this->resource) ?? false),
            'messages_count' => $this->whenCounted('messages'),
            // Reworks registered on the request (Mesa de Control); present where they were counted (the open conversation).
            'reprocesses' => $this->whenCounted('reprocesses'),
            'tags' => $this->whenLoaded('tags', fn (): array => $this->tags->map(fn (Tag $tag): array => [
                'id' => $tag->id,
                'name' => $tag->name,
                'color' => $tag->color->value,
                'is_active' => $tag->is_active,
            ])->values()->all()),
            // The contact carries a tag that blocks the attention: its name, and whether completing is refused.
            'service_block' => $this->whenLoaded('tags', fn (): ?array => ($blockingTag = app(ServiceBlocks::class)->tagOf($this->resource)) === null ? null : [
                'tag' => $blockingTag->name,
                'completion_blocked' => app(ServiceBlocks::class)->completionBlock($this->resource) !== null,
            ]),
            'unread_count' => $this->when($this->resource->getAttribute('unread_count') !== null, fn (): int => (int) $this->resource->getAttribute('unread_count')),
            'last_message' => $this->whenLoaded('lastMessage', fn (): ?array => $this->lastMessagePreview()),
            // The customer wrote last and nobody answered yet.
            'awaiting_reply' => $this->status !== ConversationStatus::Closed
                && $this->last_inbound_at !== null
                && ($this->last_outbound_at === null || $this->last_inbound_at->greaterThan($this->last_outbound_at)),
            // Open response cycle with an objective (SLA badge), or null. Lists load it for the page in one query (SlaSnapshot::load()).
            'sla' => SlaSnapshot::of($this->resource),
            'can' => $viewer === null ? [] : [
                'view' => $viewer->can('view', $this->resource),
                'accept' => $viewer->can('accept', $this->resource),
                'assign' => $viewer->can('assign', $this->resource),
                'transfer' => $viewer->can('transfer', $this->resource),
                'release' => $viewer->can('release', $this->resource),
                'close' => $viewer->can('close', $this->resource),
                // «No es solicitud» without accepting it first, and its short «Deshacer».
                'mark_not_request' => $viewer->can('markNotRequest', $this->resource),
                'undo_not_request' => $viewer->can('undoNotRequest', $this->resource),
                // Imported history: «Reabrir» continues in a live conversation.
                'reopen' => $viewer->can('reopen', $this->resource) || $viewer->can('continueImported', $this->resource),
                'addNote' => $viewer->can('addNote', $this->resource),
                'reply' => $viewer->can('reply', $this->resource),
                'reply_about_request' => $viewer->can('replyAboutRequest', $this->resource),
                'tag' => $viewer->can('tag', $this->resource),
                'viewHistory' => $viewer->can('viewHistory', $this->resource),
                // Read-only supervision of the viewer's reach (never grants operations).
                'supervise' => $viewer->can('supervise', $this->resource),
                'send_templates' => $viewer->can('sendTemplate', $this->resource),
                'confirm_ready' => $viewer->can('confirmReadiness', $this->resource),
                'override_queue_rules' => $viewer->can('overrideQueueRules', $this->resource),
                'categorize' => $viewer->can('categorize', $this->resource),
                // Record or correct the credit result of the completed request.
                'record_outcome' => $viewer->can('recordOutcome', $this->resource),
                // «Registrar reproceso» (Mesa de Control) and its undo.
                'record_reprocess' => $viewer->can('recordReprocess', $this->resource),
                // Correct the resolution amounts (a typo) of the completed request.
                'correct_resolution' => $viewer->can('correctResolution', $this->resource),
                // Irreversible, reserved to the root authority (permanent-deletion.conversations).
                'delete_permanently' => $viewer->can('deletePermanently', $this->resource),
            ],
        ];
    }

    /**
     * Short preview of the latest message for the inbox list. Only listed
     * conversations get one, and they are already visible to the viewer.
     *
     * `updated_at` versions the delivery state, so the list can tell a
     * real-time status update (inbox.message_status) older than the row.
     *
     * @return array{id: int, direction: string, type: string, body: string|null, status: string, error_code: string|null, automatic: bool, sent_at: string|null, updated_at: string|null}|null
     */
    private function lastMessagePreview(): ?array
    {
        $message = $this->resource->getRelation('lastMessage');

        if (! $message instanceof Message) {
            return null;
        }

        return [
            'id' => $message->id,
            'direction' => $message->direction->value,
            'type' => $message->type->value,
            'body' => $message->body === null ? null : Str::limit(preg_replace('/\s+/u', ' ', $message->body) ?? '', self::PREVIEW_LENGTH),
            'status' => $message->status->value,
            // Tells a failure of unknown outcome (delivery_unknown) apart.
            'error_code' => $message->error_code,
            'automatic' => is_array($message->metadata) && ($message->metadata['automatic'] ?? false) === true,
            'sent_at' => ($message->sent_at ?? $message->created_at)?->toIso8601String(),
            'updated_at' => $message->updated_at?->toIso8601String(),
        ];
    }
}
