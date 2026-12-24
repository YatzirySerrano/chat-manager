<script setup lang="ts">
import { useHttp } from '@inertiajs/vue3';
import { Ban, BadgeCheck, Sparkles, XCircle } from '@lucide/vue';
import { computed, nextTick, reactive, ref, useId, watch } from 'vue';
import type { Component } from 'vue';
import InputError from '@/components/InputError.vue';
import {
    amountTyped,
    isRestructureType,
    REQUEST_TYPE_OPTIONS,
    VIDEO_OPTIONS,
} from '@/components/conversations/requestFields';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogScrollContent,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useRequestSelection } from '@/composables/useRequestSelection';
import type { ExtraRequest } from '@/composables/useRequestSelection';
import { normalizeAmount } from '@/lib/outcomes';
import type { ConversationOutcomeValue } from '@/types';

/**
 * The form of another request marked in the chat («Esto es otra
 * solicitud»). It opens filled with what the system read in the marked
 * messages (the field manager's template and, if marked too, the
 * authorization sent), and the analyst confirms or corrects it. Asks what
 * completing a request asks, so the split completes without going back.
 */
const props = defineProps<{
    conversationId: number;
    /** The messages marked, for a new one. */
    messageIds: number[];
    /** An existing one, to correct it. */
    extra?: ExtraRequest | null;
    /** Its number in the conversation («Solicitud 2»). */
    position: number;
}>();

const open = defineModel<boolean>('open', { required: true });

const selection = useRequestSelection();
const uid = useId();

type Form = Omit<ExtraRequest, 'key' | 'message_ids'>;

const form = reactive<Form>(empty());
const notes = ref<string[]>([]);
const errors = ref<Partial<Record<keyof Form, string>>>({});
const detecting = ref(false);

function empty(): Form {
    return {
        client: '',
        branch: '',
        type: '',
        product: '',
        requested: '',
        outcome: null,
        amount: '',
        disbursement: '',
        payment: '',
        video: '',
        observations: '',
        phone: '',
    };
}

const restructure = computed(() => isRestructureType(form.type));

/* «reactivacion 2» → «Reactivación»; anything else stays as written. */
function knownType(raw: string): string {
    const fold = (text: string) =>
        text
            .normalize('NFD')
            .replace(/\p{Diacritic}/gu, '')
            .toLowerCase()
            .trim();
    const folded = fold(raw);

    if (folded === '') {
        return '';
    }

    return (
        REQUEST_TYPE_OPTIONS.find((option) =>
            folded.startsWith(fold(option).slice(0, 4)),
        ) ?? raw
    );
}

type Detected = {
    data: Partial<Record<keyof Form, string | null>>;
    notes: string[];
};

const detectRequest = useHttp<{ message_ids: number[] }, Detected>({
    message_ids: [],
});

async function detect(): Promise<void> {
    detecting.value = true;
    detectRequest.cancel();
    detectRequest.message_ids = props.messageIds;

    try {
        const result = await detectRequest.post(
            `/conversations/${props.conversationId}/solicitudes-multiples/detectar`,
        );

        if (!open.value) {
            return;
        }

        const data = result.data;

        for (const key of Object.keys(form) as (keyof Form)[]) {
            const value = data[key];

            if (key === 'outcome') {
                form.outcome = (value as ConversationOutcomeValue) || null;
            } else if (typeof value === 'string') {
                form[key] = value;
            }
        }

        form.type = knownType(form.type);

        // Approved without an amount read: the requested one, to correct if needed.
        if (form.outcome === 'approved' && form.amount === '') {
            form.amount = form.requested;
        }

        notes.value = result.notes;
    } catch {
        notes.value = [
            'No se pudieron leer los mensajes marcados: llena los datos a mano.',
        ];
    } finally {
        detecting.value = false;
        void nextTick(focusFirstEmpty);
    }
}

watch(
    open,
    (isOpen) => {
        if (!isOpen) {
            detectRequest.cancel();

            return;
        }

        errors.value = {};
        notes.value = [];
        Object.assign(form, empty());

        if (props.extra) {
            const { key: _key, message_ids: _ids, ...rest } = props.extra;
            Object.assign(form, rest);
        } else {
            void detect();
        }
    },
    { immediate: true },
);

