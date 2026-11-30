<script setup lang="ts">
import { computed } from 'vue';
import ChartCard from '@/components/charts/ChartCard.vue';
import ChartDataTable from '@/components/charts/ChartDataTable.vue';
import ChartLegend from '@/components/charts/ChartLegend.vue';
import type {
    ChartLegendItem,
    ChartTableColumn,
} from '@/components/charts/types';
import type { ControlDeskDayRow } from '@/types';
import DailyGoalChart from './DailyGoalChart.vue';
import { useDrill } from './drill';
import { count, longDay, percent } from './format';

/** Card of the daily goal chart: drawing, legend and the same data as a table. */
const props = defineProps<{ days: ControlDeskDayRow[] }>();

const drill = useDrill();

const worked = computed(() =>
    props.days.filter((day) => day.worked || day.processed > 0),
);

const legend: ChartLegendItem[] = [
    {
        key: 'ok',
        label: 'En meta (≥ 100 %)',
        color: 'var(--success)',
        shape: 'square',
    },
    {
        key: 'near',
        label: '90 – 99.9 %',
        color: 'var(--warning)',
        shape: 'square',
    },
    {
        key: 'low',
        label: 'Menos de 90 %',
        color: 'var(--destructive)',
        shape: 'square',
    },
    {
        key: 'goal',
        label: 'Meta del día',
        color: 'var(--foreground)',
        shape: 'dashed',
    },
];

const columns: ChartTableColumn[] = [
    { key: 'day', label: 'Día' },
    { key: 'processed', label: 'Procesadas', align: 'right' },
    { key: 'goal', label: 'Meta', align: 'right' },
    { key: 'compliance', label: 'Cumplimiento', align: 'right' },
];

const rows = computed(() =>
    worked.value.map((day) => ({
        day: longDay(day.date),
        processed: count(day.processed),
        goal: count(day.goal),
        compliance:
            day.compliance.value === null
                ? 'No aplica'
                : percent(day.compliance.value),
    })),
);

function select(day: ControlDeskDayRow): void {
    drill?.(`day:${day.date}`, `Procesadas el ${longDay(day.date)}`);
}
</script>

<template>
    <ChartCard
        title="Procesadas contra la meta, por día laborado"
        description="Debajo de cada día, su porcentaje de cumplimiento. Toca una barra para ver sus solicitudes."
        :empty="worked.length === 0"
        empty-text="Sin días laborados en este periodo."
        storage-key="control-desk.daily-goal"
        data-daily-goal
    >
        <DailyGoalChart :days="worked" @select="select" />
        <template #legend>
            <ChartLegend :items="legend" />
        </template>
        <template #table>
            <ChartDataTable
                caption="Procesadas contra la meta por día"
                :columns="columns"
                :rows="rows"
            />
        </template>
    </ChartCard>
</template>
