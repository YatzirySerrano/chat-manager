<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    CalendarClock,
    ClipboardList,
    Pencil,
    Plus,
    Trash2,
    UserRound,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import FormDialog from '@/components/FormDialog.vue';
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { formatDateTime } from '@/lib/format';
import { destroy, store, update } from '@/routes/control-desk/findings';
import type { ControlDeskFinding } from '@/types';
import { shortDate } from './format';

/**
 * «Hallazgos y plan de acción»: what was found in the period, the corrective
 * action, who is responsible and the commitment date. Editable when the
 * board allows it (`canEdit`); deleting asks first. `context` travels with
 * every new finding so the server files it under the right board and period.
 */
const props = defineProps<{
    findings: ControlDeskFinding[];
    canEdit: boolean;
    /** Board and period the findings belong to (sent when creating). */
    context: Record<string, string | number | null>;
}>();

const open = ref(false);
const editing = ref<ControlDeskFinding | null>(null);

const form = useForm<{
    finding: string;
    action: string;
    responsible: string;
    due_date: string;
}>({ finding: '', action: '', responsible: '', due_date: '' });

function startCreate(): void {
    editing.value = null;
    form.defaults({ finding: '', action: '', responsible: '', due_date: '' });
    form.reset();
    form.clearErrors();
    open.value = true;
}

function startEdit(finding: ControlDeskFinding): void {
    editing.value = finding;
    form.defaults({
        finding: finding.finding,
        action: finding.action ?? '',
        responsible: finding.responsible ?? '',
        due_date: finding.due_date ?? '',
    });
    form.reset();
    form.clearErrors();
    open.value = true;
}

function submit(): void {
    const options = {
        preserveScroll: true,
        preserveState: true,
        only: ['board'],
        onSuccess: () => {
            open.value = false;
        },
    };

    form.transform((data) => ({
        ...(editing.value ? {} : props.context),
        finding: data.finding.trim(),
        action: data.action.trim() || null,
        responsible: data.responsible.trim() || null,
        due_date: data.due_date || null,
    }));

    if (editing.value) {
        form.submit(update(editing.value.id), options);
    } else {
        form.submit(store(), options);
    }
}

const removing = ref<ControlDeskFinding | null>(null);
const removingOpen = computed({
    get: () => removing.value !== null,
    set: (value: boolean) => {
        if (!value) {
            removing.value = null;
        }
    },
});
const deleting = ref(false);

function confirmDelete(): void {
    if (!removing.value) {
        return;
    }

    deleting.value = true;
    router.visit(destroy(removing.value.id), {
        preserveScroll: true,
        preserveState: true,
        only: ['board'],
        onSuccess: () => {
            removing.value = null;
        },
        onFinish: () => {
            deleting.value = false;
        },
    });
}
</script>

