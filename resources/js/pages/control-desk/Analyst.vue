<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    ChartNoAxesCombined,
    CircleCheckBig,
    Clock4,
    Gauge,
    Table2,
    Target,
    UsersRound,
} from '@lucide/vue';
import { computed } from 'vue';
import ControlDeskToolbar from '@/components/control-desk/ControlDeskToolbar.vue';
import DailyDetailTable from '@/components/control-desk/DailyDetailTable.vue';
import DailyGoalChart from '@/components/control-desk/DailyGoalChart.vue';
import DeskCard from '@/components/control-desk/DeskCard.vue';
import { provideDrill } from '@/components/control-desk/drill';
import DrillDownSheet from '@/components/control-desk/DrillDownSheet.vue';
import FindingsPanel from '@/components/control-desk/FindingsPanel.vue';
import { longDay, updatedText } from '@/components/control-desk/format';
import ProgressRing from '@/components/control-desk/ProgressRing.vue';
import QualityCard from '@/components/control-desk/QualityCard.vue';
import ResultsBlock from '@/components/control-desk/ResultsBlock.vue';
import RhythmCard from '@/components/control-desk/RhythmCard.vue';
import SheetDownloads from '@/components/control-desk/SheetDownloads.vue';
import TimesCard from '@/components/control-desk/TimesCard.vue';
import { boardQuery, useBoard } from '@/components/control-desk/useBoard';
import CreditBreakdown from '@/components/credits/CreditBreakdown.vue';
import ExportMenu from '@/components/ExportMenu.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import {
    analyst as analystRoute,
    index as controlDeskIndex,
    mine as mineRoute,
    team as teamRoute,
} from '@/routes/control-desk';
import sheetRoutes from '@/routes/control-desk/sheet';
import type {
    AnalystBoard,
    ControlDeskDayRow,
    ControlDeskFilterOptions,
    ControlDeskFilters,
    CreditBreakdownData,
} from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Mesa de control', href: controlDeskIndex() }],
    },
});

const props = defineProps<{
    board: AnalystBoard;
    filters: ControlDeskFilters;
    filterOptions: ControlDeskFilterOptions;
    canSeeTeam: boolean;
    /** By sucursal, producto and tipo (deferred). */
    breakdown?: CreditBreakdownData;
}>();

const page = usePage();

/** Its own board stays on «Mi tablero»; someone else's, on its analyst URL. */
const onOwnBoard = computed(() => page.url.startsWith(mineRoute.url()));

const { loading, apply, drill, openDrill } = useBoard((query) => {
    const { analyst: _analyst, ...rest } = query;
    void _analyst;

    return onOwnBoard.value
        ? mineRoute.url({ query: rest })
        : analystRoute.url(props.board.analyst.id, { query: rest });
});
provideDrill(openDrill);

/** The drill-down always lists this analyst's requests. */
const drillFilters = computed<ControlDeskFilters>(() => ({
    ...props.filters,
    analyst: props.board.analyst.id,
    ...drill.extra,
}));

/** The export always describes this analyst's board. */
const exportFilters = computed<ControlDeskFilters>(() => ({
    ...props.filters,
    analyst: props.board.analyst.id,
}));

/** The official one-page sheet of this board (PNG / PDF, with folio). */
const sheetDownload = (format: 'png' | 'pdf'): string =>
    sheetRoutes.analyst.download.url(props.board.analyst.id, {
        query: { ...boardQuery({ ...props.filters, analyst: null }), format },
    });

const teamHref = computed(() =>
    teamRoute.url({ query: boardQuery({ ...props.filters, analyst: null }) }),
);

const worked = computed(() =>
    props.board.days.filter((day) => day.worked || day.processed > 0),
);

const progressTitle = computed(
    () =>
        ({
            day: 'Avance del día',
            week: 'Avance semanal',
            month: 'Avance mensual',
            range: 'Avance del periodo',
        })[props.board.period.type],
);

function selectDay(day: ControlDeskDayRow): void {
    openDrill(`day:${day.date}`, `Procesadas el ${longDay(day.date)}`);
}

/** Board and period the new findings belong to. */
const findingsContext = computed(() => ({
    scope: 'analyst',
    user_id: props.board.analyst.id,
    ...boardQuery({ ...props.filters, analyst: null }),
}));
</script>

