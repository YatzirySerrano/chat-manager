<?php

namespace App\Listeners\InternalChat;

use App\Enums\ConnectionChannel;
use App\Enums\ConversationEventType;
use App\Enums\MessageDirection;
use App\Events\Conversations\ConversationChanged;
use App\Events\InternalChat\InternalChatSignal;
use App\Events\Messaging\MessageRecorded;
use App\Events\Messaging\MessageStatusChanged;
use App\Listeners\Realtime\QueuesRealtimeSignals;
use App\Models\Conversation;
use App\Services\InternalChat\InternalChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the user who writes through «Chat interno» that their conversation
 * changed, so their page refetches: an analyst's reply left (accepted) or
 * was read, they wrote from another tab, or the conversation was taken,
 * released, transferred, reopened or completed. The same events the web
 * chat widget listens to (SignalVisitorSessions); conversations of other
 * channels are ignored and the analysts' listeners are untouched. Delivery
 * is best effort: the page also polls.
 */
class SignalInternalWriters implements ShouldQueue
{
    use QueuesRealtimeSignals;

    /** @var list<string> */
    private const MESSAGE_STATUSES = ['accepted', 'delivered', 'read'];

    /** @var list<ConversationEventType> */
    private const CONVERSATION_REASONS = [
        ConversationEventType::Accepted,
        ConversationEventType::Assigned,
        ConversationEventType::AutoAssigned,
        ConversationEventType::Transferred,
        ConversationEventType::Unassigned,
        ConversationEventType::ChatbotRouted,
        ConversationEventType::Closed,
        ConversationEventType::Reopened,
        ConversationEventType::NotRequest,
        ConversationEventType::NotRequestUndone,
    ];

    public function __construct(private InternalChannel $channel) {}

    /**
     * Decided from the event alone (no database access); the channel is
     * checked inside the job.
     */
    public function shouldQueue(object $event): bool
    {
        if (config('broadcasting.default') === 'null') {
            return false;
        }

        return match (true) {
            $event instanceof MessageStatusChanged => in_array($event->status, self::MESSAGE_STATUSES, true),
            $event instanceof MessageRecorded => $event->direction === MessageDirection::Inbound->value,
            $event instanceof ConversationChanged => in_array(ConversationEventType::tryFrom($event->reason), self::CONVERSATION_REASONS, true),
            default => true,
        };
    }

    public function handleStatusChanged(MessageStatusChanged $event): void
    {
        if (in_array($event->status, self::MESSAGE_STATUSES, true)) {
            $this->signal($event->conversationId, 'messages');
        }
    }

    public function handleMessageRecorded(MessageRecorded $event): void
    {
        if ($event->direction === MessageDirection::Inbound->value) {
            $this->signal($event->conversationId, 'messages');
        }
    }

    public function handleConversationChanged(ConversationChanged $event): void
    {
        if (in_array(ConversationEventType::tryFrom($event->reason), self::CONVERSATION_REASONS, true)) {
            $this->signal($event->conversationId, 'conversation');
        }
    }

    /**
     * @param  'messages'|'conversation'  $type
     */
    private function signal(int $conversationId, string $type): void
    {
        $conversation = Conversation::query()
            ->with('channelConnection:id,channel')
            ->find($conversationId, ['id', 'connection_id', 'contact_id']);

        if ($conversation?->channelConnection?->channel !== ConnectionChannel::Internal) {
            return;
        }

        $userIds = $this->channel->writersOf($conversation);

        if ($userIds === []) {
            return;
        }

        try {
            broadcast(new InternalChatSignal($userIds, (int) $conversation->connection_id, $type));
        } catch (Throwable $exception) {
            Log::warning('No se pudo publicar una señal de tiempo real para el chat interno; la página se recuperará con la actualización periódica.', [
                'conversation_id' => $conversation->id,
                'error' => $exception::class,
            ]);
        }
    }
}
