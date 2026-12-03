<?php

namespace App\Models;

use App\Enums\ConversationOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One credit request inside a conversation that holds more than one (a field
 * manager who sent the template several times, for different clients). Each
 * row carries its own request data (same shape as
 * `conversations.request_fields`), the messages that belong to it, and its own
 * credit result. The weekly volante report reads these when a conversation is
 * split; a conversation with no rows keeps behaving as a single request.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $position
 * @property array<int, array{key: string, label: string, value: string}>|null $request_fields
 * @property list<int>|null $message_ids
 * @property ConversationOutcome|null $outcome
 * @property string|null $outcome_amount
 * @property Carbon|null $outcome_at
 * @property int|null $outcome_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConversationRequest extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'request_fields' => 'array',
            'message_ids' => 'array',
            'outcome' => ConversationOutcome::class,
            'outcome_amount' => 'decimal:2',
            'outcome_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'outcome_by_user_id');
    }
}
