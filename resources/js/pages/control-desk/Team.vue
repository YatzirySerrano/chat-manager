<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Settings2 } from '@lucide/vue';
import { computed } from 'vue';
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
import TeamProgress from '@/components/control-desk/TeamProgress.vue';
import { boardQuery, useBoard } from '@/components/control-desk/useBoard';
import ExportMenu from '@/components/ExportMenu.vue';
import PageHeader from '@/components/PageHeader.vue';
import SurfaceCard from '@/components/SurfaceCard.vue';
import { Button } from '@/components/ui/button';
import {
    analyst as analystRoute,
    index as controlDeskIndex,
    team as teamRoute,
} from '@/routes/control-desk';
import { show as settingsShow } from '@/routes/control-desk/settings';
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
            :description="`Resultados consolidados del equipo y de cada analista · ${updatedText(board.period)}`"
        >
            <template v-if="board.can.configure || board.can.export" #actions>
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
            class="flex flex-col gap-(--section-gap) transition-opacity duration-(--duration-base)"
            :class="{ 'opacity-60': loading }"
            :aria-busy="loading"
            data-team-board
        >
            <DeskSection
                title="Resultados generales consolidados"
                description="Todas las analistas incluidas en el filtro: los porcentajes salen de los totales, nunca del promedio de tasas."
            >
                <ResultsBlock :results="board.results" />
            </DeskSection>

            <DeskSection
                title="Avance del equipo y cumplimiento por analista"
                description="Suma de procesadas contra la suma de metas individuales; cada analista se compara con su propia meta."
            >
                <TeamProgress
                    :goal="board.goal"
                    :analysts="board.analysts"
                    :analyst-href="analystHref"
                />
            </DeskSection>

            <DeskSection title="Capacidad y control de la operación">
                <CapacityBlock
                    :capacity="board.capacity"
                    :processed="board.results.processed"
                />
            </DeskSection>

            <DeskSection
                title="Comparativa entre analistas"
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

            <DeskSection title="Concentración del trabajo">
                <ParetoSection :pareto="board.pareto" />
            </DeskSection>

            <DeskSection
                title="Hallazgos y plan de acción de Gerencia"
                description="Hallazgos del periodo, acciones correctivas o de mejora, responsable y fecha compromiso."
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
