<?php

use App\Actions\Conversations\SaveConversationRequestSplit;
use App\Enums\ConversationOutcome;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tag;
use App\Models\User;
use App\Services\VolanteCredits\VolanteCreditsReport;
use Carbon\CarbonImmutable;

/*
| «Créditos autorizados de asesores volante»: the weekly report lists every
| credit approved in the week to a request written by a contact tagged
| «volante», grouped by volante, with the product shown without the day.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 18:00:00', 'UTC'));
    $this->tag = Tag::factory()->create(['name' => 'VOLANTE', 'slug' => 'volante']);
    $this->connection = Connection::factory()->create();

    // Week of Monday 2026-11-16 (ISO week), fully in the past.
    $this->anchor = '2026-11-18';
    $this->moment = '2026-11-18 17:00:00';
});

/**
 * An approved (or other) credit written by a contact, optionally tagged.
 *
 * @param  array<string, string>  $fields  request_fields values (key => value)
 */
function credit(string $contactName, array $fields, ?float $amount, string $outcome, ?Tag $tag, string $when): Conversation
{
    $contact = Contact::factory()->create(['name' => $contactName]);

    if ($tag !== null) {
        $contact->tags()->syncWithoutDetaching([$tag->id]);
    }

    $requestFields = [];
    foreach ($fields as $key => $value) {
        $requestFields[] = ['key' => $key, 'label' => ucfirst($key), 'value' => $value];
    }

    $at = CarbonImmutable::parse($when, 'UTC');
    $conversation = new Conversation;
    $conversation->forceFill([
        'connection_id' => test()->connection->id,
        'contact_id' => $contact->id,
        'origin' => 'live',
        'status' => 'closed',
        'request_fields' => $requestFields,
        'outcome' => $outcome,
        'outcome_amount' => $amount,
        'outcome_at' => $at->format('Y-m-d H:i:s'),
        'completed_at' => $at->format('Y-m-d H:i:s'),
        'closed_at' => $at->format('Y-m-d H:i:s'),
        'last_message_at' => $at->format('Y-m-d H:i:s'),
    ])->save();

    return $conversation;
}

test('it lists only approved credits of volante-tagged contacts, grouped by volante, product without the weekday', function () {
    $approved = ConversationOutcome::Approved->value;

    credit('OSCAR IVAN', ['cliente' => 'ROSA GUZMAN', 'sucursal' => 'MIACATLAN', 'tipo' => 'Reactivación', 'producto' => 'S12 jueves'], 6000, $approved, $this->tag, $this->moment);
    credit('OSCAR IVAN', ['cliente' => 'MARISOL CANUTO', 'sucursal' => 'MIACATLAN', 'tipo' => 'Nuevo', 'producto' => 'S12 viernes'], 4000, $approved, $this->tag, $this->moment);
    credit('ISAAC SACRAMENTO', ['cliente' => 'VICTOR JIMENEZ', 'sucursal' => 'HUAMANTLA', 'tipo' => 'Nuevo', 'producto' => 'S10'], 5000, $approved, $this->tag, $this->moment);

    // Excluded: approved but the contact is not a volante.
    credit('CLIENTE DIRECTO', ['cliente' => 'ANA', 'sucursal' => 'CENTRO', 'tipo' => 'Nuevo', 'producto' => 'S12'], 9000, $approved, null, $this->moment);
    // Excluded: a volante contact but the credit was rejected.
    credit('OSCAR IVAN', ['cliente' => 'PEDRO', 'sucursal' => 'MIACATLAN', 'tipo' => 'Nuevo', 'producto' => 'S12'], null, ConversationOutcome::Rejected->value, $this->tag, $this->moment);

    $service = app(VolanteCreditsReport::class);
    $report = $service->build($service->period($this->anchor));

    expect($report['totals'])->toMatchArray(['count' => 3, 'amount' => 15000.0, 'volantes' => 2, 'sucursales' => 2])
        ->and($report['branches'])->toHaveCount(2);

    // Products keep their code without the disbursement day.
    $products = collect($report['rows'])->pluck('producto')->unique()->sort()->values()->all();
    expect($products)->toBe(['S10', 'S12']);

    // Grouped by sucursal first, then by volante, with a subtotal each.
    $miacatlan = collect($report['branches'])->firstWhere('sucursal', 'MIACATLAN');
    expect($miacatlan['count'])->toBe(2)
        ->and($miacatlan['amount'])->toBe(10000.0)
        ->and($miacatlan['volantes'][0]['volante'])->toBe('OSCAR IVAN');
});

