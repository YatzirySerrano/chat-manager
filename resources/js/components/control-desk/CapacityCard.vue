<script setup lang="ts">
import type { TeamBoard } from '@/types';
import { useDrill } from './drill';
import { count, hours, metricText } from './format';
import StatRow from './StatRow.vue';

/**
 * «Capacidad y control»: how many analysts reach their own goal (over
 * those with a valid goal), then demand, pending, overdue, Takt Time and
 * available hours of the team.
 */
defineProps<{
    capacity: TeamBoard['capacity'];
    flow: TeamBoard['flow'];
}>();

const drill = useDrill();
</script>

<template>
    <div class="flex flex-1 flex-col" data-capacity>
        <p
            class="font-display text-[2.5rem] leading-none font-bold tracking-tight tabular-nums"
            data-team-in-goal
        >
            <template v-if="capacity.analysts_evaluable > 0">
                {{ count(capacity.analysts_in_goal) }} de
                {{ count(capacity.analysts_evaluable) }}
            </template>
            <span v-else class="text-xl text-muted-foreground">No aplica</span>
        </p>
        <p class="mt-1.5 text-sm text-muted-foreground">
            {{
                capacity.analysts_evaluable > 0
                    ? 'analistas alcanzan su meta'
                    : 'sin analistas con meta en el periodo'
            }}
        </p>
        <dl class="mt-3 flex flex-1 flex-col justify-between border-t pt-1">
            <StatRow
                label="Demanda"
                :value="count(capacity.demand)"
                hint="Solicitudes nuevas del periodo; no se confunden con las procesadas."
                :drill="drill !== null"
                @drill="drill?.('received', 'Solicitudes recibidas')"
            />
            <StatRow
                label="Pendientes"
                :value="count(flow.final_pending)"
                :drill="drill !== null"
                @drill="drill?.('final_pending', 'Pendientes finales')"
            />
            <StatRow
                label="Vencidas SLA"
                :value="count(flow.out_of_sla_pending)"
                :tone="flow.out_of_sla_pending > 0 ? 'red' : 'default'"
                hint="Pendientes cuya antigüedad (desde la recepción) ya supera el SLA de cierre."
            />
            <StatRow
                label="Takt Time"
                :value="
                    capacity.takt_minutes.value === null
                        ? null
                        : metricText(capacity.takt_minutes, 'minutes')
                "
                :reason="capacity.takt_minutes.reason"
                tone="teal"
                hint="Minutos de apertura ÷ recibidas: el equipo, en conjunto, necesita resolver una solicitud cada ese tiempo."
            />
            <StatRow
                label="Horas disponibles"
                :value="
                    capacity.available_hours.value === null
                        ? null
                        : hours(capacity.available_hours.value)
                "
                :reason="capacity.available_hours.reason"
                hint="Horas-persona netas disponibles de todas las analistas."
            />
        </dl>
    </div>
</template>