<template>
    <div class="flex flex-col gap-3" data-findings>
        <div
            v-if="findings.length === 0"
            class="flex flex-col items-start gap-3 rounded-xl border border-dashed bg-card/60 px-4 py-5 sm:flex-row sm:items-center sm:px-5"
        >
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary-soft text-primary-soft-foreground"
                aria-hidden="true"
            >
                <ClipboardList class="size-5" />
            </span>
            <div class="min-w-0 flex-1 space-y-0.5">
                <p class="text-sm font-medium">
                    Sin hallazgos registrados en este periodo
                </p>
                <p class="text-xs text-pretty text-muted-foreground">
                    {{
                        canEdit
                            ? 'Registra lo que encontraste, la acción a seguir, quién la atiende y para cuándo.'
                            : 'Aquí aparecerán los hallazgos y el plan de acción que registre la Gerencia.'
                    }}
                </p>
            </div>
            <Button v-if="canEdit" size="sm" @click="startCreate">
                <Plus class="size-4" aria-hidden="true" />
                Agregar hallazgo
            </Button>
        </div>

        <template v-else>
            <ul class="grid gap-2 lg:grid-cols-2">
                <li
                    v-for="item in findings"
                    :key="item.id"
                    class="flex min-w-0 flex-col gap-2.5 rounded-xl border bg-card p-4 shadow-(--shadow-control)"
                    data-finding
                >
                    <div class="flex items-start gap-2">
                        <p
                            class="min-w-0 flex-1 text-sm font-medium text-pretty break-words whitespace-pre-line"
                        >
                            {{ item.finding }}
                        </p>
                        <div
                            v-if="canEdit"
                            class="-mt-1 -mr-1 flex shrink-0 gap-0.5"
                        >
                            <Button
                                variant="ghost"
                                size="icon"
                                class="size-8 pointer-coarse:size-10"
                                :aria-label="`Editar el hallazgo «${item.finding.slice(0, 40)}»`"
                                @click="startEdit(item)"
                            >
                                <Pencil class="size-4" aria-hidden="true" />
                            </Button>
                            <Button
                                variant="ghost"
                                size="icon"
                                class="size-8 text-muted-foreground hover:text-destructive pointer-coarse:size-10"
                                :aria-label="`Eliminar el hallazgo «${item.finding.slice(0, 40)}»`"
                                @click="removing = item"
                            >
                                <Trash2 class="size-4" aria-hidden="true" />
                            </Button>
                        </div>
                    </div>
                    <div
                        v-if="item.action"
                        class="rounded-lg bg-surface-sunken/70 px-3 py-2"
                    >
                        <p
                            class="text-[0.6875rem] font-medium text-muted-foreground"
                        >
                            Acción
                        </p>
                        <p
                            class="text-sm text-pretty break-words whitespace-pre-line"
                        >
                            {{ item.action }}
                        </p>
                    </div>
                    <div
                        class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-muted-foreground"
                    >
                        <span class="inline-flex items-center gap-1.5">
                            <UserRound class="size-3.5" aria-hidden="true" />
                            <span class="sr-only">Responsable:</span>
                            {{ item.responsible ?? 'Sin responsable' }}
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <CalendarClock
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            <span class="sr-only">Fecha compromiso:</span>
                            {{
                                item.due_date
                                    ? shortDate(item.due_date)
                                    : 'Sin fecha compromiso'
                            }}
                        </span>
                        <span class="ml-auto">
                            {{ item.author }} ·
                            {{
                                formatDateTime(item.updated_at, {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                })
                            }}
                        </span>
                    </div>
                </li>
            </ul>
            <div v-if="canEdit">
                <Button variant="outline" size="sm" @click="startCreate">
                    <Plus class="size-4" aria-hidden="true" />
                    Agregar hallazgo
                </Button>
            </div>
        </template>

        <FormDialog
            v-model:open="open"
            size="lg"
            :title="editing ? 'Editar hallazgo' : 'Nuevo hallazgo'"
            description="Lo que encontraste en el periodo y el plan para atenderlo."
            :processing="form.processing"
            :dirty="form.isDirty"
            :submit-label="editing ? 'Guardar cambios' : 'Agregar hallazgo'"
            :submit-disabled="form.finding.trim() === ''"
            @submit="submit"
        >
            <div class="grid gap-4">
                <FormField
                    id="finding-text"
                    label="Hallazgo"
                    :error="form.errors.finding"
                >
                    <Textarea
                        id="finding-text"
                        v-model="form.finding"
                        rows="3"
                        maxlength="2000"
                        placeholder="Ej. Se procesaron 98 de 99 solicitudes y hay dos pendientes fuera del SLA."
                        required
                    />
                </FormField>
                <FormField
                    id="finding-action"
                    label="Acción"
                    :error="form.errors.action"
                >
                    <Textarea
                        id="finding-action"
                        v-model="form.action"
                        rows="3"
                        maxlength="2000"
                        placeholder="Ej. Regularizar las pendientes y revisar las causas de la brecha."
                    />
                </FormField>
                <div class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        id="finding-responsible"
                        label="Responsable"
                        :error="form.errors.responsible"
                    >
                        <Input
                            id="finding-responsible"
                            v-model="form.responsible"
                            maxlength="160"
                            placeholder="Nombre de quien la atiende"
                        />
                    </FormField>
                    <FormField
                        id="finding-due"
                        label="Fecha compromiso"
                        :error="form.errors.due_date"
                    >
                        <DatePicker id="finding-due" v-model="form.due_date" />
                    </FormField>
                </div>
            </div>
        </FormDialog>

        <ConfirmDialog
            v-model:open="removingOpen"
            title="¿Eliminar este hallazgo?"
            description="Se quitará del tablero y del reporte del periodo. Esta acción queda registrada."
            confirm-label="Eliminar"
            destructive
            :processing="deleting"
            @confirm="confirmDelete"
        />
    </div>
</template>
