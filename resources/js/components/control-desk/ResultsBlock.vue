<script setup lang="ts">
import {
    Ban,
    CircleCheck,
    CircleX,
    FileStack,
    Gauge,
    HandCoins,
    Inbox,
    ReceiptText,
    Tags,
} from '@lucide/vue';
import type { ControlDeskResults } from '@/types';
import { useDrill } from './drill';
import { count, currency, decimal, metricText } from './format';
import MetricCard from './MetricCard.vue';
import OutcomeShareBar from './OutcomeShareBar.vue';

/**
 * «Resultados generales»: processed requests (the main production figure)
 * with the share of each outcome, the authorized amount, the average ticket
 * and the productivity. Requests without an outcome and administrative
 * closings are reported apart, never as production.
 */
defineProps<{ results: ControlDeskResults }>();

const drill = useDrill();

function pctSub(value: number | null): string {
    return value === null
        ? 'No aplica'
        : `${metricText({ value, reason: null }, 'percent')} del total`;
}
</script>

<template>
    <div class="flex flex-col gap-3">
        <div
            class="grid grid-cols-2 gap-2 sm:gap-3 md:grid-cols-3 xl:grid-cols-4 min-[108rem]:grid-cols-7"
            data-results
        >
            <MetricCard
                class="col-span-2 md:col-span-1"
                accent="lime"
                label="Procesadas"
                :icon="FileStack"
                :count="results.processed"
                :sub="`${count(results.approved)} + ${count(results.rejected)} + ${count(results.cancelled)}`"
                hint="Autorizadas + rechazadas + canceladas con trabajo de la analista. Cada solicitud cuenta una sola vez, en el periodo de su cierre."
                :drill="drill !== null"
                @drill="drill?.('processed', 'Solicitudes procesadas')"
            >
                <span class="mt-1.5 block w-full">
                    <OutcomeShareBar :results="results" />
                </span>
            </MetricCard>
            <MetricCard
                accent="lime"
                label="Autorizadas"
                :icon="CircleCheck"
                :count="results.approved"
                :sub="pctSub(results.approved_pct.value)"
                :drill="drill !== null"
                @drill="drill?.('approved', 'Solicitudes autorizadas')"
            />
            <MetricCard
                accent="red"
                label="Rechazadas"
                :icon="CircleX"
                tone="destructive"
                :count="results.rejected"
                :sub="pctSub(results.rejected_pct.value)"
                :drill="drill !== null"
                @drill="drill?.('rejected', 'Solicitudes rechazadas')"
            />
            <MetricCard
                accent="grey"
                label="Canceladas"
                :icon="Ban"
                :count="results.cancelled"
                :sub="pctSub(results.cancelled_pct.value)"
                :drill="drill !== null"
                @drill="drill?.('cancelled', 'Solicitudes canceladas')"
            />
            <MetricCard
                accent="cyan"
                label="Monto aut."
                :icon="HandCoins"
                :value="currency(results.authorized_amount)"
                sub="Capital autorizado"
                hint="Capital aprobado en las autorizadas del periodo."
            />
            <MetricCard
                accent="cyan"
                label="Ticket prom."
                :icon="ReceiptText"
                :value="
                    results.average_ticket.value === null
                        ? null
                        : currency(results.average_ticket.value)
                "
                :reason="results.average_ticket.reason"
                sub="Por autorización"
                hint="Monto autorizado ÷ número de autorizadas."
            />
            <MetricCard
                accent="amber"
                label="Productividad"
                :icon="Gauge"
                tone="warning"
                :value="
                    results.productivity.value === null
                        ? null
                        : `${decimal(results.productivity.value)} sol/h`
                "
                :reason="results.productivity.reason"
                :sub="
                    results.minutes_per_request.value === null
                        ? undefined
                        : `${decimal(results.minutes_per_request.value)} min/sol.`
                "
                hint="Procesadas ÷ horas netas trabajadas."
            />
        </div>

        <div
            v-if="results.without_outcome > 0 || results.administrative > 0"
            class="flex flex-wrap gap-2"
            data-results-secondary
        >
            <button
                v-if="results.without_outcome > 0"
                type="button"
                class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-dashed bg-card px-2.5 py-1 text-xs text-muted-foreground outline-none hover:border-[color-mix(in_oklch,var(--warning)_45%,var(--border))] hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none pointer-coarse:min-h-10"
                :disabled="drill === null"
                title="Completadas sin resultado registrado: no cuentan como producción hasta clasificarse"
                @click="
                    drill?.('without_outcome', 'Sin resultado (por clasificar)')
                "
            >
                <Tags class="size-3.5 text-warning" aria-hidden="true" />
                <span
                    ><span class="font-semibold text-foreground tabular-nums">{{
                        count(results.without_outcome)
                    }}</span>
                    sin resultado (por clasificar)</span
                >
            </button>
            <button
                v-if="results.administrative > 0"
                type="button"
                class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-dashed bg-card px-2.5 py-1 text-xs text-muted-foreground outline-none hover:border-[color-mix(in_oklch,var(--primary)_40%,var(--border))] hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none pointer-coarse:min-h-10"
                :disabled="drill === null"
                title="Cerradas sin completar o marcadas «No es solicitud»: se informan aparte"
                @click="
                    drill?.('administrative', 'Administrativas sin trabajo')
                "
            >
                <Inbox class="size-3.5" aria-hidden="true" />
                <span
                    ><span class="font-semibold text-foreground tabular-nums">{{
                        count(results.administrative)
                    }}</span>
                    administrativas sin trabajo</span
                >
            </button>
        </div>
    </div>
</template>
