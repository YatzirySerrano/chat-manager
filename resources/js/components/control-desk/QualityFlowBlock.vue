<script setup lang="ts">
import { ArrowRight, BadgeCheck, Repeat2 } from '@lucide/vue';
import { computed } from 'vue';
import type { ControlDeskFlow, ControlDeskQuality } from '@/types';
import { useDrill } from './drill';
import { count, metricText, signed } from './format';
import MetricCard from './MetricCard.vue';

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
    },
    {
        key: 'received',
        label: 'Recibidas',
        hint: 'Entradas nuevas del periodo',
        value: props.flow.received,
        metric: 'received' as const,
    },
    {
        key: 'processed',
        label: 'Resueltas',
        hint: 'Procesadas con resultado',
        value: props.flow.processed,
        metric: 'processed' as const,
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
    },
]);
</script>

<template>
    <div class="grid gap-3 xl:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 sm:gap-3">
            <MetricCard
                label="FPY (correctas a la primera)"
                :icon="BadgeCheck"
                :value="
                    quality.fpy.value === null
                        ? null
                        : metricText(quality.fpy, 'percent')
                "
                :reason="quality.fpy.reason"
                hint="Procesadas sin reproceso ÷ procesadas evaluables."
            />
            <MetricCard
                label="Reprocesos"
                :icon="Repeat2"
                :value="
                    quality.reprocess_pct.value === null
                        ? null
                        : metricText(quality.reprocess_pct, 'percent')
                "
                :reason="quality.reprocess_pct.reason"
                hint="Procesadas que repitieron una revisión por una causa registrada."
            >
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
                            class="w-20 shrink-0 truncate text-muted-foreground"
                            >{{ cause.label }}</span
                        >
                        <span
                            class="relative h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-[color-mix(in_oklch,var(--muted-foreground)_12%,transparent)]"
                            aria-hidden="true"
                        >
                            <span
                                class="absolute inset-y-0 left-0 rounded-full bg-warning"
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
                <span v-else class="text-xs text-muted-foreground"
                    >Sin reprocesos registrados.</span
                >
            </MetricCard>
        </div>

        <div
            class="flex min-w-0 flex-col gap-2 rounded-xl border bg-card p-4 shadow-(--shadow-control)"
        >
            <p class="text-[0.8125rem] font-medium text-muted-foreground">
                Flujo de solicitudes
            </p>
            <ol class="grid grid-cols-2 gap-2 md:grid-cols-4" data-flow>
                <li
                    v-for="(step, index) in steps"
                    :key="step.key"
                    class="relative flex min-w-0"
                >
                    <component
                        :is="step.metric && drill ? 'button' : 'div'"
                        :type="step.metric && drill ? 'button' : undefined"
                        class="flex w-full min-w-0 flex-col items-start gap-0.5 rounded-lg bg-surface-sunken/70 px-3 py-2.5 text-left"
                        :class="
                            step.metric &&
                            drill &&
                            'transition-colors duration-(--duration-fast) outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring'
                        "
                        :aria-label="
                            step.metric && drill
                                ? `${step.label}: ${count(step.value)}. Ver las solicitudes`
                                : undefined
                        "
                        @click="step.metric && drill?.(step.metric, step.label)"
                    >
                        <span class="text-xs text-muted-foreground">{{
                            step.label
                        }}</span>
                        <span
                            class="font-display text-2xl font-semibold tabular-nums"
                            :class="
                                step.key === 'final_pending' &&
                                flow.out_of_sla_pending > 0 &&
                                'text-warning'
                            "
                            >{{ count(step.value) }}</span
                        >
                        <span
                            class="text-[0.6875rem] text-pretty text-muted-foreground"
                            >{{ step.hint }}</span
                        >
                    </component>
                    <ArrowRight
                        v-if="index < steps.length - 1"
                        class="absolute top-1/2 -right-2 z-10 hidden size-4 -translate-y-1/2 rounded-full bg-card text-muted-foreground md:block"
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
            <p class="text-[0.6875rem] text-muted-foreground">
                Iniciales + recibidas − resueltas − sin resultado −
                administrativas = pendientes finales.
            </p>
        </div>
    </div>
</template>
