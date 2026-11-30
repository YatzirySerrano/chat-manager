<?php

use App\Enums\ConversationStatus;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\User;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

/*
| An analyst may consult (read only) a request of their department that a
| colleague attends, or one already closed: the chat, «Solicitudes del
| contacto» and «Conversación completa». It never takes the request, never
| lets them write, never lists it in their inbox.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00:00', 'UTC'));
    $this->department = Department::factory()->create();
    $this->owner = User::factory()->agent()->available()->inDepartments($this->department)->create();
    $this->colleague = User::factory()->agent()->available()->inDepartments($this->department)->create();
    $this->contact = Contact::factory()->create();
    $this->attended = Conversation::factory()->inDepartment($this->department)->assignedTo($this->owner)->create(['contact_id' => $this->contact->id]);
    Message::factory()->create(['conversation_id' => $this->attended->id, 'body' => 'Cliente: ANA LÓPEZ']);
});

test('a colleague of the department opens the request read only, and it stays with whoever attends it', function () {
    $this->actingAs($this->colleague)
        ->get(route('conversations.index', ['c' => $this->attended->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('conversation.id', $this->attended->id)
            ->where('conversation.can.reply', false)
            ->where('conversation.can.close', false)
            ->where('conversation.can.accept', false));

    $this->actingAs($this->colleague)
        ->getJson(route('conversations.full-history', $this->attended))
        ->assertOk()
        ->assertJsonPath('segments.0.conversation.id', $this->attended->id);

    $this->actingAs($this->colleague)
        ->post(route('conversations.messages.store', $this->attended), ['body' => 'Hola', 'client_reference' => (string) str()->uuid()])
        ->assertNotFound();

    $this->attended->refresh();
    expect($this->attended->status)->toBe(ConversationStatus::Open)
        ->and($this->attended->assigned_user_id)->toBe($this->owner->id)
        ->and($this->attended->messages()->count())->toBe(1);
});

test('the colleague\'s inbox does not list it', function () {
    $ids = collect($this->actingAs($this->colleague)->getJson(route('conversations.page', ['status' => 'all', 'limit' => 500]))->json('data'))->pluck('id');

    expect($ids)->not->toContain($this->attended->id);
});

test('a closed request of the department is consulted too, also from «Solicitudes del contacto»', function () {
    $closed = Conversation::factory()->inDepartment($this->department)->assignedTo($this->owner)->closed()->create([
        'contact_id' => $this->contact->id,
        'created_at' => now()->subDays(2),
    ]);
    $mine = Conversation::factory()->inDepartment($this->department)->assignedTo($this->colleague)->create(['contact_id' => $this->contact->id]);

    $this->actingAs($this->colleague)
        ->get(route('conversations.index', ['c' => $mine->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('details.history', fn ($history) => collect($history)->pluck('id')->sort()->values()->all() === collect([$mine->id, $this->attended->id, $closed->id])->sort()->values()->all()));

    $this->actingAs($this->colleague)->getJson(route('conversations.full-history', $closed))->assertOk();
});

test('someone outside the department cannot consult it', function () {
    $outsider = User::factory()->agent()->available()->inDepartments(Department::factory()->create())->create();

    $this->actingAs($outsider)->getJson(route('conversations.full-history', $this->attended))->assertNotFound();
    $this->actingAs($outsider)
        ->get(route('conversations.index', ['c' => $this->attended->id]))
        ->assertInertia(fn (Assert $page) => $page->where('conversation', null));
});

test('a chat the analyst starts is theirs even when the queue rules would keep it waiting', function () {
    config(['features.phase_two' => true]);
    $connection = Connection::factory()->whatsAppWeb()->create();
    $connection->departments()->attach($this->department);
    $this->department->forceFill([
        'service_rules' => ['queue.chronological_order' => true, 'queue.min_wait_minutes' => 30],
        'max_open_conversations_per_agent' => 1,
    ])->save();
    // An earlier request waits its turn, and the analyst is at their limit.
    Conversation::factory()->inDepartment($this->department)->create(['queued_at' => now()->subHour()]);
    Conversation::factory()->inDepartment($this->department)->assignedTo($this->colleague)->create();

    $this->actingAs($this->colleague)
        ->post(route('conversations.start.store'), [
            'connection_id' => $connection->id,
            'department_id' => $this->department->id,
            'phone' => '55 1234 5678',
        ])
        ->assertSessionHasNoErrors();

    $started = Conversation::query()->where('connection_id', $connection->id)->latest('id')->firstOrFail();

    expect($started->status)->toBe(ConversationStatus::Open)
        ->and($started->assigned_user_id)->toBe($this->colleague->id);
});

test('the contacts list offers «Conversación completa» through the newest conversation the viewer may consult', function () {
    $admin = User::factory()->administrator()->create();

    $this->actingAs($admin)
        ->get(route('contacts.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('fullHistoryAnchors.'.$this->contact->id, $this->attended->id));
});
