<?php

namespace App\Services\InternalChat;

use App\Enums\ConnectionChannel;
use App\Enums\MessageDirection;
use App\Enums\Permission;
use App\Http\Resources\WebChat\VisitorMessageResource;
use App\Models\Connection;
use App\Models\ContactIdentity;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The «Chat interno» channel seen from the user who writes (a field
 * manager / adviser acting as the contact). The user is identified in the
 * conversations pipeline by the identity 'user:{id}' of the Internal
 * channel, so every conversation rule (routing, queues, completion,
 * request data, metrics, Mesa de Control) applies unchanged; this class
 * only answers what the writer may see: the active internal connections,
 * their own contact, the messages of their own conversations (theirs and
 * the replies that really left, never notes, events or failed drafts) and
 * the state of their latest conversation.
 */
class InternalChannel
{
    public const EXTERNAL_ID_PREFIX = 'user:';

    public const INBOUND_PREFIX = 'internal.in.';

    public function externalIdFor(User $user): string
    {
        return self::EXTERNAL_ID_PREFIX.$user->id;
    }

    /**
     * Whether the user may write through Chat interno at all (an active
     * account with the permission; a connection is checked separately).
     */
    public function canWrite(User $user): bool
    {
        return $user->is_active && $user->holdsPermission(Permission::WriteInternalChannel);
    }

    /**
     * Active internal connections, in name order.
     *
     * @return Collection<int, Connection>
     */
    public function connections(): Collection
    {
        return Connection::query()
            ->where('channel', ConnectionChannel::Internal)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /**
     * Whether the user has somewhere to write right now.
     */
    public function isAvailableTo(User $user): bool
    {
        return $this->canWrite($user) && Connection::query()
            ->where('channel', ConnectionChannel::Internal)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * The contact the pipeline registered for the user; null before their
     * first message.
     */
    public function contactIdOf(User $user): ?int
    {
        $id = ContactIdentity::query()
            ->where('channel', ConnectionChannel::Internal)
            ->where('external_id', $this->externalIdFor($user))
            ->value('contact_id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Messages of the user's conversations on the connection that the user
     * may read: what they wrote and the replies that left.
     *
     * @return Builder<Message>
     */
    public function visibleMessages(User $user, Connection $connection): Builder
    {
        return Message::query()
            ->whereIn('conversation_id', Conversation::query()
                ->select('id')
                ->where('connection_id', $connection->id)
                ->where('contact_id', $this->contactIdOf($user) ?? 0))
            ->where(fn (Builder $visible) => $visible
                ->where('direction', MessageDirection::Inbound)
                ->orWhere(fn (Builder $outbound) => $outbound
                    ->where('direction', MessageDirection::Outbound)
                    ->whereIn('status', VisitorMessageResource::VISIBLE_OUTBOUND)));
    }

    /**
     * The user's latest conversation on the connection, for the status line.
     */
    public function latestConversation(User $user, Connection $connection): ?Conversation
    {
        $contactId = $this->contactIdOf($user);

        if ($contactId === null) {
            return null;
        }

        return Conversation::query()
            ->with('assignee:id,name')
            ->where('connection_id', $connection->id)
            ->where('contact_id', $contactId)
            ->orderByDesc('id')
            ->first(['id', 'status', 'assigned_user_id', 'connection_id', 'contact_id']);
    }

    /**
     * The users who write through an internal conversation (its contact's
     * internal identities), for the real-time signals.
     *
     * @return list<int>
     */
    public function writersOf(Conversation $conversation): array
    {
        return ContactIdentity::query()
            ->where('channel', ConnectionChannel::Internal)
            ->where('contact_id', $conversation->contact_id)
            ->where('external_id', 'like', self::EXTERNAL_ID_PREFIX.'%')
            ->pluck('external_id')
            ->map(fn (string $externalId): int => (int) substr($externalId, strlen(self::EXTERNAL_ID_PREFIX)))
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();
    }
}