/* Amounts take numbers only. */
watch(
    () => [form.requested, form.amount, form.disbursement, form.payment],
    () => {
        form.requested = amountTyped(form.requested);
        form.amount = amountTyped(form.amount);
        form.disbursement = amountTyped(form.disbursement);
        form.payment = amountTyped(form.payment);
    },
    { flush: 'sync' },
);

watch(
    () => ({ ...form }),
    (now, before) => {
        for (const key of Object.keys(now) as (keyof Form)[]) {
            if (now[key] !== before?.[key] && errors.value[key]) {
                errors.value = { ...errors.value, [key]: undefined };
            }
        }
    },
);

function pickOutcome(value: ConversationOutcomeValue): void {
    form.outcome = value;

    if (value === 'approved' && form.amount === '') {
        form.amount = form.requested;
    }
}

const NOT_A_NUMBER = 'Escribe el monto solo con números, por ejemplo 3000.';

/* The same as completing it (ConversationRequestSplitController::update). */
function validate(): Partial<Record<keyof Form, string>> {
    const found: Partial<Record<keyof Form, string>> = {};
    const required: [keyof Form, string][] = [
        ['client', 'Falta el cliente.'],
        ['branch', 'Falta la sucursal.'],
        ['type', 'Falta el tipo: nuevo, adicional, reactivación…'],
    ];

    if (!restructure.value) {
        required.push(['product', 'Falta el producto.']);
    }

    for (const [key, message] of required) {
        if (String(form[key] ?? '').trim() === '') {
            found[key] = message;
        }
    }

    const amounts: [keyof Form, boolean, string][] = [
        ['requested', !restructure.value, 'Falta el monto solicitado.'],
        [
            'amount',
            form.outcome === 'approved' && !restructure.value,
            'Falta el monto autorizado.',
        ],
        [
            'disbursement',
            form.outcome === 'approved' && !restructure.value,
            'Falta el desembolso.',
        ],
        ['payment', form.outcome === 'approved', 'Falta la cantidad a pagar.'],
    ];

    for (const [key, needed, message] of amounts) {
        const value = normalizeAmount(String(form[key] ?? ''));

        if (value === null) {
            found[key] = NOT_A_NUMBER;
        } else if (value === '' && needed) {
            found[key] = message;
        }
    }

    if (form.outcome === null) {
        found.outcome =
            'Elige el resultado (crédito aprobado, rechazada o cancelada).';
    }

    if (
        form.outcome === 'approved' &&
        !restructure.value &&
        form.video === ''
    ) {
        found.video = 'Indica el video de desembolso: SI, NO o RETRO.';
    }

    if (form.observations.trim() === '') {
        found.observations =
            'Faltan las observaciones (en un rechazo, el motivo).';
    }

    if (form.phone.trim() === '') {
        found.phone = 'Falta el teléfono del cliente.';
    }

    return found;
}

const panel = ref<HTMLElement | null>(null);

function focusFirstEmpty(): void {
    const first = panel.value?.querySelector<HTMLElement>(
        '[aria-invalid="true"], [data-extra-field]:placeholder-shown',
    );
    first?.focus();
}

function submit(): void {
    errors.value = validate();

    if (Object.values(errors.value).some(Boolean)) {
        void nextTick(() =>
            panel.value
                ?.querySelector<HTMLElement>('[aria-invalid="true"]')
                ?.focus(),
        );

        return;
    }

    const approved = form.outcome === 'approved';

    selection.save({
        key: props.extra?.key,
        ...form,
        client: form.client.trim(),
        branch: form.branch.trim(),
        type: form.type.trim(),
        product: form.product.trim(),
        requested: normalizeAmount(form.requested) ?? '',
        amount: approved ? (normalizeAmount(form.amount) ?? '') : '',
        disbursement: approved
            ? (normalizeAmount(form.disbursement) ?? '')
            : '',
        payment: approved ? (normalizeAmount(form.payment) ?? '') : '',
        video: approved ? form.video : '',
        observations: form.observations.trim(),
        phone: form.phone.trim(),
        message_ids: props.extra?.message_ids ?? [...props.messageIds],
    });

    open.value = false;
}

