<?php

namespace App\Http\Controllers\ControlDesk;

use App\Actions\Settings\UpdatePlatformSettings;
use App\Enums\AuditAction;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\ControlDesk\ControlDeskDayOverride;
use App\Models\ControlDesk\ControlDeskSchedule;
use App\Models\Department;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ControlDesk\ControlDeskAccess;
use App\Services\ControlDesk\ControlDeskPlan;
use App\Services\PlatformSettings;
use App\Support\SaveToast;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configuration of Mesa de Control (control-desk.configure): the weekly
 * schedule and goals of each analyst, the incidences of a day, and the
 * settings (departments, closing SLA, opening hours of the takt time).
 * Every change is audited.
 */
class ControlDeskSettingsController extends Controller
{
    /** Upcoming incidences listed per analyst (past ones stay in the database). */
    private const OVERRIDES_SINCE_DAYS = 31;

    public function __construct(
        private ControlDeskAccess $access,
        private AuditLogger $audit,
    ) {}

    public function show(Request $request, PlatformSettings $settings, ControlDeskPlan $plan): Response
    {
        $actor = $this->authorizeConfigure($request);

        $ids = array_values(array_unique([
            ...$plan->configuredUserIds(),
            ...User::query()->active()->withPermission(Permission::ViewOwnControlDesk)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        ]));
        $analysts = User::query()
            ->whereKey($ids)
            ->visibleTo($actor)
            ->withoutProtectedFor($actor)
            ->orderBy('name')
            ->get(['id', 'name']);
        $schedules = ControlDeskSchedule::query()->whereIn('user_id', $analysts->modelKeys())->get()->groupBy('user_id');
        $since = CarbonImmutable::now($this->access->timezone())->subDays(self::OVERRIDES_SINCE_DAYS)->toDateString();
        $overrides = ControlDeskDayOverride::query()
            ->whereIn('user_id', $analysts->modelKeys())
            ->where('date', '>=', $since)
            ->orderBy('date')
            ->get()
            ->groupBy('user_id');

        return Inertia::render('control-desk/Settings', [
            'analysts' => $analysts->map(function (User $analyst) use ($schedules, $overrides): array {
                $own = $schedules->get($analyst->id, collect())->keyBy('weekday');
                $week = [];

                for ($weekday = 1; $weekday <= 7; $weekday++) {
                    $day = $own->get($weekday);
                    $week[(string) $weekday] = [
                        'goal' => $day->goal ?? 0,
                        'net_minutes' => $day->net_minutes ?? 0,
                        'available_minutes' => $day->available_minutes ?? 0,
                    ];
                }

                return [
                    'id' => $analyst->id,
                    'name' => $analyst->name,
                    'schedules' => $week,
                    'overrides' => $overrides->get($analyst->id, collect())->map(fn (ControlDeskDayOverride $override): array => self::presentOverride($override))->values()->all(),
                ];
            })->values()->all(),
            'settings' => [
                'sla_minutes' => (int) $settings->get('control_desk.sla_minutes', 60),
                'opening_minutes_per_day' => (int) $settings->get('control_desk.opening_minutes_per_day', 480),
                'opening_days' => array_values(array_map('intval', (array) $settings->get('control_desk.opening_days', [1, 2, 3, 4, 5]))),
                'department_ids' => array_values(array_map('intval', (array) $settings->get('control_desk.department_ids', []))),
            ],
            'departments' => Department::query()
                ->orderBy('name')
                ->get()
                ->map(fn (Department $department): array => ['id' => $department->id, 'name' => $department->name, 'color' => $department->color->value])
                ->values()
                ->all(),
        ]);
    }

    /**
     * The four settings of Mesa de Control, audited through the platform
     * settings (only what changed).
     */
    public function update(Request $request, UpdatePlatformSettings $update): RedirectResponse
    {
        $actor = $this->authorizeConfigure($request);

        $validated = $request->validate([
            'sla_minutes' => ['required', 'integer', 'min:1', 'max:43200'],
            'opening_minutes_per_day' => ['required', 'integer', 'min:1', 'max:1440'],
            'opening_days' => ['present', 'array', 'max:7'],
            'opening_days.*' => ['integer', 'between:1,7', 'distinct'],
            'department_ids' => ['present', 'array'],
            'department_ids.*' => ['integer', 'distinct', Rule::exists('departments', 'id')],
        ], [], [
            'sla_minutes' => 'SLA de cierre',
            'opening_minutes_per_day' => 'minutos de apertura por día',
            'opening_days' => 'días de apertura',
            'department_ids' => 'departamentos',
        ]);

        $days = array_map('intval', $validated['opening_days']);
        sort($days);
        $departments = array_map('intval', $validated['department_ids']);
        sort($departments);

        $changes = $update->handle(['control_desk' => [
            'sla_minutes' => (int) $validated['sla_minutes'],
            'opening_minutes_per_day' => (int) $validated['opening_minutes_per_day'],
            'opening_days' => $days,
            'department_ids' => $departments,
        ]], $actor, AuditAction::ControlDeskSettingsUpdated);

        SaveToast::flash($changes !== [], 'Ajustes de Mesa de Control guardados.');

        return back();
    }

