<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import {
    Ban,
    BadgeCheck,
    GripHorizontal,
    Layers,
    MessageSquareText,
    Sparkles,
    X,
    XCircle,
} from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, nextTick, reactive, ref, useId, watch } from 'vue';
import type { Component } from 'vue';
import InputError from '@/components/InputError.vue';
import ReprocessQuestion from '@/components/conversations/ReprocessQuestion.vue';
import {
    amountInputValue,
    amountTyped,
    isRestructureType,
    REQUEST_TYPE_OPTIONS,
    requestFieldValue,
} from '@/components/conversations/requestFields';
import type {
    CompletedRequestFields,
    CompleteRequestPayload,
} from '@/components/conversations/requestFields';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useFloatingPanel } from '@/composables/useFloatingPanel';
import { formatMoney, normalizeAmount } from '@/lib/outcomes';
import { suggestion as suggestionRoute } from '@/routes/conversations/outcome';
import { edit as requestSplitRoute } from '@/routes/conversations/request-split';
import type {
    ConversationOutcomeSuggestion,
    ConversationOutcomeValue,
    ConversationSummary,
} from '@/types';

/**
 * «Solicitud completada»: the one form that ends a request, with or
 * without the farewell. It floats over the chat without darkening it and
 * the analyst drags it by its header, so the field manager's messages stay
 * readable (and copyable) behind it while the data is checked. Its place is
 * remembered; on phones it is a bottom sheet.
 *
 * Top to bottom, and nothing completes until it is all answered:
 *
 * 1. «¿Fue más de una solicitud?» first. «Sí, varias» goes to the page that
 *    splits the conversation by message (and completes it from there).
 * 2. The request data (Cliente, Sucursal, Producto, Tipo, Monto
 *    solicitado), prefilled from what the server read in the field
 *    manager's message («del mensaje»).
 * 3. The credit result; an approval asks for its «Monto autorizado»,
 *    prefilled with the known one, else with the requested amount (and it
 *    follows it until the analyst types another).
 * 4. «¿Fue reproceso?» and how many times.
 *
 * Outside Mesa de Control (`request_form` false) only the result is asked,
 * and it is optional, as completing always was there.
 *
 * Keyboard: Esc closes, Enter moves to the next field and submits from the
 * last one, N / S answer the first question.
 */
const props = withDefaults(
    defineProps<{
        conversation: ConversationSummary;
        /** Completing sends the connection's farewell. */
        farewell: boolean;
        processing?: boolean;
        /** Errors of the last attempt, as the server sent them. */
        errors?: Record<string, string | undefined>;
        canMarkNotRequest?: boolean;
    }>(),
    { processing: false, errors: () => ({}), canMarkNotRequest: false },
);

const open = defineModel<boolean>('open', { required: true });

const emit = defineEmits<{
    confirm: [payload: CompleteRequestPayload];
    notRequest: [];
}>();

const uid = useId();
const formId = `${uid}-form`;
const titleId = `${uid}-title`;
const panel = ref<HTMLElement | null>(null);

/* ---------- Placement: floating and draggable, a bottom sheet on phones */

const phone = useMediaQuery('(max-width: 639.98px)');
const floating = computed(() => !phone.value);
const {
    style: placement,
    dragging,
    onPointerDown,
} = useFloatingPanel({
    storageKey: 'complete-request-panel',
    panel,
    enabled: floating,
    anchor: () => document.querySelector<HTMLElement>('[data-chat-pane]'),
    width: 416,
});

/* ---------- State */

type DataKey =
    | 'cliente'
    | 'sucursal'
    | 'producto'
    | 'tipo'
    | 'monto_solicitado';
type ErrorKey =
    | 'multiple'
    | Exclude<DataKey, 'tipo'>
    | 'telefono'
    | 'outcome'
    | 'outcome_amount'
    | 'desembolso'
    | 'cantidad_a_pagar'
    | 'video_desembolso'
    | 'feedback_count';
/* An approval: what is disbursed, the daily / weekly payment and the disbursement video. */
type ApprovalKey = 'desembolso' | 'cantidad_a_pagar';
const VIDEO_OPTIONS = ['SI', 'NO', 'RETRO'] as const;
type VideoOption = (typeof VIDEO_OPTIONS)[number];

/** Mesa de Control asks for the data; other departments only the result. */
const requestForm = computed(() => props.conversation.request_form !== false);

const multiple = ref<'no' | 'yes' | null>(null);
const data = reactive<Record<DataKey, string>>({
    cliente: '',
    sucursal: '',
    producto: '',
    tipo: '',
    monto_solicitado: '',
});
/* What the server read from the message, to say «del mensaje». */
const fromMessage = ref<Partial<Record<DataKey, string>>>({});
const outcome = ref<ConversationOutcomeValue | null>(null);
const outcomeTouched = ref(false);
const authorized = ref('');
/* «Teléfono» of the client (from the field manager's template), the approval's payment data and «V.DESEM». */
const telefono = ref('');
const approval = reactive<Record<ApprovalKey, string>>({
    desembolso: '',
    cantidad_a_pagar: '',
});
const video = ref<VideoOption | null>(null);
/* «OBSERVACIONES» of the sheet: optional, any result. */
const observaciones = ref('');
/*
 * Where «Monto autorizado» comes from: following the requested amount, a
 * known one (typed in «Resolución», or the team's «Se autoriza…»), or typed
 * here by the analyst. Only `sync` follows «Monto solicitado».
 */
const authorizedSource = ref<'sync' | 'known' | 'manual'>('sync');
const feedback = ref<number | null>(null);
const suggestion = ref<ConversationOutcomeSuggestion | null>(null);
const clientErrors = ref<Partial<Record<ErrorKey, string>>>({});
const serverErrors = ref<Partial<Record<ErrorKey, string>>>({});
const generalError = ref<string | null>(null);

const types = REQUEST_TYPE_OPTIONS;
/* «Reestructura»: no product nor amount asked, none authorized. */
const restructure = computed(() => isRestructureType(data.tipo));
/* Side by side under «Cliente». */
const PAIRED = ['sucursal', 'producto'] as const;

