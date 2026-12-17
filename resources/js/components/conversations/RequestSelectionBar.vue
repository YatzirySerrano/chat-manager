<script setup lang="ts">
import { Link } from "@inertiajs/vue3";
import { Check, Layers, Pencil, Trash2, X } from "@lucide/vue";
import { computed, ref } from "vue";
import ExtraRequestDialog from "@/components/conversations/ExtraRequestDialog.vue";
import { Button } from "@/components/ui/button";
import { useRequestSelection } from "@/composables/useRequestSelection";
import type { ExtraRequest } from "@/composables/useRequestSelection";
import { formatMoney } from "@/lib/outcomes";

/**
 * In place of the composer while the analyst marks the messages of another
 * request: how many are ticked, «Esto es otra solicitud» (opens its form,
 * filled from them) and the requests already marked, to correct or drop.
 * «Listo» goes back to the completion form when it was started from there.
 */
const props = defineProps<{
    conversationId: number;
}>();

const selection = useRequestSelection();
const state = selection.state;

const dialogOpen = ref(false);
const editing = ref<ExtraRequest | null>(null);
const dialogIds = ref<number[]>([]);

const count = computed(() => state.selected.length);

function markAsOther(): void {
    if (count.value === 0) {
        return;
    }

    editing.value = null;
    dialogIds.value = [...state.selected];
    dialogOpen.value = true;
}

function edit(extra: ExtraRequest): void {
    editing.value = extra;
    dialogIds.value = extra.message_ids;
    dialogOpen.value = true;
}

const position = computed(() =>
    editing.value
        ? state.extras.findIndex((e) => e.key === editing.value?.key) + 2
        : state.extras.length + 2,
);

const OUTCOME_LABEL: Record<string, string> = {
    approved: "Aprobado",
    rejected: "Rechazada",
    cancelled: "Cancelada",
};

function summary(extra: ExtraRequest): string {
    const result = extra.outcome
        ? OUTCOME_LABEL[extra.outcome]
        : "Sin resultado";

    return extra.outcome === "approved" && extra.amount
        ? `${result} ${formatMoney(extra.amount)}`
        : result;
}
</script>

<template>
    <div
        class="grid gap-2 border-t border-border bg-card px-3 py-2.5 sm:px-4"
        role="region"
        aria-label="Marcar otra solicitud"
        data-request-selection-bar
    >
        <ul
            v-if="state.extras.length > 0"
            class="flex min-w-0 flex-wrap gap-1.5"
        >
            <li
                v-for="(extra, index) in state.extras"
                :key="extra.key"
                class="flex max-w-full min-w-0 items-center gap-1 rounded-full whitespace-nowrap border border-primary/40 bg-primary/10 py-0.5 ps-2.5 pe-1 text-xs"
                data-extra-request
            >
                <span class="shrink-0 font-semibold"
                    >Solicitud {{ index + 2 }}</span
                >
                <span class="min-w-0 truncate">{{
                    extra.client || "Sin cliente"
                }}</span>
                <span class="shrink-0 text-muted-foreground"
                    >· {{ summary(extra) }}</span
                >
                <button
                    type="button"
                    class="rounded-full p-1 text-muted-foreground hover:bg-background hover:text-foreground"
                    :aria-label="`Corregir la solicitud ${index + 2}`"
                    @click="edit(extra)"
                >
                    <Pencil class="size-3" aria-hidden="true" />
                </button>
                <button
                    type="button"
                    class="rounded-full p-1 text-muted-foreground hover:bg-background hover:text-destructive"
                    :aria-label="`Quitar la solicitud ${index + 2}`"
                    @click="selection.remove(extra.key)"
                >
                    <Trash2 class="size-3" aria-hidden="true" />
                </button>
            </li>
        </ul>

        <div class="flex flex-wrap items-center gap-2">
            <p
                class="me-auto flex items-center gap-1.5 text-sm"
                aria-live="polite"
            >
                <Layers class="size-4 text-primary" aria-hidden="true" />
                <span v-if="count === 0" class="text-muted-foreground">
                    Toca los mensajes de la otra solicitud
                </span>
                <span v-else>
                    <strong>{{ count }}</strong>
                    {{ count === 1 ? "mensaje marcado" : "mensajes marcados" }}
                </span>
            </p>
            <Button
                size="sm"
                :disabled="count === 0"
                data-mark-other-request
                @click="markAsOther"
            >
                <Layers aria-hidden="true" />
                Esto es otra solicitud
            </Button>
            <Button
                size="sm"
                variant="outline"
                data-selection-done
                @click="selection.stop()"
            >
                <Check aria-hidden="true" />
                {{ state.fromComplete ? "Listo, volver a completar" : "Listo" }}
            </Button>
            <Button
                size="icon"
                variant="ghost"
                class="size-8"
                title="Salir sin marcar más"
                aria-label="Salir de marcar mensajes"
                @click="selection.stop(false)"
            >
                <X aria-hidden="true" />
            </Button>
        </div>
        <p class="text-[11px] text-muted-foreground">
            Lo que no marques queda en la solicitud 1 (la del formulario de
            completar).
            <Link
                :href="`/conversations/${props.conversationId}/solicitudes-multiples`"
                class="underline underline-offset-2 hover:text-foreground"
                >Abrir el divisor completo</Link
            >
        </p>

        <ExtraRequestDialog
            v-model:open="dialogOpen"
            :conversation-id="conversationId"
            :message-ids="dialogIds"
            :extra="editing"
            :position="position"
        />
    </div>
</template>
