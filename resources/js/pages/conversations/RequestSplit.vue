<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Ban,
    Check,
    CircleDashed,
    Plus,
    Save,
    Sparkles,
    Trash2,
    X,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { index as conversationsIndex } from '@/routes/conversations';

type Message = { id: number; at: string | null; body: string };

type Group = {
    client: string;
    branch: string;
    type: string;
    product: string;
    outcome: string | null;
    amount: string;
    date: string | null;
    message_ids: number[];
};

const props = defineProps<{
    conversation: {
        id: number;
        folio: string;
        volante: string;
        completed_at: string | null;
    };
    messages: Message[];
    requests: Group[];
    typeOptions: string[];
    outcomeOptions: { value: string; label: string }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Conversaciones', href: conversationsIndex() },
            { title: 'Dividir solicitudes' },
        ],
    },
});

const backUrl = `/conversations/${props.conversation.id}`;
const saveUrl = `/conversations/${props.conversation.id}/solicitudes-multiples`;

/* ---------- Colors: each request has its own, the messages take it */

const palette = [
    { dot: 'bg-[#7CC23A]', ring: 'ring-[#7CC23A]', soft: 'bg-lime-50 dark:bg-lime-500/10', border: 'border-l-[#7CC23A]', text: 'text-lime-800 dark:text-lime-300' },
    { dot: 'bg-[#2BB5CE]', ring: 'ring-[#2BB5CE]', soft: 'bg-cyan-50 dark:bg-cyan-500/10', border: 'border-l-[#2BB5CE]', text: 'text-cyan-800 dark:text-cyan-300' },
    { dot: 'bg-amber-500', ring: 'ring-amber-500', soft: 'bg-amber-50 dark:bg-amber-500/10', border: 'border-l-amber-500', text: 'text-amber-800 dark:text-amber-300' },
    { dot: 'bg-violet-500', ring: 'ring-violet-500', soft: 'bg-violet-50 dark:bg-violet-500/10', border: 'border-l-violet-500', text: 'text-violet-800 dark:text-violet-300' },
    { dot: 'bg-rose-500', ring: 'ring-rose-500', soft: 'bg-rose-50 dark:bg-rose-500/10', border: 'border-l-rose-500', text: 'text-rose-800 dark:text-rose-300' },
    { dot: 'bg-teal-700', ring: 'ring-teal-700', soft: 'bg-teal-50 dark:bg-teal-500/10', border: 'border-l-teal-700', text: 'text-teal-800 dark:text-teal-300' },
];

const color = (index: number) => palette[index % palette.length];

/* ---------- State */

/** The day the request was completed, the default date of the results. */
const defaultDate = props.conversation.completed_at
    ? props.conversation.completed_at.slice(0, 10)
    : localDay(new Date());

function blankGroup(): Group {
    return {
        client: '',
        branch: '',
        type: '',
        product: '',
        outcome: 'approved',
        amount: '',
        date: defaultDate,
        message_ids: [],
    };
}

const groups = ref<Group[]>(
    props.requests.length > 0
        ? props.requests.map((g) => ({
              ...g,
              amount: g.amount ?? '',
              date: g.date ?? defaultDate,
          }))
        : [blankGroup(), blankGroup()],
);

/** Which request each message belongs to (index), or null. */
const assignment = ref<Record<number, number | null>>(
    Object.fromEntries(
        props.messages.map((message) => {
            const index = props.requests.findIndex((group) =>
                group.message_ids.includes(message.id),
            );

            return [message.id, index === -1 ? null : index];
        }),
    ),
);

const saving = ref(false);

function addGroup(): void {
    groups.value.push(blankGroup());
}

function removeGroup(index: number): void {
    groups.value.splice(index, 1);

    for (const id of Object.keys(assignment.value)) {
        const key = Number(id);
        const current = assignment.value[key];

        if (current === index) {
            assignment.value[key] = null;
        } else if (current !== null && current > index) {
            assignment.value[key] = current - 1;
        }
    }
}

function messagesOf(index: number): number[] {
    return props.messages
        .map((message) => message.id)
        .filter((id) => assignment.value[id] === index);
}

const counts = computed(() =>
    groups.value.map((_, index) => messagesOf(index).length),
);

/* ---------- Assign a message: one tap, and its data fills the empty fields */

function assign(message: Message, index: number): void {
    const next = assignment.value[message.id] === index ? null : index;
    assignment.value[message.id] = next;

    if (next !== null) {
        fillFrom(message.body, groups.value[next]);
    }
}

