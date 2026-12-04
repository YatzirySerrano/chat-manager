<script setup lang="ts">
import {
    ChevronRight,
    FileStack,
    Gauge,
    HandCoins,
    ReceiptText,
} from '@lucide/vue';
import { computed } from 'vue';
import type { ControlDeskResults } from '@/types';
import { useDrill } from './drill';
import {
    count,
    currency,
    decimal,
    percentFixed,
    reasonHint,
    reasonLabel,
} from './format';

/**
 * The results band of both boards: processed (the production figure) on a
 * teal panel, how they ended as one stacked bar with the three outcomes
 * (each opens its requests), and the money and pace on the right.
 */
const props = withDefaults(
    defineProps<{
        results: ControlDeskResults;
        /** Show the minutes per request under the productivity (the individual board shows them in «Ritmo»). */
        minutesUnderProductivity?: boolean;
    }>(),
    { minutesUnderProductivity: true },
);

const drill = useDrill();

const outcomes = computed(() => [
    {
        key: 'approved' as const,
        label: 'Autorizadas',
        title: 'Solicitudes autorizadas',
        value: props.results.approved,
        pct: props.results.approved_pct.value,
        bar: 'bg-[#7CC23A]',
        dot: 'bg-[#7CC23A]',
        ink: 'text-[#3F7A12] dark:text-[#9BDD4F]',
    },
    {
        key: 'rejected' as const,
        label: 'Rechazadas',
        title: 'Solicitudes rechazadas',
        value: props.results.rejected,
        pct: props.results.rejected_pct.value,
        bar: 'bg-rose-500',
        dot: 'bg-rose-500',
        ink: 'text-rose-700 dark:text-rose-300',
    },
    {
        key: 'cancelled' as const,
        label: 'Canceladas',
        title: 'Solicitudes canceladas',
        value: props.results.cancelled,
        pct: props.results.cancelled_pct.value,
        bar: 'bg-slate-400',
        dot: 'bg-slate-400',
        ink: 'text-slate-600 dark:text-slate-300',
    },
]);

const total = computed(() => Math.max(1, props.results.processed));

const productivity = computed(() =>
    props.results.productivity.value === null
        ? null
        : `${decimal(props.results.productivity.value)} sol/h`,
);

const pace = computed(() =>
    props.minutesUnderProductivity &&
    props.results.minutes_per_request.value !== null
        ? `${decimal(props.results.minutes_per_request.value)} min por solicitud`
        : 'Por hora neta',
);
</script>

