<script setup lang="ts">
import {
    ChartNoAxesCombined,
    ChartSpline,
    FileImage,
    FileText,
    LoaderCircle,
    Table2,
} from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import ChartDataTable from '@/components/charts/ChartDataTable.vue';
import ParetoChart from '@/components/charts/ParetoChart.vue';
import type { ChartTableColumn } from '@/components/charts/types';
import type { Pareto, ParetoItem } from '@/types';
import DeskCard from './DeskCard.vue';
import { useSheetDownload } from './download';
import { count } from './format';

/**
 * «Diagrama de Pareto · solicitudes procesadas»: which share of the
 * analysts concentrates 80 % of the processed requests, with the two
 * summary boxes of the official sheet (the group up to the cut and the
 * rest). It reads concentration, not productivity. The chart switches to
 * its exact table; PNG and PDF download the standalone Pareto sheet.
 */
const props = defineProps<{
    pareto: Pareto;
    pngUrl?: string;
    pdfUrl?: string;
}>();

const { busy, download } = useSheetDownload();

function pct(value: number): string {
    return `${new Intl.NumberFormat('es-MX', { maximumFractionDigits: 1, minimumFractionDigits: 1 }).format(value)}%`;
}

const totalAnalysts = computed(
    () => props.pareto.group.count + props.pareto.rest.count,
);

const noun = (amount: number): string =>
    amount === 1 ? 'analista' : 'analistas';

const empty = computed(
    () => props.pareto.no_base || props.pareto.items.length === 0,
);

const description = computed(() =>
    empty.value
        ? 'Sin base para calcular la concentración'
        : `Pareto de ${count(props.pareto.total)} solicitudes procesadas entre ${count(props.pareto.items.length)} ${noun(props.pareto.items.length)}. ${props.pareto.reading}`,
);

const hint = computed(() => {
    const zero = props.pareto.reconciliation.zero_count;

    return `Qué parte de las analistas concentra el 80 % de las solicitudes procesadas. Es una lectura de concentración, no un ranking de productividad.${zero > 0 ? ` ${count(zero)} ${noun(zero)} sin procesadas no ${zero === 1 ? 'aparece' : 'aparecen'} en la gráfica.` : ''}`;
});

const showTable = ref(false);

onMounted(() => {
    try {
        showTable.value =
            window.localStorage.getItem('chart-view:control-desk.pareto') ===
            'table';
    } catch {
        // Storage blocked: the chart stays the default.
    }
});

watch(showTable, (value) => {
    try {
        window.localStorage.setItem(
            'chart-view:control-desk.pareto',
            value ? 'table' : 'chart',
        );
    } catch {
        // Storage blocked: the choice lasts for this visit only.
    }
});

const columns: ChartTableColumn[] = [
    { key: 'position', label: '#', align: 'right' },
    { key: 'label', label: 'Analista' },
    { key: 'value', label: 'Procesadas', align: 'right' },
    {
        key: 'share',
        label: 'Participación',
        align: 'right',
        format: (value) => pct(Number(value)),
    },
    {
        key: 'cumulative',
        label: 'Acumulado',
        align: 'right',
        format: (value) => pct(Number(value)),
    },
    {
        key: 'in_group',
        label: 'Grupo',
        format: (value) => (value ? 'Hasta el 80 %' : 'Resto'),
    },
];

const rows = computed(() =>
    props.pareto.items.map(
        (item: ParetoItem) => ({ ...item }) as Record<string, unknown>,
    ),
);

const legend = [
    { key: 'group', label: 'Grupo hasta 80%' },
    { key: 'rest', label: 'Resto' },
    { key: 'line', label: '% acumulado' },
    { key: 'cut', label: 'Referencia 80%' },
] as const;

const actionClass =
    'inline-flex h-7 items-center gap-1.5 rounded-md border bg-card px-2 text-xs font-semibold text-muted-foreground transition-colors duration-(--duration-fast) outline-none hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60 pointer-coarse:h-10';
</script>

