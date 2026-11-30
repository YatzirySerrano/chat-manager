<script setup lang="ts">
import type { LucideIcon } from '@lucide/vue';
import { useId } from 'vue';
import InfoTip from './InfoTip.vue';
import type { DeskAccent } from './accents';
import { accentChip } from './accents';

/**
 * A block of a board: a short title (h2) with an optional icon chip in the
 * accent of the official sheets; the explanation goes in the «i», not in a
 * paragraph.
 */
withDefaults(
    defineProps<{
        title: string;
        description?: string;
        icon?: LucideIcon;
        accent?: DeskAccent;
    }>(),
    { description: undefined, icon: undefined, accent: 'lime' },
);

const headingId = `desk-section-${useId()}`;
</script>

<template>
    <section :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-3">
        <div
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
        >
            <div class="flex min-w-0 items-center gap-2.5">
                <span
                    v-if="icon"
                    class="inline-flex size-7 shrink-0 items-center justify-center rounded-lg"
                    :class="accentChip(accent)"
                    aria-hidden="true"
                >
                    <component :is="icon" class="size-4" />
                </span>
                <h2
                    :id="headingId"
                    class="text-[0.9375rem] leading-6 font-semibold tracking-tight text-balance"
                >
                    {{ title }}
                </h2>
                <InfoTip
                    v-if="description"
                    :text="description"
                    :label="`Acerca de ${title}`"
                />
            </div>
            <div
                v-if="$slots.actions"
                class="flex flex-wrap items-center gap-2"
            >
                <slot name="actions" />
            </div>
        </div>
        <slot />
    </section>
</template>
