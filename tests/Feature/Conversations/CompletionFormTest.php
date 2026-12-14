<?php

use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Enums\DataScope;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\Permission;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Support\RequestFields\RequestFieldCatalog;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Completing a request in Mesa de Control is one mandatory form: the request
| data (Cliente, Sucursal, Producto, Tipo, Monto solicitado), the result
| (with the authorized amount of an approval) and «¿Fue reproceso?». When
| it was more than one request, the split editor completes it.
*/

beforeEach(function () {
    $this->department = Department::factory()->create();
    app(PlatformSettings::class)->update(['control_desk' => ['department_ids' => [$this->department->id]]]);
    $this->agent = User::factory()->agent()->inDepartments($this->department)->create();
    $this->conversation = Conversation::factory()->inDepartment($this->department)->assignedTo($this->agent)->create();
});

function postCompletion(Conversation $conversation, User $actor, array $form)
{
    return test()->actingAs($actor)
        ->from(route('conversations.show', $conversation))
        ->post(route('conversations.close', $conversation), ['version' => $conversation->refresh()->version, ...$form]);
}

test('the completion form saves the request data, the result and «¿Fue reproceso?»', function () {
    postCompletion($this->conversation, $this->agent, completionForm([
        'request_fields' => ['cliente' => 'Ana Leticia', 'sucursal' => 'Atlacomulco', 'producto' => 'S12', 'tipo' => 'Nuevo', 'monto_solicitado' => '$3,000.50', 'desembolso' => '2400', 'cantidad_a_pagar' => '398', 'video_desembolso' => 'SI', 'observaciones' => 'Sin observaciones', 'telefono' => '2712148551'],
        'outcome_amount' => '$2,500',
        'feedback_count' => 2,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $conversation = $this->conversation->refresh();

    expect($conversation)
        ->status->toBe(ConversationStatus::Closed)
        ->outcome->toBe(ConversationOutcome::Approved)
        ->outcome_amount->toBe('2500.00')
        ->feedback_confirmed->toBe(2)
        ->and($conversation->completed_at)->not->toBeNull()
        ->and(RequestFieldCatalog::values($conversation->request_fields))->toBe([
            'cliente' => 'Ana Leticia',
            'sucursal' => 'Atlacomulco',
            'producto' => 'S12',
            'tipo' => 'Nuevo',
            'monto_solicitado' => '$3,000.50',
            'desembolso' => '$2,400',
            'cantidad_a_pagar' => '$398',
            'video_desembolso' => 'SI',
            'observaciones' => 'Sin observaciones',
            'telefono' => '2712148551',
            'monto_autorizado' => '$2,500',
        ]);
});

test('a restructuring needs no product nor amount and authorizes none', function () {
    postCompletion($this->conversation, $this->agent, completionForm([
        'request_fields' => ['cliente' => 'Ana Leticia', 'sucursal' => 'Atlacomulco', 'producto' => '', 'tipo' => 'Reestructura', 'monto_solicitado' => '', 'cantidad_a_pagar' => '398', 'observaciones' => 'Sin observaciones', 'telefono' => '2712148551'],
        'outcome_amount' => '$2,500',
    ]))->assertSessionHasNoErrors();

    $conversation = $this->conversation->refresh();

    expect($conversation)
        ->outcome->toBe(ConversationOutcome::Approved)
        ->outcome_amount->toBeNull()
        ->and(RequestFieldCatalog::values($conversation->request_fields))->toBe([
            'cliente' => 'Ana Leticia',
            'sucursal' => 'Atlacomulco',
            'tipo' => 'Reestructura',
            'cantidad_a_pagar' => '$398',
            'observaciones' => 'Sin observaciones',
            'telefono' => '2712148551',
        ]);
});

test('a group without a client and «No fue reproceso» complete it', function () {
    postCompletion($this->conversation, $this->agent, completionForm([
        'request_fields' => ['grupo' => 'Emprendedoras', 'sucursal' => 'Toluca', 'producto' => 'S16', 'tipo' => 'Nuevo', 'monto_solicitado' => '20000', 'observaciones' => 'Sin comprobante', 'telefono' => '2712148551'],
        'outcome' => 'rejected',
        'outcome_amount' => null,
    ]))->assertSessionHasNoErrors();

    expect($this->conversation->refresh())
        ->outcome->toBe(ConversationOutcome::Rejected)
        ->outcome_amount->toBeNull()
        ->feedback_confirmed->toBe(0);
});

test('each missing answer has its own message and nothing is saved', function (array $overrides, string $key, string $message) {
    $form = completionForm();
    $form = array_replace_recursive($form, $overrides);

    if (array_key_exists('request_fields', $overrides)) {
        $form['request_fields'] = array_filter($form['request_fields'], fn (mixed $value): bool => $value !== null);
    }

    $form = array_filter($form, fn (mixed $value): bool => $value !== null);

    postCompletion($this->conversation, $this->agent, $form)->assertSessionHasErrors([$key => $message]);

    expect($this->conversation->refresh())
        ->status->not->toBe(ConversationStatus::Closed)
        ->request_fields->toBeNull();
})->with([
    'cliente' => [['request_fields' => ['cliente' => null]], 'request_fields.cliente', 'Falta el cliente.'],
    'sucursal' => [['request_fields' => ['sucursal' => null]], 'request_fields.sucursal', 'Falta la sucursal.'],
    'producto' => [['request_fields' => ['producto' => null]], 'request_fields.producto', 'Falta el producto.'],
    'monto solicitado' => [['request_fields' => ['monto_solicitado' => null]], 'request_fields.monto_solicitado', 'Falta el monto solicitado.'],
    'monto solicitado en letra' => [['request_fields' => ['monto_solicitado' => 'tres mil']], 'request_fields.monto_solicitado', 'Escribe el monto solicitado solo con números, por ejemplo 3000.'],
    'resultado' => [['outcome' => null], 'outcome', 'Elige el resultado: crédito aprobado, rechazada o cancelada.'],
    'resultado inválido' => [['outcome' => 'maybe'], 'outcome', 'Elige el resultado: crédito aprobado, rechazada o cancelada.'],
    'monto autorizado' => [['outcome_amount' => null], 'outcome_amount', 'Falta el monto autorizado.'],
    'reproceso' => [['feedback_count' => null], 'feedback_count', 'Indica si fue reproceso.'],
]);

test('a close refused by the engine saves none of the request data', function () {
    $this->actingAs($this->agent)
        ->from(route('conversations.show', $this->conversation))
        ->post(route('conversations.close', $this->conversation), ['version' => 99, ...completionForm()]);

    expect($this->conversation->refresh())
        ->status->not->toBe(ConversationStatus::Closed)
        ->request_fields->toBeNull();
});

test('someone who sees it but may not close it is refused (403), not asked for the form', function () {
    $viewer = conversationUser([Permission::ViewConversations], DataScope::Departments, [$this->department]);

    $this->actingAs($viewer)
        ->post(route('conversations.close', $this->conversation), ['version' => 0, 'completed' => true])
        ->assertForbidden();
});

test('a plain close and other departments keep closing without the form', function () {
    postCompletion($this->conversation, $this->agent, ['completed' => false])->assertSessionHasNoErrors();

    $other = Department::factory()->create();
    $agent = User::factory()->agent()->inDepartments($other)->create();
    $elsewhere = Conversation::factory()->inDepartment($other)->assignedTo($agent)->create();
    $withData = Conversation::factory()->inDepartment($other)->assignedTo($agent)->create();

    postCompletion($elsewhere, $agent, ['completed' => true])->assertSessionHasNoErrors();
    postCompletion($withData, $agent, ['completed' => true, 'request_fields' => ['cliente' => 'Luis', 'producto' => 'S12']])->assertSessionHasNoErrors();

    expect($this->conversation->refresh()->status)->toBe(ConversationStatus::Closed)
        ->and($elsewhere->refresh()->completed_at)->not->toBeNull()
        ->and(RequestFieldCatalog::values($withData->refresh()->request_fields))->toBe(['cliente' => 'Luis', 'producto' => 'S12']);
});

test('the conversation says whether completing it takes the form', function () {
    $other = Conversation::factory()->inDepartment(Department::factory()->create())->create();

    expect((new ConversationResource($this->conversation))->resolve(request())['request_form'])->toBeTrue()
        ->and((new ConversationResource($other))->resolve(request())['request_form'])->toBeFalse();
});

function inboundRequest(Conversation $conversation, string $body): Message
{
    return Message::factory()->create([
        'conversation_id' => $conversation->id,
        'direction' => MessageDirection::Inbound,
        'type' => MessageType::Text,
        'body' => $body,
    ]);
}

test('the split editor in completion mode proposes one group per request', function () {
    $first = inboundRequest($this->conversation, "Solicitud de crédito nuevo\nCliente: Ana Leticia\nSucursal: Atlacomulco\nMonto solicitado: \$3,000\nProducto: S12");
    $second = inboundRequest($this->conversation, "Cliente: Rosa María\nSucursal: Toluca\nMonto: 5000\nProducto: S16");
    inboundRequest($this->conversation, 'Buenas tardes');

    $this->actingAs($this->agent)
        ->get(route('conversations.request-split.edit', [$this->conversation, 'completar' => 1, 'despedida' => 0]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('conversations/RequestSplit')
            ->where('completing', ['farewell' => false])
            ->has('prefill', 2)
            ->where('prefill.0.message_ids', [$first->id])
            ->where('prefill.0.client', 'Ana Leticia')
            ->where('prefill.0.branch', 'Atlacomulco')
            ->where('prefill.0.type', 'Nuevo')
            ->where('prefill.0.product', 'S12')
            ->where('prefill.0.requested', '3000')
            ->where('prefill.1.message_ids', [$second->id])
            ->where('prefill.1.requested', '5000'));

    $this->actingAs($this->agent)
        ->get(route('conversations.request-split.edit', $this->conversation))
        ->assertInertia(fn (Assert $page) => $page->where('completing', null));
});

function splitGroups(): array
{
    return [
        ['client' => 'Ana Leticia', 'branch' => 'Atlacomulco', 'type' => 'Nuevo', 'product' => 'S12', 'requested' => '$3,000', 'outcome' => 'approved', 'amount' => '3000', 'disbursement' => '2900', 'payment' => '398', 'video' => 'SI', 'observations' => 'Sin observaciones', 'phone' => '2712148551', 'message_ids' => []],
        ['client' => 'Rosa María', 'branch' => 'Toluca', 'type' => 'Adicional', 'product' => 'S16', 'requested' => '5000', 'outcome' => 'approved', 'amount' => '4500', 'disbursement' => '4300', 'payment' => '560', 'video' => 'NO', 'observations' => 'Sin observaciones', 'phone' => '7221234567', 'message_ids' => []],
        ['client' => 'Luis', 'branch' => 'Toluca', 'type' => 'Nuevo', 'product' => 'S12', 'requested' => '2000', 'outcome' => 'rejected', 'amount' => null, 'observations' => 'Sin comprobante', 'phone' => '7227654321', 'message_ids' => []],
    ];
}

test('completing from the split saves every request and completes the conversation', function () {
    $this->actingAs($this->agent)
        ->from(route('conversations.request-split.edit', [$this->conversation, 'completar' => 1]))
        ->put(route('conversations.request-split.update', $this->conversation), [
            'groups' => splitGroups(),
            'complete' => true,
            'farewell' => false,
            'feedback_count' => 1,
        ])
        ->assertRedirect(route('conversations.show', $this->conversation))
        ->assertSessionHasNoErrors();

    $conversation = $this->conversation->refresh();
    $subs = $conversation->creditRequests;

    expect($conversation)
        ->status->toBe(ConversationStatus::Closed)
        ->outcome->toBe(ConversationOutcome::Approved)
        ->outcome_amount->toBe('7500.00')
        ->feedback_confirmed->toBe(1)
        ->and($conversation->completed_at)->not->toBeNull()
        ->and(RequestFieldCatalog::values($conversation->request_fields))->toMatchArray(['cliente' => 'Ana Leticia', 'sucursal' => 'Atlacomulco', 'producto' => 'S12', 'monto_solicitado' => '$3,000'])
        ->and($subs)->toHaveCount(3)
        ->and(RequestFieldCatalog::values($subs[1]->request_fields))->toBe(['cliente' => 'Rosa María', 'sucursal' => 'Toluca', 'tipo' => 'Adicional', 'producto' => 'S16', 'monto_solicitado' => '$5,000', 'desembolso' => '$4,300', 'cantidad_a_pagar' => '$560', 'video_desembolso' => 'NO', 'observaciones' => 'Sin observaciones', 'telefono' => '7221234567'])
        ->and($subs[2]->outcome)->toBe(ConversationOutcome::Rejected);

    $this->actingAs($this->agent)
        ->get(route('conversations.request-split.edit', $this->conversation))
        ->assertInertia(fn (Assert $page) => $page->where('requests.0.requested', '3000')->where('requests.1.requested', '5000'));
});

test('the overall result is rejected when all were, cancelled otherwise', function (array $outcomes, ConversationOutcome $expected) {
    $groups = array_map(fn (array $group, string $outcome): array => [...$group, 'outcome' => $outcome, 'amount' => null], array_slice(splitGroups(), 0, 2), $outcomes);

    $this->actingAs($this->agent)
        ->put(route('conversations.request-split.update', $this->conversation), ['groups' => $groups, 'complete' => true, 'feedback_count' => 0])
        ->assertSessionHasNoErrors();

    expect($this->conversation->refresh())->outcome->toBe($expected)->outcome_amount->toBeNull();
})->with([
    'all rejected' => [['rejected', 'rejected'], ConversationOutcome::Rejected],
    'mixed' => [['rejected', 'cancelled'], ConversationOutcome::Cancelled],
]);

test('completing from the split asks for every answer of every request', function () {
    $groups = splitGroups();
    $groups[1]['client'] = '';
    $groups[1]['requested'] = '';
    $groups[0]['amount'] = null;

    $this->actingAs($this->agent)
        ->put(route('conversations.request-split.update', $this->conversation), ['groups' => $groups, 'complete' => true])
        ->assertSessionHasErrors([
            'groups.1.client' => 'Solicitud 2: falta el cliente.',
            'groups.1.requested' => 'Solicitud 2: falta el monto solicitado.',
            'groups.0.amount' => 'Solicitud 1: falta el monto autorizado.',
            'feedback_count' => 'Indica si fue reproceso.',
        ]);

    $this->actingAs($this->agent)
        ->put(route('conversations.request-split.update', $this->conversation), ['groups' => array_slice(splitGroups(), 0, 1), 'complete' => true, 'feedback_count' => 0])
        ->assertSessionHasErrors('groups');

    expect($this->conversation->refresh())
        ->status->not->toBe(ConversationStatus::Closed)
        ->and($this->conversation->creditRequests()->count())->toBe(0);
});

test('an approved credit is not completed without its resolution, nor from a page with the old form', function (array $form, string $error) {
    postCompletion($this->conversation, $this->agent, $form)->assertSessionHasErrors($error);

    expect($this->conversation->refresh()->status)->not->toBe(ConversationStatus::Closed);
})->with([
    'no disbursement' => fn () => [completionForm(['request_fields' => ['cliente' => 'Ana', 'sucursal' => 'Toluca', 'producto' => 'S12', 'monto_solicitado' => '3000']]), 'request_fields.desembolso'],
    'old form (page not reloaded)' => fn () => [array_diff_key(completionForm(), ['form_version' => true]), 'form_version'],
]);

test('a rejected restructuring completes, and an amount written with dots («$3.825.00») is read as 3825', function () {
    postCompletion($this->conversation, $this->agent, completionForm([
        'request_fields' => ['cliente' => 'Herminia Magdaleno Sanchez', 'sucursal' => 'HUAMANTLA', 'tipo' => 'Reestructura', 'monto_solicitado' => '$3.825.00', 'observaciones' => 'Reestructura vencida en ruta', 'telefono' => '2411082702'],
        'outcome' => 'rejected',
        'outcome_amount' => null,
    ]))->assertSessionHasNoErrors();

    expect($this->conversation->refresh())
        ->status->toBe(ConversationStatus::Closed)
        ->outcome->toBe(ConversationOutcome::Rejected);
});
