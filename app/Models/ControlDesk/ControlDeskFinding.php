<?php

namespace App\Models\ControlDesk;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A finding and its action plan, written on a board of Mesa de Control for
 * a period: the team panel (`scope` team, no user) or the board of one
 * analyst (`scope` analyst, `user_id` the analyst).
 *
 * @property int $id
 * @property string $scope team|analyst
 * @property int|null $user_id
 * @property string $period_type day|week|month|range
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property string $finding
 * @property string|null $action
 * @property string|null $responsible
 * @property Carbon|null $due_date
 * @property int|null $author_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ControlDeskFinding extends Model
{
    public const SCOPE_TEAM = 'team';

    public const SCOPE_ANALYST = 'analyst';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'due_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function analyst(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
