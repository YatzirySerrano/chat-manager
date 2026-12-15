<script setup lang="ts">
import { ScrollText } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed } from 'vue';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useDockedComposer } from '@/composables/useDockedComposer';
import { usePolicyFinder } from '@/composables/usePolicyFinder';

/**
 * Opens the floating policy finder. `floating` sits at the bottom right, beside the help button,
 * and shows its label when hovered; whenever a message composer is docked (an open chat) it moves
 * to the top bar as `inline`, so it never covers the send button. Same rules as TourHelpButton:
 * mount one of each, only one shows at a time.
 */
const props = withDefaults(defineProps<{ variant?: 'floating' | 'inline' }>(), {
    variant: 'floating',
});

const finder = usePolicyFinder();
const { clearance, docked } = useDockedComposer();
const veryShort = useMediaQuery('(max-height: 20rem)');
const inTopBar = computed(() => docked.value || veryShort.value);
const visible = computed(() =>
    props.variant === 'floating' ? !inTopBar.value : inTopBar.value,
);

const floatingStyle = computed(() => ({
    bottom: `calc(${Math.max(16, clearance.value)}px + env(safe-area-inset-bottom))`,
}));
</script>

<template>
    <div
        v-if="visible && variant === 'floating'"
        class="fixed right-[calc(max(1rem,env(safe-area-inset-right))+3.75rem)] z-40 transition-[bottom] duration-(--duration-base) ease-standard print:hidden"
        :style="floatingStyle"
        data-tour-layer
    >
        <button
            type="button"
            class="group/pf relative flex h-12 items-center gap-0 overflow-hidden rounded-full bg-foreground pr-3.5 pl-3.5 text-background shadow-elevated ring-1 ring-white/10 transition-[gap,padding,transform,background-color] duration-(--duration-base) ease-standard outline-none hover:gap-2 hover:pr-4.5 focus-visible:gap-2 focus-visible:pr-4.5 focus-visible:ring-[3px] focus-visible:ring-ring/60 active:scale-95 motion-reduce:transition-none dark:bg-primary dark:text-primary-foreground"
            :class="finder.open.value ? 'gap-2 pr-4.5' : ''"
            :aria-expanded="finder.open.value"
            aria-controls="policy-finder"
            aria-keyshortcuts="Alt+P"
            @click="finder.toggle()"
        >
            <span
                class="pointer-events-none absolute inset-0 rounded-full bg-[radial-gradient(120%_80%_at_20%_0%,rgba(255,255,255,0.22),transparent_60%)]"
                aria-hidden="true"
            />
            <ScrollText class="relative size-5 shrink-0" aria-hidden="true" />
            <span
                class="relative grid grid-cols-[0fr] transition-[grid-template-columns] duration-(--duration-base) ease-standard group-hover/pf:grid-cols-[1fr] group-focus-visible/pf:grid-cols-[1fr]"
                :class="finder.open.value ? 'grid-cols-[1fr]' : ''"
            >
                <span
                    class="overflow-hidden text-sm font-semibold whitespace-nowrap"
                >
                    Políticas
                    <kbd
                        class="ml-1 rounded border border-current/25 px-1 font-sans text-[0.625rem] font-medium opacity-70"
                        >Alt P</kbd
                    >
                </span>
            </span>
            <span class="sr-only" v-if="!finder.open.value"
                >Buscar en las políticas MR LANA</span
            >
        </button>
    </div>

    <Tooltip v-else-if="visible">
        <TooltipTrigger as-child>
            <button
                type="button"
                class="inline-flex h-9 items-center gap-1.5 rounded-lg border bg-card px-2.5 text-xs font-semibold text-foreground shadow-card transition-colors outline-none hover:border-primary/40 hover:bg-primary-soft focus-visible:ring-[3px] focus-visible:ring-ring/50 pointer-coarse:h-10"
                :class="
                    finder.open.value
                        ? 'border-primary/40 bg-primary-soft text-primary'
                        : ''
                "
                :aria-expanded="finder.open.value"
                aria-controls="policy-finder"
                aria-keyshortcuts="Alt+P"
                @click="finder.toggle()"
            >
                <ScrollText class="size-4 text-primary" aria-hidden="true" />
                <span class="hidden sm:inline">Políticas</span>
                <span class="sr-only sm:hidden">Buscar en las políticas</span>
            </button>
        </TooltipTrigger>
        <TooltipContent>Buscar en las políticas (Alt+P)</TooltipContent>
    </Tooltip>
</template>
