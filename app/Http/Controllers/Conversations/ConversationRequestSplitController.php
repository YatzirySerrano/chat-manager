<?php

namespace App\Http\Controllers\Conversations;

use App\Actions\Conversations\CloseConversation;
use App\Actions\Conversations\QueueOutboundMessage;
use App\Actions\Conversations\SaveConversationRequestSplit;
use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Exceptions\ConversationConflict;
use App\Http\Requests\Conversations\CloseConversationRequest;
use App\Models\Conversation;
use App\Models\ConversationRequest;
use App\Models\Message;
use App\Models\User;
use App\Policies\ConversationPolicy;
use App\Services\ControlDesk\RequestCompleteness;
use App\Services\Conversations\CompletionMessage;
use App\Services\Conversations\ConversationLifecycle;
use App\Services\Conversations\ServiceBlocks;
use App\Services\PlatformSettings;
use App\Support\OutcomeText;
use App\Support\RequestFields\RequestFieldCatalog;
use App\Support\RequestFields\RequestFieldParser;
use App\Support\RequestFields\RequestSplitDetector;
use App\Support\RequestOutcomeEvidence;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Ramsey\Uuid\Uuid;

/**
 * «Aquí hay más de una solicitud»: when a field manager (volante) sent the
 * request template several times in one conversation, for different clients,
 * the analyst assigns the messages of each client and its credit result. The
 * conversation is split into its sub-requests (conversation_requests), which
 * the weekly volante report reads as separate rows.
 *
 * Authorized like recording the credit result (ConversationPolicy::permitsOutcome).
 */
