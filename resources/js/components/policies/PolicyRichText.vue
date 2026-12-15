<script setup lang="ts">
import { computed } from 'vue';
import { segmentar } from '@/lib/policies';

/**
 * Literal text of the policies with its `**bold**` and the search terms highlighted. Rendered as
 * nodes (strong / mark / text), never as HTML from the content.
 */
const props = withDefaults(
    defineProps<{ texto: string | null | undefined; terminos?: string[] }>(),
    { terminos: () => [] },
);

const segmentos = computed(() => segmentar(props.texto, props.terminos));
</script>

<template>
    <template v-for="(s, i) in segmentos" :key="i">
        <mark
            v-if="s.marca"
            class="rounded-[3px] bg-warning/30 px-0.5 text-foreground dark:bg-warning/25"
            :class="s.negrita ? 'font-bold' : ''"
            >{{ s.texto }}</mark
        >
        <strong v-else-if="s.negrita" class="font-semibold">{{
            s.texto
        }}</strong>
        <template v-else>{{ s.texto }}</template>
    </template>
</template>
