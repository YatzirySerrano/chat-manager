<script setup lang="ts">
import { computed } from 'vue';
import type {
    ControlDeskDayRow,
    ControlDeskGoal,
    ControlDeskResults,
} from '@/types';
import { useDrill } from './drill';
import { count, longDay, percentFixed, reasonLabel, shortDay } from './format';

/**
 * «Detalle diario»: one row per day (processed, goal, compliance and the
 * three outcomes) and the totals of the period. Every number with requests
 * behind it opens them (drill-down). On phones the table scrolls inside
 * its card; the day column stays put.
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

function complianceClass(value: number | null): string {
    if (value === null) {
        return 'font-medium text-muted-foreground';
    }

    return value >= 100 ? 'text-desk-lime-ink' : 'text-desk-red-ink';
}

function complianceText(day: {
    compliance: ControlDeskGoal['compliance'];
}): string {
    return day.compliance.value === null
        ? reasonLabel(day.compliance.reason)
        : percentFixed(
              day.compliance.value,
              day.compliance.value % 1 === 0 ? 0 : 2,
          );
}

const cellButton =
    'rounded-sm px-0.5 tabular-nums underline decoration-transparent decoration-dotted underline-offset-4 outline-none hover:decoration-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-default disabled:no-underline';

const outcomes = ['approved', 'rejected', 'cancelled'] as const;
</script>

<template>
    <div class="overflow-x-auto px-3 sm:px-4" data-daily-table>
        <table
            class="w-full min-w-[30rem] border-separate border-spacing-0 text-sm"
        >
            <caption class="sr-only">
                Detalle diario de solicitudes procesadas, meta y resultados
            </caption>
            <thead>
                <tr class="text-xs font-bold text-desk-head-ink">
                    <th
                        scope="col"
                        class="sticky left-0 z-[1] rounded-l-lg bg-desk-head px-3 py-2 text-left"
                    >
                        Día
                    </th>
                    <th scope="col" class="bg-desk-head px-2.5 py-2 text-right">
                        <abbr title="Procesadas" class="no-underline"
                            >Proc.</abbr
                        >
                    </th>
                    <th scope="col" class="bg-desk-head px-2.5 py-2 text-right">
                        Meta
                    </th>
                    <th scope="col" class="bg-desk-head px-2.5 py-2 text-right">
                        <abbr title="Cumplimiento" class="no-underline"
                            >Cumpl.</abbr
                        >
                    </th>
                    <th scope="col" class="bg-desk-head px-2.5 py-2 text-right">
                        <abbr title="Autorizadas" class="no-underline"
                            >Aut.</abbr
                        >
                    </th>
                    <th scope="col" class="bg-desk-head px-2.5 py-2 text-right">
                        <abbr title="Rechazadas" class="no-underline"
                            >Rech.</abbr
                        >
                    </th>
                    <th
                        scope="col"
                        class="rounded-r-lg bg-desk-head px-2.5 py-2 pr-3 text-right"
                    >
                        <abbr title="Canceladas" class="no-underline"
                            >Canc.</abbr
                        >
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="day in rows"
                    :key="day.date"
                    class="even:[&>*]:bg-surface-sunken hover:[&>*]:bg-muted"
                    data-day-row
                >
                    <th
                        scope="row"
                        class="sticky left-0 z-[1] rounded-l-md bg-card px-3 py-1.5 text-left font-medium whitespace-nowrap"
                        :title="longDay(day.date)"
                    >
                        {{ shortDay(day.date) }}
                    </th>
                    <td class="bg-card px-2.5 py-1.5 text-right">
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="day.processed === 0 || !drill"
                            :aria-label="`${count(day.processed)} procesadas el ${longDay(day.date)}`"
                            @click="openDay(day)"
                        >
                            {{ count(day.processed) }}
                        </button>
                    </td>
                    <td
                        class="bg-card px-2.5 py-1.5 text-right text-muted-foreground tabular-nums"
                    >
                        {{ day.goal > 0 ? count(day.goal) : '—' }}
                    </td>
                    <td
                        class="bg-card px-2.5 py-1.5 text-right font-bold tabular-nums"
                        :class="complianceClass(day.compliance.value)"
                    >
                        {{ complianceText(day) }}
                    </td>
                    <td
                        v-for="outcome in outcomes"
                        :key="outcome"
                        class="bg-card px-2.5 py-1.5 text-right last:rounded-r-md last:pr-3"
                    >
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="day[outcome] === 0 || !drill"
                            :aria-label="`${count(day[outcome])} ${outcomeTitle[outcome].toLowerCase()} el ${longDay(day.date)}`"
                            @click="openDay(day, outcome)"
                        >
                            {{ count(day[outcome]) }}
                        </button>
                    </td>
                </tr>
                <tr v-if="rows.length === 0">
                    <td
                        colspan="7"
                        class="px-3 py-5 text-sm text-muted-foreground"
                    >
                        Sin días laborados en este periodo.
                    </td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="font-bold" data-day-total>
                    <th
                        scope="row"
                        class="sticky left-0 z-[1] rounded-l-lg bg-desk-total px-3 py-2 text-left"
                    >
                        TOTAL
                    </th>
                    <td class="bg-desk-total px-2.5 py-2 text-right">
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
                    <td
                        class="bg-desk-total px-2.5 py-2 text-right tabular-nums"
                    >
                        {{ goal.goal > 0 ? count(goal.goal) : '—' }}
                    </td>
                    <td
                        class="bg-desk-total px-2.5 py-2 text-right tabular-nums"
                        :class="complianceClass(goal.compliance.value)"
                    >
                        {{ complianceText(goal) }}
                    </td>
                    <td
                        v-for="outcome in outcomes"
                        :key="outcome"
                        class="bg-desk-total px-2.5 py-2 text-right last:rounded-r-lg last:pr-3"
                    >
                        <button
                            type="button"
                            :class="cellButton"
                            :disabled="results[outcome] === 0 || !drill"
                            @click="
                                drill?.(
                                    outcome,
                                    `Solicitudes ${outcomeTitle[outcome].toLowerCase()}`,
                                )
                            "
                        >
                            {{ count(results[outcome]) }}
                        </button>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
