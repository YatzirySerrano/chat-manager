<?php

use App\Enums\AuditAction;
use App\Enums\ConversationOutcome;
use App\Http\Resources\ConversationResource;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\RequestReprocess;
use App\Models\User;
use App\Services\Conversations\RequestSummary;
use App\Support\OutcomeText;

/*
| Mesa de Control on the conversation: «Cancelada», the new credit result
| that never carries an amount, and «Registrar reproceso» with its cause
| and undo.
*/

beforeEach(function () {
    // Outside Mesa de Control: the result and the request data stay optional (CloseConversationRequest).
    outsideControlDesk();
    $this->department = Department::factory()->create();
    $this->agent = User::factory()->agent()->inDepartments($this->department)->create();
    $this->conversation = Conversation::factory()->inDepartment($this->department)->assignedTo($this->agent)->create();
});

test('a request completed as cancelled keeps no amount and reads «Cancelada» everywhere', function () {
    $this->actingAs($this->agent)
        ->post(route('conversations.close', $this->conversation), ['version' => 0, 'completed' => true, 'outcome' => 'cancelled', 'outcome_amount' => '3000'])
        ->assertSessionHasNoErrors();

    $conversation = $this->conversation->refresh()->load(['department', 'assignee']);

    expect($conversation)
        ->outcome->toBe(ConversationOutcome::Cancelled)
        ->outcome_amount->toBeNull()
        ->and(OutcomeText::of($conversation))->toBe('Cancelada')
        ->and(app(RequestSummary::class)->of($conversation, $this->agent)['result'])->toBe(['value' => 'cancelled', 'label' => 'Cancelada', 'amount' => null])
        ->and(ConversationOutcome::options())->toContain(['value' => 'cancelled', 'label' => 'Cancelada']);

    // Corrected afterwards to approved and back to cancelled: the amount goes away.
    $this->actingAs($this->agent)->put(route('conversations.outcome.update', $conversation), ['outcome' => 'approved', 'outcome_amount' => '5000'])->assertSessionHasNoErrors();
    expect($conversation->refresh()->outcome_amount)->toBe('5000.00');

    $this->actingAs($this->agent)->put(route('conversations.outcome.update', $conversation), ['outcome' => 'cancelled', 'outcome_amount' => '5000'])->assertSessionHasNoErrors();
    expect($conversation->refresh())->outcome->toBe(ConversationOutcome::Cancelled)->outcome_amount->toBeNull()
        ->and(AuditLog::query()->where('action', AuditAction::ConversationOutcomeRecorded)->latest('id')->first()->properties)
        ->toMatchArray(['outcome' => 'cancelled', 'outcome_label' => 'Cancelada', 'outcome_amount' => null]);
});

test('whoever attends the request registers a reprocess with its cause and may undo it, audited', function () {
    $this->actingAs($this->agent)
        ->post(route('conversations.reprocesses.store', $this->conversation), ['cause' => 'branch', 'note' => 'Faltó la INE'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->post(route('conversations.reprocesses.store', $this->conversation), ['cause' => 'weather'])->assertSessionHasErrors('cause');

    $reprocess = RequestReprocess::query()->sole();

    expect($reprocess)
        ->cause->value->toBe('branch')
        ->note->toBe('Faltó la INE')
        ->user_id->toBe($this->agent->id)
        ->and(AuditLog::query()->where('action', AuditAction::ConversationReprocessRecorded)->sole()->properties)
        ->toMatchArray(['cause' => 'branch', 'cause_label' => 'Sucursal']);

    $resource = ConversationResource::make($this->conversation->refresh()->loadCount('reprocesses'))->resolve(request()->setUserResolver(fn () => $this->agent));
    expect($resource['reprocesses'])->toBe(1)
        ->and($resource['can']['record_reprocess'])->toBeTrue();

    $this->actingAs($this->agent)->delete(route('conversations.reprocesses.destroy', [$this->conversation, $reprocess]))->assertRedirect();

    expect(RequestReprocess::query()->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', AuditAction::ConversationReprocessRemoved)->count())->toBe(1);
});

test('someone who neither attends nor manages the request cannot register a reprocess', function () {
    $colleague = User::factory()->agent()->inDepartments($this->department)->create();
    $outsider = User::factory()->agent()->create();

    $this->actingAs($colleague)->post(route('conversations.reprocesses.store', $this->conversation), ['cause' => 'analyst'])->assertNotFound();
    $this->actingAs($outsider)->post(route('conversations.reprocesses.store', $this->conversation), ['cause' => 'analyst'])->assertNotFound();

    $supervisor = User::factory()->supervisor()->inDepartments($this->department)->create();
    $this->actingAs($supervisor)->post(route('conversations.reprocesses.store', $this->conversation), ['cause' => 'system'])->assertSessionHasNoErrors();

    expect(RequestReprocess::query()->count())->toBe(1);
});
