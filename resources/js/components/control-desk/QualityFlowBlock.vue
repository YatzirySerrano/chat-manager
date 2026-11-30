<script setup lang="ts">
import { BadgeCheck, ChevronRight, Repeat2 } from '@lucide/vue';
import { computed } from 'vue';
import type { ControlDeskFlow, ControlDeskQuality } from '@/types';
import { useDrill } from './drill';
import { count, metricText, reasonLabel, signed } from './format';
import InfoTip from './InfoTip.vue';
import MiniRing from './MiniRing.vue';

/**
 * «Calidad y flujo»: first pass yield and reprocesses (with the breakdown
 * by cause), then the flow of the period, initial → received → resolved →
 * final pending, with the separate items that reconcile it (without
 * outcome, administrative and any unexplained difference, never hidden).
 */
const props = defineProps<{
    quality: ControlDeskQuality;
    flow: ControlDeskFlow;
}>();

const drill = useDrill();

const causeTotal = computed(() =>
    props.quality.reprocess_by_cause.reduce(
        (sum, cause) => sum + cause.count,
        0,
    ),
);

const steps = computed(() => [
    {
        key: 'initial',
        label: 'Iniciales',
        hint: 'Abiertas al inicio del periodo',
        value: props.flow.initial,
        metric: null,
        tone: 'bg-desk-grey-soft text-desk-grey-ink',
    },
    {
        key: 'received',
        label: 'Recibidas',
        hint: 'Entradas nuevas del periodo',
        value: props.flow.received,
        metric: 'received' as const,
        tone: 'bg-desk-cyan-soft text-desk-cyan-ink',
    },
    {
        key: 'processed',
        label: 'Resueltas',
        hint: 'Procesadas con resultado',
        value: props.flow.processed,
        metric: 'processed' as const,
        tone: 'bg-desk-lime-soft text-desk-lime-ink',
    },
    {
        key: 'final_pending',
        label: 'Pendientes finales',
        hint:
            props.flow.out_of_sla_pending > 0
                ? `${count(props.flow.out_of_sla_pending)} fuera del SLA`
                : 'Siguen abiertas al cierre',
        value: props.flow.final_pending,
        metric: 'final_pending' as const,
        tone:
            props.flow.out_of_sla_pending > 0
                ? 'bg-desk-red-soft text-desk-red-ink'
                : 'bg-desk-amber-soft text-desk-amber-ink',
    },
]);
</script>

