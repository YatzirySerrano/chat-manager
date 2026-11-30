<?php

use App\Enums\AuditAction;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\ControlDesk\ControlDeskDayOverride;
use App\Models\ControlDesk\ControlDeskFinding;
use App\Models\ControlDesk\ControlDeskSchedule;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Services\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;

/*
| Who sees which board of Mesa de Control, who writes findings and who
| configures it (docs/mesa-de-control.md, section 6), and the data
| migration that grants the new permissions to existing roles.
*/

beforeEach(function () {
    $this->sales = Department::factory()->create();
    $this->support = Department::factory()->create();
    $this->analyst = User::factory()->agent()->inDepartments($this->sales)->create();
    $this->colleague = User::factory()->agent()->inDepartments($this->sales)->create();
    $this->stranger = User::factory()->agent()->inDepartments($this->support)->create();
    $this->supervisor = User::factory()->supervisor()->inDepartments($this->sales)->create();
    $this->admin = User::factory()->administrator()->create();
});

test('an analyst sees only their own board, never the team or a colleague', function () {
    $this->actingAs($this->analyst)->get(route('control-desk.index'))->assertRedirect(route('control-desk.mine'));
    $this->actingAs($this->analyst)->get(route('control-desk.mine'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('control-desk/Analyst', false)
            ->where('board.analyst.id', $this->analyst->id)
            ->where('board.can.edit_findings', true)
            ->where('canSeeTeam', false)
            ->where('filterOptions.analysts', [['id' => $this->analyst->id, 'name' => $this->analyst->name]])
            ->has('filters')
            ->has('filterOptions.outcomes', 3));

    $this->actingAs($this->analyst)->get(route('control-desk.team'))->assertForbidden();
    $this->actingAs($this->analyst)->get(route('control-desk.analyst', $this->colleague))->assertForbidden();
    $this->actingAs($this->analyst)->get(route('control-desk.settings.show'))->assertForbidden();

    // The detail of an analyst is always their own, whatever the filter says.
    $this->actingAs($this->analyst)->getJson(route('control-desk.detail', ['metric' => 'processed', 'analyst' => $this->colleague->id]))
        ->assertOk()
        ->assertJsonPath('meta.total', 0);
    $this->actingAs($this->analyst)->getJson(route('control-desk.detail', ['metric' => 'nonsense']))->assertUnprocessable();
});

test('the management sees the team panel and the boards of analysts within reach only', function () {
    $this->actingAs($this->supervisor)->get(route('control-desk.index'))->assertRedirect(route('control-desk.team'));
    $this->actingAs($this->supervisor)->get(route('control-desk.team'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('control-desk/Team', false)
            ->where('board.can.configure', false)
            ->has('board.pareto')
            ->has('filterOptions.departments', 1));
    $this->actingAs($this->supervisor)->get(route('control-desk.analyst', $this->analyst))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canSeeTeam', true)->where('board.analyst.id', $this->analyst->id));
    $this->actingAs($this->supervisor)->get(route('control-desk.analyst', $this->stranger))->assertNotFound();
    $this->actingAs($this->admin)->get(route('control-desk.analyst', $this->stranger))->assertOk();

    $nobody = User::factory()->create();
    $this->actingAs($nobody)->get(route('control-desk.index'))->assertForbidden();
});

test('findings: the analyst writes on their own board, the management on any board within reach, all audited', function () {
    $finding = ['scope' => 'analyst', 'user_id' => $this->analyst->id, 'period' => 'week', 'date' => '2026-11-18', 'finding' => 'Retraso en sucursal Centro', 'action' => 'Llamar a la gerente', 'responsible' => 'Ana', 'due_date' => '2026-11-27'];

    $this->actingAs($this->analyst)->post(route('control-desk.findings.store'), $finding)->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($this->analyst)->post(route('control-desk.findings.store'), [...$finding, 'user_id' => $this->colleague->id])->assertForbidden();
    $this->actingAs($this->analyst)->post(route('control-desk.findings.store'), [...$finding, 'scope' => 'team', 'user_id' => null])->assertForbidden();
    $this->actingAs($this->supervisor)->post(route('control-desk.findings.store'), [...$finding, 'user_id' => $this->stranger->id])->assertForbidden();
    $this->actingAs($this->supervisor)->post(route('control-desk.findings.store'), [...$finding, 'scope' => 'team', 'user_id' => null])->assertSessionHasNoErrors();
    $this->actingAs($this->analyst)->post(route('control-desk.findings.store'), [...$finding, 'finding' => ''])->assertSessionHasErrors('finding');

    $own = ControlDeskFinding::query()->where('scope', 'analyst')->sole();

    expect($own)
        ->period_type->toBe('week')
        ->and($own->period_start->toDateString())->toBe('2026-11-16')
        ->and($own->period_end->toDateString())->toBe('2026-11-22')
        ->and($own->author_id)->toBe($this->analyst->id);

    $this->actingAs($this->analyst)->get(route('control-desk.mine', ['period' => 'week', 'date' => '2026-11-18']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('board.findings', 1)
            ->where('board.findings.0.finding', 'Retraso en sucursal Centro')
            ->where('board.findings.0.author', $this->analyst->name));
    // A day of another week does not show it.
    $this->actingAs($this->analyst)->get(route('control-desk.mine', ['period' => 'day', 'date' => '2026-11-25']))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('board.findings', 0));

    $this->actingAs($this->colleague)->put(route('control-desk.findings.update', $own), ['finding' => 'Otro'])->assertForbidden();
    $this->actingAs($this->supervisor)->put(route('control-desk.findings.update', $own), ['finding' => 'Retraso corregido', 'action' => null])->assertSessionHasNoErrors();
    expect($own->refresh())->finding->toBe('Retraso corregido')->action->toBeNull();

    $this->actingAs($this->analyst)->delete(route('control-desk.findings.destroy', $own))->assertRedirect();
    expect(ControlDeskFinding::query()->whereKey($own->id)->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', AuditAction::ControlDeskFindingCreated)->count())->toBe(2)
        ->and(AuditLog::query()->where('action', AuditAction::ControlDeskFindingUpdated)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', AuditAction::ControlDeskFindingDeleted)->count())->toBe(1);
});

test('the configuration saves schedules, incidences and settings, audited, only for control-desk.configure', function () {
    $this->actingAs($this->supervisor)->put(route('control-desk.settings.update'), [])->assertForbidden();

    $this->actingAs($this->admin)->get(route('control-desk.settings.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('control-desk/Settings', false)
            ->where('settings', ['sla_minutes' => 60, 'opening_minutes_per_day' => 480, 'opening_days' => [1, 2, 3, 4, 5], 'department_ids' => []])
            ->where('analysts', fn ($analysts): bool => collect($analysts)->contains(fn (array $row): bool => $row['id'] === $this->analyst->id
                && $row['schedules']['1'] === ['goal' => 0, 'net_minutes' => 0, 'available_minutes' => 0]))
            ->has('departments', 2));

    $week = [];
    foreach (range(1, 7) as $day) {
        $week[$day] = ['goal' => $day <= 5 ? 20 : 0, 'net_minutes' => $day <= 5 ? 480 : 0, 'available_minutes' => $day <= 5 ? 510 : 0];
    }

    $this->actingAs($this->admin)->put(route('control-desk.settings.schedules.update', $this->analyst), ['schedules' => $week])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('control-desk.settings.schedules.update', $this->analyst), ['schedules' => [9 => $week[1]]])->assertSessionHasErrors('schedules');

    // Days left at zero need no row.
    expect(ControlDeskSchedule::query()->where('user_id', $this->analyst->id)->count())->toBe(5)
        ->and(ControlDeskSchedule::query()->where('user_id', $this->analyst->id)->where('weekday', 1)->value('available_minutes'))->toBe(510);

    $this->actingAs($this->admin)->post(route('control-desk.settings.overrides.store'), ['user_id' => $this->analyst->id, 'date' => '2026-12-01', 'goal' => 0, 'net_minutes' => 0, 'reason' => 'Vacaciones'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('control-desk.settings.overrides.store'), ['user_id' => $this->analyst->id, 'date' => '2026-12-01', 'goal' => 10, 'net_minutes' => 240, 'reason' => 'Media jornada'])->assertSessionHasNoErrors();
    $override = ControlDeskDayOverride::query()->sole();
    expect($override)->goal->toBe(10)->available_minutes->toBeNull()->reason->toBe('Media jornada');

    $this->actingAs($this->admin)->delete(route('control-desk.settings.overrides.destroy', $override))->assertRedirect();
    expect(ControlDeskDayOverride::query()->exists())->toBeFalse();

    $this->actingAs($this->admin)->put(route('control-desk.settings.update'), ['sla_minutes' => 90, 'opening_minutes_per_day' => 540, 'opening_days' => [6, 1, 2], 'department_ids' => [$this->sales->id]])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('control-desk.settings.update'), ['sla_minutes' => 0, 'opening_minutes_per_day' => 540, 'opening_days' => [8], 'department_ids' => [999999]])
        ->assertSessionHasErrors(['sla_minutes', 'opening_days.0', 'department_ids.0']);

    $settings = app(PlatformSettings::class);
    expect($settings->get('control_desk.sla_minutes'))->toBe(90)
        ->and($settings->get('control_desk.opening_days'))->toBe([1, 2, 6])
        ->and($settings->get('control_desk.department_ids'))->toBe([$this->sales->id])
        // The farewell of the desk chat keeps its values.
        ->and($settings->get('control_desk.farewell_enabled'))->toBeFalse()
        ->and(AuditLog::query()->where('action', AuditAction::ControlDeskSettingsUpdated)->sole()->properties['changes'])->toHaveKey('control_desk.sla_minutes')
        ->and(AuditLog::query()->where('action', AuditAction::ControlDeskScheduleUpdated)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', AuditAction::ControlDeskOverrideSaved)->count())->toBe(2)
        ->and(AuditLog::query()->where('action', AuditAction::ControlDeskOverrideDeleted)->count())->toBe(1);
});

test('the data migration grants the boards to existing roles by what they already do', function () {
    $names = ['control-desk.view-own', 'control-desk.view-team', 'control-desk.configure'];
    $custom = Role::create(['name' => 'gerencia', 'guard_name' => 'web', 'label' => 'Gerencia', 'scope' => 'departments']);
    $custom->givePermissionTo(Permission::ViewReports->value);
    $personal = Role::create(['name' => 'consulta', 'guard_name' => 'web', 'label' => 'Consulta', 'scope' => 'assigned']);
    $personal->givePermissionTo(Permission::ViewReports->value);
    DB::table('permissions')->whereIn('name', $names)->delete();

    (require base_path('database/migrations/2026_11_30_100001_add_control_desk_permissions.php'))->up();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $granted = fn (Role|string $role): array => DB::table('role_has_permissions')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('role_id', ($role instanceof Role ? $role : role(DefaultRole::from($role)))->id)
        ->whereIn('permissions.name', $names)
        ->orderBy('permissions.name')
        ->pluck('permissions.name')
        ->all();

    expect($granted('admin'))->toBe(['control-desk.configure', 'control-desk.view-own', 'control-desk.view-team'])
        ->and($granted('administrator'))->toBe(['control-desk.configure', 'control-desk.view-own', 'control-desk.view-team'])
        ->and($granted('supervisor'))->toBe(['control-desk.view-own', 'control-desk.view-team'])
        ->and($granted('agent'))->toBe(['control-desk.view-own'])
        ->and($granted('client'))->toBe([])
        ->and($granted($custom))->toBe(['control-desk.view-team'])
        ->and($granted($personal))->toBe([]);
});
