<script setup lang="ts">
import { computed, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';

/**
 * «¿Fue reproceso?»: whether the request had to be worked again (the credit
 * did not pass and was sent again, analysis issues…) and how many times.
 * Only this answer counts as retro in Mesa de Control; «Necesita
 * información» does not. «No» is quality at the first try (FPY).
 *
 * The model is the number of times: `null` while unanswered (it must be
 * answered), 0 for «No», 1–50 for «Sí». Shared by the completion panel and
 * the split page (one answer for all its requests).
 */
const props = withDefaults(
    defineProps<{
        error?: string;
        disabled?: boolean;
    }>(),
    { error: undefined, disabled: false },
);

const model = defineModel<number | null>({ required: true });

const id = useId();
const quickCounts = [1, 2, 3, 4, 5];
const reworked = computed(() => model.value !== null && model.value > 0);

function setCount(value: number): void {
    if (Number.isFinite(value)) {
        model.value = Math.max(1, Math.min(50, Math.round(value)));
    }
}

/* «Sí» starts at once (the usual case), one tap away from the real count. */
function answerYes(): void {
    if (!reworked.value) {
        model.value = 1;
    }
}

const pill =
    'inline-flex h-8 items-center justify-center rounded-full border px-3.5 text-sm font-semibold outline-none transition-[background-color,border-color,color,scale] duration-(--duration-fast) ease-(--ease-standard) focus-visible:ring-[3px] focus-visible:ring-ring/40 active:not-disabled:scale-95 disabled:pointer-events-none disabled:opacity-50 pointer-coarse:h-10';
</script>

<template>
    <fieldset
        class="grid gap-2"
        :aria-describedby="error ? `${id}-error` : `${id}-hint`"
        :aria-invalid="Boolean(error) || undefined"
        data-reprocess-question
    >
        <legend class="mb-2 text-sm font-semibold">
            ¿Fue reproceso?
            <span class="text-destructive" aria-hidden="true">*</span>
        </legend>
        <div class="flex flex-wrap items-center gap-1.5">
            <button
                type="button"
                :class="[
                    pill,
                    model === 0
                        ? 'border-success bg-success text-white'
                        : 'bg-card hover:bg-accent',
                    error && model === null && 'border-destructive/60',
                ]"
                :aria-pressed="model === 0"
                :disabled="disabled"
                data-reprocess-option="no"
                @click="model = 0"
            >
                No
            </button>
            <button
                type="button"
                :class="[
                    pill,
                    reworked
                        ? 'border-warning bg-warning text-white'
                        : 'bg-card hover:bg-accent',
                    error && model === null && 'border-destructive/60',
                ]"
                :aria-pressed="reworked"
                :disabled="disabled"
                data-reprocess-option="yes"
                @click="answerYes"
            >
                Sí
            </button>
            <Transition
                enter-active-class="transition-opacity duration-(--duration-base) ease-(--ease-standard) motion-reduce:transition-none"
                enter-from-class="opacity-0"
                leave-active-class="hidden"
            >
                <span
                    v-if="model === 0"
                    class="ml-1 rounded-full bg-success-soft px-2 py-0.5 text-[11px] font-medium text-success-soft-foreground"
                    >FPY · calidad a la primera</span
                >
            </Transition>
        </div>

        <Transition
            enter-active-class="transition-[opacity,translate] duration-(--duration-base) ease-(--ease-spring-soft) motion-reduce:transition-none"
            enter-from-class="opacity-0 -translate-y-1"
            leave-active-class="transition-opacity duration-(--duration-fast) ease-(--ease-exit) motion-reduce:transition-none"
            leave-to-class="opacity-0"
        >
            <div
                v-if="reworked"
                class="flex flex-wrap items-center gap-1.5"
                role="group"
                aria-label="¿Cuántas veces?"
                data-reprocess-count
            >
                <span class="mr-0.5 text-xs font-medium text-muted-foreground"
                    >¿Cuántas veces?</span
                >
                <button
                    v-for="value in quickCounts"
                    :key="value"
                    type="button"
                    class="size-8 rounded-full border text-sm font-semibold tabular-nums transition-colors duration-(--duration-fast) outline-none focus-visible:ring-[3px] focus-visible:ring-ring/40 disabled:opacity-50 pointer-coarse:size-10"
                    :class="
                        model === value
                            ? 'border-warning bg-warning text-white'
                            : 'bg-card hover:bg-accent'
                    "
                    :aria-pressed="model === value"
                    :aria-label="`${value} ${value === 1 ? 'vez' : 'veces'}`"
                    :disabled="disabled"
                    @click="setCount(value)"
                >
                    {{ value }}
                </button>
                <Input
                    type="number"
                    min="1"
                    max="50"
                    inputmode="numeric"
                    class="h-8 w-18"
                    aria-label="Número de veces que fue reproceso"
                    :model-value="model ?? 1"
                    :disabled="disabled"
                    data-reprocess-input
                    @update:model-value="setCount(Number($event))"
                />
            </div>
        </Transition>

        <p
            v-if="!error"
            :id="`${id}-hint`"
            class="text-xs text-muted-foreground"
        >
            Si después de trabajarla se tuvo que volver a hacer (algo no se
            revisó, no pasó el crédito y la volvieron a mandar…). Pedirle al
            gestor la información que le faltó al enviarla («Necesita
            información») es aparte y no cuenta como reproceso.
        </p>
        <InputError :id="`${id}-error`" :message="props.error" />
    </fieldset>
</template>