function fold(text: string): string {
    return text
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase()
        .trim();
}

/* «renovacion 2» → «Renovación»; anything else stays as written. */
function knownType(raw: string): string {
    const folded = fold(raw);

    return (
        types.find((option) => folded.startsWith(fold(option).slice(0, 4))) ??
        raw
    );
}

function reset(): void {
    const fields = props.conversation.request_fields;
    const read: Record<DataKey, string> = {
        cliente:
            requestFieldValue(fields, 'cliente') ||
            requestFieldValue(fields, 'grupo'),
        sucursal: requestFieldValue(fields, 'sucursal'),
        producto: requestFieldValue(fields, 'producto'),
        tipo: knownType(requestFieldValue(fields, 'tipo')),
        monto_solicitado: amountInputValue(
            requestFieldValue(fields, 'monto_solicitado'),
        ),
    };

    Object.assign(data, read);
    fromMessage.value = Object.fromEntries(
        Object.entries(read).filter(([, value]) => value !== ''),
    );

    const known = normalizeAmount(
        requestFieldValue(fields, 'monto_autorizado'),
    );

    telefono.value = requestFieldValue(fields, 'telefono');
    approval.desembolso = amountInputValue(
        requestFieldValue(fields, 'desembolso'),
    );
    approval.cantidad_a_pagar = amountInputValue(
        requestFieldValue(fields, 'cantidad_a_pagar'),
    );
    const knownVideo = requestFieldValue(
        fields,
        'video_desembolso',
    ).toUpperCase() as VideoOption;
    video.value = VIDEO_OPTIONS.includes(knownVideo) ? knownVideo : null;
    observaciones.value = requestFieldValue(fields, 'observaciones');

    authorizedSource.value = known ? 'known' : 'sync';
    authorized.value = known ? amountInputValue(known) : data.monto_solicitado;
    multiple.value = requestForm.value ? null : 'no';
    outcome.value = null;
    outcomeTouched.value = false;
    feedback.value = null;
    suggestion.value = null;
    clientErrors.value = {};
    serverErrors.value = {};
    generalError.value = null;
}

/* ---------- The server's suggestion: the result already written in the chat */

const suggestionRequest = useHttp<
    Record<string, never>,
    {
        suggestion: ConversationOutcomeSuggestion | null;
        feedback?: { confirmed: number | null };
    }
>({});

async function loadSuggestion(): Promise<void> {
    suggestionRequest.cancel();

    try {
        const result = await suggestionRequest.get(
            suggestionRoute.url(props.conversation.id),
        );

        if (!open.value) {
            return;
        }

        const found = result.suggestion;
        suggestion.value = found;

        if (found && !outcomeTouched.value) {
            outcome.value = found.outcome;
        }

        if (
            found?.outcome === 'approved' &&
            found.amount &&
            authorizedSource.value === 'sync'
        ) {
            authorized.value = amountInputValue(found.amount);
            authorizedSource.value = 'known';
        }

        // A reopened request: what was answered the last time.
        const confirmed = result.feedback?.confirmed;

        if (requestForm.value && feedback.value === null && confirmed != null) {
            feedback.value = confirmed;
        }
    } catch {
        // Only a convenience: without it the analyst chooses by hand.
    }
}

/* Amounts take numbers only: a letter typed is dropped at once. */
watch(
    () => [data.monto_solicitado, authorized.value],
    () => {
        data.monto_solicitado = amountTyped(data.monto_solicitado);
        authorized.value = amountTyped(authorized.value);
    },
    { flush: 'sync' },
);

/* «Monto autorizado» follows «Monto solicitado» until the analyst types it. */
watch(
    () => data.monto_solicitado,
    (value) => {
        if (authorizedSource.value === 'sync') {
            authorized.value = value;
        }
    },
);

function onAuthorizedInput(): void {
    authorizedSource.value = 'manual';
}

function pickOutcome(value: ConversationOutcomeValue): void {
    outcomeTouched.value = true;
    // Optional outside Mesa de Control: a second tap clears it.
    outcome.value =
        !requestForm.value && outcome.value === value ? null : value;

    if (value === 'approved' && outcome.value === 'approved') {
        void nextTick(() => {
            if (normalizeAmount(authorized.value) === '') {
                focusIn(`#${CSS.escape(fieldId('outcome_amount'))}`);
            }
        });
    }
}

/* ---------- Errors: the analyst's own check first, then the server's */

const LABELS: Record<ErrorKey, string> = {
    multiple: '¿Fue más de una solicitud?',
    cliente: 'Cliente',
    sucursal: 'Sucursal',
    producto: 'Producto',
    monto_solicitado: 'Monto solicitado',
    telefono: 'Teléfono',
    outcome: 'Resultado',
    outcome_amount: 'Monto autorizado',
    desembolso: 'Desembolso',
    cantidad_a_pagar: 'Diario / semanal',
    video_desembolso: 'Video de desembolso',
    feedback_count: '¿Fue reproceso?',
};
const ORDER = Object.keys(LABELS) as ErrorKey[];

const MISSING: Record<ErrorKey, string> = {
    multiple: 'Responde si fue más de una solicitud.',
    cliente: 'Falta el cliente.',
    sucursal: 'Falta la sucursal.',
    producto: 'Falta el producto.',
    monto_solicitado: 'Falta el monto solicitado.',
    telefono: '',
    outcome: 'Elige el resultado del crédito.',
    outcome_amount: 'Falta el monto autorizado.',
    desembolso: 'Falta el desembolso.',
    cantidad_a_pagar: 'Falta el pago diario / semanal.',
    video_desembolso: 'Indica si ya llegó el video de desembolso.',
    feedback_count: 'Responde si fue reproceso.',
};
const NOT_A_NUMBER =
    'Escribe el monto solo con números, por ejemplo 3,000 o 3000.50.';

