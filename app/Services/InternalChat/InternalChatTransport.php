<?php

namespace App\Services\InternalChat;

use App\Models\Message;
use App\Services\Messaging\MessageTransport;
use App\Services\Meta\SendResult;
use Illuminate\Support\Str;

/**
 * Outbound transport of Chat interno. The reply already lives in the
 * database, where the user who wrote reads it from the platform, so
 * "sending" only assigns a provider id ('internal.out.{ulid}') and the
 * message becomes accepted (the same contract as WebChatTransport). The
 * user's page reports delivery and reading (InternalChatReceiptController).
 */
class InternalChatTransport implements MessageTransport
{
    public const OUTBOUND_PREFIX = 'internal.out.';

    public function send(Message $message): SendResult
    {
        return new SendResult(self::OUTBOUND_PREFIX.strtolower((string) Str::ulid()));
    }

    public function name(): string
    {
        return 'internal_chat';
    }
}
