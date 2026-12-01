<script setup lang="ts">
import { onClickOutside, useElementSize } from '@vueuse/core';
import { computed, ref, useTemplateRef } from 'vue';
import ChartTooltip from '@/components/charts/ChartTooltip.vue';
import type { ChartTooltipRow } from '@/components/charts/types';
import type { ControlDeskDayRow } from '@/types';
import { count, longDay, percent, percentFixed, shortDay } from './format';

/**
 * Processed against the goal for each worked day, as in the official
 * sheet: two bars per day (processed lime, goal cyan) with their values on
 * top, the day under them and a compliance pill (lime from 100 %, red
 * below). Each day is a button that opens its requests. With many days the
 * chart keeps a readable width and scrolls inside its card.
 */
const props = defineProps<{ days: ControlDeskDayRow[] }>();

const emit = defineEmits<{ select: [day: ControlDeskDayRow] }>();

const root = useTemplateRef<HTMLElement>('root');
const { width: measured } = useElementSize(root);

const slot = 56;
const height = 250;
const pad = { top: 24, right: 6, bottom: 58, left: 30 };

const width = computed(() =>
    Math.max(
        Math.round(measured.value || 600),
        pad.left + pad.right + props.days.length * slot,
    ),
);
const plotHeight = height - pad.top - pad.bottom;
const band = computed(
    () => (width.value - pad.left - pad.right) / Math.max(1, props.days.length),
);
const barWidth = computed(() => Math.min(34, (band.value - 18) / 2));

const top = computed(() => {
    const largest = Math.max(
        1,
        ...props.days.flatMap((day) => [day.processed, day.goal]),
    );
    const raw = largest / 2;
    const magnitude = 10 ** Math.floor(Math.log10(Math.max(1, raw)));
    const step =
        ([1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10].find(
            (factor) => factor * magnitude >= raw,
        ) ?? 10) * magnitude;

    return Math.max(2, step * 2);
});

const ticks = computed(() => [0, 1, 2].map((i) => (top.value / 2) * i));

function y(value: number): number {
    return pad.top + plotHeight - (value / top.value) * plotHeight;
}

function center(index: number): number {
    return pad.left + band.value * index + band.value / 2;
}

const groups = computed(() =>
    props.days.map((day, index) => {
        const value = day.compliance.value;

        return {
            day,
            index,
            cx: center(index),
            processedX: center(index) - barWidth.value - 2,
            goalX: center(index) + 2,
            processedY: y(day.processed),
            goalY: y(day.goal),
            good: value !== null && value >= 100,
            pill:
                value === null
                    ? '—'
                    : percentFixed(value, value % 1 === 0 ? 0 : 1),
            missing: value === null,
        };
    }),
);

const pillWidth = computed(() => Math.min(band.value - 8, 64));

const active = ref<number | null>(null);
const anchor = ref({ x: 0, y: 0 });

function show(index: number): void {
    active.value = index;
    const group = groups.value[index];
    const scroller = root.value;

    if (!group || !scroller) {
        return;
    }

    anchor.value = {
        x: group.cx - scroller.scrollLeft,
        y: Math.min(group.processedY, group.goalY) - 8,
    };
}

onClickOutside(root, () => (active.value = null));

const readout = computed<{ title: string; rows: ChartTooltipRow[] } | null>(
    () => {
        const group = active.value === null ? null : groups.value[active.value];

        if (!group) {
            return null;
        }

        return {
            title: longDay(group.day.date),
            rows: [
                {
                    key: 'processed',
                    name: 'procesadas',
                    value: count(group.day.processed),
                    color: 'var(--desk-lime)',
                    shape: 'square',
                },
                {
                    key: 'goal',
                    name: 'meta',
                    value: count(group.day.goal),
                    color: 'var(--desk-cyan)',
                    shape: 'square',
                },
                {
                    key: 'compliance',
                    name: 'cumplimiento',
                    value:
                        group.day.compliance.value === null
                            ? 'No aplica'
                            : percent(group.day.compliance.value),
                    color: group.good ? 'var(--desk-lime)' : 'var(--desk-red)',
                    shape: 'line',
                },
            ],
        };
    },
);

function dayLabel(day: ControlDeskDayRow): string {
    return `${longDay(day.date)}: ${count(day.processed)} procesadas de una meta de ${count(day.goal)}${day.compliance.value === null ? '' : `, ${percent(day.compliance.value)}`}. Ver las solicitudes`;
}
</script>

