<script setup lang="ts">
import { computed } from 'vue';
import type { ControlDeskResults } from '@/types';
import { count, outcomeColor, percent } from './format';

/**
 * 100 % bar of the processed requests split by outcome (authorized,
 * rejected, cancelled), with a legend that carries the figures, so the
 * shares never rely on color alone.
 */
const props = defineProps<{ results: ControlDeskResults }>();

const segments = computed(
    () =>
        [
            {
                key: 'approved',
                label: 'Autorizadas',
                value: props.results.approved,
                pct: props.results.approved_pct.value,
                color: outcomeColor.approved,
            },
            {
                key: 'rejected',
                label: 'Rechazadas',
                value: props.results.rejected,
                pct: props.results.rejected_pct.value,
                color: outcomeColor.rejected,
            },
            {
                key: 'cancelled',
                label: 'Canceladas',
                value: props.results.cancelled,
                pct: props.results.cancelled_pct.value,
                color: outcomeColor.cancelled,
            },
        ] as const,
);

const total = computed(() => props.results.processed);

const description = computed(() =>
    total.value === 0
        ? 'Sin solicitudes procesadas'
        : segments.value
              .map(
                  (segment) =>
                      `${segment.label}: ${count(segment.value)} (${segment.pct === null ? 'No aplica' : percent(segment.pct)})`,
              )
              .join(', '),
);
</script>

<template>
    <div class="flex w-full flex-col gap-2" data-outcome-bar>
        <div
            class="flex h-2.5 w-full gap-0.5 overflow-hidden rounded-full bg-[color-mix(in_oklch,var(--muted-foreground)_12%,transparent)]"
            role="img"
            :aria-label="description"
        >
            <template v-if="total > 0">
                <span
                    v-for="segment in segments"
                    v-show="segment.value > 0"
                    :key="segment.key"
                    class="outcome-grow h-full"
                    :style="{
                        flexGrow: segment.value,
                        flexBasis: 0,
                        minWidth: '3px',
                        backgroundColor: segment.color,
                    }"
                />
            </template>
        </div>
        <ul
            class="flex flex-wrap gap-x-3 gap-y-1 text-xs text-muted-foreground"
            aria-hidden="true"
        >
            <li
                v-for="segment in segments"
                :key="segment.key"
                class="inline-flex items-center gap-1.5"
            >
                <span
                    class="size-2 rounded-[3px]"
                    :style="{ backgroundColor: segment.color }"
                />
                <span class="text-foreground">{{ segment.label }}</span>
                <span class="tabular-nums">{{
                    segment.pct === null ? '—' : percent(segment.pct)
                }}</span>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.outcome-grow {
    transform-origin: left center;
    animation: outcome-grow var(--duration-panel) var(--ease-out-quint)
        backwards;
}

@keyframes outcome-grow {
    from {
        transform: scaleX(0);
    }
}
</style>
