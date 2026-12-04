<?php

use App\Enums\ConversationEventType;
use App\Models\Contact;
use App\Models\RequestReprocess;
use App\Models\Tag;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ControlDeskFixtures;

/*
| Mesa de Control figures (docs/mesa-de-control.md, section 9): the
| acceptance numbers of the individual board and the team panel, the
| reasons of the null figures, and the times read from the timeline.
| The week of Monday 2026-11-16 is closed: "now" is 2026-11-25.
*/

beforeEach(function () {
    ControlDeskFixtures::reset();
    $this->travelTo(CarbonImmutable::parse('2026-11-25 18:00:00', 'UTC'));
    $this->admin = User::factory()->administrator()->create();
    $this->week = ['period' => 'week', 'date' => '2026-11-18'];
});

/**
 * Completion moments (UTC) spread over Monday to Friday of the week.
 *
 * @return list<string>
 */
function weekMoments(int $days = 5): array
{
    return array_map(fn (int $day): string => sprintf('2026-11-%02d 17:00:00', 16 + $day), range(0, $days - 1));
}

test('the individual board gives 98 processed, 2.45 per hour, 24.49 minutes each and 98.99 % of a goal of 99', function () {
    $analyst = User::factory()->agent()->create();
    ControlDeskFixtures::schedule($analyst, [1 => [20, 480], 2 => [20, 480], 3 => [20, 480], 4 => [20, 480], 5 => [19, 480]]);
    ControlDeskFixtures::completed($analyst, ['approved' => 61, 'rejected' => 27, 'cancelled' => 10], weekMoments());

    $board = $this->actingAs($analyst)->get(route('control-desk.mine', $this->week))
        ->assertOk()
        ->viewData('page')['props']['board'];

    expect($board['results'])
        ->processed->toBe(98)
        ->approved->toBe(61)
        ->rejected->toBe(27)
        ->cancelled->toBe(10)
        ->authorized_amount->toEqual(61000)
        ->and($board['results']['net_hours']['value'])->toEqual(40)
        ->and(round($board['results']['productivity']['value'], 2))->toBe(2.45)
        ->and(round($board['results']['minutes_per_request']['value'], 2))->toBe(24.49)
        ->and(round($board['results']['approved_pct']['value'], 2))->toBe(62.24)
        ->and($board['goal'])->toMatchArray(['processed' => 98, 'goal' => 99, 'gap' => -1])
        ->and(round($board['goal']['compliance']['value'], 2))->toBe(98.99)
        ->and($board['days'])->toHaveCount(7)
        ->and(array_sum(array_column($board['days'], 'processed')))->toBe(98)
        ->and($board['days'][4])->toMatchArray(['date' => '2026-11-20', 'goal' => 19, 'worked' => true])
        ->and($board['days'][5])->toMatchArray(['worked' => false, 'goal' => 0])
        ->and($board['days'][5]['compliance'])->toBe(['value' => null, 'reason' => 'not_applicable'])
        ->and($board['flow'])->toMatchArray(['received' => 98, 'processed' => 98, 'final_pending' => 0, 'unreconciled' => 0]);
});

