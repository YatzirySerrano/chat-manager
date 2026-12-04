<script setup lang="ts">
import { Clock4, ExternalLink } from '@lucide/vue';
import { computed } from 'vue';
import type { ControlDeskQuality, ControlDeskTimes } from '@/types';
import { accentChip } from './accents';
import { useDrill } from './drill';
import { count, metricText, percentFixed } from './format';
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
        label: 'Con retro',
        value:
            props.quality.feedback_pct.value === null
                ? metricText(props.quality.feedback_pct, 'percent')
                : percentFixed(props.quality.feedback_pct.value, 1),
        missing: props.quality.feedback_pct.value === null,
    },
]);

const drill = useDrill();

/*
 * Retroalimentación as links: each opens the requests behind it (folio with
 * its link to the conversation, cliente and gestor).
 */
const feedbackLinks = computed(() => [
    {
        key: 'first_pass' as const,
        label: 'A la primera',
        title: 'FPY · Calidad a la primera',
        count: props.quality.first_pass,
    },
    ...props.quality.feedback_distribution
        .filter((bucket) => bucket.key !== 'first_pass')
        .map((bucket) => ({
            key: bucket.key,
            label: bucket.label.replace(/^Con /, ''),
            title: `Solicitudes ${bucket.label.toLowerCase()}`,
            count: bucket.count,
        })),
]);
</script>

<template>
    <section
        class="flex flex-col gap-3 rounded-xl border bg-card px-4 py-2.5 xl:flex-row xl:items-center xl:gap-6"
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
            <h2 class="text-sm font-semibold">
                Tiempos y calidad
            </h2>
            <InfoTip
                text="Lead Time: de la recepción a la resolución, con esperas. Atención activa: minutos dedicados a cada expediente. Cola: de que está lista a que se toma. P90: el 90 % se resolvió en ese tiempo o menos. Con retro: procesadas que se tuvieron que volver a trabajar, según lo confirmado al completarlas."
                label="Acerca de tiempos y calidad"
            />
        </div>
        <dl class="grid flex-1 grid-cols-2 gap-2 sm:grid-cols-5">
            <div
                v-for="chip in chips"
                :key="chip.key"
                class="flex min-w-0 flex-col gap-0.5 rounded-lg bg-surface-sunken px-3 py-1.5"
            >
                <dt class="text-xs whitespace-nowrap text-muted-foreground">
                    {{ chip.label }}
                </dt>
                <dd
                    class="text-[0.9375rem] font-bold whitespace-nowrap tabular-nums"
                    :class="chip.missing && 'font-medium text-muted-foreground'"
                >
                    {{ chip.value }}
                </dd>
            </div>
        </dl>
    </section>
    <section
        class="flex flex-wrap items-center gap-2 rounded-xl border bg-card px-4 py-2.5"
        aria-label="Retroalimentación: ver las solicitudes"
        data-team-feedback
    >
        <h2 class="mr-1 text-sm font-semibold">Retroalimentación</h2>
        <span class="mr-2 text-xs text-muted-foreground"
            >Clic para ver folio, cliente y gestor</span
        >
        <button
            v-for="link in feedbackLinks"
            :key="link.key"
            type="button"
            class="inline-flex h-8 items-center gap-1.5 rounded-full border px-3 text-sm font-semibold transition outline-none hover:border-[#1E6672]/50 hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-45"
            :class="
                link.key === 'first_pass'
                    ? 'text-success'
                    : 'text-desk-amber-ink'
            "
            :disabled="drill === null || link.count === 0"
            :data-feedback-link="link.key"
            @click="drill?.(link.key, link.title)"
        >
            <span class="tabular-nums">{{ count(link.count) }}</span>
            <span class="font-medium text-foreground">{{ link.label }}</span>
            <ExternalLink
                class="size-3 text-muted-foreground"
                aria-hidden="true"
            />
        </button>
        <button
            type="button"
            class="ml-auto inline-flex h-8 items-center gap-1.5 rounded-full bg-[#1E6672] px-3.5 text-sm font-semibold text-white outline-none hover:bg-[#1E6672]/90 focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-45"
            :disabled="drill === null || quality.with_feedback === 0"
            data-feedback-link="feedback"
            @click="drill?.('feedback', 'Solicitudes con retro')"
        >
            Ver todas con retro ({{ count(quality.with_feedback) }})
        </button>
    </section>
</template>
