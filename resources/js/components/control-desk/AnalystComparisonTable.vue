<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ArrowUpDown, ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import type { ControlDeskAnalystRow, ControlDeskMetric } from '@/types';
import {
    complianceTone,
    count,
    decimal,
    percent,
    reasonLabel,
    toneText,
} from './format';

/**
 * «Comparativa entre analistas»: one row per analyst and the team row
 * (sums divided, never averaged percentages). Every column sorts; the name
 * opens the analyst's board with the same period and filters.
 */
const props = defineProps<{
    rows: ControlDeskAnalystRow[];
    team: ControlDeskAnalystRow;
    analystHref: (id: number) => string;
}>();

type SortKey =
    | 'name'
    | 'processed'
    | 'goal'
    | 'compliance'
    | 'productivity'
    | 'sla_closures'
    | 'fpy';

const sortKey = ref<SortKey>('compliance');
const descending = ref(true);

const columns: {
    key: Exclude<SortKey, 'name'>;
    label: string;
    hint: string;
}[] = [
    {
        key: 'processed',
        label: 'Procesadas',
        hint: 'Autorizadas + rechazadas + canceladas',
    },
    {
        key: 'goal',
        label: 'Meta',
        hint: 'Suma de las metas diarias del periodo',
    },
    { key: 'compliance', label: 'Cumplimiento', hint: 'Procesadas ÷ meta' },
    {
        key: 'productivity',
        label: 'Productividad',
        hint: 'Solicitudes por hora neta',
    },
    {
        key: 'sla_closures',
        label: 'SLA de cierres',
        hint: 'Cierres dentro del SLA',
    },
    { key: 'fpy', label: 'FPY', hint: 'Correctas a la primera' },
];

function sortValue(
    row: ControlDeskAnalystRow,
    key: SortKey,
): number | string | null {
    if (key === 'name') {
        return row.name;
    }

    const value = row[key];

    return typeof value === 'number'
        ? value
        : (value as ControlDeskMetric).value;
}

const sorted = computed(() =>
    [...props.rows].sort((a, b) => {
        const left = sortValue(a, sortKey.value);
        const right = sortValue(b, sortKey.value);

        // Missing figures always go last, whatever the direction.
        if (left === null && right === null)
            return a.name.localeCompare(b.name, 'es');
        if (left === null) return 1;
        if (right === null) return -1;

        const order =
            typeof left === 'string'
                ? left.localeCompare(String(right), 'es')
                : left - Number(right);

        return descending.value ? -order : order;
    }),
);

function sortBy(key: SortKey): void {
    if (sortKey.value === key) {
        descending.value = !descending.value;
    } else {
        sortKey.value = key;
        descending.value = key !== 'name';
    }
}

function ariaSort(key: SortKey): 'ascending' | 'descending' | 'none' {
    return sortKey.value !== key
        ? 'none'
        : descending.value
          ? 'descending'
          : 'ascending';
}

function metric(
    value: ControlDeskMetric,
    format: 'percent' | 'decimal',
): string {
    if (value.value === null) {
        return reasonLabel(value.reason);
    }

    return format === 'percent' ? percent(value.value) : decimal(value.value);
}
</script>

