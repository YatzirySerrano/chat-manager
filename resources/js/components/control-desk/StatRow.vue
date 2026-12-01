<script setup lang="ts">
import { ChevronRight } from '@lucide/vue';
import type { ControlDeskReason } from '@/types';
import { reasonHint, reasonLabel } from './format';
import InfoTip from './InfoTip.vue';

/**
 * A label / value line of a board card («Demanda 680», «Lead Time medio
 * 32 min»). With `drill` the whole line opens the requests behind it. A
 * missing value shows its reason, never a fake zero.
 */
withDefaults(
    defineProps<{
        label: string;
        value: string | null;
        reason?: ControlDeskReason;
        tone?: 'default' | 'red' | 'teal' | 'amber' | 'lime';
        hint?: string;
        drill?: boolean;
    }>(),
    {
        reason: 'not_available',
        tone: 'default',
        hint: undefined,
        drill: false,
    },
);

const emit = defineEmits<{ drill: [] }>();

const toneClass = {
    default: 'text-foreground',
    red: 'text-desk-red-ink',
    teal: 'text-desk-cyan-ink',
    amber: 'text-desk-amber-ink',
    lime: 'text-desk-lime-ink',
} as const;
</script>

<template>
    <div
        class="group/stat relative flex min-h-10 items-center justify-between gap-3 border-b border-dashed border-border/80 py-1.5 last:border-b-0"
        data-stat-row
    >
        <button
            v-if="drill"
            type="button"
            class="absolute -inset-x-2 inset-y-0 cursor-pointer rounded-md outline-none hover:bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring"
            :aria-label="`${label}: ${value ?? reasonLabel(reason)}. Ver las solicitudes`"
            @click="emit('drill')"
        />
        <dt
            class="pointer-events-none relative flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground"
        >
            <span class="truncate">{{ label }}</span>
            <span v-if="hint" class="pointer-events-auto">
                <InfoTip :text="hint" :label="`Acerca de ${label}`" />
            </span>
        </dt>
        <dd
            class="pointer-events-none relative flex shrink-0 items-center gap-1 font-display text-lg font-bold tabular-nums"
            :class="
                value === null
                    ? 'text-sm font-medium text-muted-foreground'
                    : toneClass[tone]
            "
            :title="value === null ? reasonHint(reason) : undefined"
        >
            {{ value ?? reasonLabel(reason) }}
            <ChevronRight
                v-if="drill"
                class="size-3.5 text-muted-foreground opacity-0 transition-opacity duration-(--duration-fast) group-focus-within/stat:opacity-100 group-hover/stat:opacity-100 pointer-coarse:opacity-60"
                aria-hidden="true"
            />
        </dd>
    </div>
</template>
