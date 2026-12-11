<?php

use App\Enums\ConnectionChannel;
use App\Enums\ConnectionHealth;
use App\Enums\ConnectionProvider;
use App\Enums\ContactSource;
use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Enums\DataScope;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Enums\Permission;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\ContactIdentity;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Department;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Services\InternalChat\InternalChatTransport;
use App\Services\Messaging\ChannelTransports;
use App\Support\LandingPage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/*
| «Chat interno» as a channel of Conversaciones (fallback of WhatsApp): a
| field manager with a user account writes from the platform, the message
| enters the same pipeline as WhatsApp, and the analysts attend it in
| Conversaciones with every rule (routing, acceptance, replies,
| «Solicitud completada» with its result). The writer only ever reads
| their own conversation, never notes nor other people's messages.
*/

const INTERNAL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->department = Department::factory()->create();
    $this->agent = User::factory()->agent()->available()->inDepartments($this->department)->create();
    $this->connection = Connection::factory()->internal()->create(['name' => 'Analistas', 'default_department_id' => $this->department->id]);
    $this->connection->departments()->attach($this->department->id);
    $this->writer = conversationUser([Permission::WriteInternalChannel], DataScope::Assigned);
});

function writeInternal(TestCase $test, User $writer, Connection $connection, string $body = 'Solicitud de Ana Leticia, sucursal Atlacomulco', ?string $clientId = null): TestResponse
{
    return $test->actingAs($writer)->postJson(route('team-chat.internal.messages.store', $connection), [
        'client_message_id' => $clientId ?? (string) Str::uuid(),
        'body' => $body,
    ]);
}

test('the channel is hosted by the platform: configured, healthy by traffic and with its own transport', function () {
    expect($this->connection->isInternal())->toBeTrue()
        ->and($this->connection->isHostedByPlatform())->toBeTrue()
        ->and($this->connection->isConfigured())->toBeTrue()
        ->and($this->connection->sendingBlockReason())->toBeNull()
        ->and($this->connection->usesCustomerServiceWindow())->toBeFalse()
        ->and($this->connection->supportsTemplates())->toBeFalse()
        ->and($this->connection->health())->toBe(ConnectionHealth::Configured)
        ->and(app(ChannelTransports::class)->for($this->connection))->toBeInstanceOf(InternalChatTransport::class)
        ->and(ConnectionChannel::formCreatable())->toContain(ConnectionChannel::Internal);
});

test('the first message registers the writer as a contact and opens a pending conversation routed like WhatsApp', function () {
    writeInternal($this, $this->writer, $this->connection)
        ->assertCreated()
        ->assertJsonPath('data.direction', 'inbound')
        ->assertJsonPath('data.author', 'me');

    $conversation = Conversation::query()->sole();

    expect($conversation)
        ->connection_id->toBe($this->connection->id)
        ->department_id->toBe($this->department->id)
        ->status->toBe(ConversationStatus::Pending)
        ->and(ContactIdentity::query()->sole())
        ->channel->toBe(ConnectionChannel::Internal)
        ->external_id->toBe('user:'.$this->writer->id)
        ->and(Contact::query()->sole())
        ->source->toBe(ContactSource::Internal)
        ->name->toBe($this->writer->name)
        ->phone_e164->toBeNull()
        ->and(Message::query()->sole())
        ->whatsapp_message_id->toStartWith('internal.in.'.$this->writer->id.'.')
        ->status->toBe(MessageStatus::Received)
        ->and($this->connection->refresh()->last_inbound_at)->not->toBeNull();

    // The analysts see it in the main Conversaciones inbox, next to WhatsApp.
    $listed = $this->actingAs($this->agent)->getJson(route('conversations.page', ['limit' => 100]))->assertOk()->json('data');
    expect(collect($listed)->pluck('id')->all())->toContain($conversation->id);
});