test('the team panel sums 666 processed, 272 hours and a goal of 673, and its Pareto groups 6 of 7 analysts', function () {
    $values = [120, 110, 100, 95, 92, 75, 74];
    $analysts = [];

    foreach ($values as $index => $processed) {
        $analyst = User::factory()->agent()->create(['name' => 'Analista '.($index + 1)]);
        $analysts[] = $analyst;

        // The last one works Monday to Thursday only (32 h, goal 79).
        $index === 6
            ? ControlDeskFixtures::schedule($analyst, [1 => [20, 480], 2 => [20, 480], 3 => [20, 480], 4 => [19, 480]])
            : ControlDeskFixtures::schedule($analyst, [1 => [20, 480], 2 => [20, 480], 3 => [20, 480], 4 => [20, 480], 5 => [19, 480]]);

        ControlDeskFixtures::completed($analyst, ['approved' => $processed], weekMoments($index === 6 ? 4 : 5));
    }

    $board = $this->actingAs($this->admin)->get(route('control-desk.team', $this->week))
        ->assertOk()
        ->viewData('page')['props']['board'];

    expect($board['results']['processed'])->toBe(666)
        ->and($board['results']['net_hours']['value'])->toEqual(272)
        ->and(round($board['results']['productivity']['value'], 2))->toBe(2.45)
        ->and(round($board['results']['minutes_per_request']['value'], 2))->toBe(24.50)
        ->and($board['goal']['goal'])->toBe(673)
        ->and(round($board['goal']['compliance']['value'], 2))->toBe(98.96)
        ->and($board['analysts'])->toHaveCount(7)
        ->and($board['analysts'][0])->toMatchArray(['name' => 'Analista 1', 'processed' => 120, 'goal' => 99, 'meets_goal' => true])
        ->and($board['team_row'])->toMatchArray(['processed' => 666, 'goal' => 673, 'meets_goal' => false])
        ->and($board['capacity'])->toMatchArray(['analysts_evaluable' => 7, 'analysts_in_goal' => 3, 'demand' => 666])
        ->and($board['pareto'])->toMatchArray(['no_base' => false, 'total' => 666, 'cut_position' => 6])
        ->and($board['pareto']['group']['count'])->toBe(6)
        ->and($board['pareto']['group']['value'])->toBe(592)
        ->and(round($board['pareto']['group']['value_pct'], 2))->toBe(88.89)
        ->and(round($board['pareto']['group']['categories_pct'], 2))->toBe(85.71)
        ->and($board['pareto']['reading'])->toBe('6 de 7 analistas (85.71%) concentran el 88.89% de las solicitudes procesadas; la restante concentra el 11.11%')
        ->and($board['can'])->toBe(['edit_findings' => true, 'export' => true, 'configure' => true]);

    // Never an average of individual rates: the team divides its own sums.
    $average = array_sum(array_map(fn (array $row): float => $row['productivity']['value'], $board['analysts'])) / 7;
    expect(abs($average - $board['results']['productivity']['value']))->toBeGreaterThan(0.0001);
});

test('null figures carry their reason: «No aplica» on a zero denominator, «No disponible» without data', function () {
    $analyst = User::factory()->agent()->create();

    $board = $this->actingAs($analyst)->get(route('control-desk.mine', $this->week))
        ->assertOk()
        ->viewData('page')['props']['board'];

    expect($board['results']['net_hours'])->toBe(['value' => null, 'reason' => 'not_available'])
        ->and($board['results']['productivity'])->toBe(['value' => null, 'reason' => 'not_available'])
        ->and($board['results']['approved_pct'])->toBe(['value' => null, 'reason' => 'not_applicable'])
        ->and($board['results']['average_ticket'])->toBe(['value' => null, 'reason' => 'not_applicable'])
        ->and($board['goal']['compliance'])->toBe(['value' => null, 'reason' => 'not_applicable'])
        ->and($board['goal']['gap'])->toBeNull()
        ->and($board['times']['lead_time'])->toBe(['value' => null, 'reason' => 'not_applicable'])
        ->and($board['quality']['fpy'])->toBe(['value' => null, 'reason' => 'not_applicable']);

    // A schedule of zero hours (vacations) is known data: productivity does not apply.
    ControlDeskFixtures::schedule($analyst, [6 => [0, 0]]);
    ControlDeskFixtures::completed($analyst, ['approved' => 1], weekMoments(1));

    $board = $this->actingAs($analyst)->get(route('control-desk.mine', $this->week))->viewData('page')['props']['board'];

    expect($board['results']['net_hours'])->toBe(['value' => 0, 'reason' => null])
        ->and($board['results']['productivity'])->toBe(['value' => null, 'reason' => 'not_applicable']);
});