<template>
    <div class="grid gap-3 xl:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <div
            class="grid grid-cols-1 gap-4 rounded-xl border bg-card p-4 shadow-(--shadow-control) sm:grid-cols-2"
        >
            <div class="flex items-center gap-3" data-quality-fpy>
                <MiniRing
                    :value="quality.fpy.value"
                    :text="
                        quality.fpy.value === null
                            ? '—'
                            : metricText(quality.fpy, 'percent')
                    "
                />
                <div class="min-w-0">
                    <p
                        class="flex items-center gap-1.5 text-[0.8125rem] font-semibold text-muted-foreground"
                    >
                        <BadgeCheck
                            class="size-4 text-desk-lime-ink"
                            aria-hidden="true"
                        />
                        FPY
                        <InfoTip
                            text="Correctas a la primera: procesadas sin reproceso ÷ procesadas evaluables."
                        />
                    </p>
                    <p
                        v-if="quality.fpy.value === null"
                        class="text-sm text-muted-foreground"
                    >
                        {{ reasonLabel(quality.fpy.reason) }}
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-3">
                <MiniRing
                    :value="quality.reprocess_pct.value"
                    color="var(--desk-amber)"
                    :text="
                        quality.reprocess_pct.value === null
                            ? '—'
                            : metricText(quality.reprocess_pct, 'percent')
                    "
                />
                <div class="min-w-0 flex-1">
                    <p
                        class="flex items-center gap-1.5 text-[0.8125rem] font-semibold text-muted-foreground"
                    >
                        <Repeat2
                            class="size-4 text-desk-amber-ink"
                            aria-hidden="true"
                        />
                        Reprocesos
                        <InfoTip
                            text="Procesadas que repitieron una revisión por una causa registrada, con su desglose por causa."
                        />
                    </p>
                    <ul
                        v-if="causeTotal > 0"
                        class="mt-1 flex w-full flex-col gap-1"
                        aria-label="Reprocesos por causa"
                    >
                        <li
                            v-for="cause in quality.reprocess_by_cause"
                            :key="cause.cause"
                            class="flex items-center gap-2 text-xs"
                        >
                            <span
                                class="w-16 shrink-0 truncate text-muted-foreground"
                                >{{ cause.label }}</span
                            >
                            <span
                                class="relative h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-desk-grey-soft"
                                aria-hidden="true"
                            >
                                <span
                                    class="absolute inset-y-0 left-0 rounded-full bg-desk-amber"
                                    :style="{
                                        width: `${(cause.count / causeTotal) * 100}%`,
                                    }"
                                />
                            </span>
                            <span
                                class="w-6 shrink-0 text-right font-medium tabular-nums"
                                >{{ count(cause.count) }}</span
                            >
                        </li>
                    </ul>
                    <p v-else class="text-xs text-muted-foreground">
                        Sin reprocesos
                    </p>
                </div>
            </div>
        </div>

        <div
            class="flex min-w-0 flex-col gap-2 rounded-xl border bg-card p-4 shadow-(--shadow-control)"
        >
            <p
                class="flex items-center gap-1.5 text-[0.8125rem] font-semibold text-muted-foreground"
            >
                Flujo de solicitudes
                <InfoTip
                    text="Iniciales + recibidas − resueltas − sin resultado − administrativas = pendientes finales. Cualquier diferencia se muestra, no se oculta."
                />
            </p>
            <ol
                class="grid grid-cols-2 gap-2 md:flex md:items-stretch md:gap-1"
                data-flow
            >
                <li
                    v-for="(step, index) in steps"
                    :key="step.key"
                    class="flex min-w-0 items-center gap-1 md:flex-1"
                >
                    <component
                        :is="step.metric && drill ? 'button' : 'div'"
                        :type="step.metric && drill ? 'button' : undefined"
                        class="flex h-full w-full min-w-0 flex-col items-start gap-0.5 rounded-lg px-3 py-2.5 text-left"
                        :class="[
                            step.tone,
                            step.metric &&
                                drill &&
                                'transition-[filter] duration-(--duration-fast) outline-none hover:brightness-95 focus-visible:ring-2 focus-visible:ring-ring',
                        ]"
                        :title="step.hint"
                        :aria-label="
                            step.metric && drill
                                ? `${step.label}: ${count(step.value)}. Ver las solicitudes`
                                : undefined
                        "
                        @click="step.metric && drill?.(step.metric, step.label)"
                    >
                        <span class="text-xs font-semibold">{{
                            step.label
                        }}</span>
                        <span
                            class="font-display text-2xl font-bold text-foreground tabular-nums"
                            >{{ count(step.value) }}</span
                        >
                        <span
                            v-if="
                                step.key === 'final_pending' &&
                                flow.out_of_sla_pending > 0
                            "
                            class="text-[0.6875rem] font-semibold"
                            >{{ count(flow.out_of_sla_pending) }} fuera del
                            SLA</span
                        >
                    </component>
                    <ChevronRight
                        v-if="index < steps.length - 1"
                        class="hidden size-4 shrink-0 text-muted-foreground md:block"
                        aria-hidden="true"
                    />
                </li>
            </ol>
            <div
                v-if="
                    flow.without_outcome > 0 ||
                    flow.administrative > 0 ||
                    flow.unreconciled !== 0
                "
                class="flex flex-wrap gap-x-4 gap-y-1 border-t border-dashed pt-2 text-xs text-muted-foreground"
            >
                <button
                    v-if="flow.without_outcome > 0"
                    type="button"
                    class="rounded-sm underline decoration-border decoration-dotted underline-offset-4 outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                    @click="
                        drill?.(
                            'without_outcome',
                            'Sin resultado (por clasificar)',
                        )
                    "
                >
                    <span class="font-semibold text-foreground tabular-nums">{{
                        count(flow.without_outcome)
                    }}</span>
                    sin resultado
                </button>
                <button
                    v-if="flow.administrative > 0"
                    type="button"
                    class="rounded-sm underline decoration-border decoration-dotted underline-offset-4 outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                    @click="
                        drill?.('administrative', 'Administrativas sin trabajo')
                    "
                >
                    <span class="font-semibold text-foreground tabular-nums">{{
                        count(flow.administrative)
                    }}</span>
                    administrativas
                </button>
                <span
                    v-if="flow.unreconciled !== 0"
                    class="font-medium text-warning"
                    title="Iniciales + recibidas − procesadas − sin resultado − administrativas − pendientes finales"
                >
                    Diferencia por conciliar: {{ signed(flow.unreconciled) }}
                </span>
            </div>
        </div>
    </div>
</template>