const OUTCOMES: {
    value: ConversationOutcomeValue;
    label: string;
    icon: Component;
    on: string;
}[] = [
    {
        value: 'approved',
        label: 'Crédito aprobado',
        icon: BadgeCheck,
        on: 'border-success bg-success text-white',
    },
    {
        value: 'rejected',
        label: 'Rechazada',
        icon: XCircle,
        on: 'border-destructive bg-destructive text-white',
    },
    {
        value: 'cancelled',
        label: 'Cancelada',
        icon: Ban,
        on: 'border-warning bg-warning text-white',
    },
];

type TextField = {
    key: keyof Form;
    label: string;
    amount?: boolean;
    hidden?: () => boolean;
};

const DATA_FIELDS: TextField[] = [
    { key: 'client', label: 'Cliente' },
    { key: 'branch', label: 'Sucursal' },
    { key: 'product', label: 'Producto', hidden: () => restructure.value },
    {
        key: 'requested',
        label: 'Monto solicitado',
        amount: true,
        hidden: () => restructure.value,
    },
];

const APPROVED_FIELDS: TextField[] = [
    {
        key: 'amount',
        label: 'Monto autorizado',
        amount: true,
        hidden: () => restructure.value,
    },
    {
        key: 'disbursement',
        label: 'Desembolso',
        amount: true,
        hidden: () => restructure.value,
    },
    { key: 'payment', label: 'Cantidad a pagar', amount: true },
];

type TextKey = Exclude<keyof Form, 'outcome'>;

function textOf(key: keyof Form): string {
    return key === 'outcome' ? '' : form[key as TextKey];
}

function setText(key: keyof Form, value: string | number): void {
    if (key !== 'outcome') {
        form[key as TextKey] = String(value);
    }
}