test('times come from the timeline: queue from ready to taken, attention without the waits for information', function () {
    $analyst = User::factory()->agent()->create();
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse("2026-11-18 {$time}", 'UTC');
    $id = ControlDeskFixtures::request($at('10:00:00'), [
        'status' => 'closed', 'closed_by_user_id' => $analyst->id, 'closed_at' => '2026-11-18 11:30:00',
        'completed_at' => '2026-11-18 11:30:00', 'outcome' => 'rejected',
    ]);
    $events = [
        [ConversationEventType::ReadinessReverted, '10:05:00'],
        [ConversationEventType::ReadinessConfirmed, '10:20:00'],
        [ConversationEventType::Accepted, '10:30:00'],
        [ConversationEventType::ReadinessReverted, '10:50:00'],
        [ConversationEventType::ReadinessConfirmed, '11:00:00'],
    ];

    foreach ($events as [$type, $time]) {
        DB::table('conversation_events')->insert(['conversation_id' => $id, 'type' => $type->value, 'created_at' => "2026-11-18 {$time}"]);
    }

    RequestReprocess::query()->forceCreate(['conversation_id' => $id, 'cause' => 'branch', 'user_id' => $analyst->id]);

    $board = $this->actingAs($analyst)->get(route('control-desk.mine', $this->week))->viewData('page')['props']['board'];

    expect($board['times']['lead_time']['value'])->toEqual(90)
        ->and($board['times']['lead_time_stddev']['value'])->toEqual(0)
        ->and($board['times']['queue_time']['value'])->toEqual(10)
        ->and($board['times']['active_attention']['value'])->toEqual(50)
        ->and($board['times']['sla_closures'])->toBe(['value' => 0, 'reason' => null])
        ->and($board['times']['evaluable'])->toBe(1)
        ->and($board['quality']['fpy']['value'])->toEqual(0)
        ->and($board['quality']['reprocess_pct']['value'])->toEqual(100)
        ->and(collect($board['quality']['reprocess_by_cause'])->firstWhere('cause', 'branch'))->toBe(['cause' => 'branch', 'label' => 'Sucursal', 'count' => 1]);
});

test('without result and administrative closures are reported apart, and the flow reconciles', function () {
    $analyst = User::factory()->agent()->create();
    ControlDeskFixtures::completed($analyst, ['approved' => 2, 'none' => 1], weekMoments(1));
    // Closed without completing, and «No es solicitud», during the week.
    ControlDeskFixtures::request(CarbonImmutable::parse('2026-11-17 15:00:00', 'UTC'), ['status' => 'closed', 'assigned_user_id' => $analyst->id, 'closed_at' => '2026-11-17 16:00:00', 'contact_id' => Contact::factory()->create()->id]);
    ControlDeskFixtures::request(CarbonImmutable::parse('2026-11-17 15:00:00', 'UTC'), ['status' => 'closed', 'assigned_user_id' => $analyst->id, 'closed_at' => '2026-11-17 16:00:00', 'not_request_at' => '2026-11-17 16:00:00', 'contact_id' => Contact::factory()->create()->id]);
    // Received before the week, still open at its end, and one received during it still open.
    ControlDeskFixtures::request(CarbonImmutable::parse('2026-11-10 15:00:00', 'UTC'), ['status' => 'open', 'assigned_user_id' => $analyst->id, 'contact_id' => Contact::factory()->create()->id]);
    ControlDeskFixtures::request(CarbonImmutable::parse('2026-11-19 15:00:00', 'UTC'), ['status' => 'open', 'assigned_user_id' => $analyst->id, 'contact_id' => Contact::factory()->create()->id]);

    $board = $this->actingAs($analyst)->get(route('control-desk.mine', $this->week))->viewData('page')['props']['board'];

    expect($board['results'])->toMatchArray(['processed' => 2, 'without_outcome' => 1, 'administrative' => 2])
        ->and($board['flow'])->toBe([
            'initial' => 1, 'received' => 6, 'processed' => 2, 'without_outcome' => 1, 'administrative' => 2,
            'final_pending' => 2, 'unreconciled' => 0, 'out_of_sla_pending' => 2,
        ]);

    $detail = $this->actingAs($analyst)->getJson(route('control-desk.detail', [...$this->week, 'metric' => 'final_pending']))->assertOk();

    expect($detail->json('meta.total'))->toBe(2)
        ->and($detail->json('data.0'))->toHaveKeys(['id', 'folio', 'client', 'branch', 'product', 'type', 'analyst', 'status', 'outcome', 'outcome_label', 'amount', 'received_at', 'taken_at', 'resolved_at', 'lead_minutes', 'queue_minutes', 'active_minutes', 'reprocesses', 'url']);
});

