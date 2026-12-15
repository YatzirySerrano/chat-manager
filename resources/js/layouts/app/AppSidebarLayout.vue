<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { onKeyStroke } from '@vueuse/core';
import { computed, defineAsyncComponent, ref, watch } from 'vue';
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import PolicyFinderButton from '@/components/policies/PolicyFinderButton.vue';
import TourHelpButton from '@/components/tour/TourHelpButton.vue';
import { Toaster } from '@/components/ui/sonner';
import { useDockedComposer } from '@/composables/useDockedComposer';
import { usePolicyFinder } from '@/composables/usePolicyFinder';
import { useToastClearance } from '@/composables/useToastClearance';
import type { BreadcrumbItem } from '@/types';

// Not needed for the first paint: loaded in their own chunks after the shell.
const AttentionAlertCenter = defineAsyncComponent(
    () => import('@/components/attention/AttentionAlertCenter.vue'),
);
// The policy finder panel is only downloaded the first time it opens.
const PolicyFinderPanel = defineAsyncComponent(
    () => import('@/components/policies/PolicyFinderPanel.vue'),
);
const TourOverlay = defineAsyncComponent(
    () => import('@/components/tour/TourOverlay.vue'),
);

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

// Toasts stay at the bottom but above a docked message composer, a sticky
// save bar and the floating help button.
const toastClearance = useToastClearance();

/**
 * Room at the end of scrolling pages so the floating help button never
 * covers their last control (pagination, a row's actions). Not needed when
 * a composer is docked (the button moves to the top bar) or the page has a
 * sticky save bar (the button rises above it); full-height screens
 * (conversations, internal chat) do not scroll as a document.
 */
const { docked, hasDockBar } = useDockedComposer();
const page = usePage();
const FULL_HEIGHT_PAGES = new Set(['conversations/Index', 'team-chat/Index']);
const reserveHelpSpace = computed(
    () =>
        !docked.value &&
        !hasDockBar.value &&
        !FULL_HEIGHT_PAGES.has(page.component),
);

/**
 * Floating policy finder: the button lives here and in the top bar; the panel
 * chunk loads on first use (button or Alt+P) and then stays mounted, so the
 * panel's own transition plays on later open / close.
 */
const policyFinder = usePolicyFinder();
const policyFinderUsed = ref(policyFinder.open.value);
watch(policyFinder.open, (open) => {
    if (open) {
        policyFinderUsed.value = true;
    }
});
onKeyStroke(
    (e) => e.altKey && !e.ctrlKey && !e.metaKey && e.code === 'KeyP',
    (e) => {
        if (policyFinderUsed.value) {
            return; // the panel handles it from now on
        }
        e.preventDefault();
        policyFinder.show();
    },
);

/**
 * Every toast gets a visible close button: swiping or waiting is not
 * possible with a screen reader or on some touch screens. Closing a toast
 * only hides it; a notification is marked read only when it is opened.
 * The button looks 24 px wide, and its ::after extends the touch target.
 * Its colors, hover and focus ring come from the Toaster wrapper
 * (components/ui/sonner), like the rest of the toast.
 */
const toastOptions = {
    closeButtonAriaLabel: 'Cerrar notificación',
    classes: {
        closeButton:
            "size-6! after:absolute after:-inset-2.5 after:content-[''] pointer-coarse:size-8!",
    },
};
</script>

<template>
    <AppShell>
        <AppSidebar />
        <AppContent class="min-w-0 overflow-x-clip">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <!--
              The page itself. It is the only part that changes on navigation:
              [data-page-content] is the "page" group of the view transition
              (app.css), while the sidebar and the top bar keep still.
            -->
            <div data-page-content class="flex min-h-0 min-w-0 flex-1 flex-col">
                <slot />
            </div>
            <div
                v-if="reserveHelpSpace"
                class="h-16 shrink-0"
                aria-hidden="true"
            />
        </AppContent>
        <AttentionAlertCenter />
        <Toaster
            :offset="toastClearance.offset()"
            :mobile-offset="toastClearance.mobileOffset()"
            close-button
            close-button-position="top-left"
            container-aria-label="Notificaciones"
            :toast-options="toastOptions"
        />
        <PolicyFinderButton variant="floating" />
        <TourHelpButton variant="floating" />
        <PolicyFinderPanel v-if="policyFinder.open.value || policyFinderUsed" />
        <TourOverlay />
    </AppShell>
</template>