<template>
    <Head :title="`Mesa de control · ${board.analyst.name}`" />

    <div class="page-shell">
        <PageHeader
            help="mesa-de-control"
            :title="board.analyst.name"
            :description="`Tablero individual · ${updatedText(board.period)}`"
        >
            <template #actions>
                <SheetDownloads
                    :png-url="sheetDownload('png')"
                    :pdf-url="sheetDownload('pdf')"
                    name="tablero-individual"
                />
                <ExportMenu
                    v-if="board.can.export"
                    report="control-desk-analyst"
                    :filters="exportFilters"
                />
                <Button v-if="canSeeTeam" variant="outline" as-child>
                    <Link :href="teamHref" prefetch>
                        <UsersRound class="size-4" aria-hidden="true" />
                        Panel de Gerencia
                    </Link>
                </Button>
            </template>
        </PageHeader>

        <ControlDeskToolbar
            :filters="filters"
            :options="filterOptions"
            :period="board.period"
            @change="apply"
        />

        <div
            class="grid min-w-0 grid-cols-1 gap-3 transition-opacity duration-(--duration-base)"
            :class="{ 'opacity-60': loading }"
            :aria-busy="loading"
            data-analyst-board
        >
            <ResultsBlock
                :results="board.results"
                :minutes-under-productivity="false"
            />

            <div
                class="grid gap-3 lg:grid-cols-2 xl:grid-cols-[minmax(0,1.95fr)_minmax(15rem,0.95fr)_minmax(17rem,1.1fr)]"
            >
                <DeskCard
                    class="order-3 lg:col-span-2 xl:order-none xl:col-span-1"
                    title="Cumplimiento de meta diaria"
                    :icon="ChartNoAxesCombined"
                    hint="Procesadas contra la meta de cada día laborado; debajo, el cumplimiento del día. Toca un día para ver sus solicitudes."
                    data-daily-goal
                >
                    <template v-if="worked.length > 0" #actions>
                        <ul
                            class="flex items-center gap-3 text-xs font-semibold"
                            aria-hidden="true"
                        >
                            <li class="inline-flex items-center gap-1.5">
                                <span
                                    class="size-2.5 rounded-full bg-desk-lime"
                                />
                                Procesadas
                            </li>
                            <li
                                class="inline-flex items-center gap-1.5 text-desk-cyan-ink"
                            >
                                <span
                                    class="size-2.5 rounded-full bg-desk-cyan"
                                />
                                Meta
                            </li>
                        </ul>
                    </template>
                    <p
                        v-if="worked.length === 0"
                        class="flex flex-1 items-center justify-center py-10 text-sm text-muted-foreground"
                    >
                        Sin días laborados en este periodo.
                    </p>
                    <DailyGoalChart
                        v-else
                        class="flex flex-1 flex-col justify-end"
                        :days="worked"
                        @select="selectDay"
                    />
                </DeskCard>
                <DeskCard
                    class="order-1 xl:order-none"
                    :title="progressTitle"
                    :icon="Target"
                    accent="cyan"
                    hint="Procesadas contra la suma de las metas diarias del periodo; el cumplimiento nunca promedia porcentajes."
                >
                    <ProgressRing :goal="board.goal" :label="progressTitle" />
                </DeskCard>
                <DeskCard
                    class="order-2 xl:order-none"
                    title="Ritmo y nivel de servicio"
                    :icon="Gauge"
                    accent="amber"
                    hint="Horas netas trabajadas según la jornada y las incidencias autorizadas, tiempo de jornada por solicitud y cierres dentro del SLA."
                >
                    <RhythmCard
                        :results="board.results"
                        :times="board.times"
                        :flow="board.flow"
                    />
                </DeskCard>
            </div>

            <div
                class="grid gap-3 lg:grid-cols-2 2xl:grid-cols-[minmax(0,1.55fr)_minmax(0,1.05fr)_minmax(0,0.8fr)]"
            >
                <DeskCard
                    class="lg:col-span-2 2xl:col-span-1"
                    title="Detalle diario"
                    :icon="Table2"
                    hint="Cada cifra abre las solicitudes que la integran. El total coincide con las tarjetas superiores."
                    flush
                >
                    <DailyDetailTable
                        :days="board.days"
                        :goal="board.goal"
                        :results="board.results"
                    />
                </DeskCard>
                <DeskCard
                    title="Tiempos y estadística"
                    :icon="Clock4"
                    accent="cyan"
                    hint="La velocidad que percibe la sucursal frente al tiempo que realmente se dedica a cada expediente. Los promedios salen de las solicitudes con marcas de tiempo válidas."
                >
                    <TimesCard :times="board.times" />
                </DeskCard>
                <DeskCard
                    title="Calidad y flujo"
                    :icon="CircleCheckBig"
                    hint="Calidad de la producción y conciliación de entradas y salidas del periodo."
                >
                    <QualityCard :quality="board.quality" :flow="board.flow" />
                </DeskCard>
            </div>

            <CreditBreakdown :data="breakdown" />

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