test('the sucursal comes from the contact sucursal etiquetas, the request field only choosing among several', function () {
    $approved = ConversationOutcome::Approved->value;
    $miacatlan = Tag::factory()->create(['name' => 'Miacatlan', 'slug' => 'miacatlan', 'is_branch' => true]);
    $huamantla = Tag::factory()->create(['name' => 'HUAMANTLA', 'slug' => 'huamantla', 'is_branch' => true]);
    $cuautla = Tag::factory()->create(['name' => 'CUAUTLA', 'slug' => 'cuautla', 'is_branch' => true]);
    // Not a sucursal: never taken as one.
    $vip = Tag::factory()->create(['name' => 'VIP', 'slug' => 'vip']);

    // No «Sucursal» in the request: the contact's other etiqueta fills it.
    credit('OSCAR IVAN', ['cliente' => 'KARLA', 'tipo' => 'Nuevo', 'producto' => 'S12'], 4000, $approved, $this->tag, $this->moment)
        ->contact->tags()->syncWithoutDetaching([$miacatlan->id, $vip->id]);

    // Two sucursal etiquetas: the request names which one.
    credit('ISAAC', ['cliente' => 'VICTOR', 'sucursal' => 'cuautla', 'tipo' => 'Nuevo', 'producto' => 'S12'], 5000, $approved, $this->tag, $this->moment)
        ->contact->tags()->syncWithoutDetaching([$huamantla->id, $cuautla->id]);

    // No other etiqueta: the request field as written.
    credit('LUIS', ['cliente' => 'ANA', 'sucursal' => 'Jojutla', 'tipo' => 'Nuevo', 'producto' => 'S12'], 3000, $approved, $this->tag, $this->moment);

    $service = app(VolanteCreditsReport::class);
    $report = $service->build($service->period($this->anchor));

    $bySucursal = collect($report['rows'])->pluck('sucursal', 'cliente')->all();
    expect($bySucursal)->toBe(['VICTOR' => 'CUAUTLA', 'ANA' => 'JOJUTLA', 'KARLA' => 'MIACATLAN'])
        ->and(collect($report['branches'])->pluck('sucursal')->all())->toBe(['CUAUTLA', 'JOJUTLA', 'MIACATLAN']);
});

test('a split conversation contributes one row per approved sub-request', function () {
    $conversation = credit('OSCAR IVAN', ['cliente' => 'SIN DIVIDIR', 'sucursal' => 'MIACATLAN', 'tipo' => 'Nuevo', 'producto' => 'S12'], 6000, ConversationOutcome::Approved->value, $this->tag, $this->moment);

    app(SaveConversationRequestSplit::class)->handle($conversation, User::factory()->create(), [
        ['client' => 'CLIENTE UNO', 'branch' => 'MIACATLAN', 'type' => 'Nuevo', 'product' => 'S12 jueves', 'outcome' => 'approved', 'amount' => '2500', 'date' => '2026-11-18', 'message_ids' => []],
        ['client' => 'CLIENTE DOS', 'branch' => 'MIACATLAN', 'type' => 'Reactivación', 'product' => 'S12', 'outcome' => 'approved', 'amount' => '3500', 'date' => '2026-11-18', 'message_ids' => []],
    ], 'America/Mexico_City');

    $service = app(VolanteCreditsReport::class);
    $report = $service->build($service->period($this->anchor));

    // The single $6,000 request became two client rows that sum the same.
    expect($report['totals'])->toMatchArray(['count' => 2, 'amount' => 6000.0]);

    $clients = collect($report['rows'])->pluck('cliente')->sort()->values()->all();
    expect($clients)->toBe(['CLIENTE DOS', 'CLIENTE UNO'])
        ->and(collect($report['rows'])->pluck('producto')->unique()->all())->toBe(['S12']);
});

