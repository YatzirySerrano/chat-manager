<script setup lang="ts">
import { computed } from 'vue';
import type {
    ControlDeskDayRow,
    ControlDeskGoal,
    ControlDeskResults,
} from '@/types';
import { useDrill } from './drill';
import {
    complianceTone,
    count,
    longDay,
    percent,
    reasonLabel,
    toneText,
} from './format';

/**
 * «Detalle diario»: one row per day (processed, goal, compliance and the
 * three outcomes) and the totals of the period, which match the cards
 * above. Every number with requests behind it opens them (drill-down).
 * On phones the table scrolls inside its card; the day column stays put.
 */
const props = defineProps<{
    days: ControlDeskDayRow[];
    goal: ControlDeskGoal;
    results: ControlDeskResults;
}>();

const drill = useDrill();

const rows = computed(() =>
    props.days.filter((day) => day.worked || day.processed > 0 || day.goal > 0),
);

const outcomeTitle = {
    approved: 'Autorizadas',
    rejected: 'Rechazadas',
    cancelled: 'Canceladas',
} as const;

function openDay(
    day: ControlDeskDayRow,
    outcome?: keyof typeof outcomeTitle,
): void {
    drill?.(
        `day:${day.date}`,
        `${outcome ? outcomeTitle[outcome] : 'Procesadas'} el ${longDay(day.date)}`,
        outcome ? { outcome } : undefined,
    );
}

const cellButton =
    'rounded-sm tabular-nums underline decoration-border decoration-dotted underline-offset-4 outline-none hover:decoration-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:no-underline';
</script>

<template>
    <div class="overflow-x-auto" data-daily-table>
        <table class="w-full min-w-[40rem] text-sm">
            <caption class="sr-only">
                Detalle diario de solicitudes procesadas, meta y resultados
            </caption>
            <thead>
                <tr
                    class="border-b bg-surface-sunken/60 text-xs text-muted-foreground"
                >
                    <th
                        scope="col"
                        class="sticky left-0 bg-surface-sunken px-4 py-2.5 text-left font-medium sm:px-5"
                    >
                        Día
                    </th>
                    <th scope="col" class="px-3 py-2.5 text-right font-medium">
                        Procesadas
                    </th>
                    <th scope="col" class="px-3 py-2.5 text-right font-medium">
                        Meta
                    </th>
                    <th scope="col" class="px-3 py-2.5 text-right font-medium">
                        Cumplimiento
                    </th>
                    <th scope="col" class="px-3 py-2.5 text-right font-medium">
                        Autorizadas
                    </th>
                    <th scope="col" class="px-3 py-2.5 text-right font-medium">
                        Rechazadas
                    </th>
                    <th
                        scope="col"
                        class="px-3 py-2.5 pr-4 text-right font-medium sm:pr-5"
                    >
                        Canceladas
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="day in rows"
                    :key="day.date"
                    class="row-accent border-b last:border-b-0"
                    data-day-row
                >
                    <th
                        scope="row"
                        class="sticky left-0 bg-card px-4 py-2 text-left font-medium first-letter:uppercase sm:px-5"
                    >
                        {{ longDay(day.date) }}
                    </th>
                    <td class="px-3 py-2 text-right">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="day.processed === 0 || !drill"
                            @click="openDay(day)"
                        >
                            {{ count(day.processed) }}
                        </button>
                    </td>
                    <td
                        class="px-3 py-2 text-right text-muted-foreground tabular-nums"
                    >
                        {{ day.goal > 0 ? count(day.goal) : '—' }}
                    </td>
                    <td
                        class="px-3 py-2 text-right font-semibold tabular-nums"
                        :class="toneText[complianceTone(day.compliance.value)]"
                    >
                        {{
                            day.compliance.value === null
                                ? reasonLabel(day.compliance.reason)
                                : percent(day.compliance.value)
                        }}
                    </td>
                    <td class="px-3 py-2 text-right tabular-nums">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="day.approved === 0 || !drill"
                            @click="openDay(day, 'approved')"
                        >
                            {{ count(day.approved) }}
                        </button>
                    </td>
                    <td class="px-3 py-2 text-right tabular-nums">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="day.rejected === 0 || !drill"
                            @click="openDay(day, 'rejected')"
                        >
                            {{ count(day.rejected) }}
                        </button>
                    </td>
                    <td class="px-3 py-2 pr-4 text-right tabular-nums sm:pr-5">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="day.cancelled === 0 || !drill"
                            @click="openDay(day, 'cancelled')"
                        >
                            {{ count(day.cancelled) }}
                        </button>
                    </td>
                </tr>
                <tr v-if="rows.length === 0">
                    <td
                        colspan="7"
                        class="px-5 py-6 text-sm text-muted-foreground"
                    >
                        Sin días laborados ni solicitudes procesadas en este
                        periodo.
                    </td>
                </tr>
            </tbody>
            <tfoot>
                <tr
                    class="border-t-2 bg-surface-sunken/60 font-semibold"
                    data-day-total
                >
                    <th
                        scope="row"
                        class="sticky left-0 bg-surface-sunken px-4 py-2.5 text-left sm:px-5"
                    >
                        Total del periodo
                    </th>
                    <td class="px-3 py-2.5 text-right">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="results.processed === 0 || !drill"
                            @click="
                                drill?.('processed', 'Solicitudes procesadas')
                            "
                        >
                            {{ count(results.processed) }}
                        </button>
                    </td>
                    <td class="px-3 py-2.5 text-right tabular-nums">
                        {{ goal.goal > 0 ? count(goal.goal) : '—' }}
                    </td>
                    <td
                        class="px-3 py-2.5 text-right tabular-nums"
                        :class="toneText[complianceTone(goal.compliance.value)]"
                    >
                        {{
                            goal.compliance.value === null
                                ? reasonLabel(goal.compliance.reason)
                                : percent(goal.compliance.value)
                        }}
                    </td>
                    <td class="px-3 py-2.5 text-right">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="results.approved === 0 || !drill"
                            @click="
                                drill?.('approved', 'Solicitudes autorizadas')
                            "
                        >
                            {{ count(results.approved) }}
                        </button>
                    </td>
                    <td class="px-3 py-2.5 text-right">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="results.rejected === 0 || !drill"
                            @click="
                                drill?.('rejected', 'Solicitudes rechazadas')
                            "
                        >
                            {{ count(results.rejected) }}
                        </button>
                    </td>
                    <td class="px-3 py-2.5 pr-4 text-right sm:pr-5">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="results.cancelled === 0 || !drill"
                            @click="
                                drill?.('cancelled', 'Solicitudes canceladas')
                            "
                        >
                            {{ count(results.cancelled) }}
                        </button>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
