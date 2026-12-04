<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ArrowUpDown, ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import type { ControlDeskAnalystRow, ControlDeskMetric } from '@/types';
import { useDrill } from './drill';
import { count, decimal, percentFixed, reasonLabel } from './format';

function complianceClass(value: number | null): string {
    if (value === null) {
        return 'text-muted-foreground';
    }

    return value >= 100 ? 'text-desk-lime-ink' : 'text-desk-red-ink';
}

function complianceText(value: ControlDeskMetric): string {
    return value.value === null
        ? reasonLabel(value.reason)
        : percentFixed(value.value, 2);
}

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

/** Without goals in the period, «Meta» and «Cumpl.» would only say «—». */
const hasGoals = computed(() => props.team.goal > 0);

const sortKey = ref<SortKey>(props.team.goal > 0 ? 'compliance' : 'processed');
const descending = ref(true);

const allColumns: {
    key: Exclude<SortKey, 'name'>;
    label: string;
    hint: string;
}[] = [
    {
        key: 'processed',
        label: 'Proc.',
        hint: 'Procesadas: autorizadas + rechazadas + canceladas',
    },
    {
        key: 'goal',
        label: 'Meta',
        hint: 'Suma de las metas diarias del periodo',
    },
    {
        key: 'compliance',
        label: 'Cumpl.',
        hint: 'Cumplimiento: procesadas ÷ meta',
    },
    {
        key: 'productivity',
        label: 'Sol/h',
        hint: 'Productividad: solicitudes por hora neta',
    },
    {
        key: 'sla_closures',
        label: 'SLA',
        hint: 'Cierres dentro del SLA',
    },
    { key: 'fpy', label: 'FPY', hint: 'Calidad a la primera (sin retro)' },
];

const columns = computed(() =>
    allColumns.filter(
        (column) =>
            hasGoals.value || (column.key !== 'goal' && column.key !== 'compliance'),
    ),
);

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
        return '—';
    }

    return format === 'percent'
        ? percentFixed(value.value, 1)
        : decimal(value.value);
}

const drill = useDrill();
</script>

<template>
    <div class="overflow-x-auto px-3 sm:px-4" data-comparison-table>
        <table
            class="w-full min-w-[26rem] border-separate border-spacing-0 text-sm"
        >
            <caption class="sr-only">
                Comparativa entre analistas, ordenable por columna
            </caption>
            <thead>
                <tr class="text-xs text-desk-head-ink">
                    <th
                        scope="col"
                        class="sticky left-0 z-[1] rounded-l-lg bg-desk-head px-3 py-2 text-left"
                        :aria-sort="ariaSort('name')"
                    >
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm font-bold outline-none focus-visible:ring-2 focus-visible:ring-ring"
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
                                :class="sortKey === 'name' ? '' : 'opacity-45'"
                                aria-hidden="true"
                            />
                        </button>
                    </th>
                    <th
                        v-for="column in columns"
                        :key="column.key"
                        scope="col"
                        class="bg-desk-head px-2.5 py-2 text-right last:rounded-r-lg last:pr-3"
                        :aria-sort="ariaSort(column.key)"
                    >
                        <button
                            type="button"
                            class="inline-flex items-center gap-1 rounded-sm font-bold whitespace-nowrap outline-none focus-visible:ring-2 focus-visible:ring-ring"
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
                                :class="
                                    sortKey === column.key ? '' : 'opacity-45'
                                "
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
                    class="even:[&>*]:bg-surface-sunken hover:[&>*]:bg-muted"
                    data-comparison-row
                >
                    <th
                        scope="row"
                        class="sticky left-0 z-[1] rounded-l-md bg-card px-3 py-1.5 text-left font-medium"
                    >
                        <Link
                            :href="analystHref(row.id)"
                            class="inline-flex max-w-[12rem] items-center gap-1 rounded-sm outline-none hover:underline hover:underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring"
                            :title="`Abrir el tablero de ${row.name} con el mismo periodo y filtros`"
                        >
                            <span class="truncate">{{ row.name }}</span>
                            <ChevronRight
                                class="size-3.5 shrink-0 text-muted-foreground"
                                aria-hidden="true"
                            />
                        </Link>
                    </th>
                    <td class="bg-card px-2.5 py-1.5 text-right tabular-nums">
                        {{ count(row.processed) }}
                    </td>
                    <td
                        v-if="hasGoals"
                        class="bg-card px-2.5 py-1.5 text-right text-muted-foreground tabular-nums"
                    >
                        {{ row.goal > 0 ? count(row.goal) : '—' }}
                    </td>
                    <td
                        v-if="hasGoals"
                        class="bg-card px-2.5 py-1.5 text-right font-bold tabular-nums"
                        :class="complianceClass(row.compliance.value)"
                    >
                        {{ complianceText(row.compliance) }}
                    </td>
                    <td class="bg-card px-2.5 py-1.5 text-right tabular-nums">
                        {{ metric(row.productivity, 'decimal') }}
                    </td>
                    <td class="bg-card px-2.5 py-1.5 text-right tabular-nums">
                        {{ metric(row.sla_closures, 'percent') }}
                    </td>
                    <td
                        class="rounded-r-md bg-card px-2.5 py-1.5 pr-3 text-right tabular-nums"
                    >
                        {{ metric(row.fpy, 'percent') }}
                        <button
                            v-if="drill && row.with_feedback > 0"
                            type="button"
                            class="block w-full text-right text-[0.6875rem] font-semibold text-desk-amber-ink underline decoration-dotted underline-offset-2 outline-none hover:decoration-solid focus-visible:ring-2 focus-visible:ring-ring"
                            :title="`Ver las solicitudes con retro de ${row.name}`"
                            data-analyst-feedback
                            @click="
                                drill('feedback', `Con retro · ${row.name}`, {
                                    analyst: row.id,
                                })
                            "
                        >
                            {{ count(row.with_feedback) }} con retro
                        </button>
                    </td>
                </tr>
                <tr v-if="rows.length === 0">
                    <td
                        :colspan="hasGoals ? 7 : 5"
                        class="px-3 py-5 text-sm text-muted-foreground"
                    >
                        Sin analistas con actividad o meta en este periodo.
                    </td>
                </tr>
            </tbody>
            <tfoot>
                <tr class="font-bold" data-comparison-team>
                    <th
                        scope="row"
                        class="sticky left-0 z-[1] rounded-l-lg bg-desk-total px-3 py-2 text-left"
                    >
                        Equipo
                    </th>
                    <td
                        class="bg-desk-total px-2.5 py-2 text-right tabular-nums"
                    >
                        {{ count(team.processed) }}
                    </td>
                    <td
                        v-if="hasGoals"
                        class="bg-desk-total px-2.5 py-2 text-right tabular-nums"
                    >
                        {{ team.goal > 0 ? count(team.goal) : '—' }}
                    </td>
                    <td
                        v-if="hasGoals"
                        class="bg-desk-total px-2.5 py-2 text-right tabular-nums"
                        :class="complianceClass(team.compliance.value)"
                    >
                        {{ complianceText(team.compliance) }}
                    </td>
                    <td
                        class="bg-desk-total px-2.5 py-2 text-right tabular-nums"
                    >
                        {{ metric(team.productivity, 'decimal') }}
                    </td>
                    <td
                        class="bg-desk-total px-2.5 py-2 text-right tabular-nums"
                    >
                        {{ metric(team.sla_closures, 'percent') }}
                    </td>
                    <td
                        class="rounded-r-lg bg-desk-total px-2.5 py-2 pr-3 text-right tabular-nums"
                    >
                        {{ metric(team.fpy, 'percent') }}
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
