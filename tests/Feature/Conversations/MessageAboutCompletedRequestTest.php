<?php

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Enums\MessageStatus;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\SynologySheetRow;
use App\Models\User;
use Tests\Support\WhatsAppFixtures;

/*
| «Enviar mensaje sobre esta solicitud»: a completed request is written to
| (a correction, a missing document for the field manager) without
| reopening it, so nobody reopens it or reuses it for another request.
| «Iniciar chat» lists the contact's completed requests to choose from.
*/

beforeEach(function () {
    $this->department = Department::factory()->create();
    $this->connection = Connection::factory()->operational()->create(['default_department_id' => $this->department->id]);
    $this->agent = User::factory()->agent()->available()->inDepartments($this->department)->create();
    WhatsAppFixtures::transport();
});

function completedRequest(array $attributes = []): Conversation
{
    return Conversation::factory()
        ->for(test()->connection, 'channelConnection')
        ->inDepartment(test()->department)
        ->assignedTo(test()->agent)
        ->closed()
        ->create([
            'completed_at' => now()->subHour(),
            'closed_by_user_id' => test()->agent->id,
            'last_inbound_at' => now()->subMinutes(30),
            'request_fields' => [['key' => 'cliente', 'label' => 'Cliente', 'value' => 'ANA PRUEBA', 'message_id' => null, 'captured_at' => null]],
            ...$attributes,
        ]);
}

test('a completed request is written to without reopening it', function () {
    $conversation = completedRequest();
    $closedAt = $conversation->closed_at;

    $this->actingAs($this->agent)
        ->postJson(route('conversations.messages.store', $conversation), ['body' => 'Falta la INE', 'client_reference' => (string) str()->uuid()])
        ->assertStatus(202);

    $conversation->refresh();
    $message = Message::query()->where('conversation_id', $conversation->id)->latest('id')->firstOrFail();

    expect($conversation->status)->toBe(ConversationStatus::Closed)
        ->and($conversation->completed_at)->not->toBeNull()
        ->and($conversation->closed_at->equalTo($closedAt))->toBeTrue()
        ->and($message->body)->toBe('Falta la INE')
        ->and($message->metadata['about_request'] ?? null)->toBeTrue();

    // Delivered, not «Envío bloqueado» by the check made right before sending.
    expect($message->status)->not->toBe(MessageStatus::Failed)
        ->and($conversation->events()->where('type', ConversationEventType::OutboundBlocked)->exists())->toBeFalse();
});

test('a closed conversation that was not completed is still not written to', function (array $attributes) {
    $conversation = completedRequest($attributes);

    $this->actingAs($this->agent)
        ->postJson(route('conversations.messages.store', $conversation), ['body' => 'Hola', 'client_reference' => (string) str()->uuid()])
        ->assertStatus(409);

    expect(Message::query()->where('conversation_id', $conversation->id)->exists())->toBeFalse();
})->with([
    'never completed' => [['completed_at' => null]],
    'not a request' => [['not_request_at' => now()]],
]);

test('someone outside the request cannot write about it', function () {
    $conversation = completedRequest();
    $other = User::factory()->agent()->available()->inDepartments(Department::factory()->create())->create();

    $this->actingAs($other)
        ->postJson(route('conversations.messages.store', $conversation), ['body' => 'Hola', 'client_reference' => (string) str()->uuid()])
        ->assertNotFound();
});

test('start chat lists the contact completed requests the viewer may write about', function () {
    $conversation = completedRequest();
    completedRequest(['contact_id' => $conversation->contact_id, 'completed_at' => null]);

    $this->actingAs($this->agent)
        ->getJson(route('conversations.start.requests', $conversation->contact_id))
        ->assertOk()
        ->assertJsonCount(1, 'requests')
        ->assertJsonPath('requests.0.id', $conversation->id)
        ->assertJsonPath('requests.0.client', 'ANA PRUEBA');
});

test('correcting the client of a completed request updates its sheet row in place', function () {
    $conversation = completedRequest();
    $row = SynologySheetRow::query()->create([
        'conversation_id' => $conversation->id,
        'row_key' => 'CM-'.$conversation->id.'-1',
        'sheet_title' => 'DICIEMBRE 2026',
        'row_number' => 10,
        'values_hash' => 'x',
        'notes' => ['_client' => 'ANA PRUEBA'],
        'synced_at' => now(),
    ]);

    $this->actingAs(User::factory()->administrator()->create())
        ->put(route('conversations.request-fields.update', $conversation), [
            'mode' => 'merge',
            'fields' => [['label' => 'Cliente', 'value' => 'ANA MARIA PRUEBA']],
        ])
        ->assertSessionHasNoErrors();

    expect($row->refresh()->notes['_rename_from'] ?? null)->toBe('ANA PRUEBA');
});
