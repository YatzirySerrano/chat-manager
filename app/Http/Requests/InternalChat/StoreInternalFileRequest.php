<?php

namespace App\Http\Requests\InternalChat;

use App\Http\Requests\WebChat\StoreVisitorFileRequest;
use App\Models\User;
use App\Services\InternalChat\InternalChannel;

/**
 * POST team-chat/internal/{connection}/files (multipart): one file with an
 * optional caption, inspected by its real type with the same rules as a web
 * chat upload (VisitorFiles), for a user who may write through «Chat
 * interno».
 */
class StoreInternalFileRequest extends StoreVisitorFileRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && app(InternalChannel::class)->canWrite($user);
    }
}
