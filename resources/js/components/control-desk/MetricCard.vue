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

/** Long figures («$4,868,600») shrink with the card so they never overflow it. */
const sizeClass = computed(() => {
    if (props.hero) {
        return 'text-[2.5rem] leading-[1.05] sm:text-5xl';
    }

    const length = (props.value ?? String(props.count ?? '')).length;

    return length >= 9
        ? 'text-[min(1.875rem,max(1.125rem,15.5cqi))] leading-tight'
        : 'text-[min(2.25rem,max(1.5rem,23cqi))] leading-tight';
});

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
        class="group/metric @container relative flex h-full min-w-0 flex-col items-start gap-1.5 rounded-2xl border bg-card text-left shadow-(--shadow-control)"
        :class="[
            hero ? 'p-4 sm:p-5' : 'px-3 py-3 sm:py-3.5 2xl:px-4',
            accent && accentBorder(accent),
            drill &&
                'transition-[border-color,box-shadow] duration-(--duration-fast) hover:shadow-hover',
        ]"
        data-control-metric
    >
        <button
            v-if="drill"
            type="button"
            class="absolute inset-0 z-0 cursor-pointer rounded-2xl outline-none focus-visible:ring-2 focus-visible:ring-ring"
            :aria-label="`${label}: ${missing ? reasonLabel(reason) : (value ?? count)}. ${drillLabel ?? 'Ver las solicitudes'}`"
            data-metric-drill
            @click="emit('drill')"
        />
        <span
            class="pointer-events-none relative flex w-full min-w-0 items-center gap-1.5 text-[0.625rem] font-bold tracking-[0.04em] text-muted-foreground uppercase @[10rem]:gap-2 @[10rem]:text-[0.6875rem]"
        >
            <span
                v-if="icon && accent"
                class="inline-flex size-[1.375rem] shrink-0 items-center justify-center rounded-md @[10rem]:size-7 @[10rem]:rounded-lg"
                :class="accentChip(accent)"
                aria-hidden="true"
            >
                <component :is="icon" class="size-3.5 @[10rem]:size-4" />
            </span>
            <component
                :is="icon"
                v-else-if="icon"
                class="size-3.5 shrink-0"
                :class="toneClass"
                aria-hidden="true"
            />
            <span class="min-w-0 flex-1 truncate" :title="label">{{
                label
            }}</span>
            <ChevronRight
                v-if="drill"
                class="size-3.5 shrink-0 opacity-0 transition-opacity duration-(--duration-fast) group-focus-within/metric:opacity-100 group-hover/metric:opacity-100 pointer-coarse:opacity-60"
                aria-hidden="true"
            />
        </span>

        <span
            v-if="!missing"
            class="pointer-events-none relative max-w-full font-display font-bold tracking-tight whitespace-nowrap tabular-nums"
            :class="[sizeClass, tone !== 'default' ? toneClass : '']"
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
            v-if="sub || hint"
            class="pointer-events-none relative flex w-full min-w-0 items-center gap-1 text-xs font-medium text-muted-foreground tabular-nums"
        >
            <span class="min-w-0 truncate">{{ sub }}</span>
            <span v-if="hint" class="pointer-events-auto relative z-10">
                <InfoTip :text="hint" :label="`Acerca de ${label}`" />
            </span>
        </span>
        <div v-if="$slots.default" class="relative w-full">
            <slot />
        </div>
    </div>
</template>
