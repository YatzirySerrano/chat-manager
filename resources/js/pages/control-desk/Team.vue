<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ChartColumnBig,
    ChartPie,
    FileSpreadsheet,
    Gauge,
    LayoutDashboard,
    NotebookPen,
    Settings2,
    Table2,
    Target,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import AnalystComparisonTable from '@/components/control-desk/AnalystComparisonTable.vue';
import CapacityBlock from '@/components/control-desk/CapacityBlock.vue';
import ControlDeskToolbar from '@/components/control-desk/ControlDeskToolbar.vue';
import DeskSection from '@/components/control-desk/DeskSection.vue';
import { provideDrill } from '@/components/control-desk/drill';
import DrillDownSheet from '@/components/control-desk/DrillDownSheet.vue';
import FindingsPanel from '@/components/control-desk/FindingsPanel.vue';
import { updatedText } from '@/components/control-desk/format';
import ParetoSection from '@/components/control-desk/ParetoSection.vue';
import ResultsBlock from '@/components/control-desk/ResultsBlock.vue';
import SheetViewer from '@/components/control-desk/SheetViewer.vue';
import TeamProgress from '@/components/control-desk/TeamProgress.vue';
import { boardQuery, useBoard } from '@/components/control-desk/useBoard';
import ExportMenu from '@/components/ExportMenu.vue';
import PageHeader from '@/components/PageHeader.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import { Segmented } from '@/components/ui/segmented';
import {
    analyst as analystRoute,
    index as controlDeskIndex,
    team as teamRoute,
} from '@/routes/control-desk';
import { show as settingsShow } from '@/routes/control-desk/settings';
import sheetRoutes from '@/routes/control-desk/sheet';
import type {
    ControlDeskFilterOptions,
    ControlDeskFilters,
    TeamBoard,
} from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Mesa de control', href: controlDeskIndex() }],
    },
});

const props = defineProps<{
    board: TeamBoard;
    filters: ControlDeskFilters;
    filterOptions: ControlDeskFilterOptions;
}>();

const { loading, apply, drill, openDrill } = useBoard((query) =>
    teamRoute.url({ query }),
);
provideDrill(openDrill);

const drillFilters = computed<ControlDeskFilters>(() => ({
    ...props.filters,
    ...drill.extra,
}));

/** An analyst's board keeps the period and every filter of the panel. */
function analystHref(id: number): string {
    return analystRoute.url(id, {
        query: boardQuery({ ...props.filters, analyst: null }),
    });
}

/** «Panel» (interactive) or «Tablero» (the official one-page sheet). */
const view = ref<'panel' | 'sheet'>(
    typeof window !== 'undefined' &&
        new URLSearchParams(window.location.search).get('vista') === 'tablero'
        ? 'sheet'
        : 'panel',
);

const sheetQuery = computed(() => boardQuery(props.filters));
const sheetSrc = computed(() =>
    sheetRoutes.team.url({ query: sheetQuery.value }),
);
const sheetDownload = (format: 'png' | 'pdf'): string =>
    sheetRoutes.team.download.url({
        query: { ...sheetQuery.value, format },
    });
const paretoDownload = (format: 'png' | 'pdf'): string =>
    sheetRoutes.pareto.download.url({
        query: { ...boardQuery({ ...props.filters, analyst: null }), format },
    });

const findingsContext = computed(() => ({
    scope: 'team',
    ...boardQuery({ ...props.filters, analyst: null }),
}));
</script>

<template>
    <Head title="Mesa de control · Gerencia" />

    <div class="page-shell">
        <PageHeader
            help="mesa-de-control"
            title="Gerencia de Mesa de Control"
            :description="updatedText(board.period)"
        >
            <template #actions>
                <Segmented
                    v-model="view"
                    aria-label="Vista"
                    :options="[
                        {
                            value: 'panel',
                            label: 'Panel',
                            icon: LayoutDashboard,
                        },
                        {
                            value: 'sheet',
                            label: 'Tablero',
                            icon: FileSpreadsheet,
                        },
                    ]"
                    data-view-toggle
                />
                <ExportMenu
                    v-if="board.can.export"
                    report="control-desk-team"
                    :filters="filters"
                />
                <Button v-if="board.can.configure" variant="outline" as-child>
                    <Link :href="settingsShow()" prefetch>
                        <Settings2 class="size-4" aria-hidden="true" />
                        Metas y jornadas
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <ControlDeskToolbar
            :filters="filters"
            :options="filterOptions"
            :period="board.period"
            show-analyst
            @change="apply"
        />

        <SheetViewer
            v-if="view === 'sheet'"
            :src="sheetSrc"
            :png-url="sheetDownload('png')"
            :pdf-url="sheetDownload('pdf')"
            name="tablero-gerencial"
            title="Tablero gerencial"
            :class="{ 'opacity-60': loading }"
        />

        <div
            v-else
            class="flex flex-col gap-(--section-gap) transition-opacity duration-(--duration-base)"
            :class="{ 'opacity-60': loading }"
            :aria-busy="loading"
            data-team-board
        >
            <DeskSection
                title="Resultados del equipo"
                :icon="ChartColumnBig"
                description="Todas las analistas incluidas en el filtro: los porcentajes salen de los totales, nunca del promedio de tasas. Toca una cifra para ver sus solicitudes."
            >
                <ResultsBlock :results="board.results" />
            </DeskSection>

            <DeskSection
                title="Avance y cumplimiento"
                :icon="Target"
                accent="cyan"
                description="Suma de procesadas contra la suma de metas individuales; cada analista se compara con su propia meta."
            >
                <TeamProgress
                    :goal="board.goal"
                    :analysts="board.analysts"
                    :analyst-href="analystHref"
                />
            </DeskSection>

            <DeskSection
                title="Capacidad y control"
                :icon="Gauge"
                accent="amber"
                description="Analistas en meta, demanda, pendientes, vencidas, horas disponibles y Takt Time del equipo."
            >
                <CapacityBlock
                    :capacity="board.capacity"
                    :processed="board.results.processed"
                    :flow="board.flow"
                />
            </DeskSection>

            <DeskSection
                title="Comparativa entre analistas"
                :icon="Table2"
                description="Ordena cualquier columna. El nombre abre el tablero individual con el mismo periodo y filtros."
            >
                <SurfaceCard>
                    <AnalystComparisonTable
                        :rows="board.analysts"
                        :team="board.team_row"
                        :analyst-href="analystHref"
                    />
                </SurfaceCard>
            </DeskSection>

            <DeskSection
                title="Concentración del trabajo"
                :icon="ChartPie"
                accent="cyan"
            >
                <ParetoSection
                    :pareto="board.pareto"
                    :png-url="paretoDownload('png')"
                    :pdf-url="paretoDownload('pdf')"
                />
            </DeskSection>

            <DeskSection
                title="Hallazgos y plan de acción"
                :icon="NotebookPen"
                description="Hallazgos del periodo, acciones correctivas o de mejora, responsable y fecha compromiso. Aparecen en el tablero oficial."
            >
                <FindingsPanel
                    :findings="board.findings"
                    :can-edit="board.can.edit_findings"
                    :context="findingsContext"
                />
            </DeskSection>
        </div>

        <DrillDownSheet
            v-model:open="drill.open"
            :metric="drill.metric"
            :title="drill.title"
            :filters="drillFilters"
            :period-label="board.period.label"
        />
    </div>
</template>