function validate(): Partial<Record<ErrorKey, string>> {
    const found: Partial<Record<ErrorKey, string>> = {};
    const approvedAmount =
        outcome.value === 'approved' && !restructure.value
            ? normalizeAmount(authorized.value)
            : '';

    if (!requestForm.value) {
        if (approvedAmount === null) {
            found.outcome_amount = NOT_A_NUMBER;
        }

        return found;
    }

    if (multiple.value === null) {
        found.multiple = MISSING.multiple;
    }

    for (const key of ['cliente', 'sucursal', 'producto'] as const) {
        if (
            data[key].trim() === '' &&
            !(key === 'producto' && restructure.value)
        ) {
            found[key] = MISSING[key];
        }
    }

    const requested = normalizeAmount(data.monto_solicitado);

    if (requested === null) {
        found.monto_solicitado = NOT_A_NUMBER;
    } else if (requested === '' && !restructure.value) {
        found.monto_solicitado = MISSING.monto_solicitado;
    }

    if (outcome.value === null) {
        found.outcome = MISSING.outcome;
    } else if (approvedAmount === null) {
        found.outcome_amount = NOT_A_NUMBER;
    } else if (
        outcome.value === 'approved' &&
        approvedAmount === '' &&
        !restructure.value
    ) {
        found.outcome_amount = MISSING.outcome_amount;
    }

    if (outcome.value === 'approved') {
        for (const key of ['desembolso', 'cantidad_a_pagar'] as const) {
            const value = normalizeAmount(approval[key]);

            if (value === null) {
                found[key] = NOT_A_NUMBER;
            } else if (
                value === '' &&
                !(key === 'desembolso' && restructure.value)
            ) {
                found[key] = MISSING[key];
            }
        }

        if (video.value === null && !restructure.value) {
            found.video_desembolso = MISSING.video_desembolso;
        }
    }

    if (feedback.value === null) {
        found.feedback_count = MISSING.feedback_count;
    }

    return found;
}

function errorOf(key: ErrorKey): string | undefined {
    return clientErrors.value[key] ?? serverErrors.value[key];
}

const missingLabels = computed(() =>
    ORDER.filter((key) => errorOf(key)).map((key) => LABELS[key]),
);

/* Fixing a field clears its message right away. */
function clearError(key: ErrorKey): void {
    if (clientErrors.value[key] || serverErrors.value[key]) {
        clientErrors.value = { ...clientErrors.value, [key]: undefined };
        serverErrors.value = { ...serverErrors.value, [key]: undefined };
    }
}

for (const key of [
    'cliente',
    'sucursal',
    'producto',
    'monto_solicitado',
] as const) {
    watch(
        () => data[key],
        () => clearError(key),
    );
}

watch(multiple, () => clearError('multiple'));
watch(outcome, () => {
    clearError('outcome');
    clearError('outcome_amount');
});
watch(authorized, () => clearError('outcome_amount'));
watch(
    () => approval.desembolso,
    () => clearError('desembolso'),
);
watch(
    () => approval.cantidad_a_pagar,
    () => clearError('cantidad_a_pagar'),
);
watch(video, () => clearError('video_desembolso'));
/* Numbers only in the payment amounts. */
watch(
    () => [approval.desembolso, approval.cantidad_a_pagar],
    () => {
        approval.desembolso = amountTyped(approval.desembolso);
        approval.cantidad_a_pagar = amountTyped(approval.cantidad_a_pagar);
    },
    { flush: 'sync' },
);
watch(feedback, () => clearError('feedback_count'));

/*
 * The server's answer to the last attempt: `request_fields.cliente` and the
 * other keys of the form go under their field; anything else (the
 * conversation changed, a rule refused it) goes on top.
 */
watch(
    () => props.errors,
    (bag) => {
        const mapped: Partial<Record<ErrorKey, string>> = {};
        let general: string | null = null;

        for (const [key, message] of Object.entries(bag ?? {})) {
            if (!message) {
                continue;
            }

            const field = key.replace(/^request_fields\./, '') as ErrorKey;

            if (ORDER.includes(field) && field !== 'multiple') {
                mapped[field] = message;
            } else if (!key.startsWith('conversation_')) {
                general ??= message;
            }
        }

        serverErrors.value = mapped;
        generalError.value = general;

        if (open.value && Object.keys(mapped).length > 0) {
            void nextTick(focusFirstError);
        }
    },
);

/* ---------- Focus */

function fieldId(
    key: DataKey | 'outcome_amount' | 'telefono' | ApprovalKey,
): string {
    return `${uid}-${key}`;
}

function focusIn(selector: string): boolean {
    const target = panel.value?.querySelector<HTMLElement>(selector);
    target?.focus();

    return Boolean(target);
}

const FOCUS_TARGET: Record<ErrorKey, string> = {
    multiple: '[data-multiple-option="no"]',
    cliente: `[data-field="cliente"]`,
    sucursal: `[data-field="sucursal"]`,
    producto: `[data-field="producto"]`,
    monto_solicitado: `[data-field="monto_solicitado"]`,
    outcome: '[data-outcome-option]',
    telefono: '[data-field="telefono"]',
    outcome_amount: '[data-field="outcome_amount"]',
    desembolso: '[data-field="desembolso"]',
    cantidad_a_pagar: '[data-field="cantidad_a_pagar"]',
    video_desembolso: '[data-video-option]',
    feedback_count: '[data-reprocess-option="no"]',
};

function focusFirstError(): void {
    const first = ORDER.find((key) => errorOf(key));

    if (first) {
        focusIn(FOCUS_TARGET[first]);
    }
}

/* The first thing still to answer, or the main button when all is done. */
function focusFirstPending(): void {
    const first = ORDER.find((key) => validate()[key]);

    if (!first || !focusIn(FOCUS_TARGET[first])) {
        focusIn('[data-complete-submit]');
    }
}

let returnFocus: HTMLElement | null = null;

