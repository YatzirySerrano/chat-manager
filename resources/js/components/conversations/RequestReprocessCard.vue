<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    Building2,
    MonitorCog,
    Plus,
    Repeat2,
    Undo2,
    UserRound,
    UsersRound,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { RadioCards } from '@/components/ui/radio-cards';
import type { RadioCardOption } from '@/components/ui/radio-cards';
import { Textarea } from '@/components/ui/textarea';
import { formatDateTime } from '@/lib/format';
import { PHONE_SHEET_DIALOG } from '@/lib/phoneSheet';
import { destroy, store } from '@/routes/conversations/reprocesses';
import type {
    ConversationReprocessItem,
    ConversationSummary,
    ReprocessCauseValue,
} from '@/types';

/**
 * «Reprocesos» in the details panel, under «Resultado del crédito»: the
 * reworks registered on the request (cause, who and when) and «Registrar
 * reproceso» with its cause and an optional note. They feed the FPY and
 * the reprocess rate of Mesa de Control. Whoever completed or attends the
 * request, or manages it, may register and undo them
 * (can.record_reprocess); everyone else only reads the list.
 */
const props = defineProps<{
    conversation: ConversationSummary;
}>();

const items = computed<ConversationReprocessItem[]>(
    () => props.conversation.reprocess_items ?? [],
);
const canRecord = computed(() =>
    Boolean(props.conversation.can.record_reprocess),
);

const causes: RadioCardOption<ReprocessCauseValue>[] = [
    {
        value: 'analyst',
        label: 'Analista',
        description: 'Un error propio de la revisión',
        icon: UserRound,
    },
    {
        value: 'branch',
        label: 'Sucursal',
        description: 'Datos o documentos incompletos de la sucursal',
        icon: Building2,
    },
    {
        value: 'customer',
        label: 'Cliente',
        description: 'El cliente corrigió o cambió información',
        icon: UsersRound,
    },
    {
        value: 'system',
        label: 'Sistema',
        description: 'Una falla de un sistema',
        icon: MonitorCog,
    },
];

const open = ref(false);
const removing = ref<number | null>(null);
const form = useForm<{ cause: ReprocessCauseValue | undefined; note: string }>({
    cause: undefined,
    note: '',
});

watch(open, (isOpen) => {
    if (isOpen) {
        form.reset();
        form.clearErrors();
    }
});

function submit(): void {
    if (form.processing) {
        return;
    }

    if (!form.cause) {
        form.setError('cause', 'Elige la causa de la retro.');

        return;
    }

    form.transform((data) => ({
        cause: data.cause,
        note: data.note.trim() === '' ? null : data.note.trim(),
    })).post(store.url(props.conversation.id), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => (open.value = false),
    });
}

function undo(item: ConversationReprocessItem): void {
    if (removing.value !== null) {
        return;
    }

    router.delete(
        destroy.url({
            conversation: props.conversation.id,
            reprocess: item.id,
        }),
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (removing.value = item.id),
            onError: (errors) => {
                const message = Object.values(errors)[0];

                if (message) {
                    toast.error(message);
                }
            },
            onFinish: () => (removing.value = null),
        },
    );
}
</script>

<template>
    <div
        v-if="canRecord || items.length > 0"
        class="grid min-w-0 grid-cols-1 gap-1.5"
        data-request-reprocesses
    >
        <div
            class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1"
        >
            <p class="text-xs whitespace-nowrap text-muted-foreground">
                Retroalimentación
                <span v-if="items.length > 0" class="tabular-nums"
                    >· {{ items.length }}</span
                >
            </p>
            <button
                v-if="canRecord"
                type="button"
                class="inline-flex items-center gap-1 rounded text-sm font-medium whitespace-nowrap text-primary underline-offset-2 outline-none hover:underline focus-visible:ring-[3px] focus-visible:ring-ring/40"
                data-request-reprocess-open
                @click="open = true"
            >
                <Plus class="size-3.5" aria-hidden="true" />
                Registrar retro
            </button>
        </div>

        <p v-if="items.length === 0" class="text-sm text-muted-foreground">
            Sin retros registradas a mano
        </p>
        <ul v-else class="grid gap-1.5" data-request-reprocess-list>
            <li
                v-for="item in items"
                :key="item.id"
                class="flex items-start gap-2 rounded-md border bg-surface-sunken/40 px-2.5 py-1.5 text-sm"
                :data-request-reprocess="item.id"
            >
                <Repeat2
                    class="mt-0.5 size-3.5 shrink-0 text-warning"
                    aria-hidden="true"
                />
                <div class="grid min-w-0 flex-1 gap-0.5">
                    <p class="font-medium">Causa: {{ item.cause_label }}</p>
                    <p
                        v-if="item.note"
                        class="text-xs wrap-anywhere text-foreground/80"
                    >
                        {{ item.note }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ item.author ?? 'Usuario eliminado' }} ·
                        {{ formatDateTime(item.created_at) }}
                    </p>
                </div>
                <button
                    v-if="canRecord"
                    type="button"
                    class="grid size-7 shrink-0 place-items-center rounded text-muted-foreground outline-none hover:bg-accent hover:text-destructive focus-visible:ring-[3px] focus-visible:ring-ring/40 disabled:opacity-50"
                    :disabled="removing !== null"
                    :aria-label="`Deshacer la retro (causa: ${item.cause_label})`"
                    title="Deshacer: eliminar esta retro"
                    data-request-reprocess-undo
                    @click="undo(item)"
                >
                    <Undo2 class="size-3.5" aria-hidden="true" />
                </button>
            </li>
        </ul>

        <Dialog v-if="canRecord" v-model:open="open">
            <DialogContent
                :class="[
                    'max-h-[90dvh] overflow-y-auto sm:max-w-lg',
                    PHONE_SHEET_DIALOG,
                ]"
                data-request-reprocess-dialog
            >
                <form class="grid gap-4" novalidate @submit.prevent="submit">
                    <DialogHeader>
                        <DialogTitle>Registrar retroalimentación</DialogTitle>
                        <DialogDescription>
                            La solicitud regresó al gestor porque le faltaba
                            algo, sin usar «Necesita información» (esas ya se
                            cuentan solas). Cuenta para el FPY (calidad a la
                            primera) de Mesa de Control; el cliente no lo ve.
                        </DialogDescription>
                    </DialogHeader>
                    <FormField
                        id="reprocess-cause"
                        label="Causa"
                        :error="form.errors.cause"
                    >
                        <RadioCards
                            id="reprocess-cause"
                            v-model="form.cause"
                            :options="causes"
                            aria-label="Causa de la retro"
                            class="[--col-min:12rem]"
                            :invalid="Boolean(form.errors.cause)"
                            :disabled="form.processing"
                            @change="form.clearErrors('cause')"
                        />
                    </FormField>
                    <FormField
                        id="reprocess-note"
                        label="Nota (opcional)"
                        :error="form.errors.note"
                        hint="Qué se corrigió o qué faltaba. Queda en el historial interno."
                    >
                        <Textarea
                            id="reprocess-note"
                            v-model="form.note"
                            rows="3"
                            maxlength="500"
                            :disabled="form.processing"
                        />
                    </FormField>
                    <DialogFooter class="gap-2 pointer-coarse:*:h-10">
                        <Button
                            type="button"
                            variant="outline"
                            :disabled="form.processing"
                            @click="open = false"
                        >
                            Cancelar
                        </Button>
                        <Button
                            type="submit"
                            :disabled="form.processing"
                            :loading="form.processing"
                            data-request-reprocess-confirm
                        >
                            Registrar retro
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
