<?php

namespace App\Http\Resources;

use App\Models\Tag;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tag
 */
class TagResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'color' => $this->color->value,
            'description' => $this->description,
            'is_branch' => $this->is_branch,
            'blocks_service' => $this->blocks_service,
            'block_message' => $this->block_message,
            'is_active' => $this->is_active,
            'is_deleted' => $this->isDeleted(),
            'contacts_count' => $this->whenCounted('contacts'),
            'conversations_count' => $this->whenCounted('conversations'),
            'created_at' => $this->created_at?->toIso8601String(),
            'can' => [
                'update' => $request->user()?->can('update', $this->resource) ?? false,
                'delete' => $request->user()?->can('delete', $this->resource) ?? false,
                'restore' => $request->user()?->can('restore', $this->resource) ?? false,
                // Irreversible (permanent-deletion.*, Superadministrador): only for records already deleted.
                'purge' => $request->user()?->can('deletePermanently', $this->resource) ?? false,
            ],
        ];
    }
}
