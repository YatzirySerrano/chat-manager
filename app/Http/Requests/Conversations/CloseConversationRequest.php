<?php

namespace App\Http\Requests\Conversations;

use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Services\ControlDesk\RequestCompleteness;
use App\Services\Conversations\ConversationLifecycle;
use App\Support\RequestFields\RequestFieldCatalog;
use App\Support\RequestOutcomeEvidence;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Closing a conversation, usually as «Solicitud completada». On top of the
 * common input it may carry the credit result, «¿Fue reproceso?» and the
 * request data (Cliente, Sucursal, Producto, Tipo, Monto solicitado).
 *
 * In Mesa de Control (RequestCompleteness::applies()) completing an open
 * conversation is the completion form: the request data, the result (with
 * the authorized amount of an approval) and «¿Fue reproceso?» are all
 * mandatory. Anywhere else, or on a plain close, they stay optional and
 * clients that do not send them keep closing exactly as before.
 */
class CloseConversationRequest extends ConversationOperationRequest
{
    /** Amounts without separators, up to two decimals: «3000» or «3000.50». */
    public const AMOUNT_REGEX = '/^\d{1,10}(\.\d{1,2})?$/';

    /** The request data the completion form carries, in the order of a request. */
    public const FORM_FIELDS = ['cliente', 'grupo', 'sucursal', 'producto', 'tipo', 'monto_solicitado', 'telefono', 'desembolso', 'cantidad_a_pagar', 'video_desembolso', 'observaciones'];

    /** Amounts of the form, read without symbols nor separators. */
    private const AMOUNT_FIELDS = ['monto_solicitado', 'desembolso', 'cantidad_a_pagar'];

    /** Only an approval carries them («ATENCION A SOLICITUDES»: DESEMBOLSO, DIARIO / SEMANAL, V.DESEM). */
    private const APPROVAL_FIELDS = ['desembolso', 'cantidad_a_pagar', 'video_desembolso'];

    /** «V.DESEM»: the disbursement video received (SI), not yet (NO), or received without meeting the policies (RETRO). */
    public const VIDEO_OPTIONS = ['SI', 'NO', 'RETRO'];

    /**
     * Visibility first (404), then, when the completion form is mandatory,
     * the permission to close (403): a refusal never turns into the form's
     * validation errors.
     */
    public function authorize(): Response
    {
        $visible = parent::authorize();

        if ($visible->denied() || ! $this->requiresForm()) {
            return $visible;
        }

        /** @var Conversation $conversation */
        $conversation = $this->route('conversation');

        try {
            app(ConversationLifecycle::class)->ensurePermitted($this->user(), 'close', $conversation);
        } catch (AuthorizationException $exception) {
            return Response::deny($exception->getMessage());
        }

        return $visible;
    }

    /**
     * Amounts as people write them («$3,000.50», «3 000») read without
     * symbols nor separators before they are validated.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('outcome_amount'))) {
            $this->merge(['outcome_amount' => self::plainAmount($this->input('outcome_amount'))]);
        }

        // A restructuring authorizes no amount.
        if ($this->isRestructure()) {
            $this->merge(['outcome_amount' => null]);
        }

        $fields = $this->input('request_fields');

        if (is_array($fields)) {
            foreach (self::AMOUNT_FIELDS as $key) {
                if (is_string($fields[$key] ?? null)) {
                    $fields[$key] = self::plainAmount($fields[$key]);
                }
            }

            if (is_string($fields['video_desembolso'] ?? null)) {
                $fields['video_desembolso'] = mb_strtoupper(trim($fields['video_desembolso']));
            }

            $this->merge(['request_fields' => $fields]);
        }
    }

    /**
     * Whether the form completes a restructuring («Tipo: Reestructura»):
     * it carries neither a product nor an amount, and none is authorized.
     */
    public function isRestructure(): bool
    {
        return self::restructureType($this->input('request_fields.tipo'));
    }