test('repeating a client message id stores the message once', function () {
    $id = (string) Str::uuid();

    writeInternal($this, $this->writer, $this->connection, 'Hola', $id)->assertCreated();
    writeInternal($this, $this->writer, $this->connection, 'Hola', $id)->assertOk();

    expect(Message::query()->count())->toBe(1);
});

test('analysts accept, reply and complete the request in Conversaciones and the writer reads the reply, never the notes', function () {
    writeInternal($this, $this->writer, $this->connection)->assertCreated();
    $conversation = Conversation::query()->sole();

    $this->actingAs($this->agent)->post(route('conversations.accept', $conversation))->assertSessionHasNoErrors();
    $this->actingAs($this->agent)
        ->postJson(route('conversations.messages.store', $conversation), ['body' => 'Recibida, la reviso.', 'client_reference' => (string) Str::uuid()])
        ->assertStatus(202);
    ConversationNote::factory()->create(['conversation_id' => $conversation->id, 'body' => 'Nota interna confidencial']);

    $reply = Message::query()->where('sender_user_id', $this->agent->id)->sole();
    expect($reply)->status->toBe(MessageStatus::Accepted)->whatsapp_message_id->toStartWith(InternalChatTransport::OUTBOUND_PREFIX);

    $page = $this->actingAs($this->writer)->getJson(route('team-chat.internal.messages.index', $this->connection))->assertOk();
    expect($page->json('data.1'))->toMatchArray([
        'direction' => 'outbound',
        'author' => 'agent',
        'agent_name' => $this->agent->name,
        'body' => 'Recibida, la reviso.',
    ])->and($page->json('conversation'))->toBe(['status' => 'open', 'agent_name' => $this->agent->name])
        ->and($page->getContent())->not->toContain('Nota interna');

    // «Solicitud completada» with the same completion form as WhatsApp.
    $this->actingAs($this->agent)
        ->post(route('conversations.close', $conversation), ['version' => $conversation->refresh()->version, ...completionForm()])
        ->assertSessionHasNoErrors();

    expect($conversation->refresh())
        ->status->toBe(ConversationStatus::Closed)
        ->completed_at->not->toBeNull()
        ->outcome->toBe(ConversationOutcome::Approved);

    $this->actingAs($this->writer)->getJson(route('team-chat.internal.messages.index', $this->connection))
        ->assertJsonPath('conversation', ['status' => 'closed', 'agent_name' => null]);
});

test('a reply still queued or failed is not shown and polling after an id returns only newer messages', function () {
    writeInternal($this, $this->writer, $this->connection, 'Primero')->assertCreated();
    $conversation = Conversation::query()->sole();
    Message::factory()->create(['conversation_id' => $conversation->id, 'direction' => 'outbound', 'status' => 'queued', 'body' => 'Borrador']);
    Message::factory()->create(['conversation_id' => $conversation->id, 'direction' => 'outbound', 'status' => 'failed', 'body' => 'Fallido']);
    $first = Message::query()->where('direction', MessageDirection::Inbound)->value('id');
    writeInternal($this, $this->writer, $this->connection, 'Segundo')->assertCreated();

    $this->actingAs($this->writer)->getJson(route('team-chat.internal.messages.index', $this->connection))
        ->assertOk()->assertJsonCount(2, 'data');
    $this->actingAs($this->writer)->getJson(route('team-chat.internal.messages.index', [$this->connection, 'after' => $first]))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.body', 'Segundo');
});