class ConversationRequestSplitController extends ConversationOperationController
{
    public function edit(Request $request, Conversation $conversation, ConversationPolicy $policy): Response
    {
        $this->ensureVisible($conversation);

        /** @var User $actor */
        $actor = $request->user();

        if (! $policy->permitsOutcome($actor, $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        $conversation->loadMissing('contact:id,name');

        $inbound = $conversation->messages()
            ->where('direction', MessageDirection::Inbound->value)
            ->where('type', MessageType::Text->value)
            ->orderBy('id')
            ->get(['id', 'body', 'created_at']);

        $messages = $inbound
            ->map(fn (Message $message): array => [
                'id' => $message->id,
                'at' => $message->created_at?->toIso8601String(),
                'body' => (string) $message->body,
                // What it brings, to fill a request when the analyst gives it this message.
                'data' => RequestSplitDetector::dataOf((string) $message->body),
            ])
            ->all();

        return Inertia::render('conversations/RequestSplit', [
            'conversation' => [
                'id' => $conversation->id,
                'folio' => (string) $conversation->id,
                'volante' => $conversation->contact->name,
                'completed_at' => $conversation->completed_at?->toIso8601String(),
            ],
            'messages' => $messages,
            'requests' => $conversation->creditRequests->map(fn (ConversationRequest $sub): array => $this->toGroup($sub))->all(),
            // Each request found in the messages, so the editor proposes one group per request.
            'prefill' => RequestSplitDetector::detect(
                $inbound->map(fn (Message $message): array => ['id' => $message->id, 'body' => (string) $message->body]),
                RequestFieldCatalog::values($conversation->request_fields),
            ),
            // «Completar» from the completion form (?completar=1): the split also completes the conversation.
            'completing' => $request->boolean('completar') && $this->mayComplete($actor, $conversation)
                ? ['farewell' => $request->boolean('despedida', true)]
                : null,
            'typeOptions' => RequestFieldCatalog::offeredTypes(),
            'outcomeOptions' => ConversationOutcome::options(),
        ]);
    }

    /**
     * «Esto es otra solicitud» from the chat: the analyst marked some messages
     * (as when choosing messages to forward) and the system reads what they
     * bring to fill that request's form: the field manager's data (client,
     * branch, product, amount, phone) and, from a resolution message («Se
     * autoriza…»), the result, authorized amount, disbursement and payment.
     * The analyst confirms it before anything is saved.
     */
    public function detect(Request $request, Conversation $conversation, ConversationPolicy $policy): JsonResponse
    {
        $this->ensureVisible($conversation);

        /** @var User $actor */
        $actor = $request->user();

        if (! $policy->permitsOutcome($actor, $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        $validated = $request->validate([
            'message_ids' => ['required', 'array', 'min:1', 'max:500'],
            'message_ids.*' => ['integer'],
        ]);

        $messages = $conversation->messages()
            ->whereIn('id', array_map('intval', $validated['message_ids']))
            ->where('type', MessageType::Text->value)
            ->orderBy('id')
            ->get(['id', 'body', 'direction']);

        $inbound = $messages->filter(fn (Message $message): bool => $message->direction === MessageDirection::Inbound);
        $found = RequestSplitDetector::detect(
            $inbound->map(fn (Message $message): array => ['id' => $message->id, 'body' => (string) $message->body])->values(),
        );

        // The first request found; loose data of the others fills what it lacks.
        $data = ['client' => '', 'branch' => '', 'type' => '', 'product' => '', 'requested' => ''];
        $notes = [];

        foreach ($found as $index => $group) {
            if ($index > 0 && $group['client'] !== '' && $data['client'] !== '' && $group['client'] !== $data['client']) {
                $notes[] = 'En lo que marcaste hay datos de otro cliente ('.$group['client'].'): si también es otra solicitud, márcala aparte.';

                continue;
            }

            foreach (array_keys($data) as $key) {
                if ($data[$key] === '' && $group[$key] !== '') {
                    $data[$key] = $group[$key];
                }
            }

            array_push($notes, ...$group['notes']);
        }

        $parser = new RequestFieldParser;
        $phone = '';
        $resolution = ['outcome' => null, 'amount' => '', 'disbursement' => '', 'payment' => '', 'video' => '', 'observations' => ''];

        foreach ($messages as $message) {
            $body = (string) $message->body;

            if ($message->direction === MessageDirection::Inbound) {
                foreach ($parser->parse($body, RequestFieldCatalog::REQUEST) as $row) {
                    if ($row['key'] === 'telefono' && $phone === '') {
                        $phone = trim($row['value']);
                    }
                }

                continue;
            }

            // The analyst's own resolution («Se autoriza refinanciamiento… Desembolso: $6,752.20»).
            $announced = RequestOutcomeEvidence::announced($body);

            if ($announced === null) {
                continue;
            }

            $resolution['outcome'] = $announced->value;

            foreach ($parser->parse($body, RequestFieldCatalog::RESOLUTION) as $row) {
                $value = trim($row['value']);
                $target = match ($row['key']) {
                    'monto_autorizado' => 'amount',
                    'desembolso' => 'disbursement',
                    'cantidad_a_pagar' => 'payment',
                    'video_desembolso' => 'video',
                    'observaciones' => 'observations',
                    'telefono' => 'phone',
                    'cliente' => 'client',
                    'producto' => 'product',
                    default => null,
                };

                if ($target === 'phone') {
                    $phone = $phone === '' ? $value : $phone;
                } elseif (in_array($target, ['client', 'product'], true)) {
                    $data[$target] = $data[$target] === '' ? $value : $data[$target];
                } elseif ($target !== null && $resolution[$target] === '') {
                    $resolution[$target] = in_array($target, ['amount', 'disbursement', 'payment'], true)
                        ? RequestSplitDetector::plainAmount($value)
                        : ($target === 'video' ? mb_strtoupper($value) : $value);
                }
            }
        }

        if ($found === [] && $resolution['outcome'] === null) {
            $notes[] = 'No encontré el formato de solicitud en lo que marcaste: llena los datos a mano.';
        }

        return response()->json([
            'data' => [
                ...$data,
                'phone' => $phone,
                ...$resolution,
            ],
            'notes' => array_values(array_unique($notes)),
        ]);
    }

    public function update(Request $request, Conversation $conversation, SaveConversationRequestSplit $action, CloseConversation $close, ConversationPolicy $policy, PlatformSettings $settings, CompletionMessage $completion, QueueOutboundMessage $queue): RedirectResponse
    {
        $this->ensureVisible($conversation);

        /** @var User $actor */
        $actor = $request->user();

        if (! $policy->permitsOutcome($actor, $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        $complete = $request->boolean('complete');

        // Completing needs the permission to close it (403 before any validation error).
        if ($complete) {
            $this->ensurePermitted($actor, 'close', $conversation);
            app(ServiceBlocks::class)->ensureMayComplete($conversation);
        }

        $request->merge(['groups' => $this->plainAmounts($request->input('groups'))]);

        $outcomes = array_map(fn (ConversationOutcome $o): string => $o->value, ConversationOutcome::cases());
        $required = $complete ? 'required' : 'nullable';

        $validated = $request->validate([
            'groups' => $complete ? ['present', 'array', 'min:2', 'max:50'] : ['present', 'array', 'max:50'],
            'groups.*.client' => [$required, 'string', 'max:255'],
            'groups.*.branch' => [$required, 'string', 'max:255'],
            'groups.*.type' => [$required, 'string', 'max:255'],
            'groups.*.observations' => [$required, 'nullable', 'string', 'max:255'],
            'groups.*.phone' => [$required, 'nullable', 'string', 'max:40'],
            ...$this->perGroupRules($request->input('groups'), $complete),
            'groups.*.outcome' => [$required, Rule::in($outcomes)],
            'groups.*.date' => ['nullable', 'date_format:Y-m-d'],
            'groups.*.message_ids' => ['nullable', 'array', 'max:500'],
            'groups.*.message_ids.*' => ['integer'],
            // «Mensaje al asesor» already edited by the analyst (the chat's completion form).
            'groups.*.message' => ['nullable', 'string', 'max:4000'],
            // Marked in the chat: the first request keeps every message not marked for another one.
            'rest_to_first' => ['sometimes', 'boolean'],
            'complete' => ['sometimes', 'boolean'],
            'farewell' => ['sometimes', 'boolean'],
            'feedback_count' => $complete ? ['required', 'integer', 'min:0', 'max:50'] : ['nullable', 'integer', 'min:0', 'max:50'],
            'version' => ['nullable', 'integer', 'min:0'],
        ], [
            'groups.min' => 'Para completarla como varias solicitudes se necesitan al menos 2. Si fue una sola, complétala como una solicitud.',
            'groups.*.client.required' => 'Solicitud :position: falta el cliente.',
            'groups.*.branch.required' => 'Solicitud :position: falta la sucursal.',
            'groups.*.product.required' => 'Solicitud :position: falta el producto.',
            'groups.*.requested.required' => 'Solicitud :position: falta el monto solicitado.',
            'groups.*.requested.regex' => 'Solicitud :position: escribe el monto solicitado solo con números, por ejemplo 3000.',
            'groups.*.outcome.required' => 'Solicitud :position: elige el resultado (crédito aprobado, rechazada o cancelada).',
            'groups.*.outcome.in' => 'Solicitud :position: elige el resultado (crédito aprobado, rechazada o cancelada).',
            'groups.*.amount.required_if' => 'Solicitud :position: falta el monto autorizado.',
            'groups.*.amount.numeric' => 'Solicitud :position: escribe el monto autorizado solo con números, por ejemplo 3000.',
            'groups.*.type.required' => 'Solicitud :position: falta el tipo (nuevo, adicional, reactivación…).',
            'groups.*.observations.required' => 'Solicitud :position: faltan las observaciones (en un rechazo, el motivo).',
            'groups.*.phone.required' => 'Solicitud :position: falta el teléfono del cliente.',
            'groups.*.disbursement.required' => 'Solicitud :position: falta el desembolso.',
            'groups.*.disbursement.regex' => 'Solicitud :position: escribe el desembolso solo con números, por ejemplo 2900.',
            'groups.*.payment.required' => 'Solicitud :position: falta la cantidad a pagar.',
            'groups.*.payment.regex' => 'Solicitud :position: escribe la cantidad a pagar solo con números, por ejemplo 398.',
            'groups.*.video.required' => 'Solicitud :position: indica el video de desembolso (SI, NO o RETRO).',
            'groups.*.video.in' => 'Solicitud :position: el video de desembolso es SI, NO o RETRO.',
            'feedback_count.required' => 'Indica si fue reproceso.',
            'feedback_count.integer' => 'Indica cuántas veces fue reproceso, con número.',
            'feedback_count.min' => 'Indica cuántas veces fue reproceso, de 0 a 50.',
            'feedback_count.max' => 'Indica cuántas veces fue reproceso, de 0 a 50.',
        ], [
            'groups.*.client' => 'cliente',
            'groups.*.amount' => 'monto',
            'groups.*.requested' => 'monto solicitado',
        ]);

        /** @var list<array<string, mixed>> $groups */
        $groups = array_values($validated['groups'] ?? []);

        if ($request->boolean('rest_to_first') && $groups !== []) {
            $groups[0]['message_ids'] = $this->restOf($conversation, $groups);
        }

        $timezone = (string) $settings->get('general.timezone', config('app.timezone', 'UTC'));

        if (! $complete) {
            $saved = $action->handle($conversation, $actor, $groups, $timezone);

            $message = $saved === 0
                ? 'Se quitó la división: la conversación vuelve a ser una sola solicitud.'
                : 'Se guardó la división en '.$saved.' '.($saved === 1 ? 'solicitud' : 'solicitudes').'.';

            Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

            return redirect()->route('conversations.show', $conversation->id);
        }

        $farewell = $request->boolean('farewell', true);
        [$outcome, $amount] = $this->overallOutcome($groups);
        $first = $groups[0];

        // Mesa de Control: the system sends the field manager the result of each request
        // (before the close: queuing asks that the analyst may still reply).
        $this->sendResults($conversation, $actor, $groups, $completion, $queue);

        // One transaction: the close first (it locks the conversation), then the split.
        $saved = DB::transaction(function () use ($close, $action, $conversation, $actor, $groups, $timezone, $farewell, $outcome, $amount, $first, $request): int {
            $close->handle(
                $conversation,
                $actor,
                null,
                $request->filled('version') ? $request->integer('version') : null,
                completed: true,
                farewell: $farewell,
                outcome: $outcome,
                outcomeAmount: $amount,
                feedbackCount: $request->integer('feedback_count'),
                // The groups carry the data: the first one fills what the conversation lacks.
                requestFieldsIfMissing: array_filter([
                    'cliente' => (string) ($first['client'] ?? ''),
                    'sucursal' => (string) ($first['branch'] ?? ''),
                    'producto' => (string) ($first['product'] ?? ''),
                    'tipo' => (string) ($first['type'] ?? ''),
                    'monto_solicitado' => ($first['requested'] ?? '') === '' ? '' : RequestOutcomeEvidence::display((string) $first['requested']),
                ], fn (string $value): bool => trim($value) !== ''),
            );

            return $action->handle($conversation, $actor, $groups, $timezone);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Se completaron '.$saved.' solicitudes de esta conversación'
            .' · '.OutcomeText::of($conversation->refresh())
            .'. Si el cliente vuelve a escribir, entrará como solicitud nueva a «Pendientes».'
            .($farewell ? '' : ' No se envió mensaje de despedida.')]);

        // Back to the chat (not to this editor), or to the list once it is out of reach.
        return ($actor->fresh()?->can('view', $conversation) ?? false)
            ? redirect()->route('conversations.show', $conversation->id)
            : redirect()->to(ConversationController::listUrl());
    }

    /**
     * One «Mensaje al asesor» per request, built from its data (the marked
     * quick reply that fits, else the standard text). A retried save reuses
     * the same references and sends nothing twice.
     *
     * @param  list<array<string, mixed>>  $groups
     */
    private function sendResults(Conversation $conversation, User $actor, array $groups, CompletionMessage $completion, QueueOutboundMessage $queue): void
    {
        if (! app(RequestCompleteness::class)->applies($conversation)) {
            return;
        }

        foreach ($groups as $index => $group) {
            $outcome = ConversationOutcome::tryFrom((string) ($group['outcome'] ?? ''));
            $text = $completion->compose($actor, $conversation, $outcome, array_filter([
                'cliente' => $group['client'] ?? null,
                'sucursal' => $group['branch'] ?? null,
                'tipo' => $group['type'] ?? null,
                'producto' => $group['product'] ?? null,
                'monto_solicitado' => $group['requested'] ?? null,
                'monto_autorizado' => $group['amount'] ?? null,
                'desembolso' => $group['disbursement'] ?? null,
                'cantidad_a_pagar' => $group['payment'] ?? null,
                'video_desembolso' => $group['video'] ?? null,
                'observaciones' => $group['observations'] ?? null,
                'telefono' => $group['phone'] ?? null,
            ], fn (mixed $value): bool => is_string($value) && trim($value) !== ''));

            if (is_string($group['message'] ?? null) && trim($group['message']) !== '') {
                $text = trim($group['message']);
            }

            $reference = Uuid::uuid5(Uuid::NAMESPACE_URL, 'chatmanager:split:'.$conversation->id.':'.$conversation->version.':'.$index)->toString();

            try {
                $queue->handle($conversation, $actor, $text, $reference, metadata: [CompletionMessage::MESSAGE_FLAG => true]);
            } catch (ConversationConflict|AuthorizationException $exception) {
                throw ValidationException::withMessages(['groups' => 'No se pudo enviar el mensaje al asesor: '.$exception->getMessage()]);
            }
        }
    }

    /**
     * The conversation's messages not marked for any of the other requests.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return list<int>
     */
    private function restOf(Conversation $conversation, array $groups): array
    {
        $taken = [];

        foreach (array_slice($groups, 1) as $group) {
            foreach ($group['message_ids'] ?? [] as $id) {
                $taken[(int) $id] = true;
            }
        }

        return $conversation->messages()
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->reject(fn (int $id): bool => isset($taken[$id]))
            ->values()
            ->all();
    }

    /**
     * Whether the viewer may complete it from here: still open and closable by them.
     */
    private function mayComplete(User $actor, Conversation $conversation): bool
    {
        return $conversation->status !== ConversationStatus::Closed && $actor->can('close', $conversation);
    }

    /**
     * The result of the whole conversation from its sub-requests: approved
     * when any was (with the sum of the authorized amounts), rejected when
     * all were, cancelled otherwise.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return array{0: ConversationOutcome|null, 1: string|null}
     */
    private function overallOutcome(array $groups): array
    {
        $outcomes = array_map(fn (array $group): ?ConversationOutcome => ConversationOutcome::tryFrom((string) ($group['outcome'] ?? '')), $groups);

        if (in_array(ConversationOutcome::Approved, $outcomes, true)) {
            $sum = 0.0;

            foreach ($groups as $index => $group) {
                if ($outcomes[$index] === ConversationOutcome::Approved) {
                    $sum += (float) ($group['amount'] ?? 0);
                }
            }

            return [ConversationOutcome::Approved, number_format($sum, 2, '.', '')];
        }

        if ($outcomes !== [] && array_filter($outcomes, fn (?ConversationOutcome $o): bool => $o !== ConversationOutcome::Rejected) === []) {
            return [ConversationOutcome::Rejected, null];
        }

        return [ConversationOutcome::Cancelled, null];
    }

    /**
     * Product, requested and authorized amount of each group, by its own
     * type: a restructuring («Reestructura») asks for none of them and
     * authorizes no amount, whatever the other requests are.
     *
     * @return array<string, list<string>>
     */
    private function perGroupRules(mixed $groups, bool $complete): array
    {
        $rules = [];

        foreach (is_array($groups) ? array_keys($groups) : [] as $index) {
            $group = $groups[$index];
            $restructure = is_array($group) && ($group['type'] ?? null) === RequestFieldCatalog::RESTRUCTURE;
            $required = $complete && ! $restructure ? 'required' : 'nullable';

            $rules["groups.{$index}.product"] = [$required, 'nullable', 'string', 'max:255'];
            $rules["groups.{$index}.requested"] = [$required, 'nullable', 'string', 'regex:'.CloseConversationRequest::AMOUNT_REGEX];
            $approved = is_array($group) && ($group['outcome'] ?? null) === ConversationOutcome::Approved->value;
            $resolution = $complete && $approved;
            $rules["groups.{$index}.disbursement"] = [$resolution && ! $restructure ? 'required' : 'nullable', 'nullable', 'string', 'regex:'.CloseConversationRequest::AMOUNT_REGEX];
            $rules["groups.{$index}.payment"] = [$resolution ? 'required' : 'nullable', 'nullable', 'string', 'regex:'.CloseConversationRequest::AMOUNT_REGEX];
            $rules["groups.{$index}.video"] = [$resolution && ! $restructure ? 'required' : 'nullable', 'nullable', 'string', Rule::in(CloseConversationRequest::VIDEO_OPTIONS)];
            $rules["groups.{$index}.amount"] = $restructure
                ? ['nullable']
                : ($complete
                    ? ['nullable', 'required_if:groups.'.$index.'.outcome,'.ConversationOutcome::Approved->value, 'numeric', 'min:0', 'max:99999999.99']
                    : ['nullable', 'numeric', 'min:0', 'max:99999999.99']);
        }

        return $rules;
    }

    /**
     * The amounts of each group without symbols nor separators («$3,000» → «3000»).
     *
     * @return mixed The groups as sent, their amounts plain.
     */
    private function plainAmounts(mixed $groups): mixed
    {
        if (! is_array($groups)) {
            return $groups;
        }

        foreach ($groups as $index => $group) {
            if (! is_array($group)) {
                continue;
            }

            foreach (['requested', 'amount', 'disbursement', 'payment'] as $key) {
                if (is_string($group[$key] ?? null)) {
                    $groups[$index][$key] = CloseConversationRequest::plainAmount($group[$key]);
                }
            }

            // A restructuring authorizes no amount; its type is read as written («restructuración»).
            if (CloseConversationRequest::restructureType($group['type'] ?? null)) {
                $groups[$index]['type'] = RequestFieldCatalog::RESTRUCTURE;
                $groups[$index]['amount'] = '';
            }
        }

        return $groups;
    }

    /**
     * An existing sub-request as the editor's group shape.
     *
     * @return array<string, mixed>
     */
    private function toGroup(ConversationRequest $sub): array
    {
        $fields = RequestFieldCatalog::values($sub->request_fields);

        return [
            'client' => $fields['cliente'] ?? '',
            'branch' => $fields['sucursal'] ?? '',
            'type' => $fields['tipo'] ?? '',
            'product' => $fields['producto'] ?? '',
            'requested' => RequestSplitDetector::plainAmount($fields['monto_solicitado'] ?? null),
            'outcome' => $sub->outcome?->value,
            'amount' => $sub->outcome_amount !== null ? (string) $sub->outcome_amount : '',
            'disbursement' => RequestSplitDetector::plainAmount($fields['desembolso'] ?? null),
            'payment' => RequestSplitDetector::plainAmount($fields['cantidad_a_pagar'] ?? null),
            'video' => $fields['video_desembolso'] ?? '',
            'observations' => $fields['observaciones'] ?? '',
            'phone' => $fields['telefono'] ?? '',
            'date' => $sub->outcome_at?->toDateString(),
            'message_ids' => array_map('intval', $sub->message_ids ?? []),
        ];
    }
}
