<script setup lang="ts">
import { FileImage, FileText, LoaderCircle } from '@lucide/vue';
import { computed } from 'vue';
import ChartCard from '@/components/charts/ChartCard.vue';
import ChartDataTable from '@/components/charts/ChartDataTable.vue';
import ParetoChart from '@/components/charts/ParetoChart.vue';
import type { ChartTableColumn } from '@/components/charts/types';
import type { Pareto, ParetoItem } from '@/types';
import { useSheetDownload } from './download';
import { count } from './format';

/**
 * «Diagrama de Pareto de solicitudes procesadas»: which share of the
 * analysts concentrates 80 % of the processed requests. The chart, its two
 * summary boxes (the group up to the cut and the rest), the automatic
 * reading and, when there are negative values, the losses apart. It is a
 * reading of concentration, not a productivity ranking.
 */
const props = defineProps<{
    pareto: Pareto;
    /** Downloads of the standalone Pareto sheet (PNG / PDF). */
    pngUrl?: string;
    pdfUrl?: string;
}>();

const { busy, download } = useSheetDownload();

function pct(value: number): string {
    return `${new Intl.NumberFormat('es-MX', { maximumFractionDigits: 2 }).format(value)}%`;
}

const totalAnalysts = computed(
    () => props.pareto.group.count + props.pareto.rest.count,
);

const noun = (amount: number): string =>
    amount === 1 ? 'analista' : 'analistas';

const description = computed(() =>
    props.pareto.no_base
        ? 'Sin base para calcular la concentración'
        : `Pareto de ${count(props.pareto.total)} solicitudes procesadas entre ${count(props.pareto.items.length)} ${noun(props.pareto.items.length)}. ${props.pareto.reading}`,
);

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
        format: (value) => (value ? 'Hasta el corte' : 'Resto'),
    },
];

const rows = computed(() =>
    props.pareto.items.map(
        (item: ParetoItem) => ({ ...item }) as Record<string, unknown>,
    ),
);

const legend = [
    { key: 'group', label: 'Grupo hasta el corte', mark: 'group' },
    { key: 'rest', label: 'Resto', mark: 'rest' },
    { key: 'line', label: '% acumulado', mark: 'line' },
    { key: 'cut', label: 'Corte del 80%', mark: 'cut' },
] as const;
</script>

