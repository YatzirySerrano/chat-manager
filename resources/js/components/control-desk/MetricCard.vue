<script setup lang="ts">
import type { LucideIcon } from '@lucide/vue';
import { ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import { NumberTicker } from '@/components/ui/number-ticker';
import type { ControlDeskReason } from '@/types';
import { reasonHint, reasonLabel } from './format';

/**
 * A figure of the boards: label, value in the display face, an optional
 * secondary line and helper text. When `drill` is set the whole card is a
 * button that opens the requests behind the figure. A missing value shows
 * its reason («No aplica» / «No disponible»), never a fake zero.
 *
 * `count` animates an integer; any other value comes already formatted.
 */
const props = withDefaults(
    defineProps<{
        label: string;
        /** Formatted value, or null when the figure is missing. */
        value?: string | null;
        /** Integer that counts up (takes precedence over `value`). */
        count?: number | null;
        reason?: ControlDeskReason;
        sub?: string;
        hint?: string;
        icon?: LucideIcon;
        tone?: 'default' | 'success' | 'warning' | 'destructive';
        /** Prominent card (the main figure of a block). */
        hero?: boolean;
        drill?: boolean;
        drillLabel?: string;
    }>(),
    {
        value: undefined,
        count: undefined,
        reason: null,
        sub: undefined,
        hint: undefined,
        icon: undefined,
        tone: 'default',
        hero: false,
        drill: false,
        drillLabel: undefined,
    },
);

const emit = defineEmits<{ drill: [] }>();

const missing = computed(
    () =>
        (props.count === undefined || props.count === null) &&
        (props.value === undefined || props.value === null),
);

const toneClass = computed(
    () =>
        ({
            default: 'text-muted-foreground',
            success: 'text-success',
            warning: 'text-warning',
            destructive: 'text-destructive',
        })[props.tone],
);
</script>

<template>
    <component
        :is="drill ? 'button' : 'div'"
        :type="drill ? 'button' : undefined"
        class="group/metric relative flex min-w-0 flex-col items-start gap-1 rounded-xl border bg-card text-left shadow-(--shadow-control)"
        :class="[
            hero ? 'p-4 sm:p-5' : 'p-4',
            drill &&
                'cursor-pointer transition-[border-color,box-shadow] duration-(--duration-fast) outline-none hover:border-[color-mix(in_oklch,var(--primary)_40%,var(--border))] hover:shadow-hover focus-visible:ring-2 focus-visible:ring-ring',
        ]"
        :aria-label="
            drill
                ? `${label}: ${missing ? reasonLabel(reason) : (value ?? count)}. ${drillLabel ?? 'Ver las solicitudes'}`
                : undefined
        "
        data-control-metric
        @click="drill ? emit('drill') : undefined"
    >
        <span
            class="flex w-full min-w-0 items-start gap-1.5 text-[0.8125rem] font-medium text-muted-foreground"
        >
            <component
                :is="icon"
                v-if="icon"
                class="mt-px size-3.5 shrink-0"
                :class="toneClass"
                aria-hidden="true"
            />
            <span class="min-w-0 flex-1 text-pretty">{{ label }}</span>
            <ChevronRight
                v-if="drill"
                class="size-3.5 shrink-0 opacity-0 transition-opacity duration-(--duration-fast) group-hover/metric:opacity-100 group-focus-visible/metric:opacity-100 pointer-coarse:opacity-60"
                aria-hidden="true"
            />
        </span>

        <span
            v-if="!missing"
            class="font-display font-semibold tracking-tight tabular-nums"
            :class="[
                hero
                    ? 'text-[2.5rem] leading-[1.05] sm:text-5xl'
                    : 'text-[1.625rem] leading-8',
                tone !== 'default' && !hero ? toneClass : '',
            ]"
            data-metric-value
        >
            <NumberTicker
                v-if="count !== undefined && count !== null"
                :value="count"
            />
            <template v-else>{{ value }}</template>
        </span>
        <span
            v-else
            class="py-1 text-sm font-medium text-muted-foreground"
            :title="reasonHint(reason)"
            data-metric-missing
        >
            {{ reasonLabel(reason) }}
        </span>

        <span
            v-if="sub"
            class="text-xs font-medium text-pretty text-foreground/80 tabular-nums"
            >{{ sub }}</span
        >
        <slot />
        <span v-if="hint" class="text-xs text-pretty text-muted-foreground">{{
            hint
        }}</span>
    </component>
</template>