<template>
    <DeskCard
        title="Diagrama de Pareto · solicitudes procesadas"
        :icon="ChartNoAxesCombined"
        accent="cyan"
        :hint="hint"
        data-pareto
    >
        <p
            v-if="empty"
            class="flex flex-1 items-center justify-center py-10 text-sm text-muted-foreground"
        >
            Sin solicitudes procesadas en este periodo.
        </p>

        <div v-else class="flex flex-1 flex-col gap-2.5">
            <div
                class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
            >
                <ul
                    v-if="!showTable"
                    class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
                    aria-hidden="true"
                >
                    <li
                        v-for="item in legend"
                        :key="item.key"
                        class="inline-flex items-center gap-1.5"
                    >
                        <span
                            v-if="item.key === 'group'"
                            class="h-2.5 w-3.5 rounded-[3px] bg-desk-lime"
                        />
                        <span
                            v-else-if="item.key === 'rest'"
                            class="h-2.5 w-3.5 rounded-[3px] bg-desk-cyan"
                        />
                        <span
                            v-else-if="item.key === 'line'"
                            class="relative inline-flex w-5 items-center"
                        >
                            <span
                                class="h-0.5 w-full rounded-full bg-desk-line"
                            />
                            <span
                                class="absolute left-1/2 size-2 -translate-x-1/2 rounded-full border-2 border-desk-line bg-card"
                            />
                        </span>
                        <span
                            v-else
                            class="w-5 border-t-2 border-dashed border-desk-red"
                        />
                        {{ item.label }}
                    </li>
                </ul>
                <span v-else class="text-xs text-muted-foreground"
                    >Tabla de datos</span
                >
                <div class="flex items-center gap-1.5">
                    <button
                        type="button"
                        :class="actionClass"
                        :aria-pressed="showTable"
                        :aria-label="
                            showTable ? 'Ver como gráfica' : 'Ver como tabla'
                        "
                        :title="
                            showTable ? 'Ver como gráfica' : 'Ver como tabla'
                        "
                        @click="showTable = !showTable"
                    >
                        <ChartSpline
                            v-if="showTable"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                        <Table2 v-else class="size-3.5" aria-hidden="true" />
                    </button>
                    <template v-if="pngUrl && pdfUrl">
                        <button
                            v-for="format in ['png', 'pdf'] as const"
                            :key="format"
                            type="button"
                            :class="actionClass"
                            :disabled="busy !== null"
                            :aria-label="`Descargar el Pareto en ${format.toUpperCase()}`"
                            :data-pareto-download="format"
                            @click="
                                download(
                                    format === 'png' ? pngUrl : pdfUrl,
                                    format,
                                    'pareto-solicitudes',
                                )
                            "
                        >
                            <LoaderCircle
                                v-if="busy === format"
                                class="size-3.5 animate-spin"
                                aria-hidden="true"
                            />
                            <FileImage
                                v-else-if="format === 'png'"
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            <FileText
                                v-else
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            {{ format.toUpperCase() }}
                        </button>
                    </template>
                </div>
            </div>
            <ParetoChart
                v-if="!showTable"
                class="flex-1"
                :items="pareto.items"
                :cut-position="pareto.cut_position"
                value-label="Solicitudes"
                :description="description"
                :format="count"
                :plot-height="190"
            />
            <ChartDataTable
                v-else
                caption="Pareto de solicitudes procesadas por analista"
                :columns="columns"
                :rows="rows"
            />

            <div class="grid gap-2 sm:grid-cols-2" data-pareto-summary>
                <div class="rounded-lg bg-desk-lime-soft px-3 py-2 text-center">
                    <p
                        class="text-[0.6875rem] font-bold tracking-[0.05em] text-desk-lime-ink uppercase"
                    >
                        {{ count(pareto.group.count) }} de
                        {{ count(totalAnalysts) }} {{ noun(totalAnalysts) }} ({{
                            pct(pareto.group.categories_pct)
                        }})
                    </p>
                    <p class="text-sm font-bold tabular-nums">
                        {{ count(pareto.group.value) }} solicitudes ·
                        {{ pct(pareto.group.value_pct) }}
                    </p>
                </div>
                <div class="rounded-lg bg-desk-cyan-soft px-3 py-2 text-center">
                    <p
                        class="text-[0.6875rem] font-bold tracking-[0.05em] text-desk-cyan-ink uppercase"
                    >
                        {{ count(pareto.rest.count) }} de
                        {{ count(totalAnalysts) }} {{ noun(totalAnalysts) }} ({{
                            pct(pareto.rest.categories_pct)
                        }})
                    </p>
                    <p class="text-sm font-bold tabular-nums">
                        {{ count(pareto.rest.value) }} solicitudes ·
                        {{ pct(pareto.rest.value_pct) }}
                    </p>
                </div>
            </div>

            <div
                v-if="pareto.losses.length > 0"
                class="flex flex-col gap-1 rounded-lg border border-dashed p-2.5 text-xs"
            >
                <p class="font-medium">Pérdidas (valores negativos)</p>
                <ul class="flex flex-col gap-0.5">
                    <li
                        v-for="loss in pareto.losses"
                        :key="loss.key"
                        class="flex items-center gap-2"
                    >
                        <span class="min-w-0 flex-1 truncate">{{
                            loss.label
                        }}</span>
                        <span
                            class="font-medium text-destructive tabular-nums"
                            >{{ count(loss.value) }}</span
                        >
                        <span
                            class="w-24 text-right text-muted-foreground tabular-nums"
                            >{{ pct(loss.share) }} ·
                            {{ pct(loss.cumulative) }}</span
                        >
                    </li>
                </ul>
            </div>
        </div>
    </DeskCard>
</template>