<template>
    <div class="overflow-x-auto" data-comparison-table>
        <table class="w-full min-w-[46rem] text-sm">
            <caption class="sr-only">
                Comparativa entre analistas, ordenable por columna
            </caption>
            <thead>
                <tr
                    class="border-b bg-surface-sunken/60 text-xs text-muted-foreground"
                >
                    <th
                        scope="col"
                        class="sticky left-0 z-[1] bg-surface-sunken px-4 py-2 text-left sm:px-5"
                        :aria-sort="ariaSort('name')"
                    >
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            @click="sortBy('name')"
                        >
                            Analista
                            <component
                                :is="
                                    sortKey !== 'name'
                                        ? ArrowUpDown
                                        : descending
                                          ? ArrowDown
                                          : ArrowUp
                                "
                                class="size-3.5"
                                aria-hidden="true"
                            />
                        </button>
                    </th>
                    <th
                        v-for="column in columns"
                        :key="column.key"
                        scope="col"
                        class="px-3 py-2 text-right last:pr-4 sm:last:pr-5"
                        :aria-sort="ariaSort(column.key)"
                    >
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm font-medium whitespace-nowrap outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            :class="sortKey === column.key && 'text-foreground'"
                            :title="column.hint"
                            @click="sortBy(column.key)"
                        >
                            {{ column.label }}
                            <component
                                :is="
                                    sortKey !== column.key
                                        ? ArrowUpDown
                                        : descending
                                          ? ArrowDown
                                          : ArrowUp
                                "
                                class="size-3.5 shrink-0"
                                aria-hidden="true"
                            />
                        </button>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="row in sorted"
                    :key="row.id"
                    class="group/row row-accent border-b"
                    data-comparison-row
                >
                    <th
                        scope="row"
                        class="sticky left-0 z-[1] bg-card px-4 py-2.5 text-left font-medium sm:px-5"
                    >
                        <Link
                            :href="analystHref(row.id)"
                            class="inline-flex max-w-[14rem] items-center gap-1 rounded-sm underline decoration-border underline-offset-4 outline-none hover:decoration-foreground focus-visible:ring-2 focus-visible:ring-ring"
                            :title="`Abrir el tablero de ${row.name} con el mismo periodo y filtros`"
                        >
                            <span class="truncate">{{ row.name }}</span>
                            <ChevronRight
                                class="size-3.5 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                        </Link>
                    </th>
                    <td class="px-3 py-2.5 text-right tabular-nums">
                        {{ count(row.processed) }}
                    </td>
                    <td
                        class="px-3 py-2.5 text-right text-muted-foreground tabular-nums"
                    >
                        {{ row.goal > 0 ? count(row.goal) : '—' }}
                    </td>
                    <td
                        class="px-3 py-2.5 text-right font-semibold tabular-nums"
                        :class="toneText[complianceTone(row.compliance.value)]"
                    >
                        {{ metric(row.compliance, 'percent') }}
                    </td>
                    <td class="px-3 py-2.5 text-right tabular-nums">
                        {{ metric(row.productivity, 'decimal') }}
                    </td>
                    <td class="px-3 py-2.5 text-right tabular-nums">
                        {{ metric(row.sla_closures, 'percent') }}
                    </td>
                    <td
                        class="px-3 py-2.5 pr-4 text-right tabular-nums sm:pr-5"
                    >
                        {{ metric(row.fpy, 'percent') }}
                    </td>
                </tr>
                <tr v-if="rows.length === 0">
                    <td
                        colspan="7"
                        class="px-5 py-6 text-sm text-muted-foreground"
                    >
                        Sin analistas con actividad o meta en este periodo.
                    </td>
                </tr>
            </tbody>
            <tfoot>
                <tr
                    class="border-t-2 bg-surface-sunken/60 font-semibold"
                    data-comparison-team
                >
                    <th
                        scope="row"
                        class="sticky left-0 z-[1] bg-surface-sunken px-4 py-2.5 text-left sm:px-5"
                    >
                        Equipo
                    </th>
                    <td class="px-3 py-2.5 text-right tabular-nums">
                        {{ count(team.processed) }}
                    </td>
                    <td class="px-3 py-2.5 text-right tabular-nums">
                        {{ team.goal > 0 ? count(team.goal) : '—' }}
                    </td>
                    <td
                        class="px-3 py-2.5 text-right tabular-nums"
                        :class="toneText[complianceTone(team.compliance.value)]"
                    >
                        {{ metric(team.compliance, 'percent') }}
                    </td>
                    <td class="px-3 py-2.5 text-right tabular-nums">
                        {{ metric(team.productivity, 'decimal') }}
                    </td>
                    <td class="px-3 py-2.5 text-right tabular-nums">
                        {{ metric(team.sla_closures, 'percent') }}
                    </td>
                    <td
                        class="px-3 py-2.5 pr-4 text-right tabular-nums sm:pr-5"
                    >
                        {{ metric(team.fpy, 'percent') }}
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
