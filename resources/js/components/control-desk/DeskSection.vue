<script setup lang="ts">
import { useId } from 'vue';
import InsightHeading from '@/components/reports/InsightHeading.vue';

/** A block of a board: compact heading (h2) with its description and content. */
defineProps<{ title: string; description?: string }>();

const headingId = `desk-section-${useId()}`;
</script>

<template>
    <section :aria-labelledby="headingId" class="flex min-w-0 flex-col gap-3">
        <InsightHeading
            :id="headingId"
            :title="title"
            :description="description"
        >
            <template v-if="$slots.actions" #actions>
                <slot name="actions" />
            </template>
        </InsightHeading>
        <slot />
    </section>
</template>