test('a writer never reads another writer and the read receipt only moves their own replies', function () {
    $other = conversationUser([Permission::WriteInternalChannel]);
    writeInternal($this, $other, $this->connection, 'Mensaje de otro gestor')->assertCreated();
    writeInternal($this, $this->writer, $this->connection, 'Mío')->assertCreated();

    [$theirs, $mine] = Conversation::query()->orderBy('id')->get()->all();
    $foreign = Message::factory()->create(['conversation_id' => $theirs->id, 'direction' => 'outbound', 'status' => 'accepted', 'whatsapp_message_id' => InternalChatTransport::OUTBOUND_PREFIX.'a1', 'body' => 'Para el otro']);
    $reply = Message::factory()->create(['conversation_id' => $mine->id, 'direction' => 'outbound', 'status' => 'accepted', 'whatsapp_message_id' => InternalChatTransport::OUTBOUND_PREFIX.'b2', 'body' => 'Para ti']);

    $page = $this->actingAs($this->writer)->getJson(route('team-chat.internal.messages.index', $this->connection))->assertOk();
    expect($page->getContent())->not->toContain('Mensaje de otro gestor')->not->toContain('Para el otro');

    $this->actingAs($this->writer)
        ->postJson(route('team-chat.internal.read', $this->connection), ['read_up_to' => max($foreign->id, $reply->id)])
        ->assertNoContent();

    expect($reply->refresh()->status)->toBe(MessageStatus::Read)
        ->and($foreign->refresh()->status)->toBe(MessageStatus::Accepted);
});

test('only users with the permission write, and only to an active internal connection', function () {
    $colleague = conversationUser([Permission::UseTeamChat]);
    writeInternal($this, $colleague, $this->connection)->assertForbidden();
    $this->actingAs($colleague)->get(route('team-chat.internal.index'))->assertForbidden();

    $whatsapp = Connection::factory()->create();
    writeInternal($this, $this->writer, $whatsapp)->assertNotFound();

    $this->connection->forceFill(['is_active' => false])->save();
    writeInternal($this, $this->writer, $this->connection)->assertNotFound();

    expect(Message::query()->count())->toBe(0);
});

test('a file is stored in the contact folder, shown to the writer and served only to them', function () {
    Storage::fake((string) config('filesystems.media_disk', 'local'));
    Queue::fake();

    $this->actingAs($this->writer)->post(route('team-chat.internal.files.store', $this->connection), [
        'client_message_id' => (string) Str::uuid(),
        'file' => UploadedFile::fake()->createWithContent('ine.png', base64_decode(INTERNAL_PNG)),
        'body' => 'INE del cliente',
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.attachments.0.name', 'ine.png');

    $message = Message::query()->sole();
    $attachment = MessageAttachment::query()->sole();

    expect($message->type)->toBe(MessageType::Image)
        ->and($message->body)->toBe('INE del cliente')
        ->and($attachment->path)->toContain('Chat interno');

    $this->actingAs($this->writer)->get(route('team-chat.internal.attachments.show', $attachment->id))->assertOk();
    $this->actingAs(conversationUser([Permission::WriteInternalChannel]))->get(route('team-chat.internal.attachments.show', $attachment->id))->assertNotFound();
});

test('a user who may only write to the analysts lands on their chat page', function () {
    expect(app(LandingPage::class)->routeFor($this->writer))->toBe('team-chat.internal.index');

    $this->withoutVite()->actingAs($this->writer)->get(route('team-chat.internal.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('team-chat/Internal')
            ->where('connection.id', $this->connection->id)
            ->where('connections.0.name', 'Analistas'));
});

test('an administrator creates the internal connection from the form, without credentials, and activates it', function () {
    $admin = User::factory()->superAdministrator()->create();

    $this->actingAs($admin)->post(route('connections.store'), [
        'channel' => 'internal',
        'name' => 'Analistas de respaldo',
        'department_ids' => [$this->department->id],
        'default_department_id' => $this->department->id,
        'welcome_enabled' => false,
        'away_enabled' => false,
        'farewell_enabled' => false,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $created = Connection::query()->where('name', 'Analistas de respaldo')->sole();

    expect($created)
        ->channel->toBe(ConnectionChannel::Internal)
        ->provider->toBe(ConnectionProvider::InternalChat)
        ->is_active->toBeFalse()
        ->access_token->toBeNull();

    $this->actingAs($admin)->patch(route('connections.status.update', $created), ['is_active' => true])->assertSessionHasNoErrors();

    expect($created->refresh()->is_active)->toBeTrue();
});
