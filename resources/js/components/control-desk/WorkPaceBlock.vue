<script setup lang="ts">
import { Clock4, Gauge, Hourglass } from '@lucide/vue';
import type { ControlDeskResults } from '@/types';
import { decimal, hours, minutes } from './format';
import MetricCard from './MetricCard.vue';

/** «Ritmo de trabajo»: net hours, workday minutes per request and productivity. */
defineProps<{ results: ControlDeskResults }>();
</script>

<template>
    <div class="grid grid-cols-1 gap-2 sm:grid-cols-3 sm:gap-3">
        <MetricCard
            accent="grey"
            label="Horas netas"
            :icon="Clock4"
            :value="
                results.net_hours.value === null
                    ? null
                    : hours(results.net_hours.value)
            "
            :reason="results.net_hours.reason"
            hint="Horas efectivamente trabajadas según la jornada y las incidencias autorizadas."
        />
        <MetricCard
            accent="cyan"
            label="Tiempo prom. por solicitud"
            :icon="Hourglass"
            :value="
                results.minutes_per_request.value === null
                    ? null
                    : minutes(results.minutes_per_request.value)
            "
            :reason="results.minutes_per_request.reason"
            hint="Minutos netos ÷ procesadas. Es tiempo de jornada por unidad, no el tiempo activo de revisión."
        />
        <MetricCard
            accent="amber"
            tone="warning"
            label="Productividad"
            :icon="Gauge"
            :value="
                results.productivity.value === null
                    ? null
                    : `${decimal(results.productivity.value)} sol/h`
            "
            :reason="results.productivity.reason"
            hint="Solicitudes procesadas por hora neta trabajada."
        />
    </div>
</template>
