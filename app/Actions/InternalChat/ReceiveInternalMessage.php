<?php

namespace App\Actions\InternalChat;

use App\Actions\Conversations\ReceiveInboundMessage;
use App\Enums\ConnectionChannel;
use App\Enums\ConnectionProvider;
use App\Enums\InboundMessageOutcome;
use App\Enums\MessageType;
use App\Exceptions\ConversationConflict;
use App\Exceptions\StorageUnavailable;
use App\Models\Connection;
use App\Models\Message;
use App\Models\User;
use App\Services\InternalChat\InternalChannel;
use App\Services\Messaging\InboundUploadStore;
use App\Services\Meta\ConnectionMonitor;
use App\Services\Meta\MediaFileName;
use App\Services\Storage\MediaDisk;
use App\Services\WebChat\VisitorFiles;
use App\Support\InboundMessage;
use App\Support\InboundSender;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A message a user writes through «Chat interno» (the fallback of WhatsApp
 * for field staff) enters the SAME pipeline as a WhatsApp message
 * (ReceiveInboundMessage): contact registration, joining, reopening or
 * opening and routing the conversation, automatic assignment, request data
 * capture (RequestSubmissionCapture), notifications and real-time signals.
 * Nothing here duplicates a conversation rule: the analysts attend these
 * conversations in Conversaciones exactly like WhatsApp ones.
 *
 * The user is the contact's identity 'user:{id}' of the Internal channel;
 * the provider id is built on the server, 'internal.in.{user}.{client
 * uuid}', so a retried send is stored once (deduplicated by the pipeline)
 * and two users can never collide; the time is the server's. A file is
 * registered by the pipeline as pending and then stored right away in the
 * contact's folder (InboundUploadStore), like a web chat upload.
 */
class ReceiveInternalMessage
{
    public function __construct(
        private ReceiveInboundMessage $receiveInbound,
        private ConnectionMonitor $monitor,
        private InternalChannel $channel,
        private MediaDisk $mediaDisk,
        private InboundUploadStore $uploads,
    ) {}

    /**
     * @return array{message: Message, created: bool}
     *
     * @throws NotFoundHttpException when the connection is not an internal one or was deleted.
     * @throws ConversationConflict when it is deactivated.
     */
    public function handle(User $user, Connection $connection, string $clientMessageId, string $body): array
    {
        return $this->receive($user, $connection, $clientMessageId, MessageType::Text, $body);
    }

    /**
     * A file the user sent, already validated (its kind and real type,
     * VisitorFiles: the same rules as the web chat).
     *
     * @param  array{kind: string, mime: string}  $inspected
     * @return array{message: Message, created: bool}
     *
     * @throws StorageUnavailable when the media disk cannot keep the file (nothing recorded when it was not ready).
     */
    public function handleFile(User $user, Connection $connection, string $clientMessageId, UploadedFile $file, array $inspected, ?string $caption = null): array
    {
        // Nothing is recorded while the file could not be kept.
        $this->mediaDisk->assertReady();

        $content = [
            'source' => ReceiveInboundMessage::UPLOADED,
            'mime_type' => $inspected['mime'],
            'filename' => MediaFileName::sanitize($file->getClientOriginalName()),
            'file_size' => (int) $file->getSize(),
        ];

        $received = $this->receive($user, $connection, $clientMessageId, VisitorFiles::messageType($inspected['kind']), $caption, $content);

        $this->uploads->store($received['message'], $file, $inspected);

        return $received;
    }

    /**
     * @param  array<string, mixed>|null  $content
     * @return array{message: Message, created: bool}
     */
    private function receive(User $user, Connection $connection, string $clientMessageId, MessageType $type, ?string $body, ?array $content = null): array
    {
        if (! $connection->isInternal() || $connection->isDeleted()) {
            throw new NotFoundHttpException;
        }

        if (! $connection->is_active) {
            throw new ConversationConflict('El chat interno con los analistas está desactivado por ahora. Intenta más tarde o avisa a un administrador.');
        }

        $now = CarbonImmutable::now();

        $sender = new InboundSender(
            channel: ConnectionChannel::Internal,
            provider: ConnectionProvider::InternalChat,
            externalId: $this->channel->externalIdFor($user),
            profileName: $user->name,
            messageId: InternalChannel::INBOUND_PREFIX.$user->id.'.'.strtolower($clientMessageId),
            occurredAt: $now,
        );

        $receipt = $this->receiveInbound->handle($connection, new InboundMessage('', $sender, $type, $body, $content));
        $created = $receipt->outcome !== InboundMessageOutcome::Duplicate;

        if ($created) {
            $this->monitor->inboundReceived($connection, $now);
        }

        return ['message' => $receipt->message, 'created' => $created];
    }
}
