<?php

namespace App\Models;

use App\Concerns\DeletesLogically;
use App\Support\AppColor;
use Database\Factories\TagFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A label for contacts and conversations. Deleting it is logical (see
 * DeletesLogically): a deleted tag cannot be newly assigned but remains
 * visible, as history, where it was already applied.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property AppColor $color
 * @property string|null $description
 * @property bool $is_branch Names the sucursal of the contacts carrying it.
 * @property bool $blocks_service Contacts carrying it are not attended (ServiceBlocks).
 * @property string|null $block_message Automatic notice to a blocked contact who writes; none without it.
 * @property bool $is_active
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'slug', 'color', 'description', 'is_branch', 'blocks_service', 'block_message'])]
class Tag extends Model
{
    /** @use HasFactory<TagFactory> */
    use DeletesLogically, HasFactory;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'is_branch' => false,
        'blocks_service' => false,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'color' => AppColor::class,
            'is_active' => 'boolean',
            'is_branch' => 'boolean',
            'blocks_service' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Contact, $this>
     */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class)->withPivot(['tagged_by_user_id', 'created_at']);
    }

    /**
     * @return BelongsToMany<Conversation, $this>
     */
    public function conversations(): BelongsToMany
    {
        // Through the contact: a conversation carries its contact's tags.
        return $this->belongsToMany(Conversation::class, 'contact_tag', 'tag_id', 'contact_id', 'id', 'contact_id')->withPivot(['tagged_by_user_id', 'created_at']);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @param  Builder<Tag>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
