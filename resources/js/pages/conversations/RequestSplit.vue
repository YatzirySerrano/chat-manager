<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Ban,
    CircleAlert,
    BadgeCheck,
    Check,
    CircleDashed,
    Keyboard,
    Plus,
    Save,
    Sparkles,
    Trash2,
    Wand2,
    X,
} from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import ReprocessQuestion from '@/components/conversations/ReprocessQuestion.vue';
import {
    amountFromInput,
    isRestructureType,
} from '@/components/conversations/requestFields';
import { Button } from '@/components/ui/button';
import { normalizeAmount } from '@/lib/outcomes';
import { index as conversationsIndex } from '@/routes/conversations';

/** The data a message brings: its requests, or loose data (no client). */
type MessageData = {
    client: string;
    branch: string;
    type: string;
    product: string;
    requested: string;
};

type Message = {
    id: number;
    at: string | null;
    body: string;
    data?: MessageData[];
};

type Group = {
    client: string;
    branch: string;
    type: string;
    product: string;
    /** «Monto solicitado», as written. */
    requested: string;
    outcome: string | null;
    /** «Monto autorizado» (approved only). */
    amount: string;
    /** Resolution of an approved credit, as the sheet records it. */
    disbursement: string;
    payment: string;
    video: string;
    observations: string;
    phone: string;
    date: string | null;
    message_ids: number[];
};

/** A request found in the messages by the server, with what it was not sure of. */
type Prefill = MessageData & {
    message_ids: number[];
    missing: string[];
    notes: string[];
};

/**
 * A group while it is edited: `key` for the list, `amountEdited` stops the
 * sync, `notes` what the analyst must confirm (`confirmed` once they did).
 */
type GroupState = Omit<Group, 'message_ids'> & {
    key: number;
    amountEdited: boolean;
    notes: string[];
    confirmed: boolean;
};

type GroupField =
    | 'notes'
    | 'client'
    | 'branch'
    | 'product'
    | 'requested'
    | 'outcome'
    | 'amount'
    | 'type'
    | 'disbursement'
    | 'payment'
    | 'video'
    | 'observations'
    | 'phone';

const props = defineProps<{
    conversation: {
        id: number;
        folio: string;
        volante: string;
        completed_at: string | null;
        version?: number;
    };
    messages: Message[];
    requests: (Omit<
        Group,
        | 'requested'
        | 'disbursement'
        | 'payment'
        | 'video'
        | 'observations'
        | 'phone'
    > &
        Partial<
            Pick<
                Group,
                | 'requested'
                | 'disbursement'
                | 'payment'
                | 'video'
                | 'observations'
                | 'phone'
            >
        >)[];
    typeOptions: string[];
    outcomeOptions: { value: string; label: string }[];
    /** Opened from «Solicitud completada»: saving also completes it. */
    completing?: { farewell: boolean } | null;
    prefill?: Prefill[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Conversaciones', href: conversationsIndex() },
            { title: 'Dividir solicitudes' },
        ],
    },
});

/**
 * «¿Más de una solicitud?»: the field manager sent the template for several
 * clients in one conversation. Each request (group) takes its messages and
 * carries its own client, data, result and amount, so the reports count
 * each one.
 *
 * Built to be fast: the messages that read as a request already come as one
 * group each, with their data filled in; a message is given to a request
 * with its number (1–9, 0 takes it away) while the pointer is over it, or by
 * clicking it to go through them. Messages and requests scroll on their own,
 * side by side.
 *
 * Opened from «Solicitud completada» (`completing`), saving also completes
 * the conversation: every request then needs its data and result, and the
 * whole conversation answers «¿Fue reproceso?» once.
 */
const completing = computed(() => props.completing ?? null);

const backUrl = `/conversations/${props.conversation.id}`;
const saveUrl = `/conversations/${props.conversation.id}/solicitudes-multiples`;

/* ---------- Colors: each request has its own, the messages take it */

const palette = [
    {
        dot: 'bg-[#7CC23A]',
        ring: 'ring-[#7CC23A]',
        soft: 'bg-lime-50 dark:bg-lime-500/10',
        border: 'border-l-[#7CC23A]',
        text: 'text-lime-800 dark:text-lime-300',
    },
    {
        dot: 'bg-[#2BB5CE]',
        ring: 'ring-[#2BB5CE]',
        soft: 'bg-cyan-50 dark:bg-cyan-500/10',
        border: 'border-l-[#2BB5CE]',
        text: 'text-cyan-800 dark:text-cyan-300',
    },
    {
        dot: 'bg-amber-500',
        ring: 'ring-amber-500',
        soft: 'bg-amber-50 dark:bg-amber-500/10',
        border: 'border-l-amber-500',
        text: 'text-amber-800 dark:text-amber-300',
    },
    {
        dot: 'bg-violet-500',
        ring: 'ring-violet-500',
        soft: 'bg-violet-50 dark:bg-violet-500/10',
        border: 'border-l-violet-500',
        text: 'text-violet-800 dark:text-violet-300',
    },
    {
        dot: 'bg-rose-500',
        ring: 'ring-rose-500',
        soft: 'bg-rose-50 dark:bg-rose-500/10',
        border: 'border-l-rose-500',
        text: 'text-rose-800 dark:text-rose-300',
    },
    {
        dot: 'bg-teal-700',
        ring: 'ring-teal-700',
        soft: 'bg-teal-50 dark:bg-teal-500/10',
        border: 'border-l-teal-700',
        text: 'text-teal-800 dark:text-teal-300',
    },
];

const color = (index: number) => palette[index % palette.length];

/* ---------- State */

/** The day the request was completed, the default date of the results. */
const defaultDate = props.conversation.completed_at
    ? props.conversation.completed_at.slice(0, 10)
    : localDay(new Date());

let nextKey = 1;

/*
 * Completing asks for every result explicitly; editing a split keeps the
 * usual «Crédito aprobado» start.
 */
function blankGroup(): GroupState {
    return {
        key: nextKey++,
        client: '',
        branch: '',
        type: '',
        product: '',
        requested: '',
        outcome: completing.value ? null : 'approved',
        amount: '',
        disbursement: '',
        payment: '',
        video: '',
        observations: '',
        phone: '',
        amountEdited: false,
        date: defaultDate,
        notes: [],
        confirmed: true,
    };
}

