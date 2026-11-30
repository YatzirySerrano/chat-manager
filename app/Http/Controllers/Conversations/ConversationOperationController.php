<?php

namespace App\Http\Controllers\Conversations;

use App\Exceptions\ConversationConflict;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use App\Services\Conversations\ConversationAccess;
use App\Services\Conversations\ConversationLifecycle;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Shared behavior of the controllers that operate on a conversation.
 */
abstract class ConversationOperationController extends Controller
{
    /**
     * A conversation outside the actor's reach looks exactly like one that
     * does not exist.
     */
    protected function ensureVisible(Conversation $conversation): void
    {
        abort_unless(Gate::allows('view', $conversation), 404);
    }

    /**
     * Read-only endpoints (the chat, its timeline, attachments, «Conversación
     * completa»): also for a colleague of the department who only consults it
     * (ConversationPolicy::consult()).
     */
    protected function ensureConsultable(Conversation $conversation): void
    {
        abort_unless(Gate::allows('consult', $conversation), 404);
    }

    /**
     * Before the engine runs (and outside its lock), only permission and
     * reach are checked: a refusal is a real 403. Whether the state admits
     * the operation is decided by the engine under lock (409).
     *
     * @throws AuthorizationException
     */
    protected function ensurePermitted(User $actor, string $ability, Conversation $conversation): void
    {
        app(ConversationLifecycle::class)->ensurePermitted($actor, $ability, $conversation);
    }

    /**
     * The agent named as destination of an assignment or transfer. Someone
     * outside the actor's scope is only resolved when they could attend the
     * destination department; anyone else "does not exist", so probing ids
     * never reveals the names of people the actor may not see. Protected
     * accounts (root role) do not exist for anyone without the root authority.
     */
    protected function destinationAgent(int $userId, User $actor, ?Department $department): User
    {
        $agent = User::query()->find($userId);

        if ($agent === null
            || $agent->isHiddenFrom($actor)
            || (! User::query()->visibleTo($actor)->whereKey($agent->id)->exists()
                && ! app(ConversationAccess::class)->canAttend($agent, $department))) {
            throw new ConversationConflict('El agente elegido no existe.');
        }

        return $agent;
    }

    /**
     * Back to the page the user was on, or to the list when the operation
     * moved the conversation out of their reach (e.g. after a transfer).
     */
    protected function done(Conversation $conversation, User $actor, string $message, string $type = 'success'): RedirectResponse
    {
        Inertia::flash('toast', ['type' => $type, 'message' => $message]);

        $conversation->refresh();

        if ($actor->fresh()?->can('view', $conversation) ?? false) {
            return back();
        }

        return redirect()->to(ConversationController::listUrl());
    }
}
