<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';

const page = usePage();
const name = computed(() => page.props.platform?.name ?? page.props.name);
</script>

<template>
    <!-- Expanded: the Mr Lana wordmark; collapsed to icons: only the "mr." mark. -->
    <AppLogoIcon
        class-name="h-7 w-auto shrink-0 group-data-[collapsible=icon]:hidden"
    />
    <AppLogoIcon
        variant="mark"
        class-name="hidden size-8 shrink-0 p-0.5 group-data-[collapsible=icon]:block"
    />
    <div
        class="ml-1 grid flex-1 border-l border-sidebar-border pl-2.5 text-left text-sm"
    >
        <span
            class="truncate font-display text-[1.0625rem] leading-tight font-semibold text-foreground"
            >{{ name }}</span
        >
    </div>
</template>