watch(
    open,
    (isOpen) => {
        if (!isOpen) {
            suggestionRequest.cancel();

            if (
                returnFocus?.isConnected &&
                (!document.activeElement ||
                    document.activeElement === document.body ||
                    panel.value?.contains(document.activeElement))
            ) {
                returnFocus.focus();
            }

            returnFocus = null;

            return;
        }

        returnFocus =
            document.activeElement instanceof HTMLElement
                ? document.activeElement
                : null;
        reset();
        void loadSuggestion();
        void nextTick(focusFirstPending);
    },
    { immediate: true },
);

/* Another conversation selected: this form was about the previous one. */
watch(
    () => props.conversation.id,
    () => (open.value = false),
);

/* ---------- «¿Fue más de una solicitud?» */

function answerMultiple(value: 'no' | 'yes'): void {
    multiple.value = value;
    void nextTick(() =>
        value === 'yes'
            ? focusIn('[data-split-requests]')
            : focusFirstPending(),
    );
}

const splitUrl = computed(() =>
    requestSplitRoute.url(props.conversation.id, {
        query: { completar: 1, despedida: props.farewell ? 1 : 0 },
    }),
);

function goSplit(): void {
    open.value = false;
    router.visit(splitUrl.value);
}

/* ---------- Keyboard */

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && !event.defaultPrevented) {
        event.preventDefault();
        close();

        return;
    }

    if (
        !requestForm.value ||
        multiple.value !== null ||
        isTyping(event.target) ||
        event.ctrlKey ||
        event.metaKey ||
        event.altKey
    ) {
        return;
    }

    const key = event.key.toLowerCase();

    if (key === 'n' || key === '1') {
        event.preventDefault();
        answerMultiple('no');
    } else if (key === 's' || key === '2') {
        event.preventDefault();
        answerMultiple('yes');
    }
}

/* Enter in a field goes to the next one; from the last one it completes. */
function onEnter(event: KeyboardEvent): void {
    const target = event.target;

    if (
        !(target instanceof HTMLInputElement) ||
        !target.matches('[data-field]') ||
        event.isComposing
    ) {
        return;
    }

    event.preventDefault();
    const fields = [
        ...(panel.value?.querySelectorAll<HTMLInputElement>('[data-field]') ??
            []),
    ];
    const next = fields[fields.indexOf(target) + 1];

    if (next) {
        next.focus();
    } else {
        submit();
    }
}

/* ---------- Submit */

function submit(): void {
    if (props.processing) {
        return;
    }

    if (requestForm.value && multiple.value === 'yes') {
        goSplit();

        return;
    }

    clientErrors.value = validate();
    serverErrors.value = {};
    generalError.value = null;

    if (missingLabels.value.length > 0) {
        void nextTick(focusFirstError);

        return;
    }

    const amount =
        outcome.value === 'approved' && !restructure.value
            ? normalizeAmount(authorized.value)
            : '';
    const payload: CompleteRequestPayload = {
        outcome: outcome.value,
        outcome_amount: amount ? amount : null,
    };

    if (requestForm.value) {
        const grupo = requestFieldValue(
            props.conversation.request_fields,
            'grupo',
        );
        const fields: CompletedRequestFields = {
            cliente: data.cliente.trim(),
            sucursal: data.sucursal.trim(),
            producto: data.producto.trim(),
            tipo: data.tipo.trim(),
            monto_solicitado: normalizeAmount(data.monto_solicitado) ?? '',
            telefono: telefono.value.trim(),
            observaciones: observaciones.value.trim(),
        };

        if (outcome.value === 'approved') {
            fields.desembolso = normalizeAmount(approval.desembolso) ?? '';
            fields.cantidad_a_pagar =
                normalizeAmount(approval.cantidad_a_pagar) ?? '';
            fields.video_desembolso = video.value ?? '';
        }

        if (grupo) {
            fields.grupo = grupo;
        }

        payload.request_fields = fields;
        payload.feedback_count = feedback.value ?? 0;
    }

    emit('confirm', payload);
}

function close(): void {
    if (!props.processing) {
        open.value = false;
    }
}

/* ---------- Copy */

const OUTCOMES: {
    value: ConversationOutcomeValue;
    label: string;
    icon: Component;
    on: string;
    tone: string;
}[] = [
    {
        value: 'approved',
        label: 'Crédito aprobado',
        icon: BadgeCheck,
        on: 'border-success bg-success text-white',
        tone: 'text-success',
    },
    {
        value: 'rejected',
        label: 'Rechazada',
        icon: XCircle,
        on: 'border-destructive bg-destructive text-white',
        tone: 'text-destructive',
    },
    {
        value: 'cancelled',
        label: 'Cancelada',
        icon: Ban,
        on: 'border-warning bg-warning text-white',
        tone: 'text-warning',
    },
];

const suggestionText = computed(() => {
    const found = suggestion.value;

    if (!found) {
        return null;
    }

    const result =
        found.outcome === 'approved' && found.amount
            ? `${found.label} por ${formatMoney(found.amount)}`
            : found.label;

    return found.source === 'message' && found.excerpt
        ? `Sugerido por tu mensaje «${found.excerpt}»: ${result}.`
        : `Sugerido por los datos de la solicitud: ${result}.`;
});

const authorizedHint = computed(() => {
    if (authorizedSource.value === 'known') {
        return 'El monto autorizado que ya estaba registrado.';
    }

    return authorizedSource.value === 'sync'
        ? 'Igual al monto solicitado; cámbialo si se autorizó otro.'
        : null;
});

const noRequestDetected = computed(
    () =>
        requestForm.value &&
        (props.conversation.request_missing?.length ?? 0) > 0 &&
        Object.keys(fromMessage.value).length === 0,
);

const submitLabel = computed(() =>
    props.farewell ? 'Completar solicitud' : 'Completar sin despedida',
);

const effect = computed(
    () =>
        `${props.farewell ? 'Se envía al cliente el mensaje de despedida.' : 'No se envía ningún mensaje al cliente.'} Si vuelve a escribir, entra como solicitud nueva.`,
);

