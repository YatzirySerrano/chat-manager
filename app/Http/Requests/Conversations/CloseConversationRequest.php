<?php

namespace App\Http\Requests\Conversations;

use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Services\ControlDesk\RequestCompleteness;
use App\Services\Conversations\ConversationLifecycle;
use App\Services\Conversations\RequestOutcomeSuggestions;
use App\Support\RequestFields\RequestFieldCatalog;
use App\Support\RequestFields\RequestFieldParser;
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

    /**
     * The request data the completion form carries, in the order of the
     * requests sheet («ATENCION A SOLICITUDES»): the request, then what was
     * resolved (desembolso, cantidad a pagar, video, observaciones) and the
     * customer's phone. «Monto autorizado» travels as `outcome_amount`.
     */
    public const FORM_FIELDS = ['cliente', 'grupo', 'sucursal', 'producto', 'tipo', 'monto_solicitado', 'desembolso', 'cantidad_a_pagar', 'video_desembolso', 'observaciones', 'telefono'];

    /** Fields written as amounts of money («3000.50»), shown as «$3,000.50». */
    public const MONEY_FIELDS = ['monto_solicitado', 'desembolso', 'cantidad_a_pagar'];

    /** «STATUS DE VIDEO DESEMBOLSO»: NA only fits a restructuring (nothing is disbursed). */
    public const VIDEO_OPTIONS = ['SI', 'NO', 'RETRO', 'NA'];

    /**
     * Version of the completion form (CompleteRequestPanel sends it). A page
     * left open since before an update keeps the old form in memory: it is
     * refused until reloaded, so nothing is completed with fewer data or
     * without the advisor message by accident.
     */
    public const FORM_VERSION = 2;

    private const RELOAD = 'Recarga la página (F5) y vuelve a completar: hay una versión nueva del formulario. No se completó nada.';

    /** Longest message to the field manager sent with the completion. */
    public const MESSAGE_MAX = 4096;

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
            foreach (self::MONEY_FIELDS as $key) {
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
     * «$3,000.50» → «3000.50».
     */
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
        return is_string($type) && RequestFieldParser::typeOf(RequestFieldCatalog::normalize($type)) === RequestFieldCatalog::RESTRUCTURE;
    }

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
            $approved = $this->input('outcome') === ConversationOutcome::Approved->value;

            return [
                ...parent::rules(),
                ...$this->messageRules(required: ! $this->resultAlreadySent()),
                'form_version' => ['required', 'integer', 'min:'.self::FORM_VERSION],
                'request_fields' => ['required', 'array'],
                'request_fields.cliente' => ['nullable', 'required_without:request_fields.grupo', 'string', 'max:255'],
                'request_fields.grupo' => ['nullable', 'string', 'max:255'],
                'request_fields.sucursal' => ['required', 'string', 'max:255'],
                'request_fields.producto' => [$restructure ? 'nullable' : 'required', 'string', 'max:255'],
                'request_fields.tipo' => ['nullable', 'string', 'max:255'],
                'request_fields.monto_solicitado' => [$restructure ? 'nullable' : 'required', 'string', 'regex:'.self::AMOUNT_REGEX],
                // What was resolved, as the requests sheet records it: an approved
                // credit needs it (a restructuring disburses nothing).
                'request_fields.desembolso' => [$approved && ! $restructure ? 'required' : 'nullable', 'string', 'regex:'.self::AMOUNT_REGEX],
                'request_fields.cantidad_a_pagar' => [$approved ? 'required' : 'nullable', 'string', 'regex:'.self::AMOUNT_REGEX],
                'request_fields.video_desembolso' => [$approved && ! $restructure ? 'required' : 'nullable', 'string', Rule::in(self::VIDEO_OPTIONS)],
                'request_fields.observaciones' => ['nullable', 'string', 'max:255'],
                'request_fields.telefono' => ['nullable', 'string', 'max:40'],
                'outcome' => ['required', 'string', Rule::enum(ConversationOutcome::class)],
                'outcome_amount' => $restructure ? ['nullable'] : ['nullable', 'required_if:outcome,'.ConversationOutcome::Approved->value, 'regex:'.self::AMOUNT_REGEX],
                'feedback_count' => ['required', 'integer', 'min:0', 'max:50'],
            ];
        }

        return [
            ...parent::rules(),
            ...$this->messageRules(),
            ...self::outcomeRules(),
            // «¿Tuvo retro?»: how many times it went back to the field manager (completion only).
            'feedback_count' => ['nullable', 'integer', 'min:0', 'max:50'],
            'request_fields' => ['nullable', 'array'],
            ...array_fill_keys(array_map(fn (string $key): string => "request_fields.{$key}", array_diff(self::FORM_FIELDS, self::MONEY_FIELDS, ['video_desembolso'])), ['nullable', 'string', 'max:255']),
            ...array_fill_keys(array_map(fn (string $key): string => "request_fields.{$key}", self::MONEY_FIELDS), ['nullable', 'string', 'regex:'.self::AMOUNT_REGEX]),
            'request_fields.video_desembolso' => ['nullable', 'string', Rule::in(self::VIDEO_OPTIONS)],
        ];
    }

    /**
     * The reply to the field manager sent with the completion («Se autoriza
     * crédito …» filled from the form), so the data is written only once,
     * and the reference that keeps a retried completion from sending it twice.
     *
     * @return array<string, list<mixed>>
     */
    private function messageRules(bool $required = false): array
    {
        return [
            // Mesa de Control: the field manager always gets the result.
            'advisor_message' => [$required ? 'required' : 'nullable', 'string', 'max:'.self::MESSAGE_MAX],
            'message_reference' => ['nullable', 'required_with:advisor_message', 'string', 'uuid'],
        ];
    }

    /**
     * The analyst already wrote the result in the chat («Se autoriza …»,
     * «Solicitud rechazada …»): no need to send it again.
     */
    private function resultAlreadySent(): bool
    {
        $conversation = $this->route('conversation');

        return $conversation instanceof Conversation
            && (app(RequestOutcomeSuggestions::class)->for($conversation)['source'] ?? null) === 'message';
    }

    /** The reply to the field manager to send before completing, or null. */
    public function advisorMessage(): ?string
    {
        $message = $this->input('advisor_message');

        return $this->boolean('completed') && is_string($message) && trim($message) !== '' ? trim($message) : null;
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
            'request_fields.desembolso' => 'desembolso',
            'request_fields.cantidad_a_pagar' => 'cantidad a pagar',
            'request_fields.video_desembolso' => 'video de desembolso',
            'request_fields.observaciones' => 'observaciones',
            'request_fields.telefono' => 'teléfono',
            'advisor_message' => 'mensaje al asesor',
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
            'form_version.required' => self::RELOAD,
            'form_version.integer' => self::RELOAD,
            'form_version.min' => self::RELOAD,
            'advisor_message.required' => 'Falta el mensaje al asesor: elige la respuesta o escríbelo. Sin él no se completa.',
            'request_fields.required' => 'Faltan los datos de la solicitud.',
            'request_fields.cliente.required_without' => 'Falta el cliente.',
            'request_fields.sucursal.required' => 'Falta la sucursal.',
            'request_fields.producto.required' => 'Falta el producto.',
            'request_fields.monto_solicitado.required' => 'Falta el monto solicitado.',
            'request_fields.monto_solicitado.regex' => 'Escribe el monto solicitado solo con números, por ejemplo 3000.',
            'request_fields.desembolso.required' => 'Falta el desembolso.',
            'request_fields.desembolso.regex' => 'Escribe el desembolso solo con números, por ejemplo 2900 o 2105.20.',
            'request_fields.cantidad_a_pagar.required' => 'Falta la cantidad a pagar.',
            'request_fields.cantidad_a_pagar.regex' => 'Escribe la cantidad a pagar solo con números, por ejemplo 398.',
            'request_fields.video_desembolso.required' => 'Indica el video de desembolso: SI, NO o RETRO.',
            'request_fields.video_desembolso.in' => 'El video de desembolso es SI, NO o RETRO (NA solo en una reestructura).',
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

            if ($value !== '') {
                $fields[$key] = in_array($key, self::MONEY_FIELDS, true) ? RequestOutcomeEvidence::display($value) : $value;
            }
        }

        return $fields;
    }
}
