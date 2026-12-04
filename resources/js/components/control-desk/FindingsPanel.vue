<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import {
    CalendarClock,
    NotebookPen,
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
import DeskCard from './DeskCard.vue';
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
    <div
        v-if="findings.length === 0"
        class="flex min-h-11 items-center justify-between gap-3 rounded-xl border bg-card px-4 py-1.5"
        data-findings
    >
        <p class="flex items-center gap-2.5 text-sm text-muted-foreground">
            <span
                class="inline-flex size-7 items-center justify-center rounded-md bg-muted"
                aria-hidden="true"
            >
                <NotebookPen class="size-4" />
            </span>
            Sin hallazgos en el periodo
        </p>
        <Button v-if="canEdit" size="sm" variant="outline" @click="startCreate">
            <Plus class="size-4" aria-hidden="true" />
            Agregar hallazgo
        </Button>
    </div>
    <DeskCard
        v-else
        title="Hallazgos y plan de acción"
        :icon="NotebookPen"
        hint="Lo encontrado en el periodo, la acción correctiva o de mejora, quién la atiende y la fecha compromiso. Aparecen en el tablero descargable."
        data-findings
    >
        <template v-if="canEdit" #actions>
            <Button size="sm" variant="outline" @click="startCreate">
                <Plus class="size-4" aria-hidden="true" />
                Agregar
            </Button>
        </template>

        <div class="flex flex-col">
            <div
                class="hidden grid-cols-[minmax(0,1.1fr)_minmax(0,1.1fr)_minmax(0,0.8fr)_4.5rem] gap-4 border-b pb-2 text-[0.6875rem] font-bold tracking-[0.05em] text-muted-foreground uppercase lg:grid"
                aria-hidden="true"
            >
                <span>Hallazgo</span>
                <span>Plan de acción</span>
                <span>Responsable / fecha</span>
                <span />
            </div>
            <ul class="flex flex-col">
                <li
                    v-for="item in findings"
                    :key="item.id"
                    class="grid gap-x-4 gap-y-1.5 border-b border-dashed py-3 last:border-b-0 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1.1fr)_minmax(0,0.8fr)_4.5rem] lg:items-start"
                    data-finding
                >
                    <p
                        class="text-sm font-medium text-pretty break-words whitespace-pre-line"
                    >
                        {{ item.finding }}
                    </p>
                    <p
                        class="text-sm text-pretty break-words whitespace-pre-line"
                        :class="!item.action && 'text-muted-foreground'"
                    >
                        <span
                            class="font-semibold text-muted-foreground lg:hidden"
                            >Acción: </span
                        >{{ item.action ?? 'Sin acción definida' }}
                    </p>
                    <div
                        class="flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-muted-foreground lg:flex-col"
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
                                    : 'Sin fecha'
                            }}
                        </span>
                        <span
                            class="text-[0.6875rem]"
                            :title="
                                formatDateTime(item.updated_at, {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                })
                            "
                            >{{ item.author }}</span
                        >
                    </div>
                    <div
                        v-if="canEdit"
                        class="flex gap-0.5 max-lg:-mt-1 lg:-mt-1.5 lg:justify-end"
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
                </li>
            </ul>
        </div>
    </DeskCard>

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
</template>
