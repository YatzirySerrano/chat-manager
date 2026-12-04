<?php

use App\Enums\ApiAbility;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\Support\ControlDeskFixtures;
use Tests\Support\WebChatFixtures;

/*
| Mesa de Control in the integration API v1 (token ability
| `control-desk:read`): the same figures as the web boards, bounded by the
| token's connections and departments.
*/

beforeEach(function () {
    ControlDeskFixtures::reset();
    $this->travelTo(CarbonImmutable::parse('2026-11-25 18:00:00', 'UTC'));
    $this->analyst = User::factory()->agent()->create(['name' => 'Ana']);
    $this->other = User::factory()->agent()->create(['name' => 'Beto']);
    ControlDeskFixtures::schedule($this->analyst, [1 => [5, 480], 2 => [5, 480]]);
    $this->ids = ControlDeskFixtures::completed($this->analyst, ['approved' => 3, 'cancelled' => 1], ['2026-11-16 17:00:00', '2026-11-17 17:00:00']);
    ControlDeskFixtures::completed($this->other, ['rejected' => 1], ['2026-11-17 17:00:00']);
    $connectionId = Conversation::query()->findOrFail($this->ids[0])->connection_id;

    ['token' => $this->token, 'plain' => $this->plain] = WebChatFixtures::apiToken([
        'connection_ids' => [$connectionId],
        'abilities' => [ApiAbility::ControlDeskRead->value],
    ]);
    $this->week = ['period' => 'week', 'date' => '2026-11-18'];
});

test('the ability control-desk:read is required', function () {
    $this->token->forceFill(['abilities' => [ApiAbility::ConversationsRead->value]])->save();

    foreach (['team', 'pareto', 'requests', 'filters'] as $endpoint) {
        $this->withToken($this->plain)->getJson(route("api.v1.control-desk.{$endpoint}"))
            ->assertForbidden()
            ->assertExactJson(['message' => 'No tienes permiso para realizar esta acción.', 'code' => 'forbidden']);
    }

    $this->flushHeaders()->getJson(route('api.v1.control-desk.team'))->assertUnauthorized();
    expect(ApiAbility::options())->toContain(['value' => 'control-desk:read', 'label' => 'Consultar Mesa de Control']);
});

test('the team board, the analyst board and the Pareto answer the contract shapes', function () {
    $team = $this->withToken($this->plain)->getJson(route('api.v1.control-desk.team', $this->week))->assertOk();

    expect(array_keys($team->json('data')))->toBe(['period', 'results', 'goal', 'capacity', 'analysts', 'team_row', 'pareto', 'days', 'times', 'quality', 'flow', 'findings', 'breakdown'])
        ->and($team->json('data.results.processed'))->toBe(5)
        ->and(array_keys($team->json('data.breakdown')))->toBe(['by_branch', 'by_product', 'by_type'])
        ->and($team->json('data.results.cancelled'))->toBe(1)
        ->and($team->json('data.goal.goal'))->toBe(10)
        ->and($team->json('data.analysts.0.name'))->toBe('Ana');

    $analyst = $this->withToken($this->plain)->getJson(route('api.v1.control-desk.analysts.show', ['analyst' => $this->analyst->id, ...$this->week]))->assertOk();

    expect(array_keys($analyst->json('data')))->toBe(['analyst', 'period', 'results', 'goal', 'days', 'times', 'quality', 'flow', 'findings', 'breakdown'])
        ->and($analyst->json('data.results.processed'))->toBe(4)
        ->and($analyst->json('data.goal.compliance.value'))->toEqual(40);

    $protected = User::factory()->superAdministrator()->create();
    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.analysts.show', ['analyst' => $protected->id]))->assertNotFound();
    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.analysts.show', ['analyst' => 999999]))->assertNotFound();

    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.pareto', $this->week))
        ->assertOk()
        ->assertJsonPath('data.total', 5)
        ->assertJsonPath('data.items.0.label', 'Ana')
        ->assertJsonPath('data.cut_position', 1);

    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.team', ['period' => 'range', 'from' => '2025-01-01', 'to' => '2026-11-01']))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed');
});

