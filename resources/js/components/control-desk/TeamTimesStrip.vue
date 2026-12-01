<script setup lang="ts">
import { Clock4 } from '@lucide/vue';
import { computed } from 'vue';
import type { ControlDeskQuality, ControlDeskTimes } from '@/types';
import { accentChip } from './accents';
import { metricText, percentFixed } from './format';
import InfoTip from './InfoTip.vue';

/**
 * Times and quality of the team in one slim row: what the official sheet
 * does not show elsewhere (SLA and FPY already sit in the team row of the
 * comparison).
 */
const props = defineProps<{
    times: ControlDeskTimes;
    quality: ControlDeskQuality;
}>();

const chips = computed(() => [
    {
        key: 'lead',
        label: 'Lead Time medio',
        value: metricText(props.times.lead_time, 'minutes'),
        missing: props.times.lead_time.value === null,
    },
    {
        key: 'active',
        label: 'Atención activa',
        value: metricText(props.times.active_attention, 'minutes'),
        missing: props.times.active_attention.value === null,
    },
    {
        key: 'queue',
        label: 'Tiempo en cola',
        value: metricText(props.times.queue_time, 'minutes'),
        missing: props.times.queue_time.value === null,
    },
    {
        key: 'p90',
        label: 'P90 Lead Time',
        value: metricText(props.times.lead_time_p90, 'minutes'),
        missing: props.times.lead_time_p90.value === null,
    },
    {
        key: 'reprocess',
        label: 'Reprocesos',
        value:
            props.quality.reprocess_pct.value === null
                ? metricText(props.quality.reprocess_pct, 'percent')
                : percentFixed(props.quality.reprocess_pct.value, 1),
        missing: props.quality.reprocess_pct.value === null,
    },
]);
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-2xl border bg-card px-4 py-3 shadow-(--shadow-control) sm:px-5 lg:flex-row lg:items-center lg:gap-6"
        aria-label="Tiempos y calidad del equipo"
        data-team-times
    >
        <div class="flex shrink-0 items-center gap-2.5">
            <span
                class="inline-flex size-8 items-center justify-center rounded-lg"
                :class="accentChip('cyan')"
                aria-hidden="true"
            >
                <Clock4 class="size-[1.0625rem]" />
            </span>
            <h2 class="text-[0.8125rem] font-bold tracking-[0.04em] uppercase">
                Tiempos y calidad
            </h2>
            <InfoTip
                text="Lead Time: de la recepción a la resolución, con esperas. Atención activa: minutos dedicados a cada expediente. Cola: de que está lista a que se toma. P90: el 90 % se resolvió en ese tiempo o menos. Reprocesos: procesadas que repitieron una revisión."
                label="Acerca de tiempos y calidad"
            />
        </div>
        <dl class="grid flex-1 grid-cols-2 gap-2 sm:grid-cols-5">
            <div
                v-for="chip in chips"
                :key="chip.key"
                class="flex min-w-0 flex-col gap-0.5 rounded-lg bg-surface-sunken px-3 py-1.5"
            >
                <dt class="truncate text-xs text-muted-foreground">
                    {{ chip.label }}
                </dt>
                <dd
                    class="text-[0.9375rem] font-bold tabular-nums"
                    :class="chip.missing && 'font-medium text-muted-foreground'"
                >
                    {{ chip.value }}
                </dd>
            </div>
        </dl>
    </section>
</template>
