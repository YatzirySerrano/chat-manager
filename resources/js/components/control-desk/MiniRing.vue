<script setup lang="ts">
import { computed } from 'vue';

/**
 * A small progress ring (FPY, SLA…): the arc covers the value up to 100 %
 * in the accent color; the text in the middle is given already formatted.
 */
const props = withDefaults(
    defineProps<{
        value: number | null;
        text: string;
        color?: string;
        size?: number;
    }>(),
    { color: 'var(--desk-lime-ink)', size: 76 },
);

const radius = 15.5;
const circumference = 2 * Math.PI * radius;
const dash = computed(
    () => (circumference * Math.max(0, Math.min(100, props.value ?? 0))) / 100,
);
</script>

<template>
    <div
        class="relative shrink-0"
        :style="{ width: `${size}px`, height: `${size}px` }"
    >
        <svg
            viewBox="0 0 36 36"
            class="size-full -rotate-90"
            aria-hidden="true"
        >
            <circle
                cx="18"
                cy="18"
                :r="radius"
                fill="none"
                stroke="var(--desk-grey-soft)"
                stroke-width="3.5"
            />
            <circle
                v-if="value !== null && value > 0"
                cx="18"
                cy="18"
                :r="radius"
                fill="none"
                :stroke="color"
                stroke-width="3.5"
                stroke-linecap="round"
                :stroke-dasharray="`${dash} ${circumference}`"
            />
        </svg>
        <span
            class="absolute inset-0 flex items-center justify-center font-display text-sm font-bold tabular-nums"
            >{{ text }}</span
        >
    </div>
</template>
