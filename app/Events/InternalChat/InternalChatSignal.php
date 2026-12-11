<?php

namespace App\Events\InternalChat;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * `.internal-chat.changed` {connection_id, type} on `users.{id}`: the
 * conversation that user writes through «Chat interno» changed (a reply
 * left, was read, the conversation was taken, transferred or completed),
 * so their page asks the server again. It never carries content.
 *
 * Broadcast immediately: it is created inside the queued
 * SignalInternalWriters listener, already on the "realtime" queue.
 */
class InternalChatSignal implements ShouldBroadcastNow
{
    /**
     * @param  list<int>  $userIds
     * @param  'messages'|'conversation'  $type
     */
    public function __construct(
        public readonly array $userIds,
        public readonly int $connectionId,
        public readonly string $type,
    ) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return array_map(fn (int $userId): PrivateChannel => new PrivateChannel("users.{$userId}"), $this->userIds);
    }

    public function broadcastAs(): string
    {
        return 'internal-chat.changed';
    }

    /**
     * @return array{connection_id: int, type: string}
     */
    public function broadcastWith(): array
    {
        return ['connection_id' => $this->connectionId, 'type' => $this->type];
    }

    public function broadcastWhen(): bool
    {
        return $this->userIds !== [];
    }
}