/** A name or type compared without accents, case nor extra spaces. */
function fold(text: string): string {
    return text
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .trim();
}

/** The type as offered («reactivacion» → «Reactivación»), else as written. */
function knownType(raw: string): string {
    const folded = fold(raw);

    if (folded === '') {
        return '';
    }

    return (
        props.typeOptions.find((option) =>
            folded.startsWith(fold(option).slice(0, 4)),
        ) ?? raw
    );
}

/** The offered types, plus the one the request already has when it is another. */
function typeChoices(current: string): string[] {
    return current.trim() === '' || props.typeOptions.includes(current)
        ? props.typeOptions
        : [...props.typeOptions, current];
}

const prefill = props.prefill ?? [];
const fromSaved = props.requests.length > 0;
const fromPrefill = !fromSaved && prefill.length > 0;

/*
 * Saved groups as they were; otherwise one group per message that reads as
 * a request (its «Monto autorizado» starts as the requested amount), and
 * at least two, since one is not a split.
 */
function initialGroups(): GroupState[] {
    if (fromSaved) {
        return props.requests.map((group) => {
            const requested = group.requested ?? '';
            const amount = group.amount ?? '';

            return {
                key: nextKey++,
                client: group.client,
                branch: group.branch,
                type: group.type,
                product: group.product,
                requested,
                outcome: group.outcome,
                amount,
                disbursement: group.disbursement ?? '',
                payment: group.payment ?? '',
                video: group.video ?? '',
                observations: group.observations ?? '',
                phone: group.phone ?? '',
                amountEdited: amount !== '' && amount !== requested,
                date: group.date ?? defaultDate,
                notes: [],
                confirmed: true,
            };
        });
    }

    if (fromPrefill) {
        const groups = prefill.map((entry) => ({
            ...blankGroup(),
            client: entry.client,
            branch: entry.branch,
            type: knownType(entry.type),
            product: entry.product,
            requested: entry.requested,
            amount: entry.requested,
            notes: entry.notes,
            confirmed: entry.notes.length === 0,
        }));

        return groups.length === 1 ? [...groups, blankGroup()] : groups;
    }

    return [blankGroup(), blankGroup()];
}

const groups = ref<GroupState[]>(initialGroups());

/**
 * The requests each message belongs to (indexes): usually one, more when
 * the field manager sent several templates in one message.
 */
const assignment = ref<Record<number, number[]>>(
    Object.fromEntries(
        props.messages.map((message) => {
            const owners: { message_ids: number[] }[] = fromSaved
                ? props.requests
                : prefill;

            return [
                message.id,
                owners.flatMap((owner, index) =>
                    owner.message_ids.includes(message.id) ? [index] : [],
                ),
            ];
        }),
    ),
);

/** The first request of a message, for its color; null when it has none. */
function ownerOf(id: number): number | null {
    return assignment.value[id]?.[0] ?? null;
}

/* What was found, said once above everything (only when proposing groups). */
const detection = computed(() => {
    if (fromSaved) {
        return null;
    }

    const found = prefill.length;

    if (found >= 2) {
        return {
            tone: 'ok' as const,
            text: `Encontré ${found} solicitudes en los mensajes y ya llené sus datos. Revisa que cada una esté bien; lo que marqué en amarillo confírmalo o corrígelo.`,
        };
    }

    if (found === 1) {
        return {
            tone: 'ask' as const,
            text: 'Solo encontré 1 solicitud con el formato. Llena la otra a mano o pulsa su número en el mensaje donde viene y tomo sus datos.',
        };
    }

    return {
        tone: 'ask' as const,
        text: 'No encontré el formato de solicitud en los mensajes. Pulsa el número de la solicitud en cada mensaje y tomo sus datos, o llénalos a mano.',
    };
});

const saving = ref(false);

function addGroup(): void {
    groups.value.push(blankGroup());
}

function removeGroup(index: number): void {
    groups.value.splice(index, 1);

    for (const id of Object.keys(assignment.value)) {
        const key = Number(id);
        assignment.value[key] = assignment.value[key]
            .filter((owner) => owner !== index)
            .map((owner) => (owner > index ? owner - 1 : owner));
    }
}

function messagesOf(index: number): number[] {
    return props.messages
        .map((message) => message.id)
        .filter((id) => assignment.value[id]?.includes(index));
}

const counts = computed(() =>
    groups.value.map((_, index) => messagesOf(index).length),
);

/* ---------- Amounts: «Monto autorizado» follows «Monto solicitado» until typed */

function setRequested(group: GroupState, value: string): void {
    group.requested = value;

    if (!group.amountEdited) {
        group.amount = value;
    }
}

function setAmount(group: GroupState, value: string): void {
    group.amount = value;
    group.amountEdited = true;
}

/* ---------- Assign a message: its data fills the empty fields */

/** Gives the message to that request only (null: to none). */
function assignTo(message: Message, index: number | null): void {
    assignment.value[message.id] = index === null ? [] : [index];

    if (index !== null) {
        fillFrom(message, index);
    }
}

/*
 * The number buttons of a message: a tap adds that request (a message may
 * carry several), a second tap takes it away.
 */
function toggle(message: Message, index: number): void {
    const owners = assignment.value[message.id] ?? [];

    if (owners.includes(index)) {
        assignment.value[message.id] = owners.filter((o) => o !== index);

        return;
    }

    assignment.value[message.id] = [...owners, index].sort((a, b) => a - b);
    fillFrom(message, index);
}

/* A click on the message goes through the requests, then none. */
function cycle(message: Message, event: MouseEvent): void {
    if (
        (event.target as HTMLElement | null)?.closest('button, a') ||
        (window.getSelection()?.toString() ?? '') !== ''
    ) {
        return;
    }

    const current = ownerOf(message.id);
    const next =
        current === null
            ? 0
            : current + 1 < groups.value.length
              ? current + 1
              : null;
    assignTo(message, next);
}

/**
 * The data the server read in the message fills the empty fields of the
 * request. With several requests in the message, the one of this client,
 * else the first no other request has taken. A different client than the
 * one written is not overwritten: it is asked.
 */
