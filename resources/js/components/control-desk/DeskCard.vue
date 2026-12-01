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
        class="flex h-full min-w-0 flex-col rounded-2xl border bg-card shadow-(--shadow-control)"
        data-desk-card
    >
        <header
            class="flex min-h-12 flex-wrap items-center justify-between gap-x-3 gap-y-2 px-4 pt-3.5 sm:px-5"
        >
            <div class="flex min-w-0 items-center gap-2.5">
                <span
                    v-if="icon"
                    class="inline-flex size-8 shrink-0 items-center justify-center rounded-lg"
                    :class="accentChip(accent)"
                    aria-hidden="true"
                >
                    <component :is="icon" class="size-[1.0625rem]" />
                </span>
                <h2
                    :id="headingId"
                    class="min-w-0 text-[0.8125rem] leading-5 font-bold tracking-[0.04em] text-balance uppercase"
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
            :class="flush ? 'pt-3 pb-1' : 'px-4 pt-3 pb-4 sm:px-5 sm:pb-5'"
        >
            <slot />
        </div>
    </section>
</template>
