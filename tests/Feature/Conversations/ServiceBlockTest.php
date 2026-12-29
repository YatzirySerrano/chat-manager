<?php

use App\Actions\Conversations\AssignAutomatically;
use App\Actions\Conversations\CloseConversation;
use App\Enums\ConversationStatus;
use App\Enums\DistributionMode;
use App\Exceptions\ConversationConflict;
use App\Jobs\SendServiceBlockedNotice;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Models\Tag;
use App\Models\User;
use App\Services\Conversations\QueueRules;
use App\Support\Branches\BranchResolver;
use Carbon\CarbonImmutable;

/*
| Tags marked «Bloquea la atención» («PARO DE COLOCACIÓN»): the requests of
| the contacts carrying them are not taken, distributed nor completed, and
| the contact is told so when they write.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-29 16:00:00', 'UTC'));
    $this->department = Department::factory()->create();
    $this->agent = User::factory()->agent()->available()->inDepartments($this->department)->create();
    $this->tag = Tag::factory()->create(['name' => 'Paro de colocación', 'blocks_service' => true, 'block_message' => 'No te atendemos: {{ motivo }}.']);
    $this->blocked = Conversation::factory()->inDepartment($this->department)->create(['queued_at' => now()->subHour(), 'last_inbound_at' => now()]);
    $this->blocked->contact->tags()->attach($this->tag);
});

test('a blocked request cannot be accepted until the tag is removed', function () {
    $this->actingAs($this->agent)->postJson(route('conversations.accept', $this->blocked))
        ->assertStatus(409)->assertJsonPath('code', QueueRules::SERVICE_BLOCKED);
    expect($this->blocked->fresh()->status)->toBe(ConversationStatus::Pending);

    $this->blocked->contact->tags()->detach($this->tag);

    $this->actingAs($this->agent)->postJson(route('conversations.accept', $this->blocked))->assertRedirect();
    expect($this->blocked->fresh()->assigned_user_id)->toBe($this->agent->id);
});

test('neither an unmarked nor a deleted tag blocks', function (array $attributes) {
    $this->tag->forceFill($attributes)->save();

    $this->actingAs($this->agent)->postJson(route('conversations.accept', $this->blocked))->assertRedirect();
})->with([[['blocks_service' => false]], [['is_active' => false]]]);

test('a blocked request never holds the turn of the ones behind it nor is distributed', function () {
    $this->department->forceFill(['service_rules' => ['queue.chronological_order' => true]])->save();
    $next = Conversation::factory()->inDepartment($this->department)->create(['queued_at' => now()->subMinutes(5)]);

    expect(app(QueueRules::class)->head($this->department->id)?->id)->toBe($next->id)
        ->and(app(QueueRules::class)->isEligible($this->blocked))->toBeFalse();

    $this->department->forceFill(['distribution_mode' => DistributionMode::Automatic])->save();
    app(AssignAutomatically::class)->distributeQueue($this->department->fresh());

    expect($this->blocked->fresh()->assigned_user_id)->toBeNull();
});

test('a request already in attention cannot be completed, and nothing is sent', function () {
    $this->blocked->forceFill(['status' => ConversationStatus::Open, 'assigned_user_id' => $this->agent->id, 'assigned_at' => now()])->save();

    expect(fn () => app(CloseConversation::class)->handle($this->blocked, $this->agent, completed: true))->toThrow(ConversationConflict::class);
    expect($this->blocked->fresh()->status)->toBe(ConversationStatus::Open)
        ->and(Message::query()->where('direction', 'outbound')->count())->toBe(0);

    app(CloseConversation::class)->handle($this->blocked, $this->agent);
    expect($this->blocked->fresh()->status)->toBe(ConversationStatus::Closed);
});

test('the contact is told once a day, only with a text', function () {
    $write = fn (): Message => Message::factory()->create(['conversation_id' => $this->blocked->id, 'direction' => 'inbound', 'sent_at' => now()]);
    $notices = fn (): int => Message::query()->where('conversation_id', $this->blocked->id)->where('metadata->automatic_kind', 'service_blocked')->count();
    $notify = function () use ($write): void {
        $this->blocked->forceFill(['last_inbound_at' => now()])->save();
        app()->call([new SendServiceBlockedNotice($this->blocked->id, $write()->id), 'handle']);
    };

    $notify();
    $notify();
    expect($notices())->toBe(1)
        ->and(Message::query()->where('metadata->automatic_kind', 'service_blocked')->value('body'))->toBe('No te atendemos: Paro de colocación.');

    $this->travel(1)->days();
    $notify();
    expect($notices())->toBe(2);

    $this->travel(1)->days();
    $this->tag->forceFill(['block_message' => null])->save();
    $notify();
    expect($notices())->toBe(2);
});

test('the inbox row tells that the contact is blocked', function () {
    $rows = $this->actingAs($this->agent)->get(route('conversations.index', ['status' => 'active']))->viewData('page')['props']['conversations']['data'];
    $row = collect($rows)->firstWhere('id', $this->blocked->id);

    expect($row['service_block'])->toBe(['tag' => 'Paro de colocación', 'completion_blocked' => true])
        ->and($row['acceptance']['code'])->toBe(QueueRules::SERVICE_BLOCKED);
});

test('the catalog saves the block, and a blocking tag is not a sucursal', function () {
    $admin = User::factory()->superAdministrator()->create();
    $tag = Tag::factory()->create(['name' => 'Paro']);

    $this->actingAs($admin)->put(route('tags.update', $tag), ['name' => 'Paro', 'color' => 'blue', 'blocks_service' => true, 'block_message' => 'No por ahora.'])->assertSessionHasNoErrors();
    expect($tag->fresh())->blocks_service->toBeTrue()->block_message->toBe('No por ahora.')
        ->and(BranchResolver::isBranchTag($tag->fresh()))->toBeFalse();

    $this->actingAs($admin)->put(route('tags.update', $tag), ['name' => 'Paro', 'color' => 'blue', 'blocks_service' => false, 'block_message' => 'x'])->assertSessionHasNoErrors();
    expect($tag->fresh())->blocks_service->toBeFalse()->block_message->toBeNull();
});
