<script setup lang="ts">
import type { LucideIcon } from '@lucide/vue';
import { useId } from 'vue';
import type { DeskAccent } from './accents';
import { accentChip } from './accents';
import InfoTip from './InfoTip.vue';

/**
 * A card of the boards, in the language of the official «Tableros»: icon
 * chip and a short uppercase title, the explanation only in the «i», the
 * content filling the rest of the card (cards of a row share their height).
 */
withDefaults(
    defineProps<{
        title: string;
        icon?: LucideIcon;
        accent?: DeskAccent;
        hint?: string;
        /** Removes the inner padding of the body (tables that bleed to the edges). */
        flush?: boolean;
    }>(),
    { icon: undefined, accent: 'lime', hint: undefined, flush: false },
);

const headingId = `desk-card-${useId()}`;
</script>

<template>
    <section
        :aria-labelledby="headingId"
        class="flex h-full min-w-0 flex-col rounded-xl border bg-card"
        data-desk-card
    >
        <header
            class="flex min-h-11 flex-wrap items-center justify-between gap-x-3 gap-y-2 border-b border-border/60 px-4 py-2"
        >
            <div class="flex min-w-0 items-center gap-2.5">
                <span
                    v-if="icon"
                    class="inline-flex size-7 shrink-0 items-center justify-center rounded-md"
                    :class="accentChip(accent)"
                    aria-hidden="true"
                >
                    <component :is="icon" class="size-4" />
                </span>
                <h2
                    :id="headingId"
                    class="min-w-0 text-sm leading-5 font-semibold text-balance text-foreground"
                >
                    {{ title }}
                </h2>
                <InfoTip
                    v-if="hint"
                    :text="hint"
                    :label="`Acerca de ${title.toLowerCase()}`"
                />
            </div>
            <div
                v-if="$slots.actions"
                class="flex flex-wrap items-center gap-1.5"
            >
                <slot name="actions" />
            </div>
        </header>
        <div
            class="flex min-h-0 flex-1 flex-col"
            :class="flush ? 'pb-1' : 'px-4 pt-3 pb-4'"
        >
            <slot />
        </div>
    </section>
</template>
