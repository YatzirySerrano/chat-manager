<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

/**
 * The Mr Lana brand: the full wordmark (public/images/brand/mr-lana-logo.png)
 * or, where there is only room for a square, the "mr." mark
 * (public/favicon.svg). Both have a transparent background and white
 * letters with a dark outline, so they read on light and dark surfaces.
 */
withDefaults(
    defineProps<{
        variant?: 'wordmark' | 'mark';
        className?: HTMLAttributes['class'];
    }>(),
    { variant: 'wordmark', className: undefined },
);
</script>

<template>
    <img
        v-if="variant === 'mark'"
        src="/favicon.svg"
        alt="Mr Lana"
        width="32"
        height="32"
        decoding="async"
        :class="className"
    />
    <img
        v-else
        src="/images/brand/mr-lana-logo.png"
        alt="Mr Lana"
        width="508"
        height="192"
        decoding="async"
        :class="className"
    />
</template>
