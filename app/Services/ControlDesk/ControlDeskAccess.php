<?php

namespace App\Services\ControlDesk;

use App\Enums\ConversationOutcome;
use App\Enums\Permission;
use App\Models\ControlDesk\ControlDeskFinding;
use App\Models\Department;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Support\RequestFields\RequestFieldCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
     * Distinct branches, products and types captured in the requests of the
     * last year within reach (at most 300 of each, newest spelling first,
     * deduplicated without regard to case), cached briefly per viewer.
     *
     * Portable on purpose: the values are read in PHP from `request_fields`
     * in chunks instead of with JSON_TABLE, which MariaDB only has since
     * 10.6 and MySQL since 8.0.
     *
     * @return array{branches: list<string>, products: list<string>, types: list<string>}
     */
    public function requestFieldValues(ControlDeskReach $reach): array
    {
        $key = 'control-desk:field-values:'.($reach->viewer !== null ? 'user:'.$reach->viewer->id : 'token:'.($reach->token->id ?? 0));

        /** @var array{branches: list<string>, products: list<string>, types: list<string>} */
        return Cache::remember($key, now()->addMinutes(10), fn (): array => $this->readRequestFieldValues($reach));
    }

    /**
     * @return array{branches: list<string>, products: list<string>, types: list<string>}
     */
    private function readRequestFieldValues(ControlDeskReach $reach): array
    {
        $limit = 300;
        $filters = new ControlDeskFilters(ControlDeskPeriod::resolve('day', null, null, null, $this->timezone()));
        $query = $this->metrics->constrain(DB::table('conversations'), $reach, $filters)
            ->whereNotNull('conversations.request_fields')
            ->where('conversations.created_at', '>=', CarbonImmutable::now()->subYear()->format('Y-m-d H:i:s'))
            ->select(['conversations.id', 'conversations.request_fields']);

        /** @var array<string, array<string, string>> $values normalized value => first spelling seen */
        $values = ['sucursal' => [], 'producto' => [], 'tipo' => []];

        $query->chunkByIdDesc(500, function ($rows) use (&$values, $limit): bool {
            foreach ($rows as $row) {
                $fields = RequestFieldCatalog::values(is_string($row->request_fields) ? json_decode($row->request_fields, true) : $row->request_fields);

                foreach (array_keys($values) as $field) {
                    $value = trim((string) ($fields[$field] ?? ''));
                    $normalized = mb_strtolower($value);

                    if ($value !== '' && mb_strlen($value) <= 160 && ! isset($values[$field][$normalized]) && count($values[$field]) < $limit) {
                        $values[$field][$normalized] = $value;
                    }
                }
            }

            // Stop reading once every list is full.
            return count($values['sucursal']) < $limit || count($values['producto']) < $limit || count($values['tipo']) < $limit;
        }, 'conversations.id', 'id');

        $sorted = function (array $list): array {
            $list = array_values($list);
            usort($list, fn (string $a, string $b): int => strcmp(mb_strtolower($a), mb_strtolower($b)));

            return $list;
        };

        return [
            'branches' => $sorted($values['sucursal']),
            'products' => $sorted($values['producto']),
            'types' => $sorted($values['tipo']),
        ];
    }
}
