<?php

namespace App\Services\Messaging;

use App\Enums\AttachmentStatus;
use App\Events\Conversations\ConversationChanged;
use App\Exceptions\StorageUnavailable;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Services\Storage\MediaDisk;
use App\Services\Storage\MediaPaths;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stores a file uploaded on a channel the platform hosts (web chat, Chat
 * interno) into the attachment the inbound pipeline registered as pending.
 * The file lands in the contact's folder of the media disk (MediaPaths)
 * exactly like inbound WhatsApp media, and the attachment becomes
 * available. Only an attachment that is not available yet is written (a
 * retried send whose first copy was stored changes nothing); the row is
 * settled under a lock, so a concurrent retry never leaves two copies
 * referenced. A write that fails leaves the attachment unavailable
 * ("upload_failed") and the same client id sent again stores the file
 * into that same message.
 */
class InboundUploadStore
{
    public function __construct(
        private MediaDisk $mediaDisk,
        private MediaPaths $paths,
    ) {}

    /**
     * @param  array{kind: string, mime: string}  $inspected
     *
     * @throws StorageUnavailable
     */
    public function store(Message $message, UploadedFile $file, array $inspected): void
    {
        $attachment = MessageAttachment::query()->where('message_id', $message->id)->orderBy('id')->first();

        if ($attachment === null || $attachment->status === AttachmentStatus::Available) {
            return;
        }

        $localPath = (string) $file->getRealPath();

        try {
            $placement = $this->paths->forMessage($message, $inspected['mime'], $attachment->file_name, $inspected['kind'])
                ?? throw new StorageUnavailable('write_failed', $this->mediaDisk->name());
            $stored = $this->mediaDisk->putNamedFile($localPath, $placement['directory'], $placement['stem'], $placement['extension']);
        } catch (StorageUnavailable $exception) {
            $this->markFailed($attachment, $message);

            throw $exception;
        }

        try {
            $recorded = DB::transaction(function () use ($attachment, $stored, $inspected, $localPath): bool {
                $current = MessageAttachment::query()->lockForUpdate()->find($attachment->id);

                if ($current === null || $current->status === AttachmentStatus::Available) {
                    return false;
                }

                $current->forceFill([
                    'disk' => $stored['disk'],
                    'path' => $stored['path'],
                    'mime_type' => $inspected['mime'],
                    'size_bytes' => (int) filesize($localPath),
                    'sha256' => (string) hash_file('sha256', $localPath),
                    'status' => AttachmentStatus::Available,
                    'error_code' => null,
                    'downloaded_at' => now(),
                ])->save();

                return true;
            });
        } catch (Throwable $exception) {
            $this->mediaDisk->discard($stored['disk'], $stored['path']);
            $this->markFailed($attachment, $message);

            throw $exception;
        }

        if (! $recorded) {
            // Another attempt already stored it: this copy is unreferenced.
            $this->mediaDisk->discard($stored['disk'], $stored['path']);

            return;
        }

        // The conversation shows the file as soon as it is stored.
        ConversationChanged::dispatch($message->conversation_id, 'message', messageId: $message->id);
    }

    /**
     * The file could not be stored: the message keeps saying it had one.
     */
    private function markFailed(MessageAttachment $attachment, Message $message): void
    {
        $updated = MessageAttachment::query()
            ->whereKey($attachment->id)
            ->where('status', '!=', AttachmentStatus::Available)
            ->update(['status' => AttachmentStatus::Unavailable, 'error_code' => 'upload_failed', 'updated_at' => now()]);

        if ($updated > 0) {
            ConversationChanged::dispatch($message->conversation_id, 'message', messageId: $message->id);
        }
    }
}