function fieldId(key: string): string {
    return `${uid}-${key}`;
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogScrollContent class="sm:max-w-lg" data-extra-request-dialog>
            <DialogHeader>
                <DialogTitle>Solicitud {{ position }}</DialogTitle>
                <DialogDescription>
                    Lo leí de los mensajes que marcaste. Revisa, corrige lo que
                    haga falta y confirma.
                </DialogDescription>
            </DialogHeader>

            <div
                v-if="detecting"
                class="flex items-center gap-2 py-6 text-sm text-muted-foreground"
                role="status"
            >
                <Spinner class="size-4" /> Leyendo los mensajes marcados…
            </div>

            <form
                v-else
                ref="panel"
                class="grid gap-4"
                novalidate
                @submit.prevent="submit"
            >
                <ul
                    v-if="notes.length > 0"
                    class="grid gap-1 rounded-lg border border-warning/40 bg-warning/10 px-3 py-2 text-xs text-foreground"
                >
                    <li v-for="note in notes" :key="note" class="flex gap-1.5">
                        <Sparkles
                            class="mt-0.5 size-3 shrink-0 text-warning"
                            aria-hidden="true"
                        />
                        {{ note }}
                    </li>
                </ul>

                <fieldset class="grid gap-3">
                    <legend class="mb-2 text-sm font-medium">
                        Datos de la solicitud
                    </legend>
                    <div class="grid gap-1">
                        <label
                            :for="fieldId('type')"
                            class="text-xs font-medium"
                            >Tipo</label
                        >
                        <Input
                            :id="fieldId('type')"
                            v-model="form.type"
                            list="extra-request-types"
                            placeholder="Nuevo, adicional, reactivación…"
                            data-extra-field
                            :aria-invalid="errors.type ? 'true' : undefined"
                        />
                        <datalist id="extra-request-types">
                            <option
                                v-for="option in REQUEST_TYPE_OPTIONS"
                                :key="option"
                                :value="option"
                            />
                        </datalist>
                        <InputError :message="errors.type" />
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <template v-for="field in DATA_FIELDS" :key="field.key">
                            <div
                                v-if="!field.hidden?.()"
                                class="grid gap-1"
                                :class="
                                    field.key === 'client' && 'sm:col-span-2'
                                "
                            >
                                <label
                                    :for="fieldId(field.key)"
                                    class="text-xs font-medium"
                                    >{{ field.label }}</label
                                >
                                <Input
                                    :id="fieldId(field.key)"
                                    :model-value="textOf(field.key)"
                                    @update:model-value="
                                        (value) => setText(field.key, value)
                                    "
                                    :inputmode="
                                        field.amount ? 'decimal' : undefined
                                    "
                                    :placeholder="field.amount ? '0' : ' '"
                                    data-extra-field
                                    :aria-invalid="
                                        errors[field.key] ? 'true' : undefined
                                    "
                                />
                                <InputError :message="errors[field.key]" />
                            </div>
                        </template>
                    </div>
                </fieldset>

                <fieldset class="grid gap-2">
                    <legend class="mb-2 text-sm font-medium">Resultado</legend>
                    <div class="grid grid-cols-3 gap-2">
                        <button
                            v-for="option in OUTCOMES"
                            :key="option.value"
                            type="button"
                            class="flex items-center justify-center gap-1.5 rounded-lg border px-2 py-2 text-xs font-medium transition-colors"
                            :class="
                                form.outcome === option.value
                                    ? option.on
                                    : 'border-border bg-background hover:bg-muted'
                            "
                            :aria-pressed="form.outcome === option.value"
                            :aria-invalid="errors.outcome ? 'true' : undefined"
                            @click="pickOutcome(option.value)"
                        >
                            <component
                                :is="option.icon"
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            {{ option.label }}
                        </button>
                    </div>
                    <InputError :message="errors.outcome" />
                </fieldset>

                <fieldset v-if="form.outcome === 'approved'" class="grid gap-3">
                    <legend class="mb-2 text-sm font-medium">
                        Lo que se autorizó
                    </legend>
                    <div class="grid gap-3 sm:grid-cols-3">
                        <template
                            v-for="field in APPROVED_FIELDS"
                            :key="field.key"
                        >
                            <div v-if="!field.hidden?.()" class="grid gap-1">
                                <label
                                    :for="fieldId(field.key)"
                                    class="text-xs font-medium"
                                    >{{ field.label }}</label
                                >
                                <Input
                                    :id="fieldId(field.key)"
                                    :model-value="textOf(field.key)"
                                    @update:model-value="
                                        (value) => setText(field.key, value)
                                    "
                                    inputmode="decimal"
                                    placeholder="0"
                                    data-extra-field
                                    :aria-invalid="
                                        errors[field.key] ? 'true' : undefined
                                    "
                                />
                                <InputError :message="errors[field.key]" />
                            </div>
                        </template>
                    </div>
                    <div v-if="!restructure" class="grid gap-1">
                        <span class="text-xs font-medium"
                            >Video de desembolso</span
                        >
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="option in VIDEO_OPTIONS.filter(
                                    (o) => o !== 'NA',
                                )"
                                :key="option"
                                type="button"
                                class="rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                                :class="
                                    form.video === option
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'border-border bg-background hover:bg-muted'
                                "
                                :aria-pressed="form.video === option"
                                :aria-invalid="
                                    errors.video ? 'true' : undefined
                                "
                                @click="form.video = option"
                            >
                                {{ option }}
                            </button>
                        </div>
                        <InputError :message="errors.video" />
                    </div>
                </fieldset>

                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="grid gap-1 sm:col-span-2">
                        <label
                            :for="fieldId('observations')"
                            class="text-xs font-medium"
                            >Observaciones</label
                        >
                        <Input
                            :id="fieldId('observations')"
                            v-model="form.observations"
                            placeholder="En un rechazo, el motivo"
                            data-extra-field
                            :aria-invalid="
                                errors.observations ? 'true' : undefined
                            "
                        />
                        <InputError :message="errors.observations" />
                    </div>
                    <div class="grid gap-1">
                        <label
                            :for="fieldId('phone')"
                            class="text-xs font-medium"
                            >Teléfono del cliente</label
                        >
                        <Input
                            :id="fieldId('phone')"
                            v-model="form.phone"
                            inputmode="tel"
                            placeholder=" "
                            data-extra-field
                            :aria-invalid="errors.phone ? 'true' : undefined"
                        />
                        <InputError :message="errors.phone" />
                    </div>
                </div>

                <DialogFooter class="gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                    >
                        Cancelar
                    </Button>
                    <Button type="submit" data-extra-request-save>
                        Confirmar solicitud {{ position }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogScrollContent>
    </Dialog>
</template>
