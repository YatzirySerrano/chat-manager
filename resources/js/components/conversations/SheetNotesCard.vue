<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { Sheet } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { requestFieldValue } from '@/components/conversations/requestFields';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { update as updateSheetNotes } from '@/routes/conversations/sheet-notes';
import type { ConversationSummary } from '@/types';

/**
 * «Hoja de solicitudes» of a completed request of Mesa de Control: the
 * disbursement video (V.DESEM: SI, NO, RETRO, an approval only) and the
 * observations (OBSERVACIONES), changed here after completing it and
 * written to the sheet. Whoever may record the result may change them; a
 * request split into several («¿Más de una solicitud?») is edited there,
 * each request with its own.
 */
const props = defineProps<{
    conversation: ConversationSummary;
}>();

const VIDEO_OPTIONS = ['SI', 'NO', 'RETRO'] as const;

const shown = computed(
    () =>
        props.conversation.status === 'closed' &&
        Boolean(props.conversation.completed_at) &&
        props.conversation.request_form !== false &&
        Boolean(props.conversation.can.record_outcome),
);
const split = computed(() => (props.conversation.credit_requests ?? 0) > 0);
const approved = computed(
    () => props.conversation.outcome?.value === 'approved',
);

const storedVideo = computed(() =>
    requestFieldValue(
        props.conversation.request_fields,
        'video_desembolso',
    ).toUpperCase(),
);
const storedNotes = computed(() =>
    requestFieldValue(props.conversation.request_fields, 'observaciones'),
);

const video = ref('');
const notes = ref('');
const saving = ref(false);
const error = ref<string | undefined>(undefined);

/* What was saved (here or by someone else) replaces the drafts. */
watch(
    [storedVideo, storedNotes],
    ([storedV, storedN]) => {
        video.value = storedV;
        notes.value = storedN;
    },
    { immediate: true },
);

const dirty = computed(
    () =>
        (approved.value && video.value !== storedVideo.value) ||
        notes.value.trim() !== storedNotes.value.trim(),
);

function save(): void {
    if (!dirty.value || saving.value) {
        return;
    }

    router.put(
        updateSheetNotes.url(props.conversation.id),
        {
            ...(approved.value ? { video_desembolso: video.value } : {}),
            observaciones: notes.value.trim(),
        },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                saving.value = true;
                error.value = undefined;
            },
            onError: (errors) => {
                error.value = Object.values(errors)[0];

                if (error.value) {
                    toast.error(error.value);
                }
            },
            onFinish: () => (saving.value = false),
        },
    );
}
</script>

<template>
    <section
        v-if="shown"
        class="grid gap-2 rounded-xl border border-border bg-card px-4 py-3 text-sm"
        data-sheet-notes
    >
        <p class="flex items-center gap-1.5 font-medium text-foreground">
            <Sheet class="size-3.5" aria-hidden="true" />
            Hoja de solicitudes
        </p>

        <template v-if="split">
            <p class="text-xs text-muted-foreground">
                Tiene varias solicitudes: el video y las observaciones de cada
                una se cambian en «¿Más de una solicitud?».
            </p>
            <Button
                variant="outline"
                size="sm"
                class="justify-self-start"
                as-child
            >
                <Link
                    :href="`/conversations/${conversation.id}/solicitudes-multiples`"
                    >Editar cada solicitud</Link
                >
            </Button>
        </template>

        <form v-else class="grid gap-2.5" @submit.prevent="save">
            <div
                v-if="approved"
                class="grid gap-1"
                role="radiogroup"
                aria-label="Video de desembolso"
            >
                <span class="text-xs font-semibold text-foreground"
                    >Video de desembolso</span
                >
                <div class="grid grid-cols-3 gap-1.5">
                    <button
                        v-for="option in VIDEO_OPTIONS"
                        :key="option"
                        type="button"
                        role="radio"
                        :aria-checked="video === option"
                        class="h-8 rounded-lg border text-xs font-semibold transition-colors duration-(--duration-fast) outline-none focus-visible:ring-[3px] focus-visible:ring-ring/40 disabled:opacity-50"
                        :class="
                            video === option
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'border-border bg-background text-foreground hover:bg-accent'
                        "
                        :disabled="saving"
                        data-sheet-video
                        @click="video = option"
                    >
                        {{ option }}
                    </button>
                </div>
                <p class="text-xs text-muted-foreground">
                    SI: ya llegó · NO: aún no · RETRO: llegó pero no cumple
                    políticas.
                </p>
            </div>

            <label class="grid gap-1">
                <span class="text-xs font-semibold text-foreground"
                    >Observaciones</span
                >
                <Textarea
                    v-model="notes"
                    rows="2"
                    maxlength="255"
                    class="min-h-14 resize-none text-sm"
                    placeholder="Agrega una observación"
                    :disabled="saving"
                    data-sheet-notes-input
                />
            </label>

            <p v-if="error" class="text-xs text-destructive" role="alert">
                {{ error }}
            </p>

            <Button
                type="submit"
                size="sm"
                class="justify-self-start"
                :disabled="!dirty || saving"
            >
                {{ saving ? 'Guardando…' : 'Guardar' }}
            </Button>
        </form>
    </section>
</template>