    /**
     * The seven weekdays of one analyst at once (1 = Monday … 7 = Sunday).
     */
    public function updateSchedule(Request $request, User $user): RedirectResponse
    {
        $actor = $this->authorizeConfigure($request);
        abort_unless(User::query()->whereKey($user->id)->visibleTo($actor)->withoutProtectedFor($actor)->exists(), 404);

        $validated = $request->validate([
            'schedules' => ['required', 'array'],
            'schedules.*' => ['array'],
            'schedules.*.goal' => ['required', 'integer', 'min:0', 'max:1000'],
            'schedules.*.net_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'schedules.*.available_minutes' => ['required', 'integer', 'min:0', 'max:14400'],
        ], [], [
            'schedules.*.goal' => 'meta',
            'schedules.*.net_minutes' => 'minutos netos',
            'schedules.*.available_minutes' => 'minutos disponibles',
        ]);

        foreach (array_keys($validated['schedules']) as $weekday) {
            if (! in_array((int) $weekday, range(1, 7), true) || (string) (int) $weekday !== (string) $weekday) {
                throw ValidationException::withMessages(['schedules' => 'Los días de la semana van del 1 (lunes) al 7 (domingo).']);
            }
        }

        $changed = DB::transaction(function () use ($validated, $user, $actor): bool {
            $current = ControlDeskSchedule::query()->where('user_id', $user->id)->lockForUpdate()->get()->keyBy('weekday');
            $changes = [];

            foreach ($validated['schedules'] as $weekday => $values) {
                $weekday = (int) $weekday;
                $new = ['goal' => (int) $values['goal'], 'net_minutes' => (int) $values['net_minutes'], 'available_minutes' => (int) $values['available_minutes']];
                $existing = $current->get($weekday);
                $old = $existing === null ? ['goal' => 0, 'net_minutes' => 0, 'available_minutes' => 0] : ['goal' => $existing->goal, 'net_minutes' => $existing->net_minutes, 'available_minutes' => $existing->available_minutes];

                if ($old === $new) {
                    continue;
                }

                $schedule = $existing ?? new ControlDeskSchedule;
                $schedule->forceFill(['user_id' => $user->id, 'weekday' => $weekday, ...$new])->save();
                $changes[(string) $weekday] = ['old' => $old, 'new' => $new];
            }

            if ($changes === []) {
                return false;
            }

            $this->audit->record(AuditAction::ControlDeskScheduleUpdated, $user, ['changes' => $changes], $actor);

            return true;
        });

        SaveToast::flash($changed, "Jornada y metas de {$user->name} guardadas.");

        return back();
    }

    /**
     * An incidence of one analyst on one day, created or replaced.
     */
    public function storeOverride(Request $request): RedirectResponse
    {
        $actor = $this->authorizeConfigure($request);

        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'date' => ['required', 'date_format:Y-m-d'],
            'goal' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'net_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'available_minutes' => ['nullable', 'integer', 'min:0', 'max:14400'],
            'reason' => ['nullable', 'string', 'max:160'],
        ], [], [
            'user_id' => 'analista',
            'date' => 'fecha',
            'goal' => 'meta',
            'net_minutes' => 'minutos netos',
            'available_minutes' => 'minutos disponibles',
            'reason' => 'motivo',
        ]);

        $user = User::query()->whereKey((int) $validated['user_id'])->visibleTo($actor)->withoutProtectedFor($actor)->first();
        abort_if($user === null, 404);

        DB::transaction(function () use ($validated, $user, $actor): void {
            $override = ControlDeskDayOverride::query()
                ->where('user_id', $user->id)
                ->whereDate('date', $validated['date'])
                ->lockForUpdate()
                ->first() ?? new ControlDeskDayOverride;
            $before = $override->exists ? self::presentOverride($override) : null;

            $override->forceFill([
                'user_id' => $user->id,
                'date' => $validated['date'],
                'goal' => $validated['goal'] ?? null,
                'net_minutes' => $validated['net_minutes'] ?? null,
                'available_minutes' => $validated['available_minutes'] ?? null,
                'reason' => filled($validated['reason'] ?? null) ? trim((string) $validated['reason']) : null,
                'created_by_user_id' => $override->created_by_user_id ?? $actor->id,
            ])->save();

            $this->audit->record(AuditAction::ControlDeskOverrideSaved, $user, ['before' => $before, 'after' => self::presentOverride($override)], $actor);
        });

        SaveToast::flash(true, "Incidencia de {$user->name} guardada.");

        return back();
    }

    public function destroyOverride(Request $request, ControlDeskDayOverride $override): RedirectResponse
    {
        $actor = $this->authorizeConfigure($request);
        $user = User::query()->whereKey($override->user_id)->visibleTo($actor)->withoutProtectedFor($actor)->first();
        abort_if($user === null, 404);

        DB::transaction(function () use ($override, $user, $actor): void {
            $snapshot = self::presentOverride($override);
            $override->delete();
            $this->audit->record(AuditAction::ControlDeskOverrideDeleted, $user, ['override' => $snapshot], $actor);
        });

        SaveToast::flash(true, "Incidencia de {$user->name} eliminada.");

        return back();
    }

    private function authorizeConfigure(Request $request): User
    {
        /** @var User $actor */
        $actor = $request->user();

        abort_unless($this->access->canConfigure($actor), 403);

        return $actor;
    }

    /**
     * @return array{id: int, date: string, goal: int|null, net_minutes: int|null, available_minutes: int|null, reason: string|null}
     */
    private static function presentOverride(ControlDeskDayOverride $override): array
    {
        return [
            'id' => $override->id,
            'date' => $override->date->toDateString(),
            'goal' => $override->goal,
            'net_minutes' => $override->net_minutes,
            'available_minutes' => $override->available_minutes,
            'reason' => $override->reason,
        ];
    }
}