test('a page needs the management permission and renders the report', function () {
    credit('OSCAR IVAN', ['cliente' => 'ROSA GUZMAN', 'sucursal' => 'MIACATLAN', 'tipo' => 'Nuevo', 'producto' => 'S12'], 6000, ConversationOutcome::Approved->value, $this->tag, $this->moment);

    // An agent without control-desk.view-team cannot open it.
    $this->actingAs(User::factory()->agent()->create())
        ->get(route('volante-credits.index', ['date' => $this->anchor]))
        ->assertForbidden();

    // An administrator (global) sees the report.
    $props = $this->actingAs(User::factory()->administrator()->create())
        ->get(route('volante-credits.index', ['date' => $this->anchor]))
        ->assertOk()
        ->viewData('page')['props'];

    expect($props['report']['totals']['count'])->toBe(1)
        ->and($props['report']['tag_exists'])->toBeTrue();
});

test('with no etiqueta marked as sucursal, any etiqueta but VOLANTE is the sucursal, and each row links its conversation', function () {
    $miacatlan = Tag::factory()->create(['name' => 'MIACATLAN', 'slug' => 'miacatlan']);

    $conversation = credit('OSCAR IVAN ANGEL NAVARRO', ['cliente' => 'ANGELICA CARDENAS', 'tipo' => 'Nuevo', 'producto' => 'S12'], 3000, ConversationOutcome::Approved->value, $this->tag, $this->moment);
    $conversation->contact->tags()->syncWithoutDetaching([$miacatlan->id]);

    $service = app(VolanteCreditsReport::class);
    $report = $service->build($service->period($this->anchor));

    expect($report['rows'][0]['sucursal'])->toBe('MIACATLAN')
        ->and($report['rows'][0]['conversation_id'])->toBe($conversation->id)
        ->and($report['rows'][0]['url'])->toBe(route('conversations.show', $conversation->id));
});

test('«Créditos autorizados» lists every other gestor, gerentes and subgerentes apart, with the analyst who authorized', function () {
    $approved = ConversationOutcome::Approved->value;
    $analyst = User::factory()->create(['name' => 'LAURA MC']);
    $gerente = Tag::factory()->create(['name' => 'GERENTE', 'slug' => 'gerente']);
    $subgerente = Tag::factory()->create(['name' => 'SUB-GERENTE', 'slug' => 'sub-gerente']);
    $orizaba = Tag::factory()->create(['name' => 'ORIZABA', 'slug' => 'orizaba', 'is_branch' => true]);

    $gestor = credit('JUAN GESTOR', ['cliente' => 'ANA', 'tipo' => 'Nuevo', 'producto' => 'S12'], 7000, $approved, $orizaba, $this->moment);
    $gestor->forceFill(['closed_by_user_id' => $analyst->id])->save();
    $boss = credit('PEDRO JEFE', ['cliente' => 'LUIS', 'tipo' => 'Nuevo', 'producto' => 'S12'], 3000, $approved, $orizaba, $this->moment);
    $boss->contact->tags()->syncWithoutDetaching([$gerente->id]);
    $sub = credit('MARIA SUB', ['cliente' => 'EVA', 'tipo' => 'Nuevo', 'producto' => 'S12'], 2000, $approved, $subgerente, $this->moment);
    // Excluded: a volante belongs to «Créditos de volantes».
    credit('OSCAR IVAN', ['cliente' => 'ROSA', 'tipo' => 'Nuevo', 'producto' => 'S12'], 6000, $approved, $this->tag, $this->moment);

    $service = app(VolanteCreditsReport::class);
    $report = $service->build($service->period($this->anchor), VolanteCreditsReport::SEGMENT_GESTORES);

    expect($report['segment'])->toBe('gestores')
        ->and(array_column($report['sections'], 'label'))->toBe(['Gestores', 'Subgerentes', 'Gerentes'])
        ->and($report['totals'])->toMatchArray(['count' => 3, 'amount' => 12000.0])
        ->and($report['sections'][0]['branches'][0]['sucursal'])->toBe('ORIZABA')
        ->and($report['sections'][0]['branches'][0]['volantes'][0]['rows'][0])->toMatchArray(['volante' => 'JUAN GESTOR', 'role' => 'Gestor', 'analyst' => 'LAURA MC'])
        ->and($report['sections'][2]['branches'][0]['volantes'][0]['rows'][0]['role'])->toBe('Gerente')
        // GERENTE / SUB-GERENTE are a position, never a sucursal.
        ->and($report['sections'][1]['branches'][0]['sucursal'])->toBe('—');

    $user = User::factory()->administrator()->create();
    $this->actingAs($user)->get(route('authorized-credits.index', ['date' => $this->anchor]))->assertOk();
    $this->actingAs($user)->get(route('authorized-credits.sheet', ['date' => $this->anchor]))
        ->assertOk()->assertSee('PEDRO JEFE')->assertSee('LAURA MC')->assertDontSee('OSCAR IVAN');
});