function isFromMessage(key: DataKey): boolean {
    const read = fromMessage.value[key];

    return read !== undefined && data[key].trim() === read;
}

/* A valid amount reads «3,000» once the field is left. */
function tidyAmount(
    key: 'monto_solicitado' | 'authorized' | ApprovalKey,
): void {
    if (key === 'desembolso' || key === 'cantidad_a_pagar') {
        approval[key] = amountInputValue(approval[key]);
    } else if (key === 'authorized') {
        authorized.value = amountInputValue(authorized.value);
    } else {
        data.monto_solicitado = amountInputValue(data.monto_solicitado);
    }
}

const reveal = {
    enterActiveClass:
        'transition-[opacity,translate] duration-(--duration-panel) ease-(--ease-spring-soft) motion-reduce:transition-none',
    enterFromClass: 'opacity-0 translate-y-2',
    leaveActiveClass:
        'transition-opacity duration-(--duration-fast) ease-(--ease-exit) motion-reduce:transition-none',
    leaveToClass: 'opacity-0',
};

const segment =
    'inline-flex min-h-9 items-center justify-center gap-1.5 rounded-lg border px-3 text-sm font-semibold outline-none transition-[background-color,border-color,color,box-shadow,scale] duration-(--duration-fast) ease-(--ease-standard) focus-visible:ring-[3px] focus-visible:ring-ring/40 active:not-disabled:scale-[0.97] disabled:pointer-events-none disabled:opacity-50 pointer-coarse:min-h-11';
const labelClass =
    'flex items-center gap-1 text-xs font-semibold text-foreground';
</script>

