<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { Users } from "@lucide/vue";
import { computed } from "vue";
import { Button } from "@/components/ui/button";

/**
 * «Aquí hay más de una solicitud»: entry point to split a conversation into
 * its sub-requests when a field manager (volante) sent the template several
 * times for different clients. Shown once the request is completed, for
 * whoever may record its credit result.
 */
const props = defineProps<{
    conversation: {
        id: number;
        completed_at?: string | null;
        can?: { record_outcome?: boolean };
    };
}>();

const canSplit = computed(
    () =>
        Boolean(props.conversation.completed_at) &&
        Boolean(props.conversation.can?.record_outcome),
);

const href = computed(
    () => `/conversations/${props.conversation.id}/solicitudes-multiples`,
);
</script>

<template>
    <section
        v-if="canSplit"
        class="grid gap-2 rounded-xl border border-dashed border-border bg-card px-4 py-3 text-sm"
    >
        <p class="flex items-center gap-1.5 font-medium text-foreground">
            <Users class="size-3.5" aria-hidden="true" />
            ¿Más de una solicitud?
        </p>
        <p class="text-xs text-muted-foreground">
            Si el gestor mandó la plantilla varias veces para distintos
            clientes, divídela por mensajes para que el reporte muestre cada
            cliente con su monto.
        </p>
        <Button variant="outline" size="sm" class="justify-self-start" as-child>
            <Link :href="href">Dividir en varias solicitudes</Link>
        </Button>
    </section>
</template>
