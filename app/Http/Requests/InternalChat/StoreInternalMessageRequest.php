<?php

namespace App\Http\Requests\InternalChat;

use App\Http\Requests\WebChat\StoreVisitorMessageRequest;
use App\Models\User;
use App\Services\InternalChat\InternalChannel;

/**
 * POST team-chat/internal/{connection}/messages: the same text rules as a
 * web chat message (cleaned, trimmed, client uuid for idempotency), for a
 * signed-in user who may write through «Chat interno».
 */
class StoreInternalMessageRequest extends StoreVisitorMessageRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && app(InternalChannel::class)->canWrite($user);
    }
}
