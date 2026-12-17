<?php

use App\Enums\ConversationOrigin;
use App\Enums\ConversationStatus;
use App\Events\Messaging\MessageRecorded;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Support\RequestFields\RequestFieldCatalog;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Support\WhatsAppWebFixtures;

/*
| whatsapp-web:rescatar: what a field manager sent while the line was
| logged out lands, once linked again, in the contact's read-only WhatsApp
| history. The command takes only what was written since --desde out to a
| new live request; preview first, applied once.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    WhatsAppWebFixtures::configure();
    $this->department = Department::factory()->create();
    $this->connection = Connection::factory()->whatsAppWeb()->create(['default_department_id' => $this->department->id]);
    $this->connection->departments()->sync([$this->department->id]);

    $old = now()->subDays(30);
    $outage = now()->subHours(3);
    $this->since = $outage->copy()->subMinute()->utc()->format('Y-m-d H:i:s');

    WhatsAppWebFixtures::event($this, $this->connection, 'history.batch', ['sync_type' => 'recent', 'progress' => 100, 'messages' => [
        WhatsAppWebFixtures::inbound(['provider_message_id' => 'OLD1', 'timestamp' => $old->getTimestamp(), 'text' => 'Solicitud vieja', 'push_name' => 'Diana']),
        WhatsAppWebFixtures::inbound(['provider_message_id' => 'NEW1', 'timestamp' => $outage->getTimestamp(), 'text' => "Solicitud de renovación\nCliente: María Silvestra\nSucursal: Tula", 'push_name' => 'Diana']),
        WhatsAppWebFixtures::inbound(['provider_message_id' => 'NEW2', 'timestamp' => $outage->copy()->addMinutes(5)->getTimestamp(), 'text' => 'Va el video', 'push_name' => 'Diana']),
    ]])->assertOk();

    $this->history = Conversation::query()->where('origin', ConversationOrigin::WhatsappHistory)->sole();
});

test('the preview lists the stuck messages and changes nothing', function () {
    $this->artisan('whatsapp-web:rescatar', ['conversaciones' => [$this->history->id], '--desde' => $this->since])
        ->expectsOutputToContain('· cliente: María Silvestra')
        ->expectsOutputToContain('Vista previa: no se movió nada')
        ->assertSuccessful();

    expect(Conversation::query()->count())->toBe(1)
        ->and(Message::query()->where('conversation_id', $this->history->id)->count())->toBe(3);
});

test('applied, only the messages since --desde become a new live request, once', function () {
    Event::fake([MessageRecorded::class]);

    $this->artisan('whatsapp-web:rescatar', ['conversaciones' => [$this->history->id], '--desde' => $this->since, '--aplicar' => true])
        ->expectsOutputToContain('Solicitudes rescatadas: 1')
        ->assertSuccessful();

    $live = Conversation::query()->live()->sole();

    expect($live->contact_id)->toBe($this->history->contact_id)
        ->and($live->connection_id)->toBe($this->connection->id)
        ->and($live->status)->not->toBe(ConversationStatus::Closed)
        ->and($live->department_id)->toBe($this->department->id)
        ->and($live->last_inbound_at)->not->toBeNull()
        ->and(Message::query()->where('conversation_id', $live->id)->pluck('body')->all())->toHaveCount(2)
        ->and(Message::query()->where('conversation_id', $live->id)->where('is_historical', true)->exists())->toBeFalse()
        // The old message stays in the history.
        ->and(Message::query()->where('conversation_id', $this->history->id)->pluck('body')->all())->toBe(['Solicitud vieja'])
        ->and(RequestFieldCatalog::values($live->refresh()->request_fields)['cliente'] ?? null)->toBe('María Silvestra');

    Event::assertDispatchedTimes(MessageRecorded::class, 2);

    // A second run finds nothing left: nothing moved twice.
    $this->artisan('whatsapp-web:rescatar', ['conversaciones' => [$this->history->id], '--desde' => $this->since, '--aplicar' => true])
        ->expectsOutputToContain('Nada que mover')
        ->assertSuccessful();

    expect(Conversation::query()->live()->count())->toBe(1);
});

test('a contact with an open live request is left alone', function () {
    $open = Conversation::factory()->create([
        'connection_id' => $this->connection->id,
        'contact_id' => $this->history->contact_id,
        'department_id' => $this->department->id,
    ]);

    $this->artisan('whatsapp-web:rescatar', ['conversaciones' => [$this->history->id], '--desde' => $this->since, '--aplicar' => true])
        ->expectsOutputToContain("solicitud abierta (conversación {$open->id})")
        ->assertSuccessful();

    expect(Message::query()->where('conversation_id', $this->history->id)->count())->toBe(3);
});

test('a conversation that is not WhatsApp history is not touched', function () {
    $live = Conversation::factory()->create(['connection_id' => $this->connection->id]);

    $this->artisan('whatsapp-web:rescatar', ['conversaciones' => [$live->id], '--desde' => $this->since, '--aplicar' => true])
        ->expectsOutputToContain('no es «Historial de WhatsApp»')
        ->assertSuccessful();
});