function fillFrom(message: Message, index: number): void {
    const group = groups.value[index];
    const blocks = message.data ?? [];

    if (!group || blocks.length === 0) {
        return;
    }

    const taken = new Set(
        groups.value
            .filter((_, other) => other !== index)
            .map((other) => fold(other.client))
            .filter(Boolean),
    );
    const block =
        blocks.find((b) => b.client && fold(b.client) === fold(group.client)) ??
        blocks.find((b) => b.client && !taken.has(fold(b.client))) ??
        blocks.find((b) => !b.client) ??
        blocks[0];

    if (
        block.client &&
        group.client.trim() !== '' &&
        fold(block.client) !== fold(group.client)
    ) {
        addNote(
            group,
            `El mensaje que le diste es de «${block.client}», no de «${group.client}». Revisa que sea de esta solicitud.`,
        );

        return;
    }

    if (!group.client && block.client) group.client = block.client;
    if (!group.branch && block.branch) group.branch = block.branch;
    if (!group.product && block.product) group.product = block.product;
    if (!group.type && block.type) group.type = knownType(block.type);
    if (!group.requested && block.requested) {
        setRequested(group, block.requested);
    }
}

function addNote(group: GroupState, note: string): void {
    if (!group.notes.includes(note)) {
        group.notes.push(note);
    }

    group.confirmed = false;
}

/* ---------- Keyboard: 1–9 give the message under the pointer, 0 takes it away */

const activeMessage = ref<number | null>(null);

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

useEventListener(window, 'keydown', (event: KeyboardEvent) => {
    if (
        activeMessage.value === null ||
        isTyping(event.target) ||
        event.ctrlKey ||
        event.metaKey ||
        event.altKey ||
        !/^[0-9]$/.test(event.key)
    ) {
        return;
    }

    const message = props.messages.find(
        (item) => item.id === activeMessage.value,
    );
    const index = Number(event.key) - 1;

    if (!message || index >= groups.value.length) {
        return;
    }

    event.preventDefault();
    assignTo(message, index < 0 ? null : index);
});

function onMessageLeave(event: MouseEvent, id: number): void {
    if (
        activeMessage.value === id &&
        document.activeElement !== event.currentTarget
    ) {
        activeMessage.value = null;
    }
}

/* ↑ / ↓ move between messages without the mouse. */
function moveFocus(event: KeyboardEvent, step: number): void {
    const current = event.currentTarget as HTMLElement;
    const items = [
        ...(current.parentElement?.querySelectorAll<HTMLElement>(
            '[data-split-message]',
        ) ?? []),
    ];
    const next = items[items.indexOf(current) + step];

    if (next) {
        event.preventDefault();
        next.focus();
        next.scrollIntoView({ block: 'nearest' });
    }
}

/* ---------- Result, date */

const outcomeStyles: Record<string, { icon: typeof Check; on: string }> = {
    approved: {
        icon: BadgeCheck,
        on: 'bg-[#7CC23A] text-white border-[#7CC23A]',
    },
    rejected: { icon: X, on: 'bg-rose-500 text-white border-rose-500' },
    cancelled: { icon: Ban, on: 'bg-slate-500 text-white border-slate-500' },
};

/* Completing needs a result for each request: «Sin resultado» is not offered. */
const outcomes = computed(() => [
    ...props.outcomeOptions.map((option) => ({
        ...option,
        value: option.value as string | null,
        icon: outcomeStyles[option.value]?.icon ?? Check,
        on: outcomeStyles[option.value]?.on ?? 'bg-foreground text-background',
    })),
    ...(completing.value
        ? []
        : [
              {
                  value: null as string | null,
                  label: 'Sin resultado',
                  icon: CircleDashed,
                  on: 'bg-muted text-foreground border-foreground/30',
              },
          ]),
]);

