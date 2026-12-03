<?php

namespace App\Notifications;

use App\Enums\DataScope;
use App\Enums\Permission;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Conversations\ConversationAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who may receive each notification. Every rule goes through the same
 * authorization services the screens use (ConversationAccess, permissions),
 * evaluated on fresh user rows at delivery time.
 */
class NotificationRecipients
{
    /** Upper bound of recipients evaluated for one queue notification. */
    private const MAX_QUEUE_RECIPIENTS = 500;

    public function __construct(private ConversationAccess $access) {}

    /**
     * Active users who could accept the pending conversation right now
     * (active account and role, accept permission, reaching its queue;
     * ConversationAccess::canAccept()). There is no manual availability.
     *
     * @return Collection<int, User>
     */
    public function forPendingConversation(Conversation $conversation, ?int $exceptUserId = null): Collection
    {
        return User::query()
            ->active()
            ->withPermission(Permission::AcceptConversations)
            ->when($exceptUserId !== null, fn (Builder $query) => $query->whereKeyNot($exceptUserId))
            ->where(fn (Builder $reach) => $reach
                ->whereHas('roles', fn (Builder $roles) => $roles->where('scope', DataScope::Global->value))
                ->when($conversation->department_id !== null, fn (Builder $query) => $query
                    ->orWhereHas('departments', fn (Builder $departments) => $departments->whereKey($conversation->department_id))))
            ->with(['roles.permissions', 'departments:id'])
            ->orderBy('id')
            ->limit(self::MAX_QUEUE_RECIPIENTS)
            ->get()
            ->filter(fn (User $user): bool => $this->access->canAccept($user, $conversation))
            ->values();
    }

    /**
     * Whoever must hear about a conversation nobody has taken yet: the
     * people who can accept it (forPendingConversation) plus the
     * administrators (root role, or a role of global scope) who can see it,
     * even without the accept permission. Each one once.
     *
     * @return Collection<int, User>
     */
    public function forUnattendedConversation(Conversation $conversation, ?int $exceptUserId = null): Collection
    {
        $acceptors = $this->forPendingConversation($conversation, $exceptUserId);

        $administrators = User::query()
            ->active()
            ->whereKeyNot($acceptors->pluck('id')->all())
            ->when($exceptUserId !== null, fn (Builder $query) => $query->whereKeyNot($exceptUserId))
            ->whereHas('roles', fn (Builder $roles) => $roles->where(fn (Builder $role) => $role
                ->where('is_root', true)
                ->orWhere('scope', DataScope::Global->value)))
            ->with(['roles.permissions', 'departments:id'])
            ->orderBy('id')
            ->limit(self::MAX_QUEUE_RECIPIENTS)
            ->get()
            ->filter(fn (User $user): bool => $this->access->canView($user, $conversation));

        return $acceptors->concat($administrators)->unique('id')->values();
    }

    /**
     * Everyone who should learn a request was completed: active users who can
     * see the conversation (members of its department that ConversationAccess
     * admits, or a role of global scope / root), minus the person who marked
     * it complete, who already knows. Each one once.
     *
     * @return Collection<int, User>
     */
    public function forCompletedConversation(Conversation $conversation, ?int $exceptUserId = null): Collection
    {
        return User::query()
            ->active()
            ->withPermission(Permission::ViewConversations)
            ->when($exceptUserId !== null, fn (Builder $query) => $query->whereKeyNot($exceptUserId))
            ->where(fn (Builder $reach) => $reach
                ->whereHas('roles', fn (Builder $roles) => $roles->where(fn (Builder $role) => $role
                    ->where('is_root', true)
                    ->orWhere('scope', DataScope::Global->value)))
                ->when($conversation->department_id !== null, fn (Builder $query) => $query
                    ->orWhereHas('departments', fn (Builder $departments) => $departments->whereKey($conversation->department_id))))
            ->with(['roles.permissions', 'departments:id'])
            ->orderBy('id')
            ->limit(self::MAX_QUEUE_RECIPIENTS)
            ->get()
            ->filter(fn (User $user): bool => $this->access->canView($user, $conversation))
            ->values();
    }

    /**
     * The user, if they can still see the conversation.
     */
    public function ifCanView(?int $userId, Conversation $conversation): ?User
    {
        if ($userId === null) {
            return null;
        }

        $user = User::query()->active()->with(['roles.permissions', 'departments:id'])->find($userId);

        return $user !== null && $this->access->canView($user, $conversation) ? $user : null;
    }

    /**
     * Supervisors of a conversation for the automatic SLA alerts: active
     * users holding attention.view who can see it under the same visibility
     * rule as the screens (global scope, or members of its department that
     * ConversationAccess::canView() admits). Never the excluded user (the
     * responsible agent, who is notified as such).
     *
     * @return Collection<int, User>
     */
    public function slaSupervisors(Conversation $conversation, ?int $exceptUserId = null): Collection
    {
        return User::query()
            ->active()
            ->withPermission(Permission::ViewAttention)
            ->when($exceptUserId !== null, fn (Builder $query) => $query->whereKeyNot($exceptUserId))
            ->where(fn (Builder $reach) => $reach
                ->whereHas('roles', fn (Builder $roles) => $roles->where('scope', DataScope::Global->value))
                ->when($conversation->department_id !== null, fn (Builder $query) => $query
                    ->orWhereHas('departments', fn (Builder $departments) => $departments->whereKey($conversation->department_id))))
            ->with(['roles.permissions', 'departments:id'])
            ->orderBy('id')
            ->limit(self::MAX_QUEUE_RECIPIENTS)
            ->get()
            ->filter(fn (User $user): bool => $this->access->canView($user, $conversation))
            ->values();
    }

    /**
     * The management of Mesa de Control (control-desk.view-team), recipients
     * of the weekly volante credits report.
     *
     * @return Collection<int, User>
     */
    public function controlDeskManagers(): Collection
    {
        return User::query()
            ->active()
            ->withPermission(Permission::ViewTeamControlDesk)
            ->with(['roles.permissions'])
            ->orderBy('id')
            ->limit(self::MAX_QUEUE_RECIPIENTS)
            ->get()
            ->filter(fn (User $user): bool => NotificationKind::VolanteReportReady->concerns($user))
            ->values();
    }

    /**
     * Users responsible for watching the connections (every channel).
     *
     * @return Collection<int, User>
     */
    public function connectionWatchers(): Collection
    {
        return User::query()
            ->active()
            ->where(fn (Builder $query) => $query
                ->withPermission(Permission::ViewConnections)
                ->orWhere(fn (Builder $manage) => $manage->withPermission(Permission::ManageConnections)))
            ->with(['roles.permissions'])
            ->orderBy('id')
            ->get()
            ->filter(fn (User $user): bool => NotificationKind::ConnectionProblem->concerns($user))
            ->values();
    }
}
