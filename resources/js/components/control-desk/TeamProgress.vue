<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ControlDeskAnalystRow, ControlDeskGoal } from '@/types';
import {
    complianceTone,
    count,
    percent,
    signed,
    toneColor,
    toneText,
} from './format';
import GoalRing from './GoalRing.vue';

/**
 * «Avance del equipo»: the ring with the sum of processed requests against
 * the sum of individual goals, and one bar per analyst against her own goal
 * (never a common goal), colored by compliance, with her gap. Below, who
 * reached the goal and who did not, by name.
 */
const props = defineProps<{
    goal: ControlDeskGoal;
    analysts: ControlDeskAnalystRow[];
    /** Link to the board of an analyst with the same filters. */
    analystHref: (id: number) => string;
}>();

const evaluable = computed(() => props.analysts.filter((row) => row.goal > 0));
const met = computed(() =>
    evaluable.value.filter((row) => row.meets_goal === true),
);
const missed = computed(() =>
    evaluable.value.filter((row) => row.meets_goal !== true),
);
const withoutGoal = computed(() =>
    props.analysts.filter((row) => row.goal <= 0),
);

const sorted = computed(() =>
    [...props.analysts].sort(
        (a, b) =>
            (b.compliance.value ?? -1) - (a.compliance.value ?? -1) ||
            b.processed - a.processed ||
            a.name.localeCompare(b.name, 'es'),
    ),
);

/** Scale of the bars: at least 100 %, so the goal mark always fits. */
const scale = computed(() =>
    Math.max(120, ...props.analysts.map((row) => row.compliance.value ?? 0)),
);

function width(row: ControlDeskAnalystRow): number {
    return Math.min(100, ((row.compliance.value ?? 0) / scale.value) * 100);
}

const goalMark = computed(() => (100 / scale.value) * 100);

function names(rows: ControlDeskAnalystRow[]): string {
    return rows.map((row) => row.name).join(', ');
}
</script>

<template>
    <div class="grid gap-3 lg:grid-cols-[minmax(0,20rem)_minmax(0,1fr)]">
        <div
            class="flex flex-col justify-center gap-3 rounded-xl border bg-card p-4 shadow-(--shadow-control) sm:p-5"
        >
            <p class="text-[0.8125rem] font-medium text-muted-foreground">
                Avance del equipo
            </p>
            <GoalRing :goal="goal" label="Avance del equipo" />
        </div>

        <div
            class="flex min-w-0 flex-col gap-3 rounded-xl border bg-card p-4 shadow-(--shadow-control) sm:p-5"
        >
            <div
                class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1"
            >
                <p
                    class="font-display text-base font-semibold"
                    data-team-in-goal
                >
                    <template v-if="evaluable.length > 0">
                        {{ count(met.length) }} de {{ count(evaluable.length) }}
                        {{
                            evaluable.length === 1
                                ? 'analista alcanzó'
                                : 'analistas alcanzaron'
                        }}
                        su meta
                    </template>
                    <template v-else
                        >Sin analistas con meta en este periodo</template
                    >
                </p>
                <p
                    class="flex items-center gap-1.5 text-xs text-muted-foreground"
                >
                    <span
                        class="w-3 border-t-2 border-dashed border-foreground/70"
                        aria-hidden="true"
                    />
                    Meta (100 %)
                </p>
            </div>

            <ul
                class="flex flex-col gap-1"
                aria-label="Cumplimiento por analista"
            >
                <li
                    v-for="row in sorted"
                    :key="row.id"
                    class="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 rounded-md px-1.5 py-1.5 sm:grid-cols-[minmax(7rem,12rem)_minmax(0,1fr)_7.5rem]"
                    data-team-bar
                >
                    <Link
                        :href="analystHref(row.id)"
                        class="min-w-0 truncate rounded-sm text-sm font-medium underline decoration-border underline-offset-4 hover:decoration-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        :title="`Abrir el tablero de ${row.name}`"
                    >
                        {{ row.name }}
                    </Link>
                    <span class="text-right text-xs tabular-nums sm:order-last">
                        <span
                            class="font-semibold"
                            :class="
                                toneText[complianceTone(row.compliance.value)]
                            "
                        >
                            {{
                                row.compliance.value === null
                                    ? 'Sin meta'
                                    : percent(row.compliance.value)
                            }}
                        </span>
                        <span
                            v-if="row.gap !== null"
                            class="ml-1.5"
                            :class="
                                row.gap >= 0
                                    ? 'text-success'
                                    : 'text-destructive'
                            "
                            :title="row.gap >= 0 ? 'Excedente' : 'Faltante'"
                        >
                            {{ signed(row.gap) }}
                        </span>
                    </span>
                    <div
                        class="relative col-span-2 h-3 sm:col-span-1"
                        aria-hidden="true"
                    >
                        <span
                            class="absolute inset-0 rounded-full bg-[color-mix(in_oklch,var(--muted-foreground)_10%,transparent)]"
                        />
                        <span
                            v-if="(row.compliance.value ?? 0) > 0"
                            class="team-bar absolute inset-y-0 left-0 rounded-full"
                            :style="{
                                width: `${width(row)}%`,
                                minWidth: '3px',
                                backgroundColor:
                                    toneColor[
                                        complianceTone(row.compliance.value)
                                    ],
                            }"
                        />
                        <span
                            class="absolute -inset-y-1 w-0 border-l-2 border-dashed border-foreground/70"
                            :style="{ left: `${goalMark}%` }"
                        />
                    </div>
                    <span class="sr-only">
                        {{ count(row.processed) }} procesadas de una meta de
                        {{ count(row.goal) }}
                    </span>
                </li>
            </ul>

            <div
                v-if="evaluable.length > 0"
                class="grid gap-2 border-t border-dashed pt-3 text-xs sm:grid-cols-2"
            >
                <p class="text-pretty">
                    <span class="font-semibold text-success"
                        >Alcanzaron su meta ({{ count(met.length) }}):</span
                    >
                    {{ met.length > 0 ? names(met) : 'nadie todavía' }}
                </p>
                <p class="text-pretty">
                    <span class="font-semibold text-destructive"
                        >Por debajo de su meta ({{
                            count(missed.length)
                        }}):</span
                    >
                    {{ missed.length > 0 ? names(missed) : 'nadie' }}
                </p>
                <p
                    v-if="withoutGoal.length > 0"
                    class="text-muted-foreground sm:col-span-2"
                >
                    Sin meta en el periodo (no cuentan en el total):
                    {{ names(withoutGoal) }}
                </p>
            </div>
        </div>
    </div>
</template>

<style scoped>
.team-bar {
    transform-origin: left center;
    animation: team-grow var(--duration-panel) var(--ease-out-quint) backwards;
}

@keyframes team-grow {
    from {
        transform: scaleX(0);
    }
}
</style>
