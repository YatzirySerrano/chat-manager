<script setup lang="ts">
import { computed } from 'vue';
import type {
    ControlDeskFlow,
    ControlDeskResults,
    ControlDeskTimes,
} from '@/types';
import { count, hours, metricText, minutes, percentFixed } from './format';
import StatRow from './StatRow.vue';

/**
 * «Ritmo y nivel de servicio» of an analyst: net hours worked and the
 * workday minutes per request, the closing SLA with its bar, and the
 * pending requests already out of the SLA.
 */
const props = defineProps<{
    results: ControlDeskResults;
    times: ControlDeskTimes;
    flow: ControlDeskFlow;
}>();

const sla = computed(() => props.times.sla_closures.value);
</script>

<template>
    <div class="flex flex-1 flex-col" data-rhythm>
        <div class="grid grid-cols-2 gap-3">
            <div class="min-w-0">
                <p
                    class="font-display leading-none font-bold tracking-tight whitespace-nowrap tabular-nums"
                    :class="
                        results.net_hours.value === null
                            ? 'text-base text-muted-foreground'
                            : 'text-[1.75rem] 2xl:text-[2rem]'
                    "
                >
                    {{
                        results.net_hours.value === null
                            ? metricText(results.net_hours, 'hours')
                            : hours(results.net_hours.value)
                    }}
                </p>
                <p class="mt-1.5 text-sm text-muted-foreground">horas netas</p>
            </div>
            <div
                class="min-w-0 text-right"
                title="Minutos netos ÷ procesadas: tiempo de jornada por solicitud, no el tiempo activo de revisión."
            >
                <p
                    class="font-display leading-none font-bold tracking-tight whitespace-nowrap tabular-nums"
                    :class="
                        results.minutes_per_request.value === null
                            ? 'text-base text-muted-foreground'
                            : 'text-[1.75rem] 2xl:text-[2rem]'
                    "
                >
                    {{
                        results.minutes_per_request.value === null
                            ? metricText(results.minutes_per_request, 'minutes')
                            : minutes(results.minutes_per_request.value)
                    }}
                </p>
                <p class="mt-1.5 text-sm text-muted-foreground">
                    por solicitud
                </p>
            </div>
        </div>

        <div class="mt-4 border-t pt-3" data-rhythm-sla>
            <div class="flex items-baseline justify-between gap-3">
                <p class="text-sm font-semibold">SLA de cierres</p>
                <p
                    class="font-display text-2xl font-bold tabular-nums"
                    :class="
                        sla === null
                            ? 'text-base font-medium text-muted-foreground'
                            : sla >= 90
                              ? 'text-desk-amber-ink'
                              : 'text-desk-red-ink'
                    "
                    :title="`Procesadas con Lead Time de hasta ${count(times.sla_minutes)} min ÷ procesadas con marcas válidas.`"
                >
                    {{
                        sla === null
                            ? metricText(times.sla_closures, 'percent')
                            : percentFixed(sla, 1)
                    }}
                </p>
            </div>
            <div
                class="mt-2 h-2.5 overflow-hidden rounded-full bg-desk-track"
                aria-hidden="true"
            >
                <div
                    v-if="sla !== null"
                    class="h-full rounded-full bg-desk-lime"
                    :style="{ width: `${Math.min(100, Math.max(0, sla))}%` }"
                />
            </div>
            <p class="mt-1.5 text-xs text-muted-foreground">
                Cierre en {{ count(times.sla_minutes) }} min o menos
            </p>
        </div>

        <dl class="mt-auto pt-2">
            <StatRow
                label="Pendientes fuera del SLA"
                :value="count(flow.out_of_sla_pending)"
                :tone="flow.out_of_sla_pending > 0 ? 'red' : 'default'"
                hint="Pendientes cuya antigüedad (desde la recepción) ya supera el SLA de cierre."
            />
        </dl>
    </div>
</template>
