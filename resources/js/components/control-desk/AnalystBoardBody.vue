<script setup lang="ts">
import SurfaceCard from '@/components/SurfaceCard.vue';
import { computed } from 'vue';
import type { AnalystBoard, ControlDeskFilters } from '@/types';
import DailyDetailTable from './DailyDetailTable.vue';
import DailyGoalCard from './DailyGoalCard.vue';
import DeskSection from './DeskSection.vue';
import FindingsPanel from './FindingsPanel.vue';
import GoalRing from './GoalRing.vue';
import QualityFlowBlock from './QualityFlowBlock.vue';
import ResultsBlock from './ResultsBlock.vue';
import TimesBlock from './TimesBlock.vue';
import { boardQuery } from './useBoard';
import WorkPaceBlock from './WorkPaceBlock.vue';

/**
 * Blocks of the individual board, in the order of the requirement:
 * results, daily goal, work pace, daily detail, times, quality and flow,
 * and the findings with their action plan.
 */
const props = defineProps<{
    board: AnalystBoard;
    filters: ControlDeskFilters;
    loading: boolean;
}>();

/** Board and period the new findings belong to. */
const findingsContext = computed(() => ({
    scope: 'analyst',
    user_id: props.board.analyst.id,
    ...boardQuery({ ...props.filters, analyst: null }),
}));
</script>

<template>
    <div
        class="flex flex-col gap-(--section-gap) transition-opacity duration-(--duration-base)"
        :class="{ 'opacity-60': loading }"
        :aria-busy="loading"
        data-analyst-board
    >
        <DeskSection
            title="Resultados generales"
            description="Solicitudes concluidas con autorización, rechazo o cancelación en el periodo. Toca una cifra para ver sus solicitudes."
        >
            <ResultsBlock :results="board.results" />
        </DeskSection>

        <DeskSection
            title="Cumplimiento de la meta diaria"
            description="Las metas diarias se suman para la meta del periodo; el cumplimiento nunca promedia porcentajes."
        >
            <div
                class="grid gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]"
            >
                <DailyGoalCard :days="board.days" />
                <div
                    class="flex flex-col justify-center gap-3 rounded-xl border bg-card p-4 shadow-(--shadow-control) sm:p-5"
                >
                    <p class="text-sm font-semibold">Avance del periodo</p>
                    <GoalRing :goal="board.goal" />
                </div>
            </div>
        </DeskSection>

        <DeskSection
            title="Ritmo de trabajo"
            description="Base de la productividad y de comparaciones justas entre jornadas distintas."
        >
            <WorkPaceBlock :results="board.results" />
        </DeskSection>

        <DeskSection
            title="Detalle diario"
            description="El total coincide con las tarjetas superiores. Cada cifra abre las solicitudes que la integran."
        >
            <SurfaceCard>
                <DailyDetailTable
                    :days="board.days"
                    :goal="board.goal"
                    :results="board.results"
                />
            </SurfaceCard>
        </DeskSection>

        <DeskSection
            title="Tiempos y estadística"
            description="La velocidad que percibe la sucursal frente al tiempo que realmente se dedica a cada expediente."
        >
            <TimesBlock :times="board.times" />
        </DeskSection>

        <DeskSection
            title="Calidad y flujo de solicitudes"
            description="Calidad de la producción y conciliación de entradas y salidas del periodo."
        >
            <QualityFlowBlock :quality="board.quality" :flow="board.flow" />
        </DeskSection>

        <DeskSection
            title="Hallazgos y plan de acción"
            description="Lo encontrado en el periodo, la acción a seguir, quién la atiende y la fecha compromiso."
        >
            <FindingsPanel
                :findings="board.findings"
                :can-edit="board.can.edit_findings"
                :context="findingsContext"
            />
        </DeskSection>
    </div>
</template>
