<script setup lang="ts">
import { OctagonX } from '@lucide/vue';
import type { ConversationSummary } from '@/types';

/**
 * «No dar atención»: the contact carries a tag marked «Bloquea la atención»
 * (ServiceBlocks on the server). Always visible under the chat header,
 * whatever its width, so nobody attends them by mistake.
 */
defineProps<{
    block: NonNullable<ConversationSummary['service_block']>;
}>();
</script>

<template>
    <div
        class="flex items-start gap-2 border-t border-destructive/40 bg-destructive-soft px-3 py-2 text-destructive-soft-foreground sm:px-4"
        role="status"
        data-service-block
    >
        <OctagonX class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
        <div class="min-w-0">
            <p class="text-sm font-semibold break-words">
                No dar atención: {{ block.tag }}
            </p>
            <p class="text-xs">
                {{
                    block.completion_blocked
                        ? 'Sus solicitudes no se pueden aceptar ni completar mientras el contacto tenga esta etiqueta.'
                        : 'El contacto tiene una etiqueta que bloquea la atención.'
                }}
            </p>
        </div>
    </div>
</template>
