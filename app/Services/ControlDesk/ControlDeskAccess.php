<?php

namespace App\Services\ControlDesk;

use App\Enums\ConversationOutcome;
use App\Enums\Permission;
use App\Models\ControlDesk\ControlDeskFinding;
use App\Models\Department;
use App\Models\User;
use App\Services\PlatformSettings;

/**
 * Who may open which board of Mesa de Control, write findings on it and
 * filter by what (docs/mesa-de-control.md, section 6):
 *
 * - control-desk.view-own: the analyst's own board;
 * - control-desk.view-team: the team panel and the board of any analyst
 *   within reach (User::visibleTo(), protected accounts aside);
 * - control-desk.configure: schedules, goals, incidences and settings;
 * - findings: the team (view-team) on any board within reach, the analyst on
 *   their own.
 */
class ControlDeskAccess
{
    public function __construct(
        private ControlDeskMetrics $metrics,
        private ControlDeskPlan $plan,
        private PlatformSettings $settings,
    ) {}

    public function canViewTeam(User $user): bool
    {
        return $user->holdsPermission(Permission::ViewTeamControlDesk);
    }

    public function canViewOwn(User $user): bool
    {
        return $user->holdsPermission(Permission::ViewOwnControlDesk) || $this->canViewTeam($user);
    }

    public function canConfigure(User $user): bool
    {
        return $user->holdsPermission(Permission::ConfigureControlDesk);
    }

    public function canExport(User $user): bool
    {
        return $user->holdsPermission(Permission::ExportReports);
    }

    /**
     * Whether the user may open the board of this analyst.
     */
    public function canViewAnalyst(User $user, User $analyst): bool
    {
        if ($user->is($analyst)) {
            return $this->canViewOwn($user);
        }

        return $this->canViewTeam($user) && ControlDeskReach::forUser($user)->canSeeAnalyst($analyst);
    }

    /**
     * Whether the user may write findings on a board: the team panel
     * (scope team, no analyst) or the board of one analyst.
     */
    public function canEditFindings(User $user, string $scope, ?int $analystId): bool
    {
        if ($scope === ControlDeskFinding::SCOPE_TEAM) {
            return $this->canViewTeam($user);
        }

        if ($analystId === null) {
            return false;
        }

        if ($analystId === $user->id) {
            return $this->canViewOwn($user);
        }

        $analyst = User::query()->find($analystId);

        return $analyst !== null && $this->canViewTeam($user) && ControlDeskReach::forUser($user)->canSeeAnalyst($analyst);
    }

    public function timezone(): string
    {
        return (string) $this->settings->get('general.timezone', config('app.timezone'));
    }

    /**
     * What the filters of a board offer to this viewer.
     *
     * @return array{analysts: list<array{id: int, name: string}>, departments: list<array{id: int, name: string, color: string|null}>, branches: list<string>, products: list<string>, types: list<string>, outcomes: list<array{value: string, label: string}>}
     */
    public function filterOptions(User $viewer): array
    {
        $reach = ControlDeskReach::forUser($viewer);
        $team = $this->canViewTeam($viewer);

        $analysts = $team
            ? array_values(User::query()
                ->whereKey($reach->visibleAnalysts(array_values(array_unique([
                    ...$this->plan->configuredUserIds(),
                    ...User::query()->active()->withPermission(Permission::ViewOwnControlDesk)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
                ]))))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
                ->all())
            : [['id' => $viewer->id, 'name' => $viewer->name]];

        $departmentIds = $this->metrics->departmentIds();
        $departments = array_values(Department::query()
            ->visibleTo($viewer)
            ->when($departmentIds !== [], fn ($query) => $query->whereKey($departmentIds))
            ->orderBy('name')
            ->get()
            ->map(fn (Department $department): array => ['id' => $department->id, 'name' => $department->name, 'color' => $department->color->value])
            ->all());

        return [
            'analysts' => $analysts,
            'departments' => $departments,
            ...$this->requestFieldValues($reach),
            'outcomes' => ConversationOutcome::options(),
        ];
    }

    /**
     * Branches, products and types captured in the requests of the last year
     * within reach, normalized as filter options (ControlDeskFieldValues).
     *
     * @return array{branches: list<string>, products: list<string>, types: list<string>}
     */
    public function requestFieldValues(ControlDeskReach $reach): array
    {
        return $this->metrics->fieldOptions($reach);
    }
}