test('branch, product and type filters read the request data', function () {
    $analyst = User::factory()->agent()->create();
    $fields = fn (string $branch): string => json_encode([
        ['key' => 'sucursal', 'label' => 'Sucursal', 'value' => $branch],
        ['key' => 'producto', 'label' => 'Producto', 'value' => 'Grupal'],
    ]);
    ControlDeskFixtures::completed($analyst, ['approved' => 3], weekMoments(1), ['request_fields' => $fields('Centro')]);
    ControlDeskFixtures::completed($analyst, ['rejected' => 2], weekMoments(1), ['request_fields' => $fields('Norte')]);

    $page = $this->actingAs($analyst)->get(route('control-desk.mine', [...$this->week, 'branch' => 'Norte']))->viewData('page')['props'];

    expect($page['board']['results']['processed'])->toBe(2)
        ->and($page['filters']['branch'])->toBe('Norte')
        ->and($page['filterOptions']['branches'])->toBe(['CENTRO', 'NORTE'])
        ->and($page['filterOptions']['products'])->toBe(['GRUPAL'])
        ->and($page['canSeeTeam'])->toBeFalse();

    $detail = $this->actingAs($analyst)->getJson(route('control-desk.detail', [...$this->week, 'branch' => 'Centro', 'metric' => 'approved']))->assertOk();

    expect($detail->json('meta.total'))->toBe(3)
        ->and($detail->json('data.0.branch'))->toBe('CENTRO')
        ->and($detail->json('data.0.amount'))->toEqual(1000);
});

test('the sucursal comes from the contact sucursal etiqueta, over what the request says', function () {
    $analyst = User::factory()->agent()->create();
    $fields = fn (string $branch): string => json_encode([['key' => 'sucursal', 'label' => 'Sucursal', 'value' => $branch]]);

    $tagged = Contact::factory()->create();
    $miacatlan = Tag::factory()->create(['name' => 'Miacatlán', 'slug' => 'miacatlan', 'is_branch' => true]);
    $volante = Tag::factory()->create(['name' => 'VOLANTE', 'slug' => 'volante']);
    $tagged->tags()->sync([$miacatlan->id, $volante->id]);

    // Tagged MIACATLAN: the etiqueta wins over «Centro» written in the request.
    ControlDeskFixtures::completed($analyst, ['approved' => 2], weekMoments(1), ['request_fields' => $fields('Centro'), 'contact_id' => $tagged->id]);
    // Without a sucursal etiqueta: the field as written.
    ControlDeskFixtures::completed($analyst, ['approved' => 1], weekMoments(1), ['request_fields' => $fields('Centro')]);

    $page = $this->actingAs($analyst)->get(route('control-desk.mine', [...$this->week, 'branch' => 'MIACATLAN']))->viewData('page')['props'];

    expect($page['board']['results']['processed'])->toBe(2)
        ->and($page['filterOptions']['branches'])->toBe(['CENTRO', 'MIACATLÁN']);

    $centro = $this->actingAs($analyst)->getJson(route('control-desk.detail', [...$this->week, 'branch' => 'Centro', 'metric' => 'approved']))->assertOk();
    expect($centro->json('meta.total'))->toBe(1)
        ->and($centro->json('data.0.branch'))->toBe('CENTRO');

    $tagRows = $this->actingAs($analyst)->getJson(route('control-desk.detail', [...$this->week, 'branch' => 'miacatlan', 'metric' => 'approved']))->assertOk();
    expect($tagRows->json('meta.total'))->toBe(2)
        ->and($tagRows->json('data.0.branch'))->toBe('MIACATLÁN');
});

