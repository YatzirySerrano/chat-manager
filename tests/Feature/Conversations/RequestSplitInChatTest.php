<?php

use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Support\RequestFields\RequestFieldCatalog;

/*
| «Esto es otra solicitud» marked in the chat: the analyst ticks the messages
| of another request, the system reads them to fill its form, and the
| completion form sends the main request and the marked ones together.
*/

beforeEach(function () {
    $this->department = Department::factory()->create();
    app(PlatformSettings::class)->update(['control_desk' => ['department_ids' => [$this->department->id]]]);
    $this->agent = User::factory()->agent()->inDepartments($this->department)->create();
    $this->conversation = Conversation::factory()->inDepartment($this->department)->assignedTo($this->agent)->create();
});

function chatMessage(Conversation $conversation, string $body, MessageDirection $direction = MessageDirection::Inbound): Message
{
    return Message::factory()->create([
        'conversation_id' => $conversation->id,
        'direction' => $direction,
        'type' => MessageType::Text,
        'body' => $body,
    ]);
}

test('the marked messages fill the form of the other request, its resolution included', function () {
    chatMessage($this->conversation, "Solicitud de crédito nuevo\nCliente: Ana Leticia\nSucursal: Atlacomulco\nMonto solicitado: \$3,000\nProducto: S12");
    $request = chatMessage($this->conversation, "Solicitud de crédito Refinanciamiento\nCliente: GABRIEL SUAREZ SANLUIS\nSucursal TLAXCALA\nMonto solicitado \$9,000\nProducto S12\nTelefono 5583067821");
    $answer = chatMessage($this->conversation, "Se autoriza refinanciamiento de crédito\n\nProducto:S12\nCliente: GABRIEL SUAREZ SANLUIS\nMonto autorizado:9000\nDesembolso:\$6,752.20\nCantidad a pagar:\$1,194.00", MessageDirection::Outbound);

    $this->actingAs($this->agent)
        ->postJson(route('conversations.request-split.detect', $this->conversation), ['message_ids' => [$request->id, $answer->id]])
        ->assertOk()
        ->assertJsonPath('data.client', 'GABRIEL SUAREZ SANLUIS')
        ->assertJsonPath('data.branch', 'TLAXCALA')
        ->assertJsonPath('data.product', 'S12')
        ->assertJsonPath('data.requested', '9000')
        ->assertJsonPath('data.phone', '5583067821')
        ->assertJsonPath('data.outcome', ConversationOutcome::Approved->value)
        ->assertJsonPath('data.amount', '9000')
        ->assertJsonPath('data.disbursement', '6752.20')
        ->assertJsonPath('data.payment', '1194');
});

test('messages of another conversation are not read', function () {
    $other = chatMessage(Conversation::factory()->inDepartment($this->department)->create(), "Cliente: Otra persona\nSucursal: Toluca");

    $this->actingAs($this->agent)
        ->postJson(route('conversations.request-split.detect', $this->conversation), ['message_ids' => [$other->id]])
        ->assertOk()
        ->assertJsonPath('data.client', '');
});

test('completing with requests marked in the chat gives the first one every message not marked', function () {
    $first = chatMessage($this->conversation, "Cliente: Ana Leticia\nSucursal: Atlacomulco");
    $marked = chatMessage($this->conversation, "Cliente: Rosa María\nSucursal: Toluca");
    $greeting = chatMessage($this->conversation, 'Gracias');

    $group = fn (string $client, array $ids, ?string $message = null): array => [
        'client' => $client, 'branch' => 'Toluca', 'type' => 'Nuevo', 'product' => 'S12', 'requested' => '3000',
        'outcome' => 'approved', 'amount' => '3000', 'disbursement' => '2900', 'payment' => '398', 'video' => 'SI',
        'observations' => 'Sin observaciones', 'phone' => '2712148551', 'message_ids' => $ids, 'message' => $message,
    ];

    $this->actingAs($this->agent)
        ->put(route('conversations.request-split.update', $this->conversation), [
            'groups' => [$group('Ana Leticia', [], 'Se autoriza crédito a Ana Leticia por $3,000'), $group('Rosa María', [$marked->id])],
            'rest_to_first' => true,
            'complete' => true,
            'farewell' => false,
            'feedback_count' => 0,
            'version' => $this->conversation->version,
        ])
        ->assertRedirect(route('conversations.show', $this->conversation))
        ->assertSessionHasNoErrors();

    $conversation = $this->conversation->refresh();
    $subs = $conversation->creditRequests;

    expect($conversation->status)->toBe(ConversationStatus::Closed)
        ->and($subs)->toHaveCount(2)
        ->and($subs[0]->message_ids)->toContain($first->id, $greeting->id)->not->toContain($marked->id)
        ->and($subs[1]->message_ids)->toBe([$marked->id])
        ->and(RequestFieldCatalog::values($subs[1]->request_fields)['cliente'])->toBe('Rosa María')
        ->and($conversation->messages()->where('direction', MessageDirection::Outbound->value)->pluck('body')->all())
        ->toContain('Se autoriza crédito a Ana Leticia por $3,000');
});
