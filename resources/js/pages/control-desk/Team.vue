<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ChartBarBig,
    Settings2,
    Table2,
    Target,
    UsersRound,
} from '@lucide/vue';
import { computed } from 'vue';
import AnalystComparisonTable from '@/components/control-desk/AnalystComparisonTable.vue';
import CapacityCard from '@/components/control-desk/CapacityCard.vue';
import ComplianceBars from '@/components/control-desk/ComplianceBars.vue';
import ControlDeskToolbar from '@/components/control-desk/ControlDeskToolbar.vue';
import DeskCard from '@/components/control-desk/DeskCard.vue';
import { provideDrill } from '@/components/control-desk/drill';
import DrillDownSheet from '@/components/control-desk/DrillDownSheet.vue';
import FindingsPanel from '@/components/control-desk/FindingsPanel.vue';
import { updatedText } from '@/components/control-desk/format';
import ParetoSection from '@/components/control-desk/ParetoSection.vue';
import ProgressRing from '@/components/control-desk/ProgressRing.vue';
import ResultsBlock from '@/components/control-desk/ResultsBlock.vue';
import CreditBreakdown from '@/components/credits/CreditBreakdown.vue';
import SheetDownloads from '@/components/control-desk/SheetDownloads.vue';
import TeamTimesStrip from '@/components/control-desk/TeamTimesStrip.vue';
import { boardQuery, useBoard } from '@/components/control-desk/useBoard';
import ExportMenu from '@/components/ExportMenu.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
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
    CreditBreakdownData,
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
    /** By sucursal, producto and tipo (deferred). */
    breakdown?: CreditBreakdownData;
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

/** The official one-page sheet of this panel (PNG / PDF, with folio). */
const sheetDownload = (format: 'png' | 'pdf'): string =>
    sheetRoutes.team.download.url({
        query: { ...boardQuery(props.filters), format },
    });
const paretoDownload = (format: 'png' | 'pdf'): string =>
    sheetRoutes.pareto.download.url({
        query: { ...boardQuery({ ...props.filters, analyst: null }), format },
    });

const findingsContext = computed(() => ({
    scope: 'team',
    ...boardQuery({ ...props.filters, analyst: null }),
}));

/** Goal cards only when there are goals configured: otherwise they only say «Sin meta». */
const hasGoals = computed(() => props.board.goal.goal > 0);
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
                <SheetDownloads
                    :png-url="sheetDownload('png')"
                    :pdf-url="sheetDownload('pdf')"
                    name="tablero-gerencial"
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

        <div
            class="flex flex-col gap-3 transition-opacity duration-(--duration-base)"
            :class="{ 'opacity-60': loading }"
            :aria-busy="loading"
            data-team-board
        >
            <ResultsBlock :results="board.results" />

            <CreditBreakdown :data="breakdown" />

            <div
                class="grid gap-3 lg:grid-cols-2"
                :class="
                    hasGoals
                        ? 'xl:grid-cols-[minmax(0,1.95fr)_minmax(15rem,0.95fr)_minmax(17rem,1.1fr)]'
                        : 'xl:grid-cols-[minmax(0,1.9fr)_minmax(17rem,1fr)]'
                "
            >
                <ParetoSection
                    class="lg:col-span-2 xl:col-span-1"
                    :class="{ 'order-3 xl:order-none': hasGoals }"
                    :pareto="board.pareto"
                    :png-url="paretoDownload('png')"
                    :pdf-url="paretoDownload('pdf')"
                />
                <DeskCard
                    v-if="hasGoals"
                    class="order-1 xl:order-none"
                    title="Avance del equipo"
                    :icon="Target"
                    accent="cyan"
                    hint="Suma de procesadas contra la suma de las metas individuales del periodo; nunca un promedio de porcentajes."
                >
                    <ProgressRing
                        :goal="board.goal"
                        label="Avance del equipo"
                    />
                </DeskCard>
                <DeskCard
                    :class="
                        hasGoals
                            ? 'order-2 xl:order-none'
                            : 'lg:col-span-2 xl:col-span-1'
                    "
                    title="Capacidad y control"
                    :icon="UsersRound"
                    hint="Analistas en meta (con cumplimiento de 100 % o más, sobre las que tienen meta válida), demanda, pendientes, vencidas, Takt Time y horas disponibles del equipo."
                >
                    <CapacityCard
                        :capacity="board.capacity"
                        :flow="board.flow"
                    />
                </DeskCard>
            </div>

            <div
                class="grid gap-3"
                :class="{
                    'xl:grid-cols-[minmax(0,0.7fr)_minmax(0,1fr)]': hasGoals,
                }"
            >
                <DeskCard
                    v-if="hasGoals"
                    title="Cumplimiento por analista"
                    :icon="ChartBarBig"
                    hint="Cada analista contra su propia meta del periodo. La línea marca el 100 %. El nombre abre su tablero con los mismos filtros."
                >
                    <ComplianceBars
                        :analysts="board.analysts"
                        :analyst-href="analystHref"
                    />
                </DeskCard>
                <DeskCard
                    title="Comparativa entre analistas"
                    :icon="Table2"
                    hint="Ordena cualquier columna. El renglón Equipo divide sumas, nunca promedia porcentajes. El nombre abre el tablero individual con el mismo periodo y filtros."
                    flush
                >
                    <AnalystComparisonTable
                        :rows="board.analysts"
                        :team="board.team_row"
                        :analyst-href="analystHref"
                    />
                </DeskCard>
            </div>

            <TeamTimesStrip :times="board.times" :quality="board.quality" />

            <FindingsPanel
                :findings="board.findings"
                :can-edit="board.can.edit_findings"
                :context="findingsContext"
            />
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
