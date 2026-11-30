<?php

namespace App\Models;

use App\Enums\ReprocessCause;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A rework of a request («Registrar reproceso»): the request had to go back
 * a step, for the given cause. The quality block of Mesa de Control reads
 * them (FPY and reprocess rate).
 *
 * @property int $id
 * @property int $conversation_id
 * @property ReprocessCause $cause
 * @property string|null $note
 * @property int|null $user_id Who registered it.
 * @property Carbon|null $created_at
 */
class RequestReprocess extends Model
{
    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cause' => ReprocessCause::class,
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
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
