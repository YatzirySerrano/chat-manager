<?php

namespace App\Services\ControlDesk;

use App\Enums\DataScope;
use App\Enums\Permission;
use App\Models\ApiToken;
use App\Models\Connection;
use App\Models\User;
use App\Services\Analytics\AnalyticsScope;
use App\Support\ProtectedAccounts;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who is looking at Mesa de Control and what they reach:
 *
 * - a person: the requests within the data scope of their role
 *   (AnalyticsScope, by the analyst the request is attributed to and its
 *   department) and the analysts they may see (User::visibleTo(), without
 *   protected accounts unless they are the root authority);
 * - an integration token (API v1): the requests of its connections and
 *   departments, every analyst but the protected accounts.
 */
final class ControlDeskReach
{
    /**
     * The analyst responsible for a request: who closed it, otherwise who
     * attends it.
     */
    public const ANALYST_SQL = 'COALESCE(conversations.closed_by_user_id, conversations.assigned_user_id)';

    private function __construct(
        public readonly ?User $viewer,
        public readonly ?ApiToken $token,
    ) {}

    public static function forUser(User $viewer): self
    {
        return new self($viewer, null);
    }

    public static function forToken(ApiToken $token): self
    {
        return new self(null, $token);
    }

    /**
     * Restrict a query on the conversations table to the reach.
     */
    public function apply(Builder $query): Builder
    {
        if ($this->viewer !== null) {
            // A personal board (only control-desk.view-own) reaches only the analyst's own requests.
            if (! $this->viewer->holdsPermission(Permission::ViewTeamControlDesk)) {
                return $query->whereRaw(self::ANALYST_SQL.' = ?', [$this->viewer->id]);
            }

            return app(AnalyticsScope::class)->apply($query, $this->viewer, DB::raw(self::ANALYST_SQL), 'conversations.department_id');
        }

        if ($this->token !== null) {
            $query->whereIn('conversations.connection_id', Connection::query()
                ->select('id')
                ->whereKey(array_map('intval', $this->token->connection_ids))
                ->notDeleted()
                ->toBase());

            if (filled($this->token->department_ids)) {
                $query->whereIn('conversations.department_id', array_map('intval', (array) $this->token->department_ids));
            }

            return $query;
        }

        return $query->whereRaw('1 = 0');
    }

    /**
     * Of the given users, the ones this viewer may see as analysts.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function visibleAnalysts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        if ($this->viewer === null) {
            $protected = app(ProtectedAccounts::class)->ids();

            return array_values(array_diff($ids, $protected));
        }

        if (! $this->viewer->holdsPermission(Permission::ViewTeamControlDesk)) {
            return in_array($this->viewer->id, $ids, true) ? [$this->viewer->id] : [];
        }

        return array_values(User::query()
            ->whereKey($ids)
            ->visibleTo($this->viewer)
            ->withoutProtectedFor($this->viewer)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * Whether the viewer may open the board of this analyst.
     */
    public function canSeeAnalyst(User $analyst): bool
    {
        return $this->visibleAnalysts([$analyst->id]) === [$analyst->id];
    }

    /**
     * Whether the viewer reaches every department (global scope or a token
     * without department restriction).
     */
    public function isGlobal(): bool
    {
        return $this->viewer !== null
            ? $this->viewer->dataScope() === DataScope::Global
            : blank($this->token?->department_ids);
    }
}
