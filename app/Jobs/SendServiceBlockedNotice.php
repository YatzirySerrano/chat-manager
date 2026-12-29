<?php

namespace App\Jobs;

use App\Actions\Automation\QueueAutomaticMessage;
use App\Listeners\Automation\SendAutomaticMessages;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Automation\AutomaticMessageKind;
use App\Services\Automation\AutomaticMessagePlan;
use App\Services\Conversations\ServiceBlocks;
use App\Services\PlatformSettings;
use App\Support\Queues;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tells a contact who just wrote that they cannot be attended, with the text
 * of the tag that blocks them («Bloquea la atención»). Once per conversation,
 * tag and day (platform time zone), so somebody sending ten photos gets one
 * notice, and gets it again if they insist another day. Never for a message
 * processed too late, and never without a text.
 */
class SendServiceBlockedNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(public int $conversationId, public int $messageId)
    {
        $this->onQueue(Queues::name(Queues::MESSAGES));
    }

    public function handle(ServiceBlocks $blocks, QueueAutomaticMessage $queueMessage, PlatformSettings $settings): void
    {
        $conversation = Conversation::query()->find($this->conversationId);
        $message = Message::query()->whereKey($this->messageId)->where('conversation_id', $this->conversationId)->first(['id', 'sent_at', 'created_at']);

        if ($conversation === null || $message === null || $conversation->isImported() || $conversation->isHistoryOnly()) {
            return;
        }

        $writtenAt = $message->sent_at ?? $message->created_at;

        if ($writtenAt === null || $writtenAt->lessThan(now()->subMinutes(SendAutomaticMessages::MAX_GREETING_DELAY_MINUTES))) {
            return;
        }

        // Again at this moment: the tag may be gone, or an exception made.
        $tag = $blocks->completionBlock($conversation);

        if ($tag === null || trim((string) $tag->block_message) === '') {
            return;
        }

        // {{motivo}}: why they are not attended, the name of the tag.
        $body = (string) preg_replace_callback('/\{\{\s*motivo\s*\}\}/iu', fn (): string => $tag->name, (string) $tag->block_message);

        $day = now((string) $settings->get('general.timezone', 'America/Mexico_City'))->toDateString();

        $queueMessage->handleServiceBlocked(
            $conversation,
            new AutomaticMessagePlan(AutomaticMessageKind::ServiceBlocked, $body, 'tag'),
            "{$tag->id}:{$day}",
            $message->id,
        );
    }
}
