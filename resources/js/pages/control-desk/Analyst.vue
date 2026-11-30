<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { UsersRound } from '@lucide/vue';
import { computed } from 'vue';
import AnalystBoardBody from '@/components/control-desk/AnalystBoardBody.vue';
import ControlDeskToolbar from '@/components/control-desk/ControlDeskToolbar.vue';
import { provideDrill } from '@/components/control-desk/drill';
import { updatedText } from '@/components/control-desk/format';
import DrillDownSheet from '@/components/control-desk/DrillDownSheet.vue';
import { boardQuery, useBoard } from '@/components/control-desk/useBoard';
import ExportMenu from '@/components/ExportMenu.vue';
import PageHeader from '@/components/PageHeader.vue';
import { Button } from '@/components/ui/button';
import {
    analyst as analystRoute,
    index as controlDeskIndex,
    mine as mineRoute,
    team as teamRoute,
} from '@/routes/control-desk';
import type {
    AnalystBoard,
    ControlDeskFilterOptions,
    ControlDeskFilters,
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

const teamHref = computed(() =>
    teamRoute.url({ query: boardQuery({ ...props.filters, analyst: null }) }),
);
</script>

<template>
    <Head :title="`Mesa de control · ${board.analyst.name}`" />

    <div class="page-shell">
        <PageHeader
            help="mesa-de-control"
            :title="board.analyst.name"
            :description="`Tablero individual de Mesa de Control · ${updatedText(board.period)}`"
        >
            <template #actions>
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

        <AnalystBoardBody
            :board="board"
            :filters="filters"
            :loading="loading"
        />

        <DrillDownSheet
            v-model:open="drill.open"
            :metric="drill.metric"
            :title="drill.title"
            :filters="drillFilters"
            :period-label="board.period.label"
        />
    </div>
</template>