    /** Whether a written «Tipo» reads as «Reestructura». */
    public static function restructureType(mixed $type): bool
    {
        return RequestFieldCatalog::restructureType($type);
    }

    /**
     * «$3,000.50» → «3000.50».
     */
    public static function plainAmount(string $value): string
    {
        return (string) preg_replace('/[\s$,]+/u', '', trim($value));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->requiresForm()) {
            $restructure = $this->isRestructure();

            return [
                ...parent::rules(),
                'request_fields' => ['required', 'array'],
                'request_fields.cliente' => ['nullable', 'required_without:request_fields.grupo', 'string', 'max:255'],
                'request_fields.grupo' => ['nullable', 'string', 'max:255'],
                'request_fields.sucursal' => ['required', 'string', 'max:255'],
                'request_fields.producto' => [$restructure ? 'nullable' : 'required', 'string', 'max:255'],
                'request_fields.tipo' => ['nullable', 'string', 'max:255'],
                'request_fields.monto_solicitado' => [$restructure ? 'nullable' : 'required', 'string', 'regex:'.self::AMOUNT_REGEX],
                'outcome' => ['required', 'string', Rule::enum(ConversationOutcome::class)],
                'outcome_amount' => $restructure ? ['nullable'] : ['nullable', 'required_if:outcome,'.ConversationOutcome::Approved->value, 'regex:'.self::AMOUNT_REGEX],
                'feedback_count' => ['required', 'integer', 'min:0', 'max:50'],
                'request_fields.telefono' => ['nullable', 'string', 'max:40'],
                'request_fields.observaciones' => ['nullable', 'string', 'max:'.RequestFieldCatalog::VALUE_MAX],
                // An approval: what is disbursed (a restructuring disburses nothing), the payment and the video.
                'request_fields.desembolso' => [$restructure ? 'nullable' : 'required_if:outcome,'.ConversationOutcome::Approved->value, 'nullable', 'string', 'regex:'.self::AMOUNT_REGEX],
                'request_fields.cantidad_a_pagar' => ['nullable', 'required_if:outcome,'.ConversationOutcome::Approved->value, 'string', 'regex:'.self::AMOUNT_REGEX],
                'request_fields.video_desembolso' => [$restructure ? 'nullable' : 'required_if:outcome,'.ConversationOutcome::Approved->value, 'nullable', 'string', Rule::in(self::VIDEO_OPTIONS)],
            ];
        }

