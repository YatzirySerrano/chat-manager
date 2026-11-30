<script setup lang="ts">
import {
    Activity,
    Gauge,
    ListOrdered,
    ShieldCheck,
    Sigma,
    Timer,
} from '@lucide/vue';
import { computed } from 'vue';
import type { ControlDeskTimes } from '@/types';
import type { DeskAccent } from './accents';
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

const slaAccent = computed<DeskAccent>(() => {
    const value = props.times.sla_closures.value;

    if (value === null) {
        return 'grey';
    }

    return value >= 100 ? 'lime' : value >= 90 ? 'amber' : 'red';
});
</script>

<template>
    <div class="flex flex-col gap-2">
        <div
            class="grid grid-cols-2 gap-2 sm:gap-3 lg:grid-cols-3 2xl:grid-cols-6"
        >
            <MetricCard
                accent="cyan"
                label="Lead Time medio"
                :sub="`${count(times.evaluable)} evaluables`"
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
                accent="lime"
                label="Atención activa"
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
                accent="grey"
                label="Tiempo en cola"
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
                accent="cyan"
                label="P90 Lead Time"
                :icon="Gauge"
                :value="
                    times.lead_time_p90.value === null
                        ? null
                        : metricText(times.lead_time_p90, 'minutes')
                "
                :reason="times.lead_time_p90.reason"
                hint="El 90 % de las solicitudes se resolvió en este tiempo o menos (percentil 90 por rango más cercano): muestra la cola larga que la media esconde."
            />
            <MetricCard
                accent="grey"
                label="Desv. estándar LT"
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
                :accent="slaAccent"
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
    </div>
</template>