function localDay(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/** The last 8 days as chips (the completion day included). */
const days = computed(() => {
    const base = new Date(`${defaultDate}T12:00:00`);
    const today = new Date();
    const start = base > today ? today : base;
    const list: { value: string; top: string; day: string }[] = [];

    for (let offset = 3; offset >= -4; offset--) {
        const date = new Date(start);
        date.setDate(start.getDate() + offset);

        if (date > today) {
            continue;
        }

        list.push({
            value: localDay(date),
            top: date
                .toLocaleDateString('es-MX', { weekday: 'short' })
                .replace('.', ''),
            day: date.toLocaleDateString('es-MX', {
                day: 'numeric',
                month: 'short',
            }),
        });
    }

    return list;
});

function shortTime(at: string | null): string {
    if (!at) return '';

    return new Date(at).toLocaleString('es-MX', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}

const money = new Intl.NumberFormat('es-MX', {
    style: 'currency',
    currency: 'MXN',
    maximumFractionDigits: 0,
});

const total = computed(() =>
    groups.value.reduce(
        (sum, group) =>
            group.outcome === 'approved' && !isRestructureType(group.type)
                ? sum + (Number(normalizeAmount(group.amount)) || 0)
                : sum,
        0,
    ),
);

/* ---------- Completing: everything answered, said per request */

const feedback = ref<number | null>(null);
const attempted = ref(false);
const serverErrors = ref<Record<string, string>>({});

const NOT_A_NUMBER = 'escribe el monto solo con números, por ejemplo 3000';

function validate(): Record<string, string> {
    const found: Record<string, string> = {};

    if (!completing.value) {
        return found;
    }

    if (groups.value.length < 2) {
        found.groups =
            'Para completarla como varias solicitudes se necesitan al menos 2. Si fue una sola, complétala como una solicitud.';
    }

    groups.value.forEach((group, index) => {
        const at = (field: GroupField, message: string) =>
            (found[`groups.${index}.${field}`] =
                `Solicitud ${index + 1}: ${message}.`);

        if (!group.confirmed)
            at(
                'notes',
                'revisa el aviso y pulsa «Está bien» o corrige los datos',
            );
        if (group.client.trim() === '') at('client', 'falta el cliente');
        if (group.branch.trim() === '') at('branch', 'falta la sucursal');
        if (group.type.trim() === '')
            at('type', 'falta el tipo (nuevo, adicional, reactivación…)');
        // «Reestructura»: no product nor amount asked, none authorized.
        const restructure = isRestructureType(group.type);

        if (group.product.trim() === '' && !restructure)
            at('product', 'falta el producto');

        const requested = normalizeAmount(group.requested);

        if (requested === '' && !restructure)
            at('requested', 'falta el monto solicitado');
        if (requested === null)
            at('requested', `${NOT_A_NUMBER} (monto solicitado)`);

        if (!group.outcome) {
            at('outcome', 'elige el resultado');
        } else if (group.outcome === 'approved' && !restructure) {
            const amount = normalizeAmount(group.amount);

            if (amount === '') at('amount', 'falta el monto autorizado');
            if (amount === null)
                at('amount', `${NOT_A_NUMBER} (monto autorizado)`);
        }

        if (group.outcome === 'approved') {
            const disbursement = normalizeAmount(group.disbursement);
            const payment = normalizeAmount(group.payment);

            if (disbursement === '' && !restructure)
                at('disbursement', 'falta el desembolso');
            if (disbursement === null)
                at('disbursement', `${NOT_A_NUMBER} (desembolso)`);
            if (payment === '') at('payment', 'falta la cantidad a pagar');
            if (payment === null)
                at('payment', `${NOT_A_NUMBER} (cantidad a pagar)`);
            if (group.video === '' && !restructure)
                at('video', 'indica el video de desembolso: SI, NO o RETRO');
        }

        if (group.outcome) {
            if (group.observations.trim() === '')
                at(
                    'observations',
                    'faltan las observaciones (en un rechazo, el motivo)',
                );
            if (group.phone.trim() === '')
                at('phone', 'falta el teléfono del cliente');
        }
    });

    if (feedback.value === null) {
        found.feedback_count = 'Indica si fue reproceso.';
    }

    return found;
}

/* After the first try the messages follow what is fixed, live. */
const clientErrors = computed(() => (attempted.value ? validate() : {}));
const allErrors = computed(() => ({
    ...serverErrors.value,
    ...clientErrors.value,
}));
const errorList = computed(() => Object.values(allErrors.value));

function errorOf(index: number, field: GroupField): string | undefined {
    return allErrors.value[`groups.${index}.${field}`];
}

/* A server objection goes away once that part changes. */
watch(
    [groups, feedback],
    () => {
        if (Object.keys(serverErrors.value).length > 0) {
            serverErrors.value = {};
        }
    },
    { deep: true },
);

/* Their messages go together under the three fields. */
const DATA_FIELDS = ['branch', 'product', 'requested'] as const;
const RESOLUTION_FIELDS = [
    'disbursement',
    'payment',
    'video',
    'observations',
    'phone',
] as const;

const FOCUS_ORDER: GroupField[] = [
    'notes',
    'client',
    'branch',
    'product',
    'requested',
    'type',
    'outcome',
    'amount',
    'disbursement',
    'payment',
    'video',
    'observations',
    'phone',
];

function focusFirstError(): void {
    const keys = Object.keys(allErrors.value);

    for (let index = 0; index < groups.value.length; index++) {
        const field = FOCUS_ORDER.find((name) =>
            keys.includes(`groups.${index}.${name}`),
        );

        if (field) {
            document
                .querySelector<HTMLElement>(
                    `[data-group="${index}"] [data-group-field="${field}"]`,
                )
                ?.focus();

            return;
        }
    }

    if (keys.includes('feedback_count')) {
        document
            .querySelector<HTMLElement>('[data-reprocess-option="no"]')
            ?.focus();
    }
}

const saveLabel = computed(() => {
    if (saving.value) {
        return 'Guardando…';
    }

    return completing.value ? 'Guardar y completar' : 'Guardar';
});

function save(): void {
    if (saving.value) {
        return;
    }

    if (completing.value) {
        attempted.value = true;
        serverErrors.value = {};

        if (Object.keys(clientErrors.value).length > 0) {
            void nextTick(focusFirstError);

            return;
        }
    }

    saving.value = true;

    router.put(
        saveUrl,
        {
            groups: groups.value.map((group, index) => ({
                client: group.client.trim(),
                branch: group.branch.trim(),
                type: group.type.trim(),
                product: group.product.trim(),
                requested: group.requested.trim(),
                outcome: group.outcome,
                amount:
                    group.outcome === 'approved' &&
                    !isRestructureType(group.type)
                        ? group.amount.trim()
                        : '',
                disbursement:
                    group.outcome === 'approved'
                        ? group.disbursement.trim()
                        : '',
                payment:
                    group.outcome === 'approved' ? group.payment.trim() : '',
                video: group.outcome === 'approved' ? group.video : '',
                observations: group.observations.trim(),
                phone: group.phone.trim(),
                date: group.outcome ? group.date : null,
                message_ids: messagesOf(index),
            })),
            ...(completing.value
                ? {
                      complete: true,
                      farewell: completing.value.farewell,
                      feedback_count: feedback.value ?? 0,
                  }
                : {}),
            ...(props.conversation.version !== undefined
                ? { version: props.conversation.version }
                : {}),
        },
        {
            preserveScroll: true,
            onError: (errors) => {
                serverErrors.value = errors;
                void nextTick(focusFirstError);
            },
            onFinish: () => {
                saving.value = false;
            },
        },
    );
}

const fieldClass =
    'h-9 w-full rounded-lg border border-input bg-card px-3 py-1.5 text-sm font-semibold uppercase shadow-xs transition-[border-color,box-shadow] duration-(--duration-fast) placeholder:font-normal placeholder:normal-case placeholder:text-muted-foreground/70 focus:border-[#2BB5CE] focus:ring-[3px] focus:ring-[#2BB5CE]/20 focus:outline-none aria-invalid:border-destructive';
/* An empty field: it did not come in the messages, so it stands out to fill it. */
const emptyClass =
    'border-dashed border-amber-400/70 bg-amber-50/40 dark:bg-amber-500/5';
const labelClass = 'text-[11px] font-semibold text-muted-foreground';
</script>

<template>
    <Head title="Dividir solicitudes" />

    <div class="page-shell space-y-4">
        <!-- Header -->
        <header class="flex flex-wrap items-center gap-3">
            <Button variant="ghost" size="icon" as-child>
                <Link :href="backUrl" aria-label="Volver a la conversación">
                    <ArrowLeft class="size-5" />
                </Link>
            </Button>
            <div class="min-w-0 flex-1">
                <h1 class="text-xl font-extrabold text-foreground">
                    {{ conversation.volante }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    Solicitud #{{ conversation.folio }}
                    <span v-if="completing" class="font-medium text-foreground">
                        · Completar como varias solicitudes{{
                            completing.farewell ? '' : ' (sin despedida)'
                        }}
                    </span>
                </p>
            </div>
            <div
                class="flex items-center gap-2 rounded-full bg-[#0F2F38] py-1.5 pr-4 pl-1.5 text-white"
            >
                <span
                    class="grid size-7 place-items-center rounded-full bg-[#9BDD4F] text-sm font-extrabold text-[#0F2F38]"
                    >{{ groups.length }}</span
                >
                <span class="text-sm font-semibold">clientes</span>
                <span class="text-sm font-bold text-[#9BDD4F] tabular-nums">{{
                    money.format(total)
                }}</span>
            </div>
        </header>

        <p
            v-if="detection"
            class="flex items-start gap-2.5 rounded-xl border px-4 py-3 text-sm"
            :class="
                detection.tone === 'ok'
                    ? 'border-[#2BB5CE]/40 bg-cyan-50 text-cyan-950 dark:bg-cyan-500/10 dark:text-cyan-100'
                    : 'border-amber-400/50 bg-amber-50 text-amber-950 dark:bg-amber-500/10 dark:text-amber-100'
            "
            role="status"
            data-split-detection
        >
            <component
                :is="detection.tone === 'ok' ? Wand2 : CircleAlert"
                class="mt-0.5 size-4 shrink-0"
                aria-hidden="true"
            />
            <span>{{ detection.text }}</span>
        </p>

        <div
            class="grid gap-4 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)] lg:items-start"
        >
            <!-- Messages: a number (or a key) gives each one to a request -->
            <section
                class="space-y-2 lg:sticky lg:top-4 lg:max-h-[calc(100dvh-11rem)] lg:overflow-y-auto lg:pr-1"
                aria-label="Mensajes del gestor"
            >
                <p
                    class="sticky top-0 z-10 flex items-start gap-2 rounded-lg border bg-card/95 px-3 py-2 text-xs text-muted-foreground backdrop-blur pointer-coarse:hidden"
                    data-split-hint
                >
                    <Keyboard
                        class="mt-0.5 size-3.5 shrink-0"
                        aria-hidden="true"
                    />
                    <span>
                        Con el cursor sobre un mensaje pulsa
                        <kbd class="rounded border bg-muted px-1 font-mono"
                            >1</kbd
                        >–<kbd class="rounded border bg-muted px-1 font-mono"
                            >9</kbd
                        >
                        para dárselo a esa solicitud y
                        <kbd class="rounded border bg-muted px-1 font-mono"
                            >0</kbd
                        >
                        para quitarlo. Un clic en el mensaje la cambia.
                    </span>
                </p>
                <p
                    v-if="messages.length === 0"
                    class="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground"
                >
                    Sin mensajes de texto.
                </p>
                <article
                    v-for="message in messages"
                    :key="message.id"
                    tabindex="0"
                    class="cursor-pointer rounded-xl border border-l-4 bg-card p-3 transition-[background-color,border-color,box-shadow] duration-(--duration-base) ease-(--ease-standard) outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    :class="[
                        ownerOf(message.id) === null
                            ? 'border-l-border'
                            : [
                                  color(ownerOf(message.id) as number).border,
                                  color(ownerOf(message.id) as number).soft,
                              ],
                        activeMessage === message.id &&
                            'shadow-(--shadow-hover)',
                    ]"
                    :aria-label="`Mensaje de ${shortTime(message.at)}${
                        ownerOf(message.id) === null
                            ? ', sin solicitud'
                            : `, solicitud ${assignment[message.id].map((owner) => owner + 1).join(' y ')}`
                    }`"
                    data-split-message
                    @mouseenter="activeMessage = message.id"
                    @mouseleave="onMessageLeave($event, message.id)"
                    @focus="activeMessage = message.id"
                    @click="cycle(message, $event)"
                    @keydown.down="moveFocus($event, 1)"
                    @keydown.up="moveFocus($event, -1)"
                >
                    <div class="mb-1.5 flex items-center justify-between gap-2">
                        <span class="text-xs text-muted-foreground">{{
                            shortTime(message.at)
                        }}</span>
                        <div
                            class="flex flex-wrap justify-end gap-1"
                            role="group"
                            aria-label="Solicitud"
                        >
                            <button
                                v-for="(group, index) in groups"
                                :key="group.key"
                                type="button"
                                class="grid size-7 place-items-center rounded-full text-xs font-extrabold transition"
                                :class="
                                    assignment[message.id]?.includes(index)
                                        ? [
                                              color(index).dot,
                                              'text-white shadow-sm',
                                          ]
                                        : 'bg-muted text-muted-foreground hover:ring-2 ' +
                                          color(index).ring
                                "
                                :aria-pressed="
                                    assignment[message.id]?.includes(index)
                                "
                                :aria-label="`Solicitud ${index + 1}`"
                                @click="toggle(message, index)"
                            >
                                {{ index + 1 }}
                            </button>
                        </div>
                    </div>
                    <p
                        class="text-sm leading-snug whitespace-pre-line text-foreground"
                    >
                        {{ message.body }}
                    </p>
                </article>
            </section>

            <!-- One card per request, beside the messages -->
            <section
                class="space-y-3 lg:sticky lg:top-4 lg:max-h-[calc(100dvh-11rem)] lg:overflow-y-auto lg:pr-1"
                aria-label="Solicitudes"
            >
                <TransitionGroup
                    tag="div"
                    class="space-y-3"
                    enter-active-class="transition-[opacity,translate] duration-(--duration-panel) ease-(--ease-spring-soft) motion-reduce:transition-none"
                    enter-from-class="opacity-0 translate-y-2"
                    leave-active-class="transition-opacity duration-(--duration-fast) ease-(--ease-exit) motion-reduce:transition-none"
                    leave-to-class="opacity-0"
                >
                    <article
                        v-for="(group, index) in groups"
                        :key="group.key"
                        class="overflow-hidden rounded-xl border bg-card"
                        :data-group="index"
                    >
                        <div
                            class="flex items-center gap-3 px-4 py-2"
                            :class="color(index).soft"
                        >
                            <span
                                class="grid size-8 shrink-0 place-items-center rounded-full text-sm font-extrabold text-white"
                                :class="color(index).dot"
                                >{{ index + 1 }}</span
                            >
                            <div class="min-w-0 flex-1 leading-tight">
                                <p
                                    class="text-[11px] font-semibold tracking-wide text-muted-foreground uppercase"
                                >
                                    Solicitud {{ index + 1 }}
                                </p>
                                <p
                                    class="truncate text-sm font-bold"
                                    :class="
                                        group.client
                                            ? 'text-foreground uppercase'
                                            : 'font-medium text-muted-foreground'
                                    "
                                >
                                    {{ group.client || 'Sin cliente todavía' }}
                                </p>
                            </div>
                            <span
                                v-if="counts[index] > 0"
                                class="inline-flex items-center gap-1 rounded-full bg-card px-2 py-0.5 text-xs font-semibold"
                                :class="color(index).text"
                                :title="`${counts[index]} mensajes asignados`"
                            >
                                <Sparkles class="size-3" aria-hidden="true" />
                                {{ counts[index] }}
                            </span>
                            <button
                                type="button"
                                class="grid size-8 place-items-center rounded-full text-muted-foreground transition hover:bg-rose-100 hover:text-rose-600"
                                aria-label="Quitar esta solicitud"
                                @click="removeGroup(index)"
                            >
                                <Trash2 class="size-4" />
                            </button>
                        </div>
                        <div class="space-y-3 p-4">
                            <!-- What the detection was not sure of: confirm or correct -->
                            <div
                                v-if="
                                    group.notes.length > 0 && !group.confirmed
                                "
                                class="grid gap-2 rounded-lg border px-3 py-2.5 text-xs"
                                :class="
                                    errorOf(index, 'notes')
                                        ? 'border-destructive/60 bg-destructive/5'
                                        : 'border-amber-400/60 bg-amber-50 dark:bg-amber-500/10'
                                "
                                tabindex="-1"
                                data-group-field="notes"
                                data-group-notes
                            >
                                <ul
                                    class="grid gap-1 text-amber-950 dark:text-amber-100"
                                >
                                    <li
                                        v-for="note in group.notes"
                                        :key="note"
                                        class="flex gap-1.5"
                                    >
                                        <CircleAlert
                                            class="mt-px size-3.5 shrink-0 text-amber-600"
                                            aria-hidden="true"
                                        />
                                        {{ note }}
                                    </li>
                                </ul>
                                <div class="flex items-center gap-2">
                                    <button
                                        type="button"
                                        class="inline-flex h-7 items-center gap-1 rounded-full bg-amber-500 px-3 font-semibold text-white transition hover:bg-amber-600"
                                        data-group-confirm
                                        @click="group.confirmed = true"
                                    >
                                        <Check
                                            class="size-3.5"
                                            aria-hidden="true"
                                        />
                                        Está bien
                                    </button>
                                    <span class="text-muted-foreground"
                                        >o corrige los datos abajo.</span
                                    >
                                </div>
                                <p
                                    v-if="errorOf(index, 'notes')"
                                    class="text-destructive"
                                >
                                    {{ errorOf(index, 'notes') }}
                                </p>
                            </div>

                            <!-- Cliente -->
                            <label class="grid gap-1">
                                <span :class="labelClass"
                                    >Nombre del cliente<template
                                        v-if="completing"
                                    >
                                        *</template
                                    ></span
                                >
                                <input
                                    v-model="group.client"
                                    type="text"
                                    maxlength="255"
                                    :class="[
                                        fieldClass,
                                        'text-base',
                                        !group.client && emptyClass,
                                    ]"
                                    placeholder="Escribe el nombre del cliente"
                                    :aria-invalid="
                                        Boolean(errorOf(index, 'client'))
                                    "
                                    data-group-field="client"
                                />
                                <span
                                    v-if="errorOf(index, 'client')"
                                    class="text-xs text-destructive"
                                    >{{ errorOf(index, 'client') }}</span
                                >
                            </label>

                            <!-- Sucursal / producto / monto solicitado -->
                            <div class="grid grid-cols-3 gap-2">
                                <label class="grid content-start gap-1">
                                    <span :class="labelClass"
                                        >Sucursal<template v-if="completing">
                                            *</template
                                        ></span
                                    >
                                    <input
                                        v-model="group.branch"
                                        type="text"
                                        maxlength="255"
                                        :class="[
                                            fieldClass,
                                            !group.branch && emptyClass,
                                        ]"
                                        placeholder="Sucursal"
                                        :aria-invalid="
                                            Boolean(errorOf(index, 'branch'))
                                        "
                                        data-group-field="branch"
                                    />
                                </label>
                                <label class="grid content-start gap-1">
                                    <span :class="labelClass"
                                        >Producto<template
                                            v-if="
                                                completing &&
                                                !isRestructureType(group.type)
                                            "
                                        >
                                            *</template
                                        ></span
                                    >
                                    <input
                                        v-model="group.product"
                                        type="text"
                                        maxlength="255"
                                        :class="[
                                            fieldClass,
                                            !group.product && emptyClass,
                                        ]"
                                        placeholder="Ej. S12"
                                        :aria-invalid="
                                            Boolean(errorOf(index, 'product'))
                                        "
                                        data-group-field="product"
                                    />
                                </label>
                                <label class="grid content-start gap-1">
                                    <span :class="labelClass"
                                        >Monto solicitado<template
                                            v-if="
                                                completing &&
                                                !isRestructureType(group.type)
                                            "
                                        >
                                            *</template
                                        ></span
                                    >
                                    <span class="relative">
                                        <span
                                            class="pointer-events-none absolute inset-y-0 left-2.5 grid place-items-center text-sm text-muted-foreground"
                                            aria-hidden="true"
                                            >$</span
                                        >
                                        <input
                                            :value="group.requested"
                                            type="text"
                                            inputmode="decimal"
                                            maxlength="16"
                                            :class="[
                                                fieldClass,
                                                'pl-6 tabular-nums',
                                                !group.requested && emptyClass,
                                            ]"
                                            placeholder="0"
                                            :aria-invalid="
                                                Boolean(
                                                    errorOf(index, 'requested'),
                                                )
                                            "
                                            data-group-field="requested"
                                            @input="
                                                setRequested(
                                                    group,
                                                    amountFromInput($event),
                                                )
                                            "
                                        />
                                    </span>
                                </label>
                            </div>
                            <ul
                                v-if="
                                    errorOf(index, 'branch') ||
                                    errorOf(index, 'product') ||
                                    errorOf(index, 'requested')
                                "
                                class="grid gap-0.5 text-xs text-destructive"
                            >
                                <li
                                    v-for="field in DATA_FIELDS"
                                    v-show="errorOf(index, field)"
                                    :key="field"
                                >
                                    {{ errorOf(index, field) }}
                                </li>
                            </ul>

                            <!-- Tipo -->
                            <div
                                class="flex flex-wrap gap-1.5"
                                role="group"
                                aria-label="Tipo"
                            >
                                <button
                                    v-for="(option, optionIndex) in typeChoices(
                                        group.type,
                                    )"
                                    :key="option"
                                    :data-group-field="
                                        optionIndex === 0 ? 'type' : undefined
                                    "
                                    type="button"
                                    class="rounded-full border px-3 py-1 text-xs font-semibold transition"
                                    :class="
                                        group.type === option
                                            ? 'border-[#1E6672] bg-[#1E6672] text-white'
                                            : 'border-border text-muted-foreground hover:border-[#1E6672]/50'
                                    "
                                    :aria-pressed="group.type === option"
                                    @click="
                                        group.type =
                                            group.type === option ? '' : option
                                    "
                                >
                                    {{ option }}
                                </button>
                            </div>
                            <p
                                v-if="errorOf(index, 'type')"
                                class="text-xs text-destructive"
                            >
                                {{ errorOf(index, 'type') }}
                            </p>

                            <!-- Result -->
                            <div
                                class="grid gap-1.5"
                                :class="
                                    completing
                                        ? 'grid-cols-3'
                                        : 'grid-cols-2 sm:grid-cols-4'
                                "
                                role="group"
                                aria-label="Resultado"
                            >
                                <button
                                    v-for="(option, optionIndex) in outcomes"
                                    :key="String(option.value)"
                                    type="button"
                                    class="flex items-center justify-center gap-1.5 rounded-lg border px-2 py-2 text-sm font-semibold transition"
                                    :class="[
                                        group.outcome === option.value
                                            ? option.on
                                            : 'border-border text-muted-foreground hover:bg-muted',
                                        errorOf(index, 'outcome') &&
                                            'border-destructive/60',
                                    ]"
                                    :aria-pressed="
                                        group.outcome === option.value
                                    "
                                    :data-group-field="
                                        optionIndex === 0
                                            ? 'outcome'
                                            : undefined
                                    "
                                    @click="group.outcome = option.value"
                                >
                                    <component
                                        :is="option.icon"
                                        class="size-4 shrink-0"
                                        aria-hidden="true"
                                    />
                                    <span
                                        class="min-w-0 text-center leading-tight"
                                        >{{ option.label }}</span
                                    >
                                </button>
                            </div>
                            <p
                                v-if="errorOf(index, 'outcome')"
                                class="text-xs text-destructive"
                            >
                                {{ errorOf(index, 'outcome') }}
                            </p>

                            <!-- Monto autorizado: the requested one until typed -->
                            <Transition
                                enter-active-class="transition-[opacity,translate] duration-(--duration-base) ease-(--ease-spring-soft) motion-reduce:transition-none"
                                enter-from-class="opacity-0 -translate-y-1"
                            >
                                <div
                                    v-if="
                                        group.outcome === 'approved' &&
                                        !isRestructureType(group.type)
                                    "
                                    class="grid gap-1"
                                >
                                    <label
                                        class="flex items-center gap-2 rounded-xl border-2 border-[#7CC23A]/40 bg-lime-50/60 px-4 py-1.5 focus-within:border-[#7CC23A] dark:bg-lime-500/5"
                                        :class="
                                            errorOf(index, 'amount') &&
                                            'border-destructive/60'
                                        "
                                    >
                                        <span
                                            class="text-xs font-semibold text-lime-800 dark:text-lime-300"
                                            >Monto autorizado<template
                                                v-if="completing"
                                            >
                                                *</template
                                            ></span
                                        >
                                        <span
                                            class="ml-auto text-xl font-bold text-lime-700"
                                            >$</span
                                        >
                                        <input
                                            :value="group.amount"
                                            type="text"
                                            inputmode="decimal"
                                            maxlength="16"
                                            class="w-32 min-w-0 border-0 bg-transparent text-xl font-extrabold text-foreground tabular-nums placeholder:text-muted-foreground/50 focus:outline-none"
                                            placeholder="0"
                                            aria-label="Monto autorizado"
                                            :aria-invalid="
                                                Boolean(
                                                    errorOf(index, 'amount'),
                                                )
                                            "
                                            data-group-field="amount"
                                            @input="
                                                setAmount(
                                                    group,
                                                    amountFromInput($event),
                                                )
                                            "
                                        />
                                    </label>
                                    <p
                                        v-if="errorOf(index, 'amount')"
                                        class="text-xs text-destructive"
                                    >
                                        {{ errorOf(index, 'amount') }}
                                    </p>
                                    <p
                                        v-else-if="
                                            !group.amountEdited &&
                                            group.requested
                                        "
                                        class="text-xs text-muted-foreground"
                                    >
                                        Igual al monto solicitado; cámbialo si
                                        se autorizó otro.
                                    </p>
                                </div>
                            </Transition>

                            <!-- Resolution, as the requests sheet records it -->
                            <div
                                v-if="group.outcome"
                                class="grid grid-cols-2 gap-2"
                            >
                                <template v-if="group.outcome === 'approved'">
                                    <label
                                        v-if="!isRestructureType(group.type)"
                                        class="grid content-start gap-1"
                                    >
                                        <span :class="labelClass"
                                            >Desembolso *</span
                                        >
                                        <input
                                            v-model="group.disbursement"
                                            type="text"
                                            inputmode="decimal"
                                            maxlength="16"
                                            :class="[
                                                fieldClass,
                                                'tabular-nums',
                                                !group.disbursement &&
                                                    emptyClass,
                                            ]"
                                            placeholder="$0"
                                            :aria-invalid="
                                                Boolean(
                                                    errorOf(
                                                        index,
                                                        'disbursement',
                                                    ),
                                                )
                                            "
                                            data-group-field="disbursement"
                                        />
                                    </label>
                                    <label class="grid content-start gap-1">
                                        <span :class="labelClass"
                                            >Cantidad a pagar *</span
                                        >
                                        <input
                                            v-model="group.payment"
                                            type="text"
                                            inputmode="decimal"
                                            maxlength="16"
                                            :class="[
                                                fieldClass,
                                                'tabular-nums',
                                                !group.payment && emptyClass,
                                            ]"
                                            placeholder="$0"
                                            :aria-invalid="
                                                Boolean(
                                                    errorOf(index, 'payment'),
                                                )
                                            "
                                            data-group-field="payment"
                                        />
                                    </label>
                                    <div
                                        v-if="!isRestructureType(group.type)"
                                        class="col-span-2 grid gap-1"
                                    >
                                        <span :class="labelClass"
                                            >Video de desembolso *</span
                                        >
                                        <div
                                            class="flex gap-1.5"
                                            role="group"
                                            aria-label="Video de desembolso"
                                        >
                                            <button
                                                v-for="(option, optionIndex) in [
                                                    'SI',
                                                    'NO',
                                                    'RETRO',
                                                ]"
                                                :key="option"
                                                type="button"
                                                class="rounded-full border px-3 py-1 text-xs font-semibold transition"
                                                :class="
                                                    group.video === option
                                                        ? 'border-[#1E6672] bg-[#1E6672] text-white'
                                                        : 'border-border text-muted-foreground hover:border-[#1E6672]/50'
                                                "
                                                :aria-pressed="
                                                    group.video === option
                                                "
                                                :data-group-field="
                                                    optionIndex === 0
                                                        ? 'video'
                                                        : undefined
                                                "
                                                @click="group.video = option"
                                            >
                                                {{ option }}
                                            </button>
                                        </div>
                                    </div>
                                </template>
                                <label class="col-span-2 grid gap-1">
                                    <span :class="labelClass"
                                        >Observaciones *</span
                                    >
                                    <input
                                        v-model="group.observations"
                                        type="text"
                                        maxlength="255"
                                        :class="[
                                            fieldClass,
                                            !group.observations && emptyClass,
                                        ]"
                                        :placeholder="
                                            group.outcome === 'approved'
                                                ? 'Video retro, reprogramación…'
                                                : 'Motivo, por ejemplo 1.1 Negocio no establecido'
                                        "
                                        :aria-invalid="
                                            Boolean(
                                                errorOf(index, 'observations'),
                                            )
                                        "
                                        data-group-field="observations"
                                    />
                                </label>
                                <label class="col-span-2 grid gap-1">
                                    <span :class="labelClass"
                                        >Teléfono del cliente *</span
                                    >
                                    <input
                                        v-model="group.phone"
                                        type="text"
                                        inputmode="tel"
                                        maxlength="40"
                                        :class="[
                                            fieldClass,
                                            'tabular-nums',
                                            !group.phone && emptyClass,
                                        ]"
                                        :aria-invalid="
                                            Boolean(errorOf(index, 'phone'))
                                        "
                                        data-group-field="phone"
                                    />
                                </label>
                                <ul
                                    class="col-span-2 grid gap-0.5 text-xs text-destructive"
                                >
                                    <li
                                        v-for="field in RESOLUTION_FIELDS"
                                        v-show="errorOf(index, field)"
                                        :key="field"
                                    >
                                        {{ errorOf(index, field) }}
                                    </li>
                                </ul>
                            </div>

                            <!-- Date: the days, one tap -->
                            <div
                                v-if="group.outcome"
                                class="flex gap-1.5 overflow-x-auto pb-1"
                                role="group"
                                aria-label="Fecha del resultado"
                            >
                                <button
                                    v-for="day in days"
                                    :key="day.value"
                                    type="button"
                                    class="flex min-w-14 shrink-0 flex-col items-center rounded-lg border px-2 py-1 transition"
                                    :class="
                                        group.date === day.value
                                            ? 'border-[#0F2F38] bg-[#0F2F38] text-white'
                                            : 'border-border text-muted-foreground hover:bg-muted'
                                    "
                                    :aria-pressed="group.date === day.value"
                                    @click="group.date = day.value"
                                >
                                    <span
                                        class="text-[0.65rem] font-semibold uppercase"
                                        >{{ day.top }}</span
                                    >
                                    <span class="text-sm font-bold">{{
                                        day.day
                                    }}</span>
                                </button>
                            </div>
                        </div>
                    </article>
                </TransitionGroup>

                <button
                    type="button"
                    class="flex w-full items-center justify-center gap-2 rounded-xl border-2 border-dashed border-border py-3 text-sm font-semibold text-muted-foreground transition hover:border-[#7CC23A] hover:text-foreground"
                    @click="addGroup"
                >
                    <Plus class="size-4" aria-hidden="true" />
                    Otra solicitud
                </button>
            </section>
        </div>

        <!-- Save bar (and, when completing, the one question for all). On the
             bottom edge also at the end of the page, so the help button
             rises above it (data-dock-bottom) instead of covering «Guardar». -->
        <div
            class="sticky bottom-0 z-30 -mx-1 -mb-(--page-gutter) grid gap-3 rounded-xl border bg-card/95 px-4 py-3 shadow-lg backdrop-blur md:-mb-(--page-gutter-md) lg:-mb-(--page-gutter-lg)"
            data-dock-bottom
        >
            <ReprocessQuestion
                v-if="completing"
                v-model="feedback"
                :error="allErrors.feedback_count"
                :disabled="saving"
            />
            <ul
                v-if="errorList.length > 0"
                class="grid gap-0.5 rounded-lg bg-destructive/5 px-3 py-2 text-xs font-medium text-destructive"
                role="alert"
                data-split-errors
            >
                <li v-for="message in errorList.slice(0, 4)" :key="message">
                    {{ message }}
                </li>
                <li v-if="errorList.length > 4">
                    y {{ errorList.length - 4 }} más.
                </li>
            </ul>
            <div class="flex items-center justify-end gap-2">
                <Button variant="ghost" as-child>
                    <Link :href="backUrl">Cancelar</Link>
                </Button>
                <Button
                    :disabled="saving"
                    class="bg-[#1E6672] text-white hover:bg-[#164a54]"
                    data-split-save
                    @click="save"
                >
                    <Save class="size-4" aria-hidden="true" />
                    <!-- On phones the count does not fit beside «Cancelar». -->
                    <span
                        >{{ saveLabel
                        }}<span
                            v-if="completing && !saving"
                            class="max-sm:hidden"
                            >{{ ` ${groups.length} solicitudes` }}</span
                        ></span
                    >
                </Button>
            </div>
        </div>
    </div>
</template>
