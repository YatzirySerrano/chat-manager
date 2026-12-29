<?php

namespace App\Services\Conversations;

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Exceptions\ConversationConflict;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

/**
 * Contacts the team must not attend: the ones carrying an active tag marked
 * «Bloquea la atención» (Tag::$blocks_service), like «PARO DE COLOCACIÓN».
 *
 * While they carry it, their requests cannot be taken from the queue nor
 * distributed (QueueRules, code `service_blocked`) nor completed
 * (CloseConversation), and they get the tag's notice when they write
 * (SendServiceBlockedNotice). Their messages are still received, and «No es
 * solicitud» and returning to «Pendientes» stay available. Removing the tag
 * from the contact lifts everything at once.
 *
 * A request taken with a justified exception to the queue rules may be
 * completed: the exception was already explained and recorded.
 */
class ServiceBlocks
{
    /** The tag that blocks the conversation's contact, or null. */
    public function tagOf(Conversation $conversation): ?Tag
    {
        if ($conversation->relationLoaded('tags')) {
            $tags = $conversation->tags;

            // A partial select without the column says nothing: ask the database.
            if ($tags->every(fn (Tag $tag): bool => array_key_exists('blocks_service', $tag->getAttributes()))) {
                return $tags->first(fn (Tag $tag): bool => $tag->blocks_service && $tag->is_active);
            }
        }

        return Tag::query()
            ->active()
            ->where('blocks_service', true)
            ->whereExists(fn (QueryBuilder $query) => $query->selectRaw('1')->from('contact_tag')
                ->whereColumn('contact_tag.tag_id', 'tags.id')
                ->where('contact_tag.contact_id', $conversation->contact_id))
            ->orderBy('name')
            ->first();
    }

    /**
     * The tag that keeps the request from being completed: the blocking one,
     * unless it was taken with a justified exception.
     */
    public function completionBlock(Conversation $conversation): ?Tag
    {
        $tag = $this->tagOf($conversation);

        return $tag === null || $this->excepted($conversation) ? null : $tag;
    }

    /**
     * @throws ConversationConflict
     */
    public function ensureMayComplete(Conversation $conversation): void
    {
        $tag = $this->completionBlock($conversation);

        if ($tag !== null) {
            throw new ConversationConflict(self::message($tag).' No se puede completar su solicitud.');
        }
    }

    public static function message(Tag $tag): string
    {
        return 'No dar atención: el contacto tiene la etiqueta «'.Str::upper($tag->name).'».';
    }

    /**
     * Leaves the conversations of blocked contacts out of the query.
     *
     * @param  Builder<Conversation>  $query
     */
    public static function exclude(Builder $query): void
    {
        $query->whereNotExists(fn (QueryBuilder $blocked) => $blocked->selectRaw('1')
            ->from('contact_tag')
            ->join('tags as blocking_tags', 'blocking_tags.id', '=', 'contact_tag.tag_id')
            ->whereColumn('contact_tag.contact_id', 'conversations.contact_id')
            ->where('blocking_tags.blocks_service', true)
            ->where('blocking_tags.is_active', true));
    }

    /**
     * Whether whoever attends it now got it through an exception to this
     * rule, since it last entered a queue.
     */
    private function excepted(Conversation $conversation): bool
    {
        if (! in_array($conversation->status, ConversationStatus::attending(), true)) {
            return false;
        }

        $since = (int) ConversationEvent::query()
            ->where('conversation_id', $conversation->id)
            ->whereIn('type', [ConversationEventType::Created, ConversationEventType::Reopened, ConversationEventType::Unassigned])
            ->max('id');

        return ConversationEvent::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', '>', $since)
            ->whereJsonContains('metadata->queue_override->rules', QueueRules::SERVICE_BLOCKED)
            ->exists();
    }
}