/** «Cliente: X», «Monto 5000», «Producto s12», «Sucursal: Córdoba» from the template. */
function fillFrom(body: string, group: Group): void {
    const clean = body.replace(/[*_▶️•]/gu, ' ');
    const pick = (pattern: RegExp): string => {
        const match = clean.match(pattern);

        return match ? match[1].trim().replace(/\s+/g, ' ') : '';
    };

    const client = pick(/cliente\s*:?\s*([^\n]+)/i);
    const branch = pick(/sucursal\s*:?\s*([^\n]+)/i);
    const product = pick(/producto\s*:?\s*([^\n]+)/i);
    const amount = pick(/monto(?:\s+solicitado)?\s*:?\s*\$?\s*([\d.,]+)/i);
    const typeLine = pick(/cr[eé]dito\s+([a-záéíóú]+)/i).toLowerCase();

    if (!group.client && client) group.client = client.toUpperCase();
    if (!group.branch && branch) group.branch = branch.toUpperCase();
    if (!group.product && product) group.product = product.toUpperCase();
    if (!group.amount && amount) group.amount = amount.replace(/,/g, '');

    if (!group.type && typeLine) {
        const found = props.typeOptions.find((option) =>
            option
                .toLowerCase()
                .normalize('NFD')
                .replace(/\p{Diacritic}/gu, '')
                .startsWith(
                    typeLine
                        .normalize('NFD')
                        .replace(/\p{Diacritic}/gu, '')
                        .slice(0, 5),
                ),
        );

        if (found) group.type = found;
    }
}

/* ---------- Result, date */

const outcomeStyles: Record<string, { icon: typeof Check; on: string }> = {
    approved: { icon: Check, on: 'bg-[#7CC23A] text-white border-[#7CC23A]' },
    rejected: { icon: X, on: 'bg-rose-500 text-white border-rose-500' },
    cancelled: { icon: Ban, on: 'bg-slate-500 text-white border-slate-500' },
};

const outcomes = computed(() => [
    ...props.outcomeOptions.map((option) => ({
        ...option,
        icon: outcomeStyles[option.value]?.icon ?? Check,
        on: outcomeStyles[option.value]?.on ?? 'bg-foreground text-background',
    })),
    {
        value: null as string | null,
        label: 'Sin resultado',
        icon: CircleDashed,
        on: 'bg-muted text-foreground border-foreground/30',
    },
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
            group.outcome === 'approved' ? sum + (Number(group.amount) || 0) : sum,
        0,
    ),
);

