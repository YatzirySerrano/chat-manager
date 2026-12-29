<?php

namespace App\Actions\Tags;

use App\Actions\Contacts\SaveContactToDirectory;
use App\Actions\Conversations\AssignAutomatically;
use App\Enums\AuditAction;
use App\Models\Contact;
use App\Models\Tag;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SyncContactTags
{
    public function __construct(private AuditLogger $audit, private SaveContactToDirectory $saveContact, private AssignAutomatically $assignAutomatically) {}

    /**
     * Replace the contact's tags with the given ones. Only active tags can be
     * newly attached; inactive tags the contact already carries may remain.
     *
     * @param  list<int>  $tagIds
     * @return array{added: list<string>, removed: list<string>}
     */
    public function handle(Contact $contact, array $tagIds, User $actor): array
    {
        return DB::transaction(function () use ($contact, $tagIds, $actor): array {
            Contact::query()->whereKey($contact->id)->lockForUpdate()->first();

            $currentIds = $contact->tags()->pluck('tags.id')->map(fn (mixed $id): int => (int) $id)->all();
            $requestedIds = array_values(array_unique($tagIds));

            $addedIds = array_values(array_diff($requestedIds, $currentIds));
            $removedIds = array_values(array_diff($currentIds, $requestedIds));

            $added = Tag::query()->whereKey($addedIds)->orderBy('name')->get(['id', 'name', 'is_active']);
            $deleted = $added->filter(fn (Tag $tag): bool => $tag->isDeleted());

            if ($deleted->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'tag_ids' => $deleted->count() === 1
                        ? "La etiqueta «{$deleted->first()->name}» está eliminada y no puede asignarse."
                        : 'Las etiquetas «'.$deleted->pluck('name')->join('», «', '» y «').'» están eliminadas y no pueden asignarse.',
                ]);
            }

            $removed = Tag::query()->whereKey($removedIds)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Tag $tag): string => $tag->name)
                ->all();

            if ($addedIds === [] && $removedIds === []) {
                return ['added' => [], 'removed' => []];
            }

            if ($removedIds !== []) {
                $contact->tags()->detach($removedIds);

                // Unblocked: what waited for it may be distributed again (ServiceBlocks).
                if (Tag::query()->whereKey($removedIds)->where('blocks_service', true)->exists()) {
                    $this->assignAutomatically->distributeAllQueuesAfterCommit();
                }
            }

            if ($addedIds !== []) {
                $now = now();
                $contact->tags()->attach(array_fill_keys($addedIds, [
                    'tagged_by_user_id' => $actor->id,
                    'created_at' => $now,
                ]));
            }

            $changes = [
                'added' => array_values($added->map(fn (Tag $tag): string => $tag->name)->all()),
                'removed' => array_values($removed),
            ];

            $this->audit->record(AuditAction::ContactTagsChanged, $contact, $changes, $actor);

            // Tagging somebody means the team is working with them: an
            // unknown sender becomes a saved contact listed in Contactos.
            if ($addedIds !== [] && ! $contact->isSaved() && $actor->can('saveToDirectory', $contact)) {
                $this->saveContact->promote($contact, $actor, 'tags');
            }

            return $changes;
        });
    }
}
