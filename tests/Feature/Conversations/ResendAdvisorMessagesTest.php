<?php

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Jobs\DeliverOutboundMessage;
use App\Models\Message;
use App\Services\Conversations\CompletionMessage;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('blocked advisor messages are listed, and queued again only with --enviar', function () {
    Queue::fake([DeliverOutboundMessage::class]);
    $blocked = Message::factory()->create([
        'direction' => MessageDirection::Outbound, 'status' => MessageStatus::Failed, 'error_code' => 'sender_not_allowed',
        'metadata' => [CompletionMessage::MESSAGE_FLAG => true], 'client_reference' => (string) Str::uuid(),
    ]);
    $blocked->conversation->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
    // Written by whoever completed it, right before the close.
    $lastReply = Message::factory()->create([
        'conversation_id' => $blocked->conversation_id, 'sender_user_id' => $blocked->conversation->assigned_user_id ?? App\Models\User::factory()->create()->id,
        'direction' => MessageDirection::Outbound, 'status' => MessageStatus::Failed, 'error_code' => 'sender_not_allowed',
        'client_reference' => (string) Str::uuid(),
    ]);
    $blocked->conversation->forceFill(['closed_by_user_id' => $lastReply->sender_user_id])->save();
    $ordinary = Message::factory()->create([
        'direction' => MessageDirection::Outbound, 'status' => MessageStatus::Failed, 'error_code' => 'sender_not_allowed',
        'client_reference' => (string) Str::uuid(),
    ]);

    $this->artisan('mensajes:asesor-fallidos')->assertSuccessful();
    expect($blocked->refresh()->status)->toBe(MessageStatus::Failed);
    Queue::assertNothingPushed();

    $this->artisan('mensajes:asesor-fallidos --enviar')->assertSuccessful();
    expect($blocked->refresh()->status)->toBe(MessageStatus::Queued)
        ->and($lastReply->refresh()->status)->toBe(MessageStatus::Queued)
        ->and($ordinary->refresh()->status)->toBe(MessageStatus::Failed);
    Queue::assertPushed(DeliverOutboundMessage::class, 2);
});
