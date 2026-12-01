<script setup lang="ts">
import {
    Ban,
    CircleCheck,
    CircleX,
    FileStack,
    Gauge,
    HandCoins,
    ReceiptText,
} from '@lucide/vue';
import type { ControlDeskResults } from '@/types';
import { useDrill } from './drill';
import { currency, decimal, metricText } from './format';
import MetricCard from './MetricCard.vue';

/**
 * The KPI row of both boards, as in the official sheets: processed (the
 * production figure), the three outcomes with their share, the authorized
 * amount, the average ticket and the productivity. Each count opens its
 * requests.
 */
withDefaults(
    defineProps<{
        results: ControlDeskResults;
        /** Show the minutes per request under the productivity (the individual board shows them in «Ritmo»). */
        minutesUnderProductivity?: boolean;
    }>(),
    { minutesUnderProductivity: true },
);

const drill = useDrill();

function share(value: number | null): string {
    return value === null
        ? 'Sin base'
        : `${metricText({ value, reason: null }, 'percent')} del total`;
}
</script>

<template>
    <div
        class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 sm:gap-3 lg:grid-cols-4 xl:grid-cols-7"
        data-results
    >
        <MetricCard
            accent="lime"
            label="Procesadas"
            :icon="FileStack"
            :count="results.processed"
            sub="Con resultado"
            hint="Autorizadas + rechazadas + canceladas con trabajo de la analista. Cada solicitud cuenta una sola vez, en el periodo de su cierre. Las cerradas sin resultado o administrativas no son producción."
            :drill="drill !== null"
            @drill="drill?.('processed', 'Solicitudes procesadas')"
        />
        <MetricCard
            accent="lime"
            label="Autorizadas"
            :icon="CircleCheck"
            :count="results.approved"
            :sub="share(results.approved_pct.value)"
            :drill="drill !== null"
            @drill="drill?.('approved', 'Solicitudes autorizadas')"
        />
        <MetricCard
            accent="red"
            label="Rechazadas"
            :icon="CircleX"
            tone="destructive"
            :count="results.rejected"
            :sub="share(results.rejected_pct.value)"
            :drill="drill !== null"
            @drill="drill?.('rejected', 'Solicitudes rechazadas')"
        />
        <MetricCard
            accent="grey"
            label="Canceladas"
            :icon="Ban"
            :count="results.cancelled"
            :sub="share(results.cancelled_pct.value)"
            :drill="drill !== null"
            @drill="drill?.('cancelled', 'Solicitudes canceladas')"
        />
        <MetricCard
            accent="cyan"
            label="Monto aut."
            :icon="HandCoins"
            :value="currency(results.authorized_amount)"
            sub="Capital autorizado"
        />
        <MetricCard
            accent="cyan"
            label="Ticket prom."
            :icon="ReceiptText"
            :value="
                results.average_ticket.value === null
                    ? null
                    : currency(Math.round(results.average_ticket.value))
            "
            :reason="results.average_ticket.reason"
            sub="Por autorización"
            hint="Monto autorizado ÷ número de autorizadas."
        />
        <MetricCard
            class="col-span-2 sm:col-span-1"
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
                minutesUnderProductivity &&
                results.minutes_per_request.value !== null
                    ? `${decimal(results.minutes_per_request.value)} min/sol.`
                    : 'Por hora neta'
            "
            hint="Procesadas ÷ horas netas trabajadas."
        />
    </div>
</template>
