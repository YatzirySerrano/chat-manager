<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ControlDeskAnalystRow } from '@/types';
import { count, percentFixed } from './format';

/**
 * «Cumplimiento por analista»: one bar per analyst against her own goal
 * (never a common one), lime from 100 %, red below; the name opens her
 * board with the same filters. Analysts without a goal go last.
 */
const props = defineProps<{
    analysts: ControlDeskAnalystRow[];
    analystHref: (id: number) => string;
}>();

const rows = computed(() =>
    [...props.analysts].sort(
        (a, b) =>
            Number(a.compliance.value === null) -
                Number(b.compliance.value === null) ||
            a.name.localeCompare(b.name, 'es'),
    ),
);

/** Scale of the bars: at least 120 %, so the 100 % mark sits inside. */
const scale = computed(() =>
    Math.max(120, ...props.analysts.map((row) => row.compliance.value ?? 0)),
);

function width(row: ControlDeskAnalystRow): number {
    return Math.min(100, ((row.compliance.value ?? 0) / scale.value) * 100);
}

const goalMark = computed(() => (100 / scale.value) * 100);
</script>

<template>
    <p
        v-if="rows.length === 0"
        class="flex flex-1 items-center justify-center py-6 text-sm text-muted-foreground"
    >
        Sin analistas en el filtro.
    </p>
    <ul
        v-else
        class="flex flex-1 flex-col justify-center gap-1"
        aria-label="Cumplimiento por analista"
        data-compliance-bars
    >
        <li
            v-for="row in rows"
            :key="row.id"
            class="grid grid-cols-[minmax(5.5rem,9rem)_minmax(0,1fr)_4.25rem] items-center gap-3 py-1"
            data-team-bar
        >
            <Link
                :href="analystHref(row.id)"
                class="min-w-0 truncate rounded-sm text-sm font-semibold text-foreground/80 outline-none hover:text-foreground hover:underline hover:underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring"
                :title="`Abrir el tablero de ${row.name}`"
            >
                {{ row.name }}
            </Link>
            <div class="relative h-3" aria-hidden="true">
                <span class="absolute inset-0 rounded-full bg-desk-track" />
                <span
                    v-if="(row.compliance.value ?? 0) > 0"
                    class="team-bar absolute inset-y-0 left-0 rounded-full"
                    :class="
                        (row.compliance.value ?? 0) >= 100
                            ? 'bg-desk-lime'
                            : 'bg-desk-red'
                    "
                    :style="{ width: `${width(row)}%`, minWidth: '4px' }"
                />
                <span
                    class="absolute -inset-y-1 w-px bg-foreground/35"
                    :style="{ left: `${goalMark}%` }"
                />
            </div>
            <span
                class="text-right text-sm font-bold tabular-nums"
                :class="
                    row.compliance.value === null
                        ? 'font-medium text-muted-foreground'
                        : row.compliance.value >= 100
                          ? 'text-foreground'
                          : 'text-desk-red-ink'
                "
            >
                {{
                    row.compliance.value === null
                        ? 'Sin meta'
                        : percentFixed(row.compliance.value, 1)
                }}
            </span>
            <span class="sr-only">
                {{ count(row.processed) }} procesadas de una meta de
                {{ count(row.goal) }}
            </span>
        </li>
    </ul>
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