function save(): void {
    saving.value = true;

    router.put(
        saveUrl,
        {
            groups: groups.value.map((group, index) => ({
                ...group,
                amount: group.outcome === 'approved' ? group.amount : '',
                date: group.outcome ? group.date : null,
                message_ids: messagesOf(index),
            })),
        },
        {
            preserveScroll: true,
            onFinish: () => {
                saving.value = false;
            },
        },
    );
}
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

        <div class="grid gap-4 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
            <!-- Messages: tap a number to give it to that client -->
            <section
                class="space-y-2 lg:sticky lg:top-4 lg:max-h-[calc(100vh-7rem)] lg:overflow-y-auto lg:pr-1"
                aria-label="Mensajes del gestor"
            >
                <p
                    v-if="messages.length === 0"
                    class="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground"
                >
                    Sin mensajes de texto.
                </p>
                <article
                    v-for="message in messages"
                    :key="message.id"
                    class="rounded-xl border border-l-4 bg-card p-3 transition-colors"
                    :class="
                        assignment[message.id] === null
                            ? 'border-l-border'
                            : [
                                  color(assignment[message.id] as number).border,
                                  color(assignment[message.id] as number).soft,
                              ]
                    "
                >
                    <div class="mb-1.5 flex items-center justify-between gap-2">
                        <span class="text-xs text-muted-foreground">{{
                            shortTime(message.at)
                        }}</span>
                        <div class="flex gap-1" role="group" aria-label="Cliente">
                            <button
                                v-for="(_, index) in groups"
                                :key="index"
                                type="button"
                                class="grid size-7 place-items-center rounded-full text-xs font-extrabold transition"
                                :class="
                                    assignment[message.id] === index
                                        ? [color(index).dot, 'text-white shadow-sm']
                                        : 'bg-muted text-muted-foreground hover:ring-2 ' + color(index).ring
                                "
                                :aria-pressed="assignment[message.id] === index"
                                :aria-label="`Cliente ${index + 1}`"
                                @click="assign(message, index)"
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

            <!-- One card per client -->
            <section class="space-y-3">
                <article
                    v-for="(group, index) in groups"
                    :key="index"
                    class="overflow-hidden rounded-xl border bg-card"
                >
                    <div
                        class="flex items-center gap-3 px-4 py-2.5"
                        :class="color(index).soft"
                    >
                        <span
                            class="grid size-8 place-items-center rounded-full text-sm font-extrabold text-white"
                            :class="color(index).dot"
                            >{{ index + 1 }}</span
                        >
                        <input
                            v-model="group.client"
                            type="text"
                            class="min-w-0 flex-1 border-0 bg-transparent text-base font-bold text-foreground uppercase placeholder:font-medium placeholder:text-muted-foreground/70 placeholder:normal-case focus:outline-none"
                            placeholder="Nombre del cliente"
                            aria-label="Cliente"
                        />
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
                            aria-label="Quitar este cliente"
                            @click="removeGroup(index)"
                        >
                            <Trash2 class="size-4" />
                        </button>
                    </div>

                    <div class="space-y-3 p-4">
                        <!-- Result -->
                        <div class="grid grid-cols-2 gap-1.5 sm:grid-cols-4">
                            <button
                                v-for="option in outcomes"
                                :key="String(option.value)"
                                type="button"
                                class="flex items-center justify-center gap-1.5 rounded-lg border px-2 py-2 text-sm font-semibold transition"
                                :class="
                                    group.outcome === option.value
                                        ? option.on
                                        : 'border-border text-muted-foreground hover:bg-muted'
                                "
                                :aria-pressed="group.outcome === option.value"
                                @click="group.outcome = option.value"
                            >
                                <component
                                    :is="option.icon"
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                {{ option.label }}
                            </button>
                        </div>

                        <!-- Amount -->
                        <label
                            v-if="group.outcome === 'approved'"
                            class="flex items-center gap-2 rounded-xl border-2 border-[#7CC23A]/40 bg-lime-50/60 px-4 py-2 focus-within:border-[#7CC23A] dark:bg-lime-500/5"
                        >
                            <span class="text-2xl font-bold text-lime-700">$</span>
                            <input
                                v-model="group.amount"
                                type="text"
                                inputmode="decimal"
                                class="min-w-0 flex-1 border-0 bg-transparent text-2xl font-extrabold text-foreground tabular-nums placeholder:text-muted-foreground/50 focus:outline-none"
                                placeholder="0"
                                aria-label="Monto autorizado"
                            />
                        </label>

                        <!-- Tipo -->
                        <div
                            class="flex flex-wrap gap-1.5"
                            role="group"
                            aria-label="Tipo"
                        >
                            <button
                                v-for="option in typeOptions"
                                :key="option"
                                type="button"
                                class="rounded-full border px-3 py-1 text-xs font-semibold transition"
                                :class="
                                    group.type === option
                                        ? 'border-[#1E6672] bg-[#1E6672] text-white'
                                        : 'border-border text-muted-foreground hover:border-[#1E6672]/50'
                                "
                                :aria-pressed="group.type === option"
                                @click="group.type = group.type === option ? '' : option"
                            >
                                {{ option }}
                            </button>
                        </div>

                        <!-- Sucursal / producto -->
                        <div class="grid grid-cols-2 gap-2">
                            <input
                                v-model="group.branch"
                                type="text"
                                class="rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm font-semibold uppercase placeholder:font-normal placeholder:normal-case focus:border-[#2BB5CE] focus:bg-card focus:outline-none"
                                placeholder="Sucursal"
                                aria-label="Sucursal"
                            />
                            <input
                                v-model="group.product"
                                type="text"
                                class="rounded-lg border border-border bg-muted/40 px-3 py-2 text-sm font-semibold uppercase placeholder:font-normal placeholder:normal-case focus:border-[#2BB5CE] focus:bg-card focus:outline-none"
                                placeholder="Producto"
                                aria-label="Producto"
                            />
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
                                <span class="text-[0.65rem] font-semibold uppercase">{{
                                    day.top
                                }}</span>
                                <span class="text-sm font-bold">{{ day.day }}</span>
                            </button>
                        </div>
                    </div>
                </article>

                <button
                    type="button"
                    class="flex w-full items-center justify-center gap-2 rounded-xl border-2 border-dashed border-border py-3 text-sm font-semibold text-muted-foreground transition hover:border-[#7CC23A] hover:text-foreground"
                    @click="addGroup"
                >
                    <Plus class="size-4" aria-hidden="true" />
                    Otro cliente
                </button>
            </section>
        </div>

        <!-- Save bar -->
        <div
            class="sticky bottom-0 z-30 -mx-1 rounded-xl border bg-card/95 px-4 py-3 shadow-lg backdrop-blur"
        >
            <div class="flex items-center justify-end gap-2">
                <Button variant="ghost" as-child>
                    <Link :href="backUrl">Cancelar</Link>
                </Button>
                <Button
                    :disabled="saving"
                    class="bg-[#1E6672] text-white hover:bg-[#164a54]"
                    @click="save"
                >
                    <Save class="size-4" aria-hidden="true" />
                    {{ saving ? 'Guardando…' : 'Guardar' }}
                </Button>
            </div>
        </div>
    </div>
</template>