test('filter options group the spellings typed by field managers, drop the noise, and filter by every spelling', function () {
    $analyst = User::factory()->agent()->create();
    $fields = fn (string $product, string $branch = 'Centro'): string => json_encode([
        ['key' => 'sucursal', 'label' => 'Sucursal', 'value' => $branch],
        ['key' => 'producto', 'label' => 'Producto', 'value' => $product],
    ]);
    ControlDeskFixtures::completed($analyst, ['approved' => 3], weekMoments(1), ['request_fields' => $fields('Grupal')]);
    ControlDeskFixtures::completed($analyst, ['approved' => 1], weekMoments(1), ['request_fields' => $fields('GRUPAL.')]);
    ControlDeskFixtures::completed($analyst, ['rejected' => 1], weekMoments(1), ['request_fields' => $fields(' grúpal ', 'o0')]);
    ControlDeskFixtures::completed($analyst, ['rejected' => 2], weekMoments(1), ['request_fields' => $fields('Individual', '30!')]);
    ControlDeskFixtures::completed($analyst, ['cancelled' => 1], weekMoments(1), ['request_fields' => $fields('0', 'sl2')]);

    $page = $this->actingAs($analyst)->get(route('control-desk.mine', [...$this->week, 'product' => 'GRUPAL']))->viewData('page')['props'];

    expect($page['filterOptions']['products'])->toBe(['GRUPAL', 'INDIVIDUAL'])
        ->and($page['filterOptions']['branches'])->toBe(['CENTRO'])
        ->and($page['board']['results']['processed'])->toBe(5);

    // A raw spelling from an older link still filters, by every spelling of its option.
    $legacy = $this->actingAs($analyst)->get(route('control-desk.mine', [...$this->week, 'product' => 'grupal.']))->viewData('page')['props'];

    expect($legacy['board']['results']['processed'])->toBe(5);
});

test('the credits breakdown fills on its own by sucursal, producto and tipo', function () {
    $analyst = User::factory()->agent()->create();
    $fields = fn (string $product, string $type, string $branch = 'Centro'): string => json_encode([
        ['key' => 'sucursal', 'label' => 'Sucursal', 'value' => $branch],
        ['key' => 'producto', 'label' => 'Producto', 'value' => $product],
        ['key' => 'tipo', 'label' => 'Tipo', 'value' => $type],
    ]);
    $tagged = Contact::factory()->create();
    $tagged->tags()->sync([Tag::factory()->create(['name' => 'Miacatlán', 'slug' => 'miacatlan', 'is_branch' => true])->id]);

    ControlDeskFixtures::completed($analyst, ['approved' => 2], weekMoments(1), ['request_fields' => $fields('Grupal', 'Nuevo'), 'contact_id' => $tagged->id]);
    ControlDeskFixtures::completed($analyst, ['rejected' => 1], weekMoments(1), ['request_fields' => $fields('GRUPAL.', 'Renovación')]);

    $first = $this->actingAs($analyst)->get(route('control-desk.mine', $this->week));
    $version = $first->viewData('page')['version'];
    $props = $this->actingAs($analyst)->get(route('control-desk.mine', $this->week), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) $version,
        'X-Inertia-Partial-Component' => 'control-desk/Analyst',
        'X-Inertia-Partial-Data' => 'breakdown',
    ])->assertOk()->json('props.breakdown');

    expect(array_column($props['by_branch'], 'label'))->toBe(['MIACATLÁN', 'CENTRO'])
        ->and($props['by_branch'][0])->toMatchArray(['total' => 2, 'approved' => 2, 'rejected' => 0])
        ->and($props['by_product'])->toHaveCount(1)
        ->and($props['by_product'][0])->toMatchArray(['total' => 3, 'approved' => 2, 'rejected' => 1])
        ->and(array_column($props['by_type'], 'total'))->toBe([2, 1]);
});

test('every agent is an analyst of the team board, even without a schedule or requests; managers are not', function () {
    $working = User::factory()->agent()->create(['name' => 'Ana']);
    ControlDeskFixtures::completed($working, ['approved' => 2], weekMoments(1));
    User::factory()->agent()->create(['name' => 'Beatriz']);

    $board = $this->actingAs($this->admin)->get(route('control-desk.team', $this->week))
        ->assertOk()
        ->viewData('page')['props']['board'];

    expect(array_column($board['analysts'], 'name'))->toBe(['Ana', 'Beatriz'])
        ->and($board['analysts'][1]['processed'])->toBe(0);
});
