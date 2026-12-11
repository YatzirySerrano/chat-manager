<?php

namespace App\Http\Controllers\InternalChat;

use App\Actions\InternalChat\ReceiveInternalMessage;
use App\Actions\Messaging\RecordMessageStatus;
use App\Concerns\ServesStoredAttachments;
use App\Enums\AttachmentStatus;
use App\Enums\ConnectionChannel;
use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\InternalChat\StoreInternalFileRequest;
use App\Http\Requests\InternalChat\StoreInternalMessageRequest;
use App\Http\Resources\InternalChat\InternalMessageResource;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Services\InternalChat\InternalChannel;
use App\Services\InternalChat\InternalChatTransport;
use App\Services\Meta\ProviderStatus;
use App\Services\WebChat\VisitorFiles;
use App\Support\ProtectedAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * «Chat interno» for the people who write to the analysts (field managers
 * and advisers with a user account, the fallback when WhatsApp is down).
 * Their messages enter the conversations pipeline (ReceiveInternalMessage),
 * so the analysts attend them in Conversaciones with every rule; this
 * controller only shows the writer their own conversation: the messages,
 * who attends it and its state, with delivery/read receipts of the replies
 * (RecordMessageStatus, like the web chat widget). Anyone without the
 * permission, or a connection that is not an active internal one, is 403/404.
 */
class InternalChatController extends Controller
{
    use ServesStoredAttachments;

    /** Messages per page. */
    private const LIMIT = 50;

    /** Replies advanced per receipt; older ones were acknowledged before. */
    private const MAX_RECEIPTS = 100;

