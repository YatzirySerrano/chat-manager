<script setup lang="ts">
import { Info } from '@lucide/vue';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';

/**
 * The «i» next to a title or label: the explanation of a figure lives here
 * instead of a paragraph on the board. A popover, so it opens on tap too.
 */
withDefaults(defineProps<{ text: string; label?: string }>(), {
    label: 'Más información',
});
</script>

<template>
    <Popover>
        <PopoverTrigger
            class="inline-flex size-5 shrink-0 items-center justify-center rounded-full text-muted-foreground/80 outline-none hover:bg-surface-sunken hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:size-7"
            :aria-label="label"
            data-info-tip
            @click.stop
        >
            <Info class="size-3.5" aria-hidden="true" />
        </PopoverTrigger>
        <PopoverContent
            class="w-72 text-[0.8125rem] leading-relaxed text-pretty"
            :side-offset="6"
            @click.stop
        >
            {{ text }}
        </PopoverContent>
    </Popover>
</template>
