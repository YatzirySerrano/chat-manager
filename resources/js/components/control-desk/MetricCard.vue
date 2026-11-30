<script setup lang="ts">
import type { LucideIcon } from '@lucide/vue';
import { ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import { NumberTicker } from '@/components/ui/number-ticker';
import type { ControlDeskReason } from '@/types';
import type { DeskAccent } from './accents';
import { accentBorder, accentChip } from './accents';
import { reasonHint, reasonLabel } from './format';
import InfoTip from './InfoTip.vue';

/**
 * A figure of the boards: icon chip and label, a big value, an optional
 * small sublabel; the helper text lives in an «i» next to the label. With
 * `accent` the card takes the thick colored left border of the official
 * sheets. When `drill` is set the whole card opens the requests behind
 * the figure (a stretched button, so the «i» stays its own control). A missing value shows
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
        accent?: DeskAccent;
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
        accent: undefined,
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
    <div
        class="group/metric relative flex min-w-0 flex-col items-start gap-1 rounded-xl border bg-card text-left shadow-(--shadow-control)"
        :class="[
            hero ? 'p-4 sm:p-5' : 'p-3.5 sm:p-4',
            accent && accentBorder(accent),
            drill &&
                'transition-[border-color,box-shadow] duration-(--duration-fast) hover:shadow-hover',
        ]"
        data-control-metric
    >
        <button
            v-if="drill"
            type="button"
            class="absolute inset-0 z-0 cursor-pointer rounded-xl outline-none focus-visible:ring-2 focus-visible:ring-ring"
            :aria-label="`${label}: ${missing ? reasonLabel(reason) : (value ?? count)}. ${drillLabel ?? 'Ver las solicitudes'}`"
            data-metric-drill
            @click="emit('drill')"
        />
        <span
            class="pointer-events-none relative flex w-full min-w-0 items-center gap-2 text-[0.8125rem] font-semibold text-muted-foreground"
        >
            <span
                v-if="icon && accent"
                class="inline-flex size-7 shrink-0 items-center justify-center rounded-lg"
                :class="accentChip(accent)"
                aria-hidden="true"
            >
                <component :is="icon" class="size-4" />
            </span>
            <component
                :is="icon"
                v-else-if="icon"
                class="size-3.5 shrink-0"
                :class="toneClass"
                aria-hidden="true"
            />
            <span class="min-w-0 flex-1 truncate">{{ label }}</span>
            <span v-if="hint" class="pointer-events-auto relative z-10">
                <InfoTip :text="hint" :label="`Acerca de ${label}`" />
            </span>
            <ChevronRight
                v-if="drill"
                class="size-3.5 shrink-0 opacity-0 transition-opacity duration-(--duration-fast) group-focus-within/metric:opacity-100 group-hover/metric:opacity-100 pointer-coarse:opacity-60"
                aria-hidden="true"
            />
        </span>

        <span
            v-if="!missing"
            class="pointer-events-none relative font-display font-bold tracking-tight tabular-nums"
            :class="[
                hero
                    ? 'text-[2.5rem] leading-[1.05] sm:text-5xl'
                    : 'text-[1.75rem] leading-9',
                tone !== 'default' ? toneClass : '',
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
            class="pointer-events-none relative py-1.5 text-sm font-medium text-muted-foreground"
            :title="reasonHint(reason)"
            data-metric-missing
        >
            {{ reasonLabel(reason) }}
        </span>

        <span
            v-if="sub"
            class="pointer-events-none relative text-xs font-medium text-pretty text-muted-foreground tabular-nums"
            >{{ sub }}</span
        >
        <div v-if="$slots.default" class="relative w-full">
            <slot />
        </div>
    </div>
</template>