<template>
    <Teleport to="body">
        <Transition
            :enter-active-class="
                phone
                    ? 'transition-[opacity,translate] duration-(--duration-slow) ease-(--ease-out-quint) motion-reduce:transition-none'
                    : 'transition-[opacity,translate,scale] duration-(--duration-panel) ease-(--ease-spring-soft) motion-reduce:transition-none'
            "
            :enter-from-class="
                phone
                    ? 'translate-y-full'
                    : 'opacity-0 translate-y-3 scale-[0.97]'
            "
            leave-active-class="transition-[opacity,translate,scale] duration-(--duration-fast) ease-(--ease-exit) motion-reduce:transition-none"
            :leave-to-class="
                phone
                    ? 'translate-y-full'
                    : 'opacity-0 translate-y-2 scale-[0.98]'
            "
        >
            <section
                v-if="open"
                ref="panel"
                role="dialog"
                aria-modal="false"
                :aria-labelledby="titleId"
                class="fixed z-40 flex flex-col overflow-hidden border bg-popover text-popover-foreground shadow-(--shadow-elevated)"
                :class="
                    floating
                        ? 'max-h-[calc(100dvh-1rem)] w-[26rem] max-w-[calc(100vw-1rem)] rounded-xl'
                        : 'inset-x-0 bottom-[calc(100dvh-var(--app-height,100dvh))] max-h-[calc(var(--app-height,100dvh)-1.5rem)] rounded-t-2xl border-x-0 border-b-0'
                "
                :style="placement"
                data-complete-request-panel
                @keydown="onKeydown"
            >
                <!-- The header is the handle: drag it to see the chat behind. -->
                <header
                    class="flex shrink-0 items-center gap-2 border-b bg-muted/40 py-2 pr-2 pl-3 select-none"
                    :class="
                        floating &&
                        (dragging
                            ? 'cursor-grabbing'
                            : 'cursor-grab touch-none')
                    "
                    :title="
                        floating
                            ? 'Arrástrala para ver el chat detrás'
                            : undefined
                    "
                    @pointerdown="onPointerDown"
                >
                    <GripHorizontal
                        v-if="floating"
                        class="size-4 shrink-0 text-muted-foreground/70"
                        aria-hidden="true"
                    />
                    <BadgeCheck
                        class="size-4 shrink-0 text-success"
                        aria-hidden="true"
                    />
                    <h2
                        :id="titleId"
                        class="min-w-0 flex-1 truncate text-sm font-semibold"
                    >
                        Solicitud completada
                        <span
                            v-if="!farewell"
                            class="font-normal text-muted-foreground"
                            >· sin despedida</span
                        >
                    </h2>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="size-8 shrink-0 rounded-full text-muted-foreground pointer-coarse:size-10"
                        title="Cerrar (Esc)"
                        aria-label="Cerrar sin completar"
                        :disabled="processing"
                        @click="close"
                    >
                        <X aria-hidden="true" />
                    </Button>
                </header>

                <form
                    :id="formId"
                    class="grid min-h-0 gap-4 overflow-y-auto overscroll-contain px-4 py-3"
                    novalidate
                    @submit.prevent="submit"
                    @keydown.enter="onEnter"
                >
                    <!-- What is still missing, and what the server refused. -->
                    <p
                        v-if="generalError"
                        class="rounded-lg border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
                        role="alert"
                    >
                        {{ generalError }}
                    </p>
                    <p
                        v-if="missingLabels.length > 0"
                        class="rounded-lg bg-destructive/5 px-3 py-1.5 text-xs font-medium text-destructive"
                        role="alert"
                        data-complete-missing
                    >
                        Falta: {{ missingLabels.join(', ') }}
                    </p>
                    <p
                        v-if="noRequestDetected"
                        class="rounded-lg border border-warning/40 bg-warning-soft px-3 py-2 text-xs text-warning-soft-foreground"
                    >
                        No se encontraron datos de una solicitud en los
                        mensajes. Si es una consulta, usa «No es solicitud»; si
                        sí lo es, escribe los datos abajo.
                    </p>

                    <!-- 1. More than one request: they are split first. -->
                    <fieldset v-if="requestForm" class="grid gap-2">
                        <legend class="mb-2 text-sm font-semibold">
                            ¿Fue más de una solicitud?
                            <span class="text-destructive" aria-hidden="true"
                                >*</span
                            >
                        </legend>
                        <div class="grid grid-cols-2 gap-1.5">
                            <button
                                type="button"
                                :class="[
                                    segment,
                                    multiple === 'no'
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'bg-card hover:bg-accent',
                                    errorOf('multiple') &&
                                        'border-destructive/60',
                                ]"
                                :aria-pressed="multiple === 'no'"
                                :disabled="processing"
                                data-multiple-option="no"
                                @click="answerMultiple('no')"
                            >
                                No, una sola
                                <kbd
                                    v-if="multiple === null"
                                    class="rounded border bg-muted px-1 font-mono text-[10px] font-medium text-muted-foreground max-sm:hidden"
                                    >N</kbd
                                >
                            </button>
                            <button
                                type="button"
                                :class="[
                                    segment,
                                    multiple === 'yes'
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'bg-card hover:bg-accent',
                                    errorOf('multiple') &&
                                        'border-destructive/60',
                                ]"
                                :aria-pressed="multiple === 'yes'"
                                :disabled="processing"
                                data-multiple-option="yes"
                                @click="answerMultiple('yes')"
                            >
                                Sí, varias
                                <kbd
                                    v-if="multiple === null"
                                    class="rounded border bg-muted px-1 font-mono text-[10px] font-medium text-muted-foreground max-sm:hidden"
                                    >S</kbd
                                >
                            </button>
                        </div>
                        <InputError :message="errorOf('multiple')" />
                    </fieldset>

                    <Transition v-bind="reveal" mode="out-in">
                        <!-- Several clients: the split page completes them all. -->
                        <div
                            v-if="requestForm && multiple === 'yes'"
                            key="split"
                            class="grid gap-3 rounded-lg border border-dashed bg-muted/40 p-3 text-sm"
                        >
                            <p class="text-muted-foreground">
                                Si el gestor mandó la plantilla varias veces
                                para distintos clientes, sepáralas por mensaje:
                                cada solicitud lleva su cliente, su resultado y
                                su monto, y se completan todas juntas.
                            </p>
                            <Button
                                type="button"
                                class="justify-self-start"
                                :disabled="processing"
                                data-split-requests
                                @click="goSplit"
                            >
                                <Layers aria-hidden="true" />
                                Separar solicitudes
                            </Button>
                        </div>

                        <div
                            v-else-if="multiple === 'no'"
                            key="form"
                            class="grid gap-4"
                        >
                            <!-- 2. The request data, as read from the message. -->
                            <fieldset
                                v-if="requestForm"
                                class="grid grid-cols-2 gap-x-2 gap-y-2.5"
                            >
                                <legend class="mb-2 text-sm font-semibold">
                                    Datos de la solicitud
                                </legend>
                                <div class="col-span-2 grid gap-1">
                                    <label
                                        :for="fieldId('cliente')"
                                        :class="labelClass"
                                    >
                                        Cliente
                                        <span
                                            class="text-destructive"
                                            aria-hidden="true"
                                            >*</span
                                        >
                                        <span
                                            v-if="isFromMessage('cliente')"
                                            class="ml-auto inline-flex items-center gap-1 text-[11px] font-normal text-muted-foreground"
                                        >
                                            <MessageSquareText
                                                class="size-3"
                                                aria-hidden="true"
                                            />
                                            del mensaje
                                        </span>
                                    </label>
                                    <Input
                                        :id="fieldId('cliente')"
                                        v-model="data.cliente"
                                        autocomplete="off"
                                        maxlength="255"
                                        class="h-9"
                                        :aria-invalid="
                                            Boolean(errorOf('cliente'))
                                        "
                                        :disabled="processing"
                                        data-field="cliente"
                                    />
                                    <InputError :message="errorOf('cliente')" />
                                </div>
                                <div
                                    v-for="key in PAIRED"
                                    :key="key"
                                    class="grid content-start gap-1"
                                >
                                    <label
                                        :for="fieldId(key)"
                                        :class="labelClass"
                                    >
                                        {{ LABELS[key] }}
                                        <span
                                            v-if="
                                                key === 'producto' &&
                                                restructure
                                            "
                                            class="font-normal text-muted-foreground"
                                            >(opcional)</span
                                        >
                                        <span
                                            v-else
                                            class="text-destructive"
                                            aria-hidden="true"
                                            >*</span
                                        >
                                        <span
                                            v-if="isFromMessage(key)"
                                            class="ml-auto inline-flex items-center gap-1 text-[11px] font-normal text-muted-foreground"
                                            title="Del mensaje del gestor"
                                        >
                                            <MessageSquareText
                                                class="size-3"
                                                aria-hidden="true"
                                            />
                                            <span class="sr-only"
                                                >del mensaje</span
                                            >
                                        </span>
                                    </label>
                                    <Input
                                        :id="fieldId(key)"
                                        v-model="data[key]"
                                        autocomplete="off"
                                        maxlength="255"
                                        class="h-9"
                                        :aria-invalid="Boolean(errorOf(key))"
                                        :disabled="processing"
                                        :data-field="key"
                                    />
                                    <InputError :message="errorOf(key)" />
                                </div>
                                <div class="grid content-start gap-1">
                                    <label
                                        :for="fieldId('tipo')"
                                        :class="labelClass"
                                    >
                                        Tipo
                                        <span
                                            class="font-normal text-muted-foreground"
                                            >(opcional)</span
                                        >
                                    </label>
                                    <Input
                                        :id="fieldId('tipo')"
                                        v-model="data.tipo"
                                        :list="`${uid}-types`"
                                        autocomplete="off"
                                        maxlength="255"
                                        class="h-9"
                                        :disabled="processing"
                                        data-field="tipo"
                                    />
                                    <datalist :id="`${uid}-types`">
                                        <option
                                            v-for="option in types"
                                            :key="option"
                                            :value="option"
                                        />
                                    </datalist>
                                </div>
                                <div
                                    v-if="!restructure"
                                    class="grid content-start gap-1"
                                >
                                    <label
                                        :for="fieldId('monto_solicitado')"
                                        :class="labelClass"
                                    >
                                        Monto solicitado
                                        <span
                                            class="text-destructive"
                                            aria-hidden="true"
                                            >*</span
                                        >
                                        <span
                                            v-if="
                                                isFromMessage(
                                                    'monto_solicitado',
                                                )
                                            "
                                            class="ml-auto inline-flex items-center text-muted-foreground"
                                            title="Del mensaje del gestor"
                                        >
                                            <MessageSquareText
                                                class="size-3"
                                                aria-hidden="true"
                                            />
                                            <span class="sr-only"
                                                >del mensaje</span
                                            >
                                        </span>
                                    </label>
                                    <div class="relative">
                                        <span
                                            class="pointer-events-none absolute inset-y-0 left-3 grid place-items-center text-sm text-muted-foreground"
                                            aria-hidden="true"
                                            >$</span
                                        >
                                        <Input
                                            :id="fieldId('monto_solicitado')"
                                            v-model="data.monto_solicitado"
                                            inputmode="decimal"
                                            autocomplete="off"
                                            maxlength="16"
                                            class="h-9 pl-7 tabular-nums"
                                            :aria-invalid="
                                                Boolean(
                                                    errorOf('monto_solicitado'),
                                                )
                                            "
                                            :disabled="processing"
                                            data-field="monto_solicitado"
                                            @blur="
                                                tidyAmount('monto_solicitado')
                                            "
                                        />
                                    </div>
                                    <InputError
                                        :message="errorOf('monto_solicitado')"
                                    />
                                </div>
                                <div class="grid content-start gap-1">
                                    <label
                                        :for="fieldId('telefono')"
                                        :class="labelClass"
                                    >
                                        Teléfono del cliente
                                        <span
                                            class="font-normal text-muted-foreground"
                                            >(opcional)</span
                                        >
                                    </label>
                                    <Input
                                        :id="fieldId('telefono')"
                                        v-model="telefono"
                                        type="tel"
                                        inputmode="tel"
                                        autocomplete="off"
                                        maxlength="40"
                                        class="h-9 tabular-nums"
                                        :aria-invalid="
                                            Boolean(errorOf('telefono'))
                                        "
                                        :disabled="processing"
                                        data-field="telefono"
                                    />
                                    <InputError :message="errorOf('telefono')" />
                                </div>
                            </fieldset>

                            <!-- 3. The credit result. -->
                            <fieldset class="grid gap-2">
                                <legend class="mb-2 text-sm font-semibold">
                                    Resultado
                                    <span
                                        v-if="requestForm"
                                        class="text-destructive"
                                        aria-hidden="true"
                                        >*</span
                                    >
                                    <span
                                        v-else
                                        class="font-normal text-muted-foreground"
                                        >(opcional)</span
                                    >
                                </legend>
                                <div class="grid grid-cols-3 gap-1.5">
                                    <button
                                        v-for="option in OUTCOMES"
                                        :key="option.value"
                                        type="button"
                                        :class="[
                                            segment,
                                            'px-2 py-1 text-xs sm:text-sm',
                                            outcome === option.value
                                                ? option.on
                                                : 'bg-card hover:bg-accent',
                                            errorOf('outcome') &&
                                                'border-destructive/60',
                                            suggestion?.outcome ===
                                                option.value &&
                                                outcome !== option.value &&
                                                'ring-1 ring-primary',
                                        ]"
                                        :aria-pressed="outcome === option.value"
                                        :disabled="processing"
                                        data-outcome-option
                                        @click="pickOutcome(option.value)"
                                    >
                                        <component
                                            :is="option.icon"
                                            class="size-4 shrink-0"
                                            :class="
                                                outcome !== option.value &&
                                                option.tone
                                            "
                                            aria-hidden="true"
                                        />
                                        <span
                                            class="min-w-0 text-center leading-tight"
                                            >{{ option.label }}</span
                                        >
                                    </button>
                                </div>
                                <InputError :message="errorOf('outcome')" />
                                <p
                                    v-if="suggestionText"
                                    class="flex items-start gap-1.5 text-xs text-muted-foreground"
                                    data-outcome-suggestion
                                >
                                    <Sparkles
                                        class="mt-0.5 size-3.5 shrink-0 text-primary"
                                        aria-hidden="true"
                                    />
                                    <span class="min-w-0 wrap-anywhere">{{
                                        suggestionText
                                    }}</span>
                                </p>

                                <Transition v-bind="reveal">
                                    <div
                                        v-if="
                                            outcome === 'approved' &&
                                            !restructure
                                        "
                                        class="grid gap-1"
                                    >
                                        <label
                                            :for="fieldId('outcome_amount')"
                                            :class="labelClass"
                                        >
                                            Monto autorizado
                                            <span
                                                v-if="requestForm"
                                                class="text-destructive"
                                                aria-hidden="true"
                                                >*</span
                                            >
                                            <span
                                                v-else
                                                class="font-normal text-muted-foreground"
                                                >(opcional)</span
                                            >
                                        </label>
                                        <div class="relative">
                                            <span
                                                class="pointer-events-none absolute inset-y-0 left-3 grid place-items-center text-sm text-muted-foreground"
                                                aria-hidden="true"
                                                >$</span
                                            >
                                            <Input
                                                :id="fieldId('outcome_amount')"
                                                v-model="authorized"
                                                inputmode="decimal"
                                                autocomplete="off"
                                                maxlength="16"
                                                class="h-9 pl-7 font-semibold tabular-nums"
                                                :aria-invalid="
                                                    Boolean(
                                                        errorOf(
                                                            'outcome_amount',
                                                        ),
                                                    )
                                                "
                                                :disabled="processing"
                                                data-field="outcome_amount"
                                                @input="onAuthorizedInput"
                                                @blur="tidyAmount('authorized')"
                                            />
                                        </div>
                                        <p
                                            v-if="
                                                authorizedHint &&
                                                !errorOf('outcome_amount')
                                            "
                                            class="text-xs text-muted-foreground"
                                        >
                                            {{ authorizedHint }}
                                        </p>
                                        <InputError
                                            :message="errorOf('outcome_amount')"
                                        />
                                    </div>
                                </Transition>

                                <!-- An approval: payment data and the disbursement video («ATENCION A SOLICITUDES»). -->
                                <Transition v-bind="reveal">
                                    <div
                                        v-if="
                                            requestForm &&
                                            outcome === 'approved'
                                        "
                                        class="grid gap-3"
                                        data-approval-details
                                    >
                                        <div class="grid grid-cols-2 gap-3">
                                            <div
                                                v-for="key in [
                                                    'desembolso',
                                                    'cantidad_a_pagar',
                                                ] as const"
                                                :key="key"
                                                class="grid content-start gap-1"
                                            >
                                                <label
                                                    :for="fieldId(key)"
                                                    :class="labelClass"
                                                >
                                                    {{ LABELS[key] }}
                                                    <span
                                                        v-if="
                                                            key ===
                                                                'desembolso' &&
                                                            restructure
                                                        "
                                                        class="font-normal text-muted-foreground"
                                                        >(opcional)</span
                                                    >
                                                    <span
                                                        v-else
                                                        class="text-destructive"
                                                        aria-hidden="true"
                                                        >*</span
                                                    >
                                                </label>
                                                <div class="relative">
                                                    <span
                                                        class="pointer-events-none absolute inset-y-0 left-3 grid place-items-center text-sm text-muted-foreground"
                                                        aria-hidden="true"
                                                        >$</span
                                                    >
                                                    <Input
                                                        :id="fieldId(key)"
                                                        v-model="approval[key]"
                                                        inputmode="decimal"
                                                        autocomplete="off"
                                                        maxlength="16"
                                                        class="h-9 pl-7 tabular-nums"
                                                        :aria-invalid="
                                                            Boolean(
                                                                errorOf(key),
                                                            )
                                                        "
                                                        :disabled="processing"
                                                        :data-field="key"
                                                        @blur="tidyAmount(key)"
                                                    />
                                                </div>
                                                <InputError
                                                    :message="errorOf(key)"
                                                />
                                            </div>
                                        </div>
                                        <div
                                            v-if="!restructure"
                                            class="grid gap-1"
                                            role="radiogroup"
                                            :aria-label="LABELS.video_desembolso"
                                        >
                                            <span :class="labelClass">
                                                {{ LABELS.video_desembolso }}
                                                <span
                                                    class="text-destructive"
                                                    aria-hidden="true"
                                                    >*</span
                                                >
                                            </span>
                                            <div class="grid grid-cols-3 gap-2">
                                                <button
                                                    v-for="option in VIDEO_OPTIONS"
                                                    :key="option"
                                                    type="button"
                                                    role="radio"
                                                    :aria-checked="
                                                        video === option
                                                    "
                                                    :class="[
                                                        segment,
                                                        video === option
                                                            ? 'border-primary bg-primary text-primary-foreground'
                                                            : 'border-border bg-background text-foreground hover:bg-accent',
                                                    ]"
                                                    :disabled="processing"
                                                    data-video-option
                                                    @click="video = option"
                                                >
                                                    {{ option }}
                                                </button>
                                            </div>
                                            <p
                                                v-if="
                                                    !errorOf(
                                                        'video_desembolso',
                                                    )
                                                "
                                                class="text-xs text-muted-foreground"
                                            >
                                                SI: ya llegó · NO: aún no ·
                                                RETRO: llegó pero no cumple
                                                políticas.
                                            </p>
                                            <InputError
                                                :message="
                                                    errorOf('video_desembolso')
                                                "
                                            />
                                        </div>
                                    </div>
                                </Transition>
                            </fieldset>

                            <!-- Notes for the sheet («OBSERVACIONES»), any result. -->
                            <div v-if="requestForm" class="grid gap-1">
                                <label
                                    :for="`${uid}-observaciones`"
                                    :class="labelClass"
                                >
                                    Observaciones
                                    <span
                                        class="font-normal text-muted-foreground"
                                        >(opcional)</span
                                    >
                                </label>
                                <Textarea
                                    :id="`${uid}-observaciones`"
                                    v-model="observaciones"
                                    rows="2"
                                    maxlength="255"
                                    class="min-h-14 resize-none text-sm"
                                    :disabled="processing"
                                    data-field="observaciones"
                                />
                            </div>

                            <!-- 4. Reworked or right at the first try. -->
                            <ReprocessQuestion
                                v-if="requestForm"
                                v-model="feedback"
                                :error="errorOf('feedback_count')"
                                :disabled="processing"
                            />

                            <p class="text-xs text-muted-foreground">
                                {{ effect }}
                            </p>
                        </div>
                    </Transition>
                </form>

                <footer
                    class="flex shrink-0 flex-wrap items-center gap-2 border-t px-4 py-2.5 max-sm:pb-[max(0.75rem,env(safe-area-inset-bottom))]"
                >
                    <Button
                        v-if="canMarkNotRequest"
                        type="button"
                        variant="link"
                        size="sm"
                        class="mr-auto h-auto px-0 text-muted-foreground hover:text-foreground"
                        :disabled="processing"
                        title="Una consulta o un «gracias»: se cierra sin enviar nada y no cuenta en los reportes"
                        data-complete-not-request
                        @click="emit('notRequest')"
                    >
                        No es solicitud
                    </Button>
                    <div class="ml-auto flex items-center gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            class="pointer-coarse:h-10"
                            :disabled="processing"
                            @click="close"
                        >
                            Cancelar
                        </Button>
                        <Button
                            v-if="!(requestForm && multiple === 'yes')"
                            type="submit"
                            size="sm"
                            :form="formId"
                            class="bg-success font-semibold text-background hover:bg-success hover:brightness-110 focus-visible:ring-success/45 pointer-coarse:h-10"
                            :disabled="processing"
                            :loading="processing"
                            data-complete-submit
                        >
                            {{ submitLabel }}
                        </Button>
                    </div>
                </footer>
            </section>
        </Transition>
    </Teleport>
</template>
