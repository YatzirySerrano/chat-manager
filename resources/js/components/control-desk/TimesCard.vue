<script setup lang="ts">
import type { ControlDeskTimes } from '@/types';
import { count, metricText } from './format';
import StatRow from './StatRow.vue';

/**
 * «Tiempos y estadística»: the speed the branch perceives (Lead Time),
 * the time really spent on a file (active attention), the queue, the long
 * tail (P90) and the dispersion. Averages come from the requests with
 * valid time marks.
 */
defineProps<{ times: ControlDeskTimes }>();
</script>

<template>
    <dl class="flex flex-1 flex-col justify-between" data-times>
        <StatRow
            label="Lead Time medio"
            :value="
                times.lead_time.value === null
                    ? null
                    : metricText(times.lead_time, 'minutes')
            "
            :reason="times.lead_time.reason"
            :hint="`De la recepción a la comunicación de la resolución, con esperas y pausas. Sobre ${count(times.evaluable)} solicitudes con marcas válidas.`"
        />
        <StatRow
            label="Atención activa"
            :value="
                times.active_attention.value === null
                    ? null
                    : metricText(times.active_attention, 'minutes')
            "
            :reason="times.active_attention.reason"
            hint="Minutos dedicados a revisar cada expediente, sin esperas ni pausas «Esperando información»."
        />
        <StatRow
            label="Tiempo en cola"
            :value="
                times.queue_time.value === null
                    ? null
                    : metricText(times.queue_time, 'minutes')
            "
            :reason="times.queue_time.reason"
            hint="De que la solicitud está lista a que la analista la toma."
        />
        <StatRow
            label="P90 Lead Time"
            :value="
                times.lead_time_p90.value === null
                    ? null
                    : metricText(times.lead_time_p90, 'minutes')
            "
            :reason="times.lead_time_p90.reason"
            hint="El 90 % de las solicitudes se resolvió en este tiempo o menos: la cola larga que la media esconde."
        />
        <StatRow
            label="Desv. estándar LT"
            :value="
                times.lead_time_stddev.value === null
                    ? null
                    : metricText(times.lead_time_stddev, 'minutes')
            "
            :reason="times.lead_time_stddev.reason"
            hint="Qué tanto se dispersan los tiempos respecto de su media: a mayor dispersión, menor consistencia."
        />
    </dl>
</template>
