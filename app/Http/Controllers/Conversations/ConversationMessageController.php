<?php

namespace App\Http\Controllers\Conversations;

use App\Actions\Conversations\QueueOutboundMessage;
use App\Enums\ConversationStatus;
use App\Http\Requests\Conversations\OutboundMessageRequest;
use App\Http\Resources\ConversationMessageResource;
use App\Models\Conversation;
use App\Services\Personalization\ComposerDrafts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * Agent replies from the inbox composer. The engine validates the
 * responsible agent, the customer service window and the attachment, and
 * the delivery job checks the window again before reaching the provider.
 */
class ConversationMessageController extends ConversationOperationController
{
    public function store(OutboundMessageRequest $request, Conversation $conversation, QueueOutboundMessage $queue, ComposerDrafts $drafts): RedirectResponse|JsonResponse
    {
        $this->ensureVisible($conversation);

        // A completed request is written to without reopening it («Mensaje sobre esta solicitud»).
        $aboutRequest = $conversation->status === ConversationStatus::Closed;

        $message = $queue->handle(
            $conversation,
            $request->user(),
            $request->filled('body') ? $request->string('body')->value() : null,
            $request->string('client_reference')->value(),
            $request->file('attachment'),
            $request->filled('reply_to_message_id') ? $request->integer('reply_to_message_id') : null,
            ability: $aboutRequest ? 'replyAboutRequest' : 'reply',
            metadata: $aboutRequest ? [QueueOutboundMessage::ABOUT_REQUEST => true] : [],
        );

        // The reply left: its unsent copy no longer follows the agent to other devices.
        $drafts->forget($request->user(), $conversation, ComposerDrafts::MODE_REPLY);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            $message->load(['sender', 'attachments', 'replyTo']);

            return (new ConversationMessageResource($message))->response()->setStatusCode(202);
        }

        Inertia::flash('toast', ['type' => 'info', 'message' => 'Enviando mensaje…']);

        return back();
    }
}