    /** @var list<string> */
    private const INLINE = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif',
        'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/ogg', 'audio/wav', 'audio/webm',
        'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime',
    ];

    public function __construct(private InternalChannel $channel) {}

    public function index(Request $request): Response
    {
        $user = $this->writer($request);
        $connections = $this->channel->connections();
        $validated = $request->validate(['connection' => ['nullable', 'integer']]);
        $active = $connections->firstWhere('id', (int) ($validated['connection'] ?? 0)) ?? $connections->first();

        /** @var VisitorFiles $files */
        $files = app(VisitorFiles::class);

        return Inertia::render('team-chat/Internal', [
            'connections' => $connections->map(fn (Connection $connection): array => ['id' => $connection->id, 'name' => $connection->name])->values()->all(),
            'connection' => $active === null ? null : ['id' => $active->id, 'name' => $active->name],
            'initial' => $active === null ? null : $this->page($user, $active, null, null),
            'limits' => [
                'messageMaxLength' => (int) config('webchat.message_max_length', 2000),
                'captionMaxLength' => (int) config('webchat.visitor_files.caption_max_length', 1000),
                'maxBytes' => $files->hardCapBytes(),
            ],
        ]);
    }

    /**
     * The latest page, older messages (`before`) or what arrived since
     * (`after`, the polling path), with the conversation state.
     */
    public function messages(Request $request, Connection $connection): JsonResponse
    {
        $user = $this->writer($request);
        $this->ensureInternal($connection);
        $validated = $request->validate([
            'after' => ['nullable', 'integer', 'min:0'],
            'before' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->page(
            $user,
            $connection,
            isset($validated['after']) ? (int) $validated['after'] : null,
            isset($validated['before']) ? (int) $validated['before'] : null,
        ));
    }

    public function store(StoreInternalMessageRequest $request, Connection $connection, ReceiveInternalMessage $receive): JsonResponse
    {
        $user = $this->writer($request);
        $this->ensureInternal($connection);

        ['message' => $message, 'created' => $created] = $receive->handle(
            $user,
            $connection,
            (string) $request->validated('client_message_id'),
            (string) $request->validated('body'),
        );

        return $this->messageResponse($message, $created);
    }

    public function storeFile(StoreInternalFileRequest $request, Connection $connection, ReceiveInternalMessage $receive): JsonResponse
    {
        $user = $this->writer($request);
        $this->ensureInternal($connection);

        ['message' => $message, 'created' => $created] = $receive->handleFile(
            $user,
            $connection,
            (string) $request->validated('client_message_id'),
            $request->uploadedFile(),
            $request->inspected(),
            $request->caption(),
        );

        return $this->messageResponse($message, $created);
    }

    /**
     * The writer saw the replies up to `read_up_to`: they become read
     * through the same RecordMessageStatus as Meta's status webhooks
     * (forward only, idempotent, MessageStatusChanged), so the analyst sees
     * the double check as with WhatsApp.
     */
    public function read(Request $request, Connection $connection, RecordMessageStatus $recordStatus): HttpResponse
    {
        $user = $this->writer($request);
        $this->ensureInternal($connection);
        $upTo = (int) $request->validate(['read_up_to' => ['required', 'integer', 'min:1']])['read_up_to'];
        $now = CarbonImmutable::now();

        $providerIds = $this->channel->visibleMessages($user, $connection)
            ->where('direction', MessageDirection::Outbound)
            ->where('id', '<=', $upTo)
            ->whereIn('status', [MessageStatus::Accepted, MessageStatus::Sent, MessageStatus::Delivered])
            ->where('whatsapp_message_id', 'like', InternalChatTransport::OUTBOUND_PREFIX.'%')
            ->orderByDesc('id')
            ->limit(self::MAX_RECEIPTS)
            ->pluck('whatsapp_message_id');

        foreach ($providerIds as $providerId) {
            $recordStatus->handle($connection, new ProviderStatus('', (string) $providerId, 'read', $now));
        }

        return response()->noContent();
    }

    /**
     * A file of the writer's conversations (the analysts' and their own
     * uploads; never other inbound media). Images, audio and video inline
     * with their real type; anything else downloads. Anything the writer
     * cannot see is the same 404.
     */
    public function attachment(Request $request, string $attachment): HttpResponse
    {
        $user = $this->writer($request);
        $contactId = $this->channel->contactIdOf($user);

        abort_if($contactId === null, 404);

        $file = MessageAttachment::query()
            ->whereKey((int) $attachment)
            ->where('status', AttachmentStatus::Available)
            ->whereHas('message', fn (Builder $message) => $message
                ->whereIn('conversation_id', Conversation::query()
                    ->select('id')
                    ->where('contact_id', $contactId)
                    ->whereIn('connection_id', Connection::query()->select('id')->where('channel', ConnectionChannel::Internal)))
                ->where(fn (Builder $own) => $own
                    ->where(fn (Builder $outbound) => $outbound
                        ->where('direction', MessageDirection::Outbound)
                        ->whereIn('status', [MessageStatus::Accepted, MessageStatus::Sent, MessageStatus::Delivered, MessageStatus::Read]))
                    ->orWhere('whatsapp_message_id', 'like', InternalChannel::INBOUND_PREFIX.'%')))
            ->first();

        abort_if($file === null || $file->path === null || $file->path === '', 404);

        $stored = $this->openStoredFile($file);
        $mime = strtolower($file->mime_type);
        $inline = in_array($mime, self::INLINE, true);
        $name = $file->file_name ?? 'archivo';

        $headers = [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $name,
                Str::ascii($name) !== '' ? str_replace(['%', '/', '\\'], '', Str::ascii($name)) : 'archivo',
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Referrer-Policy' => 'no-referrer',
        ];

        return $this->storedFileResponse($file, fn (): HttpResponse => $this->sendStoredFile($stored, $name, $headers, $inline ? 'inline' : 'attachment'));
    }

    /**
     * @return array{data: list<array<string, mixed>>, has_more_before: bool, conversation: array<string, mixed>|null}
     */
    private function page(User $user, Connection $connection, ?int $after, ?int $before): array
    {
        $query = $this->channel->visibleMessages($user, $connection)->with(['sender:id,name', 'attachments']);
        $hasMore = false;

        if ($after !== null) {
            $anchor = $after > 0 ? Message::query()->whereKey($after)->value('created_at') : null;

            // A reply queued before and accepted after the anchor is returned
            // again: the page deduplicates by id.
            $messages = $query
                ->where(fn (Builder $since) => $since
                    ->where('id', '>', $after)
                    ->when($anchor !== null, fn (Builder $late) => $late->orWhere(fn (Builder $outbound) => $outbound
                        ->where('direction', MessageDirection::Outbound)
                        ->where('id', '<', $after)
                        ->where('accepted_at', '>=', $anchor))))
                ->orderBy('id')
                ->limit(self::LIMIT)
                ->get();
        } else {
            $messages = $query
                ->when($before !== null, fn (Builder $older) => $older->where('id', '<', $before))
                ->orderByDesc('id')
                ->limit(self::LIMIT + 1)
                ->get();

            $hasMore = $messages->count() > self::LIMIT;
            $messages = $messages->take(self::LIMIT)->reverse()->values();
        }

        $request = request();

        return [
            'data' => $messages->map(fn (Message $message): array => (new InternalMessageResource($message))->toArray($request))->values()->all(),
            'has_more_before' => $hasMore,
            'conversation' => $this->conversationState($user, $connection, $request),
        ];
    }

    /**
     * State of the writer's latest conversation for the status line: in the
     * queue, attended by an analyst (by name, like WhatsApp shows who
     * answers) or completed.
     *
     * @return array{status: string, agent_name: string|null}|null
     */
    private function conversationState(User $user, Connection $connection, Request $request): ?array
    {
        $conversation = $this->channel->latestConversation($user, $connection);

        if ($conversation === null) {
            return null;
        }

        $agent = $conversation->status === ConversationStatus::Closed ? null : $conversation->assignee;

        return [
            'status' => $conversation->status->value,
            'agent_name' => $agent !== null ? app(ProtectedAccounts::class)->nameForRequest($agent, $request) : null,
        ];
    }

    private function messageResponse(Message $message, bool $created): JsonResponse
    {
        $message->load(['sender:id,name', 'attachments']);

        return response()->json(['data' => (new InternalMessageResource($message))->toArray(request())], $created ? 201 : 200);
    }

    private function writer(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $this->channel->canWrite($user), 403);

        return $user;
    }

    private function ensureInternal(Connection $connection): void
    {
        abort_unless($connection->isInternal() && $connection->is_active && ! $connection->isDeleted(), 404);
    }
}