test('the requests are paginated with an opaque cursor and absolute links', function () {
    $first = $this->withToken($this->plain)->getJson(route('api.v1.control-desk.requests', [...$this->week, 'limit' => 3]))->assertOk();

    expect($first->json('data'))->toHaveCount(3)
        ->and(array_keys($first->json('meta')))->toBe(['next_cursor', 'prev_cursor', 'limit'])
        ->and($first->json('data.0.url'))->toStartWith('http')
        ->and($first->json('data.0.url'))->toEndWith('/conversations/'.$first->json('data.0.id'));

    $second = $this->withToken($this->plain)->getJson(route('api.v1.control-desk.requests', [...$this->week, 'limit' => 3, 'cursor' => $first->json('meta.next_cursor')]))->assertOk();

    expect($second->json('data'))->toHaveCount(2)
        ->and($second->json('meta.next_cursor'))->toBeNull();

    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.requests', [...$this->week, 'metric' => 'cancelled']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.outcome', 'cancelled')
        ->assertJsonPath('data.0.amount', null);
    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.requests', ['metric' => 'nonsense']))->assertUnprocessable();
    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.requests', ['cursor' => 'garbage']))->assertUnprocessable();
});

test('a token only counts the requests of its connections and departments', function () {
    $department = Department::factory()->create();
    Conversation::query()->whereKey($this->ids[0])->update(['department_id' => $department->id]);

    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.filters'))
        ->assertOk()
        ->assertJsonPath('data.periods', ['day', 'week', 'month', 'range'])
        ->assertJsonPath('data.timezone', 'America/Mexico_City')
        ->assertJsonPath('data.outcomes.2', ['value' => 'cancelled', 'label' => 'Cancelada'])
        ->assertJsonStructure(['data' => ['analysts', 'departments', 'branches', 'products', 'types']]);

    $this->token->forceFill(['department_ids' => [$department->id]])->save();

    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.team', $this->week))
        ->assertOk()
        ->assertJsonPath('data.results.processed', 1);
    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.filters'))
        ->assertJsonPath('data.departments', [['id' => $department->id, 'name' => $department->name]]);

    $this->token->forceFill(['department_ids' => null, 'connection_ids' => [WebChatFixtures::connection()->id]])->save();

    $this->withToken($this->plain)->getJson(route('api.v1.control-desk.team', $this->week))
        ->assertOk()
        ->assertJsonPath('data.results.processed', 0);
});

test('docs/openapi/v1.json lists exactly the fields the Mesa de Control endpoints answer', function () {
    $schemas = json_decode((string) file_get_contents(base_path('docs/openapi/v1.json')), true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];
    $fields = fn (string $schema): array => array_keys($schemas[$schema]['properties']);
    $get = fn (string $name, array $parameters = []) => $this->withToken($this->plain)->getJson(route("api.v1.control-desk.{$name}", [...$this->week, ...$parameters]))->assertOk();

    $team = $get('team');
    $analyst = $get('analysts.show', ['analyst' => $this->analyst->id]);
    $requests = $get('requests');

    expect(array_keys($team->json('data')))->toBe($fields('ControlDeskTeamBoard'))
        ->and(array_keys($team->json('data.results')))->toBe($fields('ControlDeskResults'))
        ->and(array_keys($team->json('data.analysts.0')))->toBe($fields('ControlDeskAnalystRow'))
        ->and(array_keys($team->json('data.pareto')))->toBe($fields('ControlDeskPareto'))
        ->and(array_keys($team->json('data.pareto.items.0')))->toBe($fields('ControlDeskParetoItem'))
        ->and(array_keys($team->json('data.days.0')))->toBe($fields('ControlDeskDayRow'))
        ->and(array_keys($team->json('data.times')))->toBe($fields('ControlDeskTimes'))
        ->and(array_keys($team->json('data.quality')))->toBe($fields('ControlDeskQuality'))
        ->and(array_keys($team->json('data.flow')))->toBe($fields('ControlDeskFlow'))
        ->and(array_keys($team->json('data.period')))->toBe($fields('ControlDeskPeriod'))
        ->and(array_keys($analyst->json('data')))->toBe($fields('ControlDeskAnalystBoard'))
        ->and(array_keys($requests->json('data.0')))->toBe($fields('ControlDeskRequest'))
        ->and(array_keys($this->withToken($this->plain)->getJson(route('api.v1.control-desk.filters'))->json('data')))->toBe($fields('ControlDeskFilterOptions'));
});
