<?php

namespace App\Models\ControlDesk;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The schedule of one analyst on one ISO weekday (1 = Monday … 7 = Sunday):
 * requests expected, net working minutes and person-minutes available.
 *
 * @property int $id
 * @property int $user_id
 * @property int $weekday
 * @property int $goal
 * @property int $net_minutes
 * @property int $available_minutes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ControlDeskSchedule extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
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
