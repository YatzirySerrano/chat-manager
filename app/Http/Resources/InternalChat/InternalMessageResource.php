<?php

namespace App\Http\Resources\InternalChat;

use App\Enums\AttachmentStatus;
use App\Enums\MessageDirection;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Services\InternalChat\InternalChannel;
use App\Support\ProtectedAccounts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A message of the conversation a user writes through «Chat interno», as
 * their page shows it: the text, who answered (the analyst's name, or
 * «Asistente virtual» for automatic messages), the files and, for their own
 * messages, nothing else. Never notes, events, metadata, error codes or
 * user ids. Expects 'sender' and 'attachments' loaded; the files are
 * served by InternalChatController::attachment(), which checks again that
 * the user may see them.
 *
 * @mixin Message
 */
class InternalMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $inbound = $this->direction === MessageDirection::Inbound;
        $agent = $inbound ? null : ($this->sender_user_id !== null ? $this->sender : null);

        return [
            'id' => $this->id,
            'direction' => $this->direction->value,
            'author' => $inbound ? 'me' : ($agent !== null ? 'agent' : 'system'),
            'agent_name' => $agent !== null ? app(ProtectedAccounts::class)->nameForRequest($agent, $request) : null,
            'assistant' => ! $inbound && $agent === null && ($this->metadata['automatic'] ?? false) === true,
            'body' => $this->body,
            'status' => $this->status->value,
            'attachments' => ($inbound && ! str_starts_with((string) $this->whatsapp_message_id, InternalChannel::INBOUND_PREFIX)) ? [] : $this->attachments
                ->filter(fn (MessageAttachment $attachment): bool => $attachment->status === AttachmentStatus::Available && filled($attachment->path))
                ->map(fn (MessageAttachment $attachment): array => [
                    'id' => $attachment->id,
                    'name' => $attachment->file_name ?? 'archivo',
                    'mime_type' => $attachment->mime_type,
                    'size_bytes' => $attachment->size_bytes,
                    'url' => route('team-chat.internal.attachments.show', ['attachment' => $attachment->id], absolute: false),
                ])
                ->values()
                ->all(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