<template>
    <div class="relative" data-daily-goal-chart>
        <div ref="root" class="overflow-x-auto overscroll-x-contain pb-1">
            <svg
                :viewBox="`0 0 ${width} ${height}`"
                :width="width"
                :height="height"
                class="block"
                role="group"
                aria-label="Procesadas contra la meta por día"
            >
                <g aria-hidden="true">
                    <template v-for="tick in ticks" :key="tick">
                        <line
                            :x1="pad.left"
                            :x2="width - pad.right"
                            :y1="y(tick)"
                            :y2="y(tick)"
                            stroke="var(--chart-grid)"
                        />
                        <text
                            :x="pad.left - 8"
                            :y="y(tick)"
                            text-anchor="end"
                            dominant-baseline="middle"
                            class="fill-muted-foreground text-[11px] tabular-nums"
                        >
                            {{ count(tick) }}
                        </text>
                    </template>
                </g>

                <g
                    v-for="group in groups"
                    :key="group.day.date"
                    role="button"
                    tabindex="0"
                    class="cursor-pointer outline-none [&:focus-visible>rect.hit]:stroke-ring"
                    :aria-label="dayLabel(group.day)"
                    @pointerenter="show(group.index)"
                    @pointerleave="active = null"
                    @focus="show(group.index)"
                    @blur="active = null"
                    @click="emit('select', group.day)"
                    @keydown.enter.prevent="emit('select', group.day)"
                    @keydown.space.prevent="emit('select', group.day)"
                >
                    <rect
                        class="hit"
                        :x="group.cx - band / 2 + 2"
                        :y="pad.top - 20"
                        :width="Math.max(0, band - 4)"
                        :height="plotHeight + 20 + pad.bottom - 4"
                        rx="8"
                        :fill="
                            active === group.index
                                ? 'color-mix(in oklch, var(--muted) 70%, transparent)'
                                : 'transparent'
                        "
                        stroke="transparent"
                        stroke-width="2"
                    />
                    <rect
                        v-if="group.day.processed > 0"
                        class="day-bar"
                        :style="{ '--i': Math.min(group.index, 14) }"
                        :x="group.processedX"
                        :y="group.processedY"
                        :width="barWidth"
                        :height="Math.max(2, y(0) - group.processedY)"
                        rx="3"
                        fill="var(--desk-lime)"
                    />
                    <rect
                        v-if="group.day.goal > 0"
                        class="day-bar"
                        :style="{ '--i': Math.min(group.index, 14) }"
                        :x="group.goalX"
                        :y="group.goalY"
                        :width="barWidth"
                        :height="Math.max(2, y(0) - group.goalY)"
                        rx="3"
                        fill="var(--desk-cyan)"
                    />
                    <text
                        :x="group.processedX + barWidth / 2"
                        :y="group.processedY - 6"
                        text-anchor="middle"
                        class="fill-foreground text-[12px] font-bold tabular-nums"
                        aria-hidden="true"
                    >
                        {{ count(group.day.processed) }}
                    </text>
                    <text
                        v-if="group.day.goal > 0"
                        :x="group.goalX + barWidth / 2"
                        :y="group.goalY - 6"
                        text-anchor="middle"
                        class="fill-foreground text-[12px] font-bold tabular-nums"
                        aria-hidden="true"
                    >
                        {{ count(group.day.goal) }}
                    </text>
                    <text
                        :x="group.cx"
                        :y="y(0) + 17"
                        text-anchor="middle"
                        class="fill-foreground text-[12px] font-semibold"
                        aria-hidden="true"
                    >
                        {{ shortDay(group.day.date) }}
                    </text>
                    <rect
                        :x="group.cx - pillWidth / 2"
                        :y="y(0) + 27"
                        :width="pillWidth"
                        height="22"
                        rx="11"
                        :fill="
                            group.missing
                                ? 'var(--desk-grey-soft)'
                                : group.good
                                  ? 'var(--desk-lime-soft)'
                                  : 'var(--desk-red-soft)'
                        "
                        aria-hidden="true"
                    />
                    <text
                        :x="group.cx"
                        :y="y(0) + 42"
                        text-anchor="middle"
                        class="text-[11.5px] font-bold tabular-nums"
                        :fill="
                            group.missing
                                ? 'var(--desk-grey-ink)'
                                : group.good
                                  ? 'var(--desk-lime-ink)'
                                  : 'var(--desk-red-ink)'
                        "
                        aria-hidden="true"
                    >
                        {{ group.pill }}
                    </text>
                </g>
            </svg>
        </div>

        <ChartTooltip
            v-if="readout && active !== null"
            :title="readout.title"
            :rows="readout.rows"
            :x="anchor.x"
            :y="Math.max(0, anchor.y - 96)"
            :container-width="measured || width"
            side="center"
        />
    </div>
</template>

<style scoped>
.day-bar {
    transform-box: fill-box;
    transform-origin: bottom;
    animation: day-grow var(--duration-panel) var(--ease-out-quint) backwards;
    animation-delay: calc(var(--i, 0) * var(--stagger));
}

@keyframes day-grow {
    from {
        transform: scaleY(0);
    }
}
</style>
