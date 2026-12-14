<?php

use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Jobs\DeliverOutboundMessage;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\QuickReply;
use App\Models\User;
use App\Services\PlatformSettings;
use App\Support\RequestFields\RequestFieldCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
| «Mensaje al asesor»: the quick replies marked «Usar al completar solicitud»
| are filled with the completion form and sent before completing, so the data
| is written once. Unmarked replies never take part.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-11 16:00:00', 'UTC'));
    Queue::fake([DeliverOutboundMessage::class]);

    $this->department = Department::factory()->create();
    app(PlatformSettings::class)->update(['control_desk' => ['department_ids' => [$this->department->id]]]);
    $this->agent = User::factory()->agent()->inDepartments($this->department)->create();
    $this->conversation = Conversation::factory()->inDepartment($this->department)->assignedTo($this->agent)->create([
        'last_inbound_at' => CarbonImmutable::parse('2026-12-11 15:30:00', 'UTC'),
    ]);

    $body = "*Se autoriza crédito adicional*\n\nProducto: \nCliente: \nMonto autorizado: $\nDesembolso: $\nCantidad a pagar: $";
    $this->adicion = QuickReply::factory()->create(['shortcut' => 'adicion', 'title' => 'ADICION', 'body' => $body, 'is_global' => true, 'completion_outcome' => 'approved', 'completion_types' => ['Adicional']]);
    $this->nuevo = QuickReply::factory()->create(['shortcut' => 'nuevo', 'title' => 'NUEVO', 'body' => str_replace('adicional', 'nuevo', $body), 'is_global' => true, 'completion_outcome' => 'approved', 'completion_types' => ['Nuevo']]);
    // An ordinary reply: never proposed at completion.
    QuickReply::factory()->create(['shortcut' => 'plantilla', 'body' => 'Se autoriza revisar la plantilla', 'is_global' => true]);
});

function previewCompletion(array $data)
{
    return test()->actingAs(test()->agent)->postJson(route('conversations.completion-message', test()->conversation), $data);
}

test('the format fits the type and is filled with the form', function () {
    $response = previewCompletion([
        'outcome' => 'approved',
        'fields' => ['cliente' => 'Ana Leticia', 'producto' => 'S12', 'tipo' => 'Adicional', 'monto_autorizado' => '3000', 'desembolso' => '2521.40', 'cantidad_a_pagar' => '398'],
    ])->assertOk();

    expect($response->json('selected_id'))->toBe($this->adicion->id)
        ->and(collect($response->json('options'))->pluck('id')->all())->toEqualCanonicalizing([$this->adicion->id, $this->nuevo->id])
        ->and($response->json('text'))->toBe("*Se autoriza crédito adicional*\n\nProducto: S12\nCliente: Ana Leticia\nMonto autorizado: $3,000\nDesembolso: $2,521.40\nCantidad a pagar: $398");
});

test('a type without a marked reply proposes the standard text', function () {
    previewCompletion(['outcome' => 'approved', 'fields' => ['tipo' => 'Refinanciamiento', 'cliente' => 'Ana']])
        ->assertOk()
        ->assertJsonPath('selected_id', null)
        ->assertJsonPath('text', "*Se autoriza crédito (refinanciamiento)*\n\nCliente: Ana");
});

test('completing sends the reply first and saves the sheet fields', function () {
    $reference = (string) Str::uuid();
    $form = completionForm([
        'request_fields' => ['cliente' => 'Ana Leticia', 'sucursal' => 'Córdoba', 'producto' => 'S12', 'tipo' => 'Adicional', 'monto_solicitado' => '3000', 'desembolso' => '2,521.40', 'cantidad_a_pagar' => '398', 'video_desembolso' => 'si', 'observaciones' => 'Video retro', 'telefono' => '2712148551'],
        'advisor_message' => 'Se autoriza crédito adicional',
        'message_reference' => $reference,
    ]);

    $this->actingAs($this->agent)
        ->post(route('conversations.close', $this->conversation), ['version' => $this->conversation->version, ...$form])
        ->assertSessionHasNoErrors();

    $conversation = $this->conversation->refresh();
    $message = Message::query()->where('conversation_id', $conversation->id)->where('direction', MessageDirection::Outbound->value)->sole();

    expect($conversation->status)->toBe(ConversationStatus::Closed)
        ->and($message->body)->toBe('Se autoriza crédito adicional')
        ->and($message->client_reference)->toBe($reference)
        ->and(RequestFieldCatalog::values($conversation->request_fields))->toMatchArray([
            'desembolso' => '$2,521.40',
            'cantidad_a_pagar' => '$398',
            'video_desembolso' => 'SI',
            'observaciones' => 'Video retro',
            'telefono' => '2712148551',
        ]);
});

test('without a text from the form the system builds the advisor message and sends it', function () {
    QuickReply::query()->update(['completion_outcome' => null]);
    $form = array_diff_key(completionForm([
        'request_fields' => ['cliente' => 'Ana Leticia', 'sucursal' => 'Toluca', 'producto' => 'S12', 'tipo' => 'Nuevo', 'monto_solicitado' => '3000', 'desembolso' => '2,521.40', 'cantidad_a_pagar' => '398', 'video_desembolso' => 'SI', 'observaciones' => 'Sin observaciones', 'telefono' => '2712148551'],
    ]), ['advisor_message' => true, 'message_reference' => true]);

    $this->actingAs($this->agent)
        ->post(route('conversations.close', $this->conversation), ['version' => $this->conversation->version, ...$form])
        ->assertSessionHasNoErrors();

    $message = Message::query()->where('conversation_id', $this->conversation->id)->where('direction', MessageDirection::Outbound->value)->sole();

    expect($this->conversation->refresh()->status)->toBe(ConversationStatus::Closed)
        ->and($message->body)->toBe("*Se autoriza crédito (nuevo)*\n\nProducto: S12\nCliente: Ana Leticia\nMonto autorizado: $3,000\nDesembolso: $2,521.40\nCantidad a pagar: $398")
        ->and($message->metadata[App\Services\Conversations\CompletionMessage::MESSAGE_FLAG] ?? null)->toBeTrue();
    Queue::assertPushed(DeliverOutboundMessage::class);
});

test('a rejection without a marked reply gets the standard text with the reason', function () {
    previewCompletion(['outcome' => 'rejected', 'fields' => ['cliente' => 'Ana Leticia', 'observaciones' => 'Sin comprobante']])
        ->assertOk()
        ->assertJsonPath('selected_id', null)
        ->assertJsonPath('text', "*Solicitud rechazada*\n\nCliente: Ana Leticia\nMotivo: Sin comprobante");
});

test('a quick reply can be marked for completion and unmarked', function () {
    $admin = User::factory()->superAdministrator()->create();

    $this->actingAs($admin)->put(route('quick-replies.update', $this->adicion), [
        'title' => 'ADICION', 'shortcut' => 'adicion', 'body' => $this->adicion->body, 'is_global' => true,
        'completion_outcome' => null, 'completion_types' => ['Adicional'],
    ])->assertSessionHasNoErrors();

    expect($this->adicion->refresh())->completion_outcome->toBeNull()->completion_types->toBeNull();
});
