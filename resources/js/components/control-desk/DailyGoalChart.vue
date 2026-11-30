<script setup lang="ts">
import { onClickOutside, useElementSize } from '@vueuse/core';
import { computed, ref, useTemplateRef } from 'vue';
import ChartTooltip from '@/components/charts/ChartTooltip.vue';
import type { ChartTooltipRow } from '@/components/charts/types';
import type { ControlDeskDayRow } from '@/types';
import { complianceTone, count, longDay, percent, toneColor } from './format';

/**
 * Processed against the goal for each worked day: a bar per day colored by
 * its compliance (green ≥ 100 %, amber 90–99.9 %, red < 90 %), the goal as
 * a light column behind it with a mark at its height, and the compliance
 * under each day. Bars are buttons: they open the requests of that day.
 * With many days the chart keeps a readable width and scrolls inside its
 * card.
 */
const props = defineProps<{ days: ControlDeskDayRow[] }>();

const emit = defineEmits<{ select: [day: ControlDeskDayRow] }>();

const root = useTemplateRef<HTMLElement>('root');
const { width: measured } = useElementSize(root);

const slot = 46;
const height = 236;
const pad = { top: 22, right: 8, bottom: 44, left: 34 };

const width = computed(() =>
    Math.max(
        Math.round(measured.value || 600),
        pad.left + pad.right + props.days.length * slot,
    ),
);
const plotWidth = computed(() => width.value - pad.left - pad.right);
const plotHeight = height - pad.top - pad.bottom;
const band = computed(() => plotWidth.value / Math.max(1, props.days.length));
const barWidth = computed(() => Math.min(34, band.value * 0.56));

const top = computed(() => {
    const largest = Math.max(
        1,
        ...props.days.flatMap((day) => [day.processed, day.goal]),
    );
    const raw = largest / 4;
    const magnitude = 10 ** Math.floor(Math.log10(Math.max(1, raw)));
    const step =
        ([1, 2, 5, 10].find((factor) => factor * magnitude >= raw) ?? 10) *
        magnitude;

    return Math.max(4, step * 4);
});

const ticks = computed(() => [0, 1, 2, 3, 4].map((i) => (top.value / 4) * i));

function y(value: number): number {
    return pad.top + plotHeight - (value / top.value) * plotHeight;
}

function center(index: number): number {
    return pad.left + band.value * index + band.value / 2;
}

const bars = computed(() =>
    props.days.map((day, index) => {
        const tone = complianceTone(day.compliance.value);

        return {
            day,
            index,
            x: center(index) - barWidth.value / 2,
            cx: center(index),
            y: y(day.processed),
            height: Math.max(
                day.processed > 0 ? 2 : 0,
                y(0) - y(day.processed),
            ),
            goalY: y(day.goal),
            color: toneColor[tone],
            tone,
        };
    }),
);

const active = ref<number | null>(null);
const anchor = ref({ x: 0, y: 0 });

function show(index: number): void {
    active.value = index;
    const bar = bars.value[index];
    const scroller = root.value;

    if (!bar || !scroller) {
        return;
    }

    anchor.value = {
        x: bar.cx - scroller.scrollLeft,
        y: Math.min(bar.y, bar.goalY) - 8,
    };
}

onClickOutside(root, () => (active.value = null));

const readout = computed<{ title: string; rows: ChartTooltipRow[] } | null>(
    () => {
        const bar = active.value === null ? null : bars.value[active.value];

        if (!bar) {
            return null;
        }

        return {
            title: longDay(bar.day.date),
            rows: [
                {
                    key: 'processed',
                    name: 'procesadas',
                    value: count(bar.day.processed),
                    color: bar.color,
                    shape: 'square',
                },
                {
                    key: 'goal',
                    name: 'meta',
                    value: count(bar.day.goal),
                    color: 'var(--muted-foreground)',
                    shape: 'dashed',
                },
                {
                    key: 'compliance',
                    name: 'cumplimiento',
                    value:
                        bar.day.compliance.value === null
                            ? 'No aplica'
                            : percent(bar.day.compliance.value),
                    color: bar.color,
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
                            :stroke-dasharray="tick === 0 ? undefined : '3 4'"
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
                    v-for="bar in bars"
                    :key="bar.day.date"
                    role="button"
                    tabindex="0"
                    class="cursor-pointer outline-none [&:focus-visible>rect.hit]:stroke-ring"
                    :aria-label="dayLabel(bar.day)"
                    @pointerenter="show(bar.index)"
                    @pointerleave="active = null"
                    @focus="show(bar.index)"
                    @blur="active = null"
                    @click="emit('select', bar.day)"
                    @keydown.enter.prevent="emit('select', bar.day)"
                    @keydown.space.prevent="emit('select', bar.day)"
                >
                    <rect
                        class="hit"
                        :x="bar.cx - band / 2 + 2"
                        :y="pad.top - 16"
                        :width="Math.max(0, band - 4)"
                        :height="plotHeight + 16 + 40"
                        rx="6"
                        :fill="
                            active === bar.index
                                ? 'color-mix(in oklch, var(--muted) 70%, transparent)'
                                : 'transparent'
                        "
                        stroke="transparent"
                        stroke-width="2"
                    />
                    <!-- Goal: light column with a mark at its height. -->
                    <rect
                        v-if="bar.day.goal > 0"
                        :x="bar.x - 3"
                        :y="bar.goalY"
                        :width="barWidth + 6"
                        :height="Math.max(0, y(0) - bar.goalY)"
                        rx="4"
                        fill="color-mix(in oklch, var(--muted-foreground) 10%, transparent)"
                    />
                    <rect
                        v-if="bar.height > 0"
                        class="day-bar"
                        :style="{ '--i': Math.min(bar.index, 14) }"
                        :x="bar.x"
                        :y="bar.y"
                        :width="barWidth"
                        :height="bar.height"
                        rx="4"
                        :fill="bar.color"
                    />
                    <line
                        v-if="bar.day.goal > 0"
                        :x1="bar.x - 6"
                        :x2="bar.x + barWidth + 6"
                        :y1="bar.goalY"
                        :y2="bar.goalY"
                        stroke="var(--foreground)"
                        stroke-width="2"
                        stroke-dasharray="4 3"
                        stroke-linecap="round"
                    />
                    <text
                        :x="bar.cx"
                        :y="Math.min(bar.y, bar.goalY) - 6"
                        text-anchor="middle"
                        class="fill-foreground text-[11px] font-semibold tabular-nums"
                        aria-hidden="true"
                    >
                        {{ count(bar.day.processed) }}
                    </text>
                    <text
                        :x="bar.cx"
                        :y="y(0) + 16"
                        text-anchor="middle"
                        class="fill-muted-foreground text-[11px]"
                        aria-hidden="true"
                    >
                        {{ bar.day.label }}
                    </text>
                    <text
                        :x="bar.cx"
                        :y="y(0) + 32"
                        text-anchor="middle"
                        class="text-[11px] font-semibold tabular-nums"
                        :fill="bar.color"
                        aria-hidden="true"
                    >
                        {{
                            bar.day.compliance.value === null
                                ? '—'
                                : percent(bar.day.compliance.value).replace(
                                      ' %',
                                      '%',
                                  )
                        }}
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
