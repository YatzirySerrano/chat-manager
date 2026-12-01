<script setup lang="ts">
import { computed } from 'vue';
import type { ControlDeskGoal } from '@/types';
import { count, percent, reasonLabel } from './format';

/**
 * «Avance»: the ring of processed against the sum of the goals, the
 * processed count inside it, the compliance under it and the gap as a pill
 * (shortfall amber, surplus lime). Above 100 % a thin second lap shows the
 * surplus. Without a goal it says so instead of drawing a fake ring.
 */
const props = defineProps<{ goal: ControlDeskGoal; label: string }>();

const size = 176;
const stroke = 20;
const radius = (size - stroke) / 2;
const circumference = 2 * Math.PI * radius;
const innerRadius = radius - stroke / 2 - 5;

const value = computed(() => props.goal.compliance.value);
const firstLap = computed(() =>
    value.value === null ? 0 : Math.min(100, Math.max(0, value.value)) / 100,
);
const surplusLap = computed(() =>
    value.value === null || value.value <= 100
        ? 0
        : Math.min(100, value.value - 100) / 100,
);

const gapText = computed(() => {
    const gap = props.goal.gap;

    if (gap === null || gap === 0) {
        return gap === 0 ? 'Meta exacta' : null;
    }

    const noun = Math.abs(gap) === 1 ? 'solicitud' : 'solicitudes';

    return gap < 0
        ? `Brecha −${count(Math.abs(gap))} ${noun}`
        : `Excedente +${count(gap)} ${noun}`;
});

const description = computed(() =>
    value.value === null
        ? `${props.label}: ${count(props.goal.processed)} procesadas, sin meta registrada`
        : `${props.label}: ${count(props.goal.processed)} de ${count(props.goal.goal)} solicitudes, ${percent(value.value)} de cumplimiento`,
);
</script>

<template>
    <div
        class="flex flex-1 flex-col items-center justify-center gap-3"
        data-goal-ring
    >
        <div
            class="relative shrink-0"
            :style="{ width: `${size}px`, height: `${size}px` }"
        >
            <svg
                :viewBox="`0 0 ${size} ${size}`"
                :width="size"
                :height="size"
                role="img"
                :aria-label="description"
                class="-rotate-90"
            >
                <circle
                    :cx="size / 2"
                    :cy="size / 2"
                    :r="radius"
                    fill="none"
                    stroke="var(--desk-track)"
                    :stroke-width="stroke"
                />
                <circle
                    v-if="firstLap > 0"
                    class="ring-arc"
                    :cx="size / 2"
                    :cy="size / 2"
                    :r="radius"
                    fill="none"
                    stroke="var(--desk-ring)"
                    :stroke-width="stroke"
                    :stroke-linecap="firstLap >= 1 ? 'butt' : 'round'"
                    :stroke-dasharray="`${circumference * firstLap} ${circumference}`"
                />
                <circle
                    v-if="surplusLap > 0"
                    class="ring-arc"
                    :cx="size / 2"
                    :cy="size / 2"
                    :r="innerRadius"
                    fill="none"
                    stroke="var(--desk-lime)"
                    :stroke-width="5"
                    stroke-linecap="round"
                    :stroke-dasharray="`${2 * Math.PI * innerRadius * surplusLap} ${2 * Math.PI * innerRadius}`"
                />
            </svg>
            <div
                class="absolute inset-0 flex flex-col items-center justify-center text-center"
                aria-hidden="true"
            >
                <span
                    class="font-display text-[2.625rem] leading-none font-bold tracking-tight tabular-nums"
                    >{{ count(goal.processed) }}</span
                >
                <span class="mt-1.5 text-xs text-muted-foreground tabular-nums">
                    {{
                        goal.goal > 0
                            ? `de ${count(goal.goal)} solicitudes`
                            : 'sin meta'
                    }}
                </span>
            </div>
        </div>
        <p
            class="font-display text-[2rem] leading-none font-bold tracking-tight tabular-nums"
            :class="value === null && 'text-xl text-muted-foreground'"
            data-goal-compliance
        >
            {{
                value === null
                    ? reasonLabel(goal.compliance.reason)
                    : percent(value).replace(' %', '%')
            }}
        </p>
        <p
            v-if="gapText"
            class="rounded-full px-3.5 py-1 text-[0.6875rem] font-bold tracking-[0.06em] uppercase tabular-nums"
            :class="
                (goal.gap ?? 0) < 0
                    ? 'bg-desk-amber-soft text-desk-amber-ink'
                    : 'bg-desk-lime-soft text-desk-lime-ink'
            "
            data-goal-gap
        >
            {{ gapText }}
        </p>
    </div>
</template>

<style scoped>
.ring-arc {
    animation: ring-draw var(--duration-slow) var(--ease-out-quint) backwards;
}

@keyframes ring-draw {
    from {
        stroke-dashoffset: 120;
        opacity: 0;
    }
}
</style>
