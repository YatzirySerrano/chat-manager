<script setup lang="ts">
import { Activity, ListOrdered, ShieldCheck, Sigma, Timer } from '@lucide/vue';
import { computed } from 'vue';
import type { ControlDeskTimes } from '@/types';
import { complianceTone, count, metricText } from './format';
import MetricCard from './MetricCard.vue';

/**
 * «Tiempos y estadística»: the speed the branch perceives (Lead Time) apart
 * from the time the analyst really spends on a file (active attention),
 * with the queue time, the dispersion and the closing SLA. Every average
 * comes from the requests with valid time marks (`evaluable`).
 */
const props = defineProps<{ times: ControlDeskTimes }>();

const slaTone = computed(() => {
    const tone = complianceTone(props.times.sla_closures.value);

    return tone === 'muted' ? 'default' : tone;
});
</script>

<template>
    <div class="flex flex-col gap-2">
        <div
            class="grid grid-cols-1 gap-2 sm:grid-cols-2 sm:gap-3 xl:grid-cols-5"
        >
            <MetricCard
                label="Lead Time medio"
                :icon="Timer"
                :value="
                    times.lead_time.value === null
                        ? null
                        : metricText(times.lead_time, 'minutes')
                "
                :reason="times.lead_time.reason"
                hint="De la recepción a la comunicación de la resolución. Incluye esperas y pausas: lo que tarda la sucursal en recibir respuesta."
            />
            <MetricCard
                label="Atención activa media"
                :icon="Activity"
                :value="
                    times.active_attention.value === null
                        ? null
                        : metricText(times.active_attention, 'minutes')
                "
                :reason="times.active_attention.reason"
                hint="Minutos dedicados a revisar cada expediente, sin esperas ni pausas «Esperando información»."
            />
            <MetricCard
                label="Tiempo en cola medio"
                :icon="ListOrdered"
                :value="
                    times.queue_time.value === null
                        ? null
                        : metricText(times.queue_time, 'minutes')
                "
                :reason="times.queue_time.reason"
                hint="De que la solicitud está lista a que la analista la toma. Detecta acumulaciones antes de la revisión."
            />
            <MetricCard
                label="Desviación estándar del Lead Time"
                :icon="Sigma"
                :value="
                    times.lead_time_stddev.value === null
                        ? null
                        : metricText(times.lead_time_stddev, 'minutes')
                "
                :reason="times.lead_time_stddev.reason"
                hint="Qué tanto se dispersan los tiempos respecto de su media: a mayor dispersión, menor consistencia."
            />
            <MetricCard
                label="SLA de cierres"
                :icon="ShieldCheck"
                :tone="slaTone"
                :value="
                    times.sla_closures.value === null
                        ? null
                        : metricText(times.sla_closures, 'percent')
                "
                :reason="times.sla_closures.reason"
                :hint="`Procesadas con Lead Time de hasta ${count(times.sla_minutes)} min ÷ procesadas con marcas válidas.`"
            />
        </div>
        <p class="text-xs text-muted-foreground">
            Calculado sobre {{ count(times.evaluable) }}
            {{
                times.evaluable === 1
                    ? 'solicitud evaluable'
                    : 'solicitudes evaluables'
            }}
            (con marcas de tiempo válidas).
        </p>
    </div>
</template>
