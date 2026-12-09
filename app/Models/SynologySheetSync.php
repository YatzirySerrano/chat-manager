<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A conversation waiting for, or done with, its write to «ATENCION A
 * SOLICITUDES» (App\Services\SynologySheets\RequestSheetSync).
 *
 * @property int $id
 * @property int $conversation_id
 * @property string $state pending | synced | failed
 * @property int $attempts
 * @property string|null $last_error
 * @property Carbon|null $requested_at
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $synced_at
 */
class SynologySheetSync extends Model
{
    public const PENDING = 'pending';

    public const SYNCED = 'synced';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Conversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