<template>
    <ChartCard
        title="Diagrama de Pareto · solicitudes procesadas"
        :total="
            pareto.no_base
                ? undefined
                : `Total: ${count(pareto.total)} solicitudes procesadas`
        "
        :empty="pareto.no_base || pareto.items.length === 0"
        empty-text="Sin base para calcular la concentración: no hay solicitudes procesadas en este periodo."
        storage-key="control-desk.pareto"
        data-pareto
    >
        <template v-if="pngUrl && pdfUrl && !pareto.no_base" #actions>
            <button
                v-for="format in ['png', 'pdf'] as const"
                :key="format"
                type="button"
                class="inline-flex h-7 items-center gap-1.5 rounded-md border px-2 text-xs font-semibold text-muted-foreground transition-colors duration-(--duration-fast) outline-none hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60 pointer-coarse:h-10"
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
                <FileText v-else class="size-3.5" aria-hidden="true" />
                {{ format.toUpperCase() }}
            </button>
        </template>
        <div class="pareto-colors flex flex-col gap-3">
            <ul
                class="flex flex-wrap gap-x-5 gap-y-1.5 text-xs"
                aria-hidden="true"
            >
                <li
                    v-for="item in legend"
                    :key="item.key"
                    class="inline-flex items-center gap-1.5"
                >
                    <span
                        v-if="item.mark === 'group'"
                        class="h-2.5 w-4 rounded-[3px] border"
                        style="
                            background: var(--pareto-group);
                            border-color: var(--pareto-group-edge);
                        "
                    />
                    <span
                        v-else-if="item.mark === 'rest'"
                        class="h-2.5 w-4 rounded-[3px] border"
                        style="
                            background: var(--pareto-rest);
                            border-color: var(--pareto-rest-edge);
                        "
                    />
                    <span
                        v-else-if="item.mark === 'line'"
                        class="relative inline-flex w-5 items-center"
                    >
                        <span
                            class="h-0.5 w-full rounded-full"
                            style="background: var(--pareto-line)"
                        />
                        <span
                            class="absolute left-1/2 size-2 -translate-x-1/2 rounded-full border-2 bg-card"
                            style="border-color: var(--pareto-line)"
                        />
                    </span>
                    <span
                        v-else
                        class="w-5 border-t-2 border-dashed"
                        style="border-color: var(--destructive)"
                    />
                    <span class="text-foreground">{{ item.label }}</span>
                </li>
            </ul>

            <ParetoChart
                :items="pareto.items"
                :cut-position="pareto.cut_position"
                value-label="Solicitudes procesadas"
                :description="description"
                :format="count"
            />

            <div class="grid gap-2 sm:grid-cols-2" data-pareto-summary>
                <div class="rounded-lg bg-success-soft px-4 py-3">
                    <p
                        class="font-display text-sm font-semibold text-success-soft-foreground"
                    >
                        {{ count(pareto.group.count) }} de
                        {{ count(totalAnalysts) }} {{ noun(totalAnalysts) }} ({{
                            pct(pareto.group.categories_pct)
                        }})
                    </p>
                    <p
                        class="font-display text-base font-semibold tabular-nums"
                    >
                        {{ count(pareto.group.value) }} ·
                        {{ pct(pareto.group.value_pct) }} del total
                    </p>
                    <p class="text-xs text-muted-foreground">
                        Grupo hasta el corte
                    </p>
                </div>
                <div class="rounded-lg bg-info-soft px-4 py-3">
                    <p
                        class="font-display text-sm font-semibold text-info-soft-foreground"
                    >
                        {{ count(pareto.rest.count) }} de
                        {{ count(totalAnalysts) }} {{ noun(totalAnalysts) }} ({{
                            pct(pareto.rest.categories_pct)
                        }})
                    </p>
                    <p
                        class="font-display text-base font-semibold tabular-nums"
                    >
                        {{ count(pareto.rest.value) }} ·
                        {{ pct(pareto.rest.value_pct) }} del total
                    </p>
                    <p class="text-xs text-muted-foreground">Resto</p>
                </div>
            </div>

            <p
                class="rounded-lg border-l-4 border-l-[color-mix(in_oklch,var(--success)_60%,var(--border))] bg-surface-sunken/60 px-4 py-2.5 text-sm text-pretty"
                data-pareto-reading
            >
                {{ pareto.reading }}
            </p>

            <p
                v-if="pareto.items.length === 1"
                class="text-xs text-muted-foreground"
            >
                Solo una analista procesó solicitudes en este periodo: concentra
                el 100%.
            </p>
            <p
                v-if="pareto.reconciliation.zero_count > 0"
                class="text-xs text-muted-foreground"
            >
                {{ count(pareto.reconciliation.zero_count) }}
                {{ noun(pareto.reconciliation.zero_count) }} sin solicitudes
                procesadas no
                {{
                    pareto.reconciliation.zero_count === 1
                        ? 'aparece'
                        : 'aparecen'
                }}
                en la gráfica.
            </p>

            <div
                v-if="pareto.losses.length > 0"
                class="flex flex-col gap-1.5 rounded-lg border border-dashed p-3"
            >
                <p class="text-xs font-medium">
                    Pérdidas (valores negativos, sobre el total de pérdidas)
                </p>
                <ul class="flex flex-col gap-1 text-xs">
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
                <p class="text-[0.6875rem] text-muted-foreground tabular-nums">
                    Positivos {{ count(pareto.reconciliation.positive) }} ·
                    negativos {{ count(pareto.reconciliation.negative) }} · neto
                    {{ count(pareto.reconciliation.net) }}
                </p>
            </div>
        </div>

        <template #table>
            <ChartDataTable
                caption="Pareto de solicitudes procesadas por analista"
                :columns="columns"
                :rows="rows"
            />
        </template>
    </ChartCard>
</template>

<style scoped>
.pareto-colors {
    --pareto-group: color-mix(
        in oklch,
        var(--success) 62%,
        oklch(0.88 0.2 128)
    );
    --pareto-group-edge: color-mix(
        in oklch,
        var(--pareto-group) 70%,
        var(--foreground)
    );
    --pareto-rest: color-mix(in oklch, var(--info) 45%, oklch(0.86 0.09 215));
    --pareto-rest-edge: color-mix(
        in oklch,
        var(--pareto-rest) 75%,
        var(--foreground)
    );
    --pareto-line: color-mix(in oklch, var(--info) 55%, oklch(0.42 0.08 215));
}
</style>