<template>
    <section
        class="grid overflow-hidden rounded-xl border bg-card md:grid-cols-[minmax(11rem,0.8fr)_minmax(0,2fr)] 2xl:grid-cols-[minmax(12rem,0.75fr)_minmax(0,2fr)_minmax(0,1.5fr)]"
        aria-label="Resultados del periodo"
        data-results
    >
        <!-- Processed -->
        <component
            :is="drill ? 'button' : 'div'"
            :type="drill ? 'button' : undefined"
            class="group relative flex flex-col justify-between gap-3 overflow-hidden bg-[#1E6672] px-5 py-4 text-left text-white outline-none focus-visible:ring-2 focus-visible:ring-[#80D8E8] focus-visible:ring-inset"
            :title="
                drill
                    ? 'Ver las solicitudes procesadas'
                    : 'Autorizadas + rechazadas + canceladas con trabajo de la analista'
            "
            @click="drill?.('processed', 'Solicitudes procesadas')"
        >
            <span
                class="flex items-center gap-2 text-sm font-semibold text-white/80"
            >
                <FileStack class="size-4 text-[#9BDD4F]" aria-hidden="true" />
                Procesadas
            </span>
            <span
                class="font-display text-5xl leading-none font-bold tabular-nums"
                >{{ count(results.processed) }}</span
            >
            <span
                class="flex items-center gap-1 text-xs text-white/70 group-hover:text-white"
            >
                Con resultado
                <ChevronRight
                    v-if="drill"
                    class="size-3.5 transition group-hover:translate-x-0.5"
                    aria-hidden="true"
                />
            </span>
            <span
                class="pointer-events-none absolute -right-6 -bottom-8 size-28 rounded-full bg-[#80D8E8]/15"
                aria-hidden="true"
            />
        </component>

        <!-- How they ended -->
        <div class="flex flex-col justify-center gap-3 px-5 py-4">
            <div
                class="flex h-3 overflow-hidden rounded-full bg-muted"
                role="img"
                :aria-label="
                    outcomes
                        .map((item) => `${item.label}: ${item.value}`)
                        .join(', ')
                "
            >
                <span
                    v-for="item in outcomes"
                    :key="item.key"
                    class="outcome-bar h-full"
                    :class="item.bar"
                    :style="{ width: `${(item.value / total) * 100}%` }"
                />
            </div>
            <div class="grid grid-cols-3 gap-2">
                <component
                    :is="drill ? 'button' : 'div'"
                    v-for="item in outcomes"
                    :key="item.key"
                    :type="drill ? 'button' : undefined"
                    class="-mx-2 flex flex-col rounded-lg px-2 py-1.5 text-left outline-none hover:bg-muted/70 focus-visible:ring-2 focus-visible:ring-ring"
                    :title="
                        drill
                            ? `Ver las ${item.label.toLowerCase()}`
                            : undefined
                    "
                    @click="drill?.(item.key, item.title)"
                >
                    <span
                        class="flex items-center gap-1.5 text-xs font-semibold whitespace-nowrap text-muted-foreground"
                    >
                        <span
                            class="size-2 rounded-full"
                            :class="item.dot"
                            aria-hidden="true"
                        />
                        {{ item.label }}
                    </span>
                    <span class="flex items-baseline gap-1.5">
                        <span
                            class="font-display text-2xl font-bold tabular-nums"
                            :class="item.ink"
                            >{{ count(item.value) }}</span
                        >
                        <span
                            class="text-xs font-semibold text-muted-foreground tabular-nums"
                            >{{
                                item.pct === null
                                    ? 'Sin base'
                                    : percentFixed(item.pct)
                            }}</span
                        >
                    </span>
                </component>
            </div>
        </div>

        <!-- Money and pace -->
        <div
            class="grid grid-cols-3 gap-x-3 gap-y-1 border-t px-5 py-4 md:col-span-2 2xl:col-span-1 2xl:border-t-0 2xl:border-l"
        >
            <div class="flex flex-col justify-center">
                <span
                    class="flex items-center gap-1.5 text-xs font-semibold whitespace-nowrap text-muted-foreground"
                >
                    <HandCoins class="size-3.5" aria-hidden="true" />
                    Monto aut.
                </span>
                <span
                    class="font-display text-2xl font-bold text-[#1E6672] tabular-nums dark:text-[#80D8E8]"
                    >{{ currency(results.authorized_amount) }}</span
                >
            </div>
            <div class="flex flex-col justify-center">
                <span
                    class="flex items-center gap-1.5 text-xs font-semibold whitespace-nowrap text-muted-foreground"
                    title="Monto autorizado ÷ número de autorizadas."
                >
                    <ReceiptText class="size-3.5" aria-hidden="true" />
                    Ticket prom.
                </span>
                <span
                    v-if="results.average_ticket.value !== null"
                    class="font-display text-2xl font-bold text-foreground tabular-nums"
                    >{{
                        currency(Math.round(results.average_ticket.value))
                    }}</span
                >
                <span
                    v-else
                    class="text-sm font-semibold text-muted-foreground"
                    :title="reasonHint(results.average_ticket.reason)"
                    >{{ reasonLabel(results.average_ticket.reason) }}</span
                >
            </div>
            <div class="flex flex-col justify-center">
                <span
                    class="flex items-center gap-1.5 text-xs font-semibold whitespace-nowrap text-muted-foreground"
                    title="Procesadas ÷ horas netas trabajadas."
                >
                    <Gauge class="size-3.5" aria-hidden="true" />
                    Productividad
                </span>
                <span
                    v-if="productivity"
                    class="font-display text-2xl font-bold text-foreground tabular-nums"
                    >{{ productivity }}</span
                >
                <span
                    v-else
                    class="text-sm font-semibold text-muted-foreground"
                    :title="reasonHint(results.productivity.reason)"
                    >{{ reasonLabel(results.productivity.reason) }}</span
                >
                <span class="text-[0.6875rem] text-muted-foreground">{{
                    pace
                }}</span>
            </div>
        </div>
    </section>
</template>

<style scoped>
.outcome-bar {
    transform-origin: left;
    animation: grow 0.7s cubic-bezier(0.22, 1, 0.36, 1) both;
}

@keyframes grow {
    from {
        transform: scaleX(0);
    }
    to {
        transform: scaleX(1);
    }
}

@media (prefers-reduced-motion: reduce) {
    .outcome-bar {
        animation: none;
    }
}
</style>
