<script setup lang="ts">
import {
    AlarmClock,
    Clock4,
    Hourglass,
    Inbox,
    Metronome,
    UsersRound,
} from '@lucide/vue';
import type { TeamBoard } from '@/types';
import { useDrill } from './drill';
import { count, hours, metricText } from './format';
import MetricCard from './MetricCard.vue';

/**
 * «Capacidad y control»: analysts at goal (over those with a valid goal),
 * demand against output, the available person-hours and the Takt Time of
 * the team.
 */
defineProps<{
    capacity: TeamBoard['capacity'];
    processed: number;
    flow?: TeamBoard['flow'];
}>();

const drill = useDrill();
</script>

<template>
    <div class="grid grid-cols-2 gap-2 sm:gap-3 lg:grid-cols-3 2xl:grid-cols-6">
        <MetricCard
            accent="lime"
            label="Analistas en meta"
            :icon="UsersRound"
            :value="
                capacity.analysts_evaluable > 0
                    ? `${count(capacity.analysts_in_goal)} de ${count(capacity.analysts_evaluable)}`
                    : null
            "
            reason="not_applicable"
            hint="Con cumplimiento de 100 % o más, sobre las analistas con meta válida."
        />
        <MetricCard
            accent="cyan"
            label="Demanda"
            :icon="Inbox"
            :count="capacity.demand"
            :sub="`${count(processed)} procesadas`"
            hint="Solicitudes nuevas del periodo; no se confunden con las procesadas."
            :drill="drill !== null"
            @drill="drill?.('received', 'Solicitudes recibidas')"
        />
        <MetricCard
            accent="grey"
            label="Horas disponibles"
            :icon="Clock4"
            :value="
                capacity.available_hours.value === null
                    ? null
                    : hours(capacity.available_hours.value)
            "
            :reason="capacity.available_hours.reason"
            hint="Horas-persona netas disponibles de todas las analistas (distintas de las trabajadas)."
        />
        <MetricCard
            accent="cyan"
            label="Takt Time"
            :icon="Metronome"
            :value="
                capacity.takt_minutes.value === null
                    ? null
                    : metricText(capacity.takt_minutes, 'minutes')
            "
            :reason="capacity.takt_minutes.reason"
            hint="Minutos de apertura ÷ recibidas: el equipo, en conjunto, necesita resolver una solicitud cada ese tiempo. No es el ritmo de cada analista."
        />
        <template v-if="flow">
            <MetricCard
                accent="amber"
                label="Pendientes"
                :icon="Hourglass"
                :count="flow.final_pending"
                hint="Solicitudes abiertas al cierre del periodo (o ahora, si sigue abierto)."
                :drill="drill !== null"
                @drill="drill?.('final_pending', 'Pendientes finales')"
            />
            <MetricCard
                :accent="flow.out_of_sla_pending > 0 ? 'red' : 'lime'"
                :tone="flow.out_of_sla_pending > 0 ? 'destructive' : 'default'"
                label="Vencidas SLA"
                :icon="AlarmClock"
                :count="flow.out_of_sla_pending"
                hint="Pendientes cuya antigüedad (desde la recepción) ya supera el SLA de cierre."
            />
        </template>
    </div>
</template>
