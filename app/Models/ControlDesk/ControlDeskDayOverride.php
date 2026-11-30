<?php

namespace App\Models\ControlDesk;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An incidence of one analyst on one day (vacations, permit, absence, half
 * day…). A null value takes the one of the weekly schedule.
 *
 * @property int $id
 * @property int $user_id
 * @property Carbon $date
 * @property int|null $goal
 * @property int|null $net_minutes
 * @property int|null $available_minutes
 * @property string|null $reason
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ControlDeskDayOverride extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'goal' => 'integer',
            'net_minutes' => 'integer',
            'available_minutes' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
