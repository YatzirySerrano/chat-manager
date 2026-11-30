<script setup lang="ts">
import { computed } from 'vue';
import type { ControlDeskGoal } from '@/types';
import {
    complianceTone,
    count,
    percent,
    reasonLabel,
    signed,
    toneColor,
    toneText,
} from './format';

/**
 * Circular progress of the period: processed against the sum of the daily
 * goals, the compliance in the middle and the gap underneath (positive =
 * surplus, negative = shortfall). Above 100 % the ring closes and a second
 * lap shows the surplus.
 */
const props = withDefaults(
    defineProps<{ goal: ControlDeskGoal; label?: string }>(),
    { label: 'Avance del periodo' },
);

const size = 168;
const stroke = 14;
const radius = (size - stroke) / 2;
const circumference = 2 * Math.PI * radius;

const value = computed(() => props.goal.compliance.value);
const tone = computed(() => complianceTone(value.value));

const firstLap = computed(() =>
    value.value === null ? 0 : Math.min(100, Math.max(0, value.value)) / 100,
);
const surplusLap = computed(() =>
    value.value === null || value.value <= 100
        ? 0
        : Math.min(100, value.value - 100) / 100,
);

const description = computed(() =>
    value.value === null
        ? `${props.label}: ${count(props.goal.processed)} procesadas, sin meta registrada (${reasonLabel(props.goal.compliance.reason)})`
        : `${props.label}: ${count(props.goal.processed)} de ${count(props.goal.goal)} solicitudes, ${percent(value.value)} de cumplimiento`,
);
</script>

<template>
    <div
        class="flex flex-col items-center gap-3 sm:flex-row sm:items-center sm:gap-5"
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
                    stroke="color-mix(in oklch, var(--muted-foreground) 14%, transparent)"
                    :stroke-width="stroke"
                />
                <circle
                    v-if="firstLap > 0"
                    class="ring-arc"
                    :cx="size / 2"
                    :cy="size / 2"
                    :r="radius"
                    fill="none"
                    :stroke="toneColor[tone]"
                    :stroke-width="stroke"
                    stroke-linecap="round"
                    :stroke-dasharray="`${circumference * firstLap} ${circumference}`"
                />
                <circle
                    v-if="surplusLap > 0"
                    class="ring-arc"
                    :cx="size / 2"
                    :cy="size / 2"
                    :r="radius - stroke / 2 - 4"
                    fill="none"
                    :stroke="`color-mix(in oklch, ${toneColor[tone]} 45%, transparent)`"
                    :stroke-width="5"
                    stroke-linecap="round"
                    :stroke-dasharray="`${2 * Math.PI * (radius - stroke / 2 - 4) * surplusLap} ${circumference}`"
                />
            </svg>
            <div
                class="absolute inset-0 flex flex-col items-center justify-center text-center"
                aria-hidden="true"
            >
                <span
                    class="font-display text-[1.75rem] leading-none font-semibold tracking-tight tabular-nums"
                    :class="toneText[tone]"
                >
                    {{ value === null ? '—' : percent(value) }}
                </span>
                <span class="mt-1 text-xs text-muted-foreground tabular-nums"
                    >{{ count(goal.processed) }} / {{ count(goal.goal) }}</span
                >
            </div>
        </div>

        <dl
            class="grid w-full min-w-0 grid-cols-3 gap-2 text-center sm:w-auto sm:grid-cols-1 sm:gap-2.5 sm:text-left"
        >
            <div class="min-w-0">
                <dt class="text-xs text-muted-foreground">Procesadas</dt>
                <dd class="font-display text-lg font-semibold tabular-nums">
                    {{ count(goal.processed) }}
                </dd>
            </div>
            <div class="min-w-0">
                <dt class="text-xs text-muted-foreground">Meta</dt>
                <dd class="font-display text-lg font-semibold tabular-nums">
                    {{ goal.goal > 0 ? count(goal.goal) : 'Sin meta' }}
                </dd>
            </div>
            <div class="min-w-0">
                <dt class="text-xs text-muted-foreground">Brecha</dt>
                <dd
                    class="font-display text-lg font-semibold tabular-nums"
                    :class="
                        goal.gap === null
                            ? 'text-muted-foreground'
                            : goal.gap >= 0
                              ? 'text-success'
                              : 'text-destructive'
                    "
                >
                    {{ goal.gap === null ? 'No aplica' : signed(goal.gap) }}
                    <span
                        v-if="goal.gap !== null && goal.gap !== 0"
                        class="block font-sans text-xs font-normal text-muted-foreground"
                        >{{ goal.gap > 0 ? 'excedente' : 'faltante' }}</span
                    >
                </dd>
            </div>
        </dl>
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