        return [
            ...parent::rules(),
            ...self::outcomeRules(),
            // «¿Tuvo retro?»: how many times it went back to the field manager (completion only).
            'feedback_count' => ['nullable', 'integer', 'min:0', 'max:50'],
            'request_fields' => ['nullable', 'array'],
            ...array_fill_keys(array_map(fn (string $key): string => "request_fields.{$key}", array_diff(self::FORM_FIELDS, self::AMOUNT_FIELDS)), ['nullable', 'string', 'max:255']),
            ...array_fill_keys(array_map(fn (string $key): string => "request_fields.{$key}", self::AMOUNT_FIELDS), ['nullable', 'string', 'regex:'.self::AMOUNT_REGEX]),
        ];
    }

    /**
     * Whether this request is the mandatory completion form: completing an
     * open conversation of Mesa de Control.
     */
    public function requiresForm(): bool
    {
        $conversation = $this->route('conversation');

        return $this->boolean('completed')
            && $conversation instanceof Conversation
            && $conversation->status !== ConversationStatus::Closed
            && app(RequestCompleteness::class)->applies($conversation);
    }

    /**
     * The credit result and the authorized amount (an approval only; up to
     * two decimals, without separators: «3000» or «3000.50»).
     *
     * @return array<string, list<mixed>>
     */
    public static function outcomeRules(): array
    {
        return [
            'outcome' => ['nullable', 'string', Rule::enum(ConversationOutcome::class)],
            'outcome_amount' => ['nullable', 'regex:'.self::AMOUNT_REGEX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function outcomeAttributes(): array
    {
        return [
            'outcome' => 'resultado',
            'outcome_amount' => 'monto autorizado',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function outcomeMessages(): array
    {
        return [
            'outcome_amount.regex' => 'Escribe el monto autorizado solo con números, por ejemplo 3000 o 3000.50.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            ...self::outcomeAttributes(),
            'request_fields.cliente' => 'cliente',
            'request_fields.grupo' => 'grupo',
            'request_fields.sucursal' => 'sucursal',
            'request_fields.producto' => 'producto',
            'request_fields.tipo' => 'tipo',
            'request_fields.monto_solicitado' => 'monto solicitado',
            'feedback_count' => 'reproceso',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $outcome = 'Elige el resultado: crédito aprobado, rechazada o cancelada.';

        return [
            ...self::outcomeMessages(),
            'request_fields.required' => 'Faltan los datos de la solicitud.',
            'request_fields.cliente.required_without' => 'Falta el cliente.',
            'request_fields.sucursal.required' => 'Falta la sucursal.',
            'request_fields.producto.required' => 'Falta el producto.',
            'request_fields.monto_solicitado.required' => 'Falta el monto solicitado.',
            'request_fields.monto_solicitado.regex' => 'Escribe el monto solicitado solo con números, por ejemplo 3000.',
            'request_fields.desembolso.required_if' => 'Falta el desembolso.',
            'request_fields.desembolso.regex' => 'Escribe el desembolso solo con números, por ejemplo 2130.',
            'request_fields.cantidad_a_pagar.required_if' => 'Falta el pago diario / semanal.',
            'request_fields.cantidad_a_pagar.regex' => 'Escribe el pago solo con números, por ejemplo 398.',
            'request_fields.video_desembolso.required_if' => 'Indica si ya llegó el video de desembolso.',
            'request_fields.observaciones.max' => 'Las observaciones caben en :max caracteres.',
            'request_fields.video_desembolso.in' => 'Elige SI, NO o RETRO para el video de desembolso.',
            'outcome.required' => $outcome,
            'outcome.enum' => $outcome,
            'outcome_amount.required_if' => 'Falta el monto autorizado.',
            'feedback_count.required' => 'Indica si fue reproceso.',
            'feedback_count.integer' => 'Indica cuántas veces fue reproceso, con número.',
            'feedback_count.min' => 'Indica cuántas veces fue reproceso, de 0 a 50.',
            'feedback_count.max' => 'Indica cuántas veces fue reproceso, de 0 a 50.',
        ];
    }

    public function outcome(): ?ConversationOutcome
    {
        return $this->filled('outcome') ? ConversationOutcome::tryFrom($this->string('outcome')->value()) : null;
    }

    /**
     * «¿Fue reproceso?» as the analyst confirmed it (0: a la primera); null when not sent.
     */
    public function feedbackCount(): ?int
    {
        return $this->filled('feedback_count') ? $this->integer('feedback_count') : null;
    }

    public function outcomeAmount(): ?string
    {
        return $this->filled('outcome_amount') ? $this->string('outcome_amount')->value() : null;
    }

    /**
     * The request data sent (key => value; empty ones left out), the amount
     * requested as people read it («$3,000»).
     *
     * @return array<string, string>
     */
    public function requestFields(): array
    {
        $sent = $this->input('request_fields');

        if (! is_array($sent)) {
            return [];
        }

        $fields = [];

        foreach (self::FORM_FIELDS as $key) {
            $value = is_scalar($sent[$key] ?? null) ? trim((string) $sent[$key]) : '';

            // A rejection or a cancellation disburses nothing.
            if (in_array($key, self::APPROVAL_FIELDS, true) && $this->outcome() !== ConversationOutcome::Approved) {
                continue;
            }

            if ($value !== '') {
                $fields[$key] = in_array($key, self::AMOUNT_FIELDS, true) ? RequestOutcomeEvidence::display($value) : $value;
            }
        }

        return $fields;
    }
}