test('the filters narrow the screen and the exported sheet to the same rows', function () {
    $approved = ConversationOutcome::Approved->value;
    $laura = User::factory()->create(['name' => 'LAURA MC']);
    $orizaba = Tag::factory()->create(['name' => 'ORIZABA', 'slug' => 'orizaba', 'is_branch' => true]);
    $tula = Tag::factory()->create(['name' => 'TULA', 'slug' => 'tula', 'is_branch' => true]);

    credit('JUAN GESTOR', ['cliente' => 'ANA', 'tipo' => 'Nuevo', 'producto' => 'S12'], 7000, $approved, $orizaba, $this->moment)
        ->forceFill(['closed_by_user_id' => $laura->id])->save();
    credit('PEPE GESTOR', ['cliente' => 'LUIS', 'tipo' => 'Nuevo', 'producto' => 'S12'], 3000, $approved, $tula, $this->moment);

    $service = app(VolanteCreditsReport::class);
    $report = $service->build($service->period($this->anchor), VolanteCreditsReport::SEGMENT_GESTORES, ['analyst' => 'LAURA MC']);

    expect($report['totals'])->toMatchArray(['count' => 1, 'amount' => 7000.0])
        ->and($report['options']['branch'])->toBe(['ORIZABA', 'TULA'])
        ->and($report['options']['analyst'])->toBe(['LAURA MC', '—']);

    $this->actingAs(User::factory()->administrator()->create())
        ->get(route('authorized-credits.sheet', ['date' => $this->anchor, 'branch' => 'TULA']))
        ->assertOk()->assertSee('PEPE GESTOR')->assertDontSee('JUAN GESTOR')->assertSee('Sucursal: TULA');
});

test('regional gerentes and subgerentes: the credit goes to the sucursal where it was placed, their home sucursal otherwise', function () {
    $approved = ConversationOutcome::Approved->value;
    $tula = Tag::factory()->create(['name' => 'TULA', 'slug' => 'tula', 'is_branch' => true]);
    Tag::factory()->create(['name' => 'ORIZABA', 'slug' => 'orizaba', 'is_branch' => true])
        ->contacts()->attach(Contact::factory()->create()->id);
    $regional = Tag::factory()->create(['name' => 'GERENTE REGIONAL', 'slug' => 'gerente-regional']);
    $sub = Tag::factory()->create(['name' => 'SUB-GERENTE', 'slug' => 'sub-gerente']);

    $placed = credit('JOSE ISRAEL', ['cliente' => 'ANA', 'sucursal' => 'Orizaba', 'tipo' => 'Nuevo', 'producto' => 's12. 07-12-2026'], 5000, $approved, $tula, $this->moment);
    $placed->contact->tags()->syncWithoutDetaching([$sub->id]);
    $home = credit('JOSE ISRAEL 2', ['cliente' => 'EVA', 'tipo' => 'Nuevo', 'producto' => 'S12'], 4000, $approved, $tula, $this->moment);
    $home->contact->tags()->syncWithoutDetaching([$sub->id]);
    credit('MONICA GARCIA', ['cliente' => 'LUZ', 'tipo' => 'Nuevo', 'producto' => 'S12'], 3000, $approved, $regional, $this->moment);

    $service = app(VolanteCreditsReport::class);
    $report = $service->build($service->period($this->anchor), VolanteCreditsReport::SEGMENT_GESTORES);
    $sections = collect($report['sections'])->keyBy('key');

    expect($sections->keys()->all())->toBe(['subgerentes', 'gerentes_regionales'])
        ->and($sections['gerentes_regionales']['branches'][0]['volantes'][0]['rows'][0])->toMatchArray(['volante' => 'MONICA GARCIA', 'role' => 'Gerente regional'])
        ->and(array_column($sections['subgerentes']['branches'], 'sucursal'))->toBe(['ORIZABA', 'TULA'])
        ->and($sections['subgerentes']['branches'][0]['volantes'][0]['rows'][0]['producto'])->toBe('S12');
});
