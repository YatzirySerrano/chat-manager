<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import {
    Braces,
    Building2,
    ClipboardList,
    Globe,
    Lock,
    Users,
} from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import DepartmentTag from '@/components/DepartmentTag.vue';
import FieldHelp from '@/components/FieldHelp.vue';
import FormDialog from '@/components/FormDialog.vue';
import FormField from '@/components/FormField.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useFormValidation } from '@/composables/useFormValidation';
import {
    maxLength,
    normalizers,
    pattern,
    required,
    when,
} from '@/lib/validation';
import { REQUEST_TYPE_OPTIONS } from '@/components/conversations/requestFields';
import { store, update } from '@/routes/quick-replies';
import type {
    DepartmentOption,
    QuickReplySummary,
    QuickReplyVariableOption,
} from '@/types';
import QuickReplyPreview from './QuickReplyPreview.vue';
import {
    containsHtmlTag,
    inspectBraces,
    renderTemplate,
} from './whatsappFormat';

const props = defineProps<{
    quickReply: QuickReplySummary | null;
    departments: DepartmentOption[];
    variables: QuickReplyVariableOption[];
    sampleValues: Record<string, string>;
    bodyMaxLength: number;
    canManageGlobal: boolean;
    /** May create corporate replies (global or by department). */
    canCreateCorporate: boolean;
    /** May create own personal replies. */
    canCreatePersonal: boolean;
    defaultType: 'corporate' | 'personal';
}>();

const open = defineModel<boolean>('open', { required: true });

const isEditing = computed(() => props.quickReply !== null);

/** The type is only chosen when creating and both types are allowed. */
const choosesType = computed(
    () =>
        !isEditing.value && props.canCreateCorporate && props.canCreatePersonal,
);

const isPersonal = computed(() => form.type === 'personal');

/** Editing another user's personal reply (supervision). */
const supervisedOwner = computed(() =>
    props.quickReply?.is_personal && !props.quickReply.is_own
        ? (props.quickReply.owner?.name ?? 'otro usuario')
        : null,
);

const form = useForm<{
    type: 'corporate' | 'personal';
    title: string;
    shortcut: string;
    body: string;
    is_global: boolean;
    department_ids: number[];
    /* «Usar al completar solicitud»: optional, '' for an ordinary reply. */
    completion_outcome: '' | 'approved' | 'rejected' | 'cancelled';
    completion_types: string[];
}>({
    type: 'corporate',
    title: '',
    shortcut: '',
    body: '',
    is_global: false,
    department_ids: [],
    completion_outcome: '',
    completion_types: [],
});

const COMPLETION_OUTCOMES = [
    { value: '', label: 'No, solo para insertar con «/»' },
    { value: 'approved', label: 'Crédito aprobado' },
    { value: 'rejected', label: 'Rechazada' },
    { value: 'cancelled', label: 'Cancelada' },
] as const;
// The type a reply already has stays listed even when it is no longer offered.
const completionTypes = computed<string[]>(() => [
    ...new Set([
        ...REQUEST_TYPE_OPTIONS,
        ...(props.quickReply?.completion_types ?? []),
    ]),
]);

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    const ownDepartments =
        props.departments.length === 1 ? [props.departments[0].id] : [];

    const type = props.quickReply
        ? props.quickReply.is_personal
            ? 'personal'
            : 'corporate'
        : !props.canCreateCorporate
          ? 'personal'
          : !props.canCreatePersonal
            ? 'corporate'
            : props.defaultType;

    validation.load({
        type,
        title: props.quickReply?.title ?? '',
        shortcut: props.quickReply?.shortcut ?? '',
        body: props.quickReply?.body ?? '',
        is_global: props.quickReply?.is_global ?? props.canManageGlobal,
        department_ids:
            props.quickReply?.departments.map((department) => department.id) ??
            ownDepartments,
        completion_outcome: props.quickReply?.completion_outcome ?? '',
        completion_types: props.quickReply?.completion_types ?? [],
    });
});

/**
 * Departments that are not deleted plus deleted ones the reply already uses
 * (the server keeps those memberships until the department is restored).
 */
const selectableDepartments = computed(() =>
    props.departments.filter(
        (department) =>
            department.is_active || form.department_ids.includes(department.id),
    ),
);

function toggleDepartment(id: number, checked: boolean): void {
    form.department_ids = checked
        ? [...new Set([...form.department_ids, id])]
        : form.department_ids.filter((departmentId) => departmentId !== id);
}

/**
 * Keep the shortcut in the stored format while typing: lowercase, no "/",
 * no spaces.
 */
function normalizeShortcut(value: string | number): void {
    form.shortcut = String(value)
        .toLowerCase()
        .replace(/^\/+/, '')
        .replace(/\s+/g, '-');
}

const bodyField = ref<InstanceType<typeof Textarea> | null>(null);

async function insertVariable(token: string): Promise<void> {
    const element = bodyField.value?.$el as HTMLTextAreaElement | undefined;
    const start = element?.selectionStart ?? form.body.length;
    const end = element?.selectionEnd ?? form.body.length;

    form.body = form.body.slice(0, start) + token + form.body.slice(end);

    await nextTick();
    element?.focus();
    element?.setSelectionRange(start + token.length, start + token.length);
}

/* Buttons: the general variables, then the request data ones. */
const generalVariables = computed(() =>
    props.variables.filter((variable) => variable.group !== 'solicitud'),
);
const requestVariables = computed(() =>
    props.variables.filter((variable) => variable.group === 'solicitud'),
);

const allowedVariables = computed(() =>
    props.variables.map((variable) => variable.value),
);

const simulateMissingContactName = ref(false);

const preview = computed(() =>
    renderTemplate(
        form.body,
        simulateMissingContactName.value
            ? { ...props.sampleValues, 'contacto.nombre': '' }
            : props.sampleValues,
        allowedVariables.value,
    ),
);

/**
 * Immediate hints; the server validates the same rules on save.
 */
const bodyWarning = computed(() => {
    if (containsHtmlTag(form.body)) {
        return 'El mensaje no puede contener etiquetas HTML. Usa *negritas*, _cursivas_ o ~tachado~.';
    }

    const { unknown, strayBraces } = inspectBraces(
        form.body,
        allowedVariables.value,
    );

    if (unknown.length > 0) {
        return `Variable no reconocida: ${unknown.join(', ')}. Usa los botones para insertar variables válidas.`;
    }

    if (strayBraces) {
        return 'Las llaves { } solo se usan para escribir variables completas.';
    }

    return undefined;
});

const validation = useFormValidation(form, {
    rules: () => ({
        title: [required('Escribe el título.'), maxLength(120)],
        shortcut: [
            required('Escribe el atajo.'),
            maxLength(32),
            pattern(
                /^[a-z0-9][a-z0-9_-]*$/,
                'Usa minúsculas sin acentos, números, guion o guion bajo, empezando con letra o número.',
            ),
        ],
        body: [
            required('Escribe el mensaje.'),
            maxLength(props.bodyMaxLength),
            () => bodyWarning.value,
        ],
        department_ids: [
            when(
                (data) => data.type === 'corporate' && !data.is_global,
                [required('Elige al menos un departamento.')],
            ),
        ],
    }),
    normalize: { title: normalizers.squish },
    requireChanges: isEditing,
});

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    };

    form.transform(({ type, ...data }) => {
        const completion = {
            completion_outcome: data.completion_outcome || null,
            completion_types: data.completion_outcome
                ? data.completion_types
                : [],
        };

        return type === 'personal'
            ? {
                  type,
                  title: data.title,
                  shortcut: data.shortcut,
                  body: data.body,
                  ...completion,
              }
            : {
                  ...data,
                  ...completion,
                  type,
                  department_ids: data.is_global ? [] : data.department_ids,
              };
    });

    if (props.quickReply) {
        form.submit(update(props.quickReply.id), options);
    } else {
        form.submit(store(), options);
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        size="xl"
        :title="
            isEditing
                ? isPersonal
                    ? 'Editar respuesta personal'
                    : 'Editar respuesta rápida'
                : isPersonal
                  ? 'Nueva respuesta personal'
                  : 'Nueva respuesta rápida'
        "
        :description="
            supervisedOwner
                ? `Respuesta personal de ${supervisedOwner}. Solo esa persona la usa; el cambio queda registrado en la auditoría.`
                : isPersonal
                  ? 'Texto propio que solo tú verás e insertarás en el chat escribiendo «/» y el atajo.'
                  : 'Texto predefinido que el equipo inserta en el chat escribiendo «/» y el atajo. Siempre se puede revisar antes de enviar.'
        "
        :processing="form.processing"
        :validation="validation"
        :submit-label="isEditing ? 'Guardar cambios' : 'Crear respuesta'"
        @submit="submit"
    >
        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
            <div class="grid content-start gap-5">
                <fieldset v-if="choosesType" class="grid gap-2">
                    <legend class="mb-1 text-sm font-medium">Tipo</legend>
                    <div class="grid gap-2 sm:grid-cols-2" role="radiogroup">
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="!isPersonal"
                            class="flex items-start gap-3 rounded-xl border bg-card p-3 text-left text-sm shadow-(--shadow-control) transition-[border-color,background-color,box-shadow,translate] duration-(--duration-base) ease-(--ease-spring) outline-none hover:-translate-y-px hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring active:translate-y-0"
                            :class="
                                !isPersonal &&
                                'border-primary/60 bg-primary-soft/60 ring-1 ring-primary/30'
                            "
                            @click="form.type = 'corporate'"
                        >
                            <Building2
                                class="mt-0.5 size-4 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <span>
                                <span class="block font-medium"
                                    >Corporativa</span
                                >
                                <span class="text-xs text-muted-foreground"
                                    >Para todos o para los departamentos que
                                    elijas.</span
                                >
                            </span>
                        </button>
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="isPersonal"
                            class="flex items-start gap-3 rounded-xl border bg-card p-3 text-left text-sm shadow-(--shadow-control) transition-[border-color,background-color,box-shadow,translate] duration-(--duration-base) ease-(--ease-spring) outline-none hover:-translate-y-px hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring active:translate-y-0"
                            :class="
                                isPersonal &&
                                'border-primary/60 bg-primary-soft/60 ring-1 ring-primary/30'
                            "
                            @click="form.type = 'personal'"
                        >
                            <Lock
                                class="mt-0.5 size-4 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <span>
                                <span class="block font-medium">Personal</span>
                                <span class="text-xs text-muted-foreground"
                                    >Solo tú la verás y la usarás.</span
                                >
                            </span>
                        </button>
                    </div>
                </fieldset>
                <p
                    v-else-if="isPersonal"
                    class="flex items-start gap-2 rounded-xl border border-dashed bg-surface-sunken/60 p-3 text-sm text-muted-foreground"
                >
                    <Lock class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    {{
                        supervisedOwner
                            ? `Respuesta personal de ${supervisedOwner}: no se comparte con nadie más.`
                            : 'Respuesta personal: no se comparte con ningún departamento ni con otros usuarios.'
                    }}
                </p>

                <FormField
                    id="quick-reply-title"
                    label="Título"
                    :error="validation.error('title')"
                    hint="Nombre descriptivo para encontrarla en la lista."
                >
                    <Input
                        id="quick-reply-title"
                        v-model="form.title"
                        maxlength="120"
                        placeholder="Saludo inicial"
                        v-bind="validation.field('title', 'quick-reply-title')"
                    />
                </FormField>

                <FormField
                    id="quick-reply-shortcut"
                    label="Atajo"
                    :error="validation.error('shortcut')"
                    :help="{
                        description:
                            'Palabra que se escribe después de «/» en el chat para insertar esta respuesta.',
                        howTo: 'Usa minúsculas sin acentos, números, guion (-) o guion bajo (_). Debe empezar con letra o número. No escribas la «/».',
                        example: 'saludo',
                        warning: isPersonal
                            ? 'No puede repetirse con otra de tus respuestas personales. Puede coincidir con una corporativa: en el chat aparecerán en grupos separados.'
                            : 'No puede repetirse con otra respuesta disponible para todos ni con otra que comparta algún departamento.',
                    }"
                >
                    <div class="flex">
                        <span
                            class="inline-flex items-center rounded-l-md border border-r-0 bg-primary-soft px-3 font-mono text-sm font-semibold text-primary-soft-foreground"
                            aria-hidden="true"
                            >/</span
                        >
                        <Input
                            id="quick-reply-shortcut"
                            :model-value="form.shortcut"
                            maxlength="32"
                            autocomplete="off"
                            spellcheck="false"
                            class="rounded-l-none font-mono"
                            placeholder="saludo"
                            v-bind="
                                validation.field(
                                    'shortcut',
                                    'quick-reply-shortcut',
                                )
                            "
                            @update:model-value="normalizeShortcut"
                        />
                    </div>
                </FormField>

                <div class="grid gap-2">
                    <div class="flex items-center gap-1.5">
                        <Label for="quick-reply-body">Mensaje</Label>
                        <FieldHelp
                            title="Mensaje"
                            :help="{
                                description:
                                    'Texto plano que se insertará en el chat. Admite el formato de WhatsApp: *negritas*, _cursivas_, ~tachado~ y ```monoespaciado```.',
                                howTo: 'Las variables se reemplazan al insertar la respuesta. Si una variable no tiene valor quedará en blanco y se avisará al agente.',
                                example:
                                    'Hola {contacto.nombre}, soy {agente.nombre} de {empresa.nombre}.',
                                warning:
                                    'No se permite HTML ni variables fuera de la lista.',
                            }"
                        />
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span
                            class="inline-flex items-center gap-1 text-xs text-muted-foreground"
                        >
                            <Braces class="size-3.5" aria-hidden="true" />
                            Insertar:
                        </span>
                        <Button
                            v-for="variable in generalVariables"
                            :key="variable.value"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="h-7 rounded-full px-2.5 text-xs"
                            :title="`Inserta ${variable.token}`"
                            @click="insertVariable(variable.token)"
                        >
                            {{ variable.label }}
                        </Button>
                        <FieldHelp
                            title="Variables"
                            :help="{
                                description:
                                    'Datos que se completan automáticamente al usar la respuesta.',
                                howTo:
                                    'Coloca el cursor donde quieras el dato y pulsa el botón. Solo existen estas variables: ' +
                                    variables
                                        .map((variable) => variable.token)
                                        .join(', ') +
                                    '.',
                                warning:
                                    'Cualquier otro texto entre llaves será rechazado.',
                            }"
                        />
                    </div>
                    <div
                        v-if="requestVariables.length > 0"
                        class="flex flex-wrap items-center gap-1.5"
                    >
                        <span
                            class="inline-flex items-center gap-1 text-xs text-muted-foreground"
                        >
                            <ClipboardList
                                class="size-3.5"
                                aria-hidden="true"
                            />
                            Datos de la solicitud:
                        </span>
                        <Button
                            v-for="variable in requestVariables"
                            :key="variable.value"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="h-7 rounded-full px-2.5 text-xs"
                            :title="`Inserta ${variable.token}`"
                            @click="insertVariable(variable.token)"
                        >
                            {{ variable.label }}
                        </Button>
                        <FieldHelp
                            title="Datos de la solicitud"
                            :help="{
                                description:
                                    'Los datos de la solicitud que se toman del mensaje del gestor y se confirman al completarla (Cliente, Producto, Monto solicitado…).',
                                howTo: 'Inserta la variable donde quieras el dato. También basta con dejar una línea «Etiqueta:» vacía, por ejemplo «Producto:» o «Monto solicitado: $»: al insertar la respuesta en una conversación se completa con el dato del mismo nombre.',
                                example: 'Producto: {solicitud.producto}',
                                warning:
                                    'Si la conversación no tiene ese dato, queda en blanco y se avisa al agente. La respuesta siempre se inserta para revisarla; nunca se envía sola.',
                            }"
                        />
                    </div>
                    <Textarea
                        id="quick-reply-body"
                        ref="bodyField"
                        v-model="form.body"
                        rows="6"
                        class="max-h-72 min-h-32"
                        placeholder="Hola {contacto.nombre}, gracias por escribirnos."
                        v-bind="validation.field('body', 'quick-reply-body')"
                    />
                    <p
                        v-if="bodyWarning && !validation.error('body')"
                        class="text-xs text-foreground"
                        aria-live="polite"
                    >
                        {{ bodyWarning }}
                    </p>
                    <InputError
                        id="quick-reply-body-error"
                        :message="validation.error('body')"
                    />
                </div>

                <fieldset v-if="!isPersonal" class="grid gap-3">
                    <legend
                        class="mb-1 flex items-center gap-1.5 text-sm font-medium"
                    >
                        Disponibilidad
                        <FieldHelp
                            title="Disponibilidad"
                            :help="{
                                description:
                                    'Define quién puede usar esta respuesta en sus conversaciones.',
                                howTo: canManageGlobal
                                    ? 'Elige «Disponible para todos los departamentos» o marca los departamentos que la usarán.'
                                    : 'Marca uno o varios de tus departamentos.',
                                warning: canManageGlobal
                                    ? undefined
                                    : 'Solo quienes ven toda la organización pueden publicar respuestas para todos los departamentos.',
                            }"
                        />
                    </legend>
                    <div class="grid gap-2 sm:grid-cols-2" role="radiogroup">
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="form.is_global"
                            :disabled="!canManageGlobal"
                            class="flex items-start gap-3 rounded-xl border bg-card p-3 text-left text-sm shadow-(--shadow-control) transition-[border-color,background-color,box-shadow,translate] duration-(--duration-base) ease-(--ease-spring) outline-none hover:-translate-y-px hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring active:translate-y-0 disabled:cursor-not-allowed disabled:opacity-50"
                            :class="
                                form.is_global &&
                                'border-primary/60 bg-primary-soft/60 ring-1 ring-primary/30'
                            "
                            @click="form.is_global = true"
                        >
                            <Globe
                                class="mt-0.5 size-4 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <span>
                                <span class="block font-medium"
                                    >Disponible para todos los
                                    departamentos</span
                                >
                                <span class="text-xs text-muted-foreground"
                                    >Cualquier persona con permiso de usar
                                    respuestas rápidas.</span
                                >
                            </span>
                        </button>
                        <button
                            type="button"
                            role="radio"
                            :aria-checked="!form.is_global"
                            class="flex items-start gap-3 rounded-xl border bg-card p-3 text-left text-sm shadow-(--shadow-control) transition-[border-color,background-color,box-shadow,translate] duration-(--duration-base) ease-(--ease-spring) outline-none hover:-translate-y-px hover:border-border-strong focus-visible:ring-2 focus-visible:ring-ring active:translate-y-0"
                            :class="
                                !form.is_global &&
                                'border-primary/60 bg-primary-soft/60 ring-1 ring-primary/30'
                            "
                            @click="form.is_global = false"
                        >
                            <Users
                                class="mt-0.5 size-4 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <span>
                                <span class="block font-medium"
                                    >Departamentos seleccionados</span
                                >
                                <span class="text-xs text-muted-foreground"
                                    >Solo los miembros de los departamentos
                                    elegidos.</span
                                >
                            </span>
                        </button>
                    </div>
                    <InputError :message="validation.error('is_global')" />

                    <template v-if="!form.is_global">
                        <p
                            v-if="selectableDepartments.length === 0"
                            class="rounded-xl border border-dashed p-3 text-sm text-muted-foreground"
                        >
                            No hay departamentos activos disponibles.
                        </p>
                        <div
                            v-else
                            class="grid max-h-44 gap-1 overflow-y-auto rounded-xl border bg-surface-sunken/40 scroll-fade-y p-1 sm:grid-cols-2"
                        >
                            <Label
                                v-for="department in selectableDepartments"
                                :key="department.id"
                                class="flex min-h-9 cursor-pointer items-center gap-3 rounded-lg px-2 py-1.5 font-normal hover:bg-card pointer-coarse:min-h-11"
                            >
                                <Checkbox
                                    :model-value="
                                        form.department_ids.includes(
                                            department.id,
                                        )
                                    "
                                    @update:model-value="
                                        (checked) =>
                                            toggleDepartment(
                                                department.id,
                                                checked === true,
                                            )
                                    "
                                />
                                <DepartmentTag
                                    :name="department.name"
                                    :color="department.color"
                                    :muted="!department.is_active"
                                />
                            </Label>
                        </div>
                        <InputError
                            :message="validation.error('department_ids')"
                        />
                    </template>
                </fieldset>

                <!-- Optional: the reply sent to the field manager on completing a request. -->
                <fieldset class="grid gap-2" data-completion-settings>
                    <legend class="mb-1 text-sm font-medium">
                        ¿Usar al completar solicitud?
                    </legend>
                    <p class="text-xs text-muted-foreground">
                        Opcional. Al completar una solicitud con este resultado
                        se propone y envía al asesor, llena con los datos del
                        formulario (Producto, Cliente, Monto autorizado,
                        Desembolso, Cantidad a pagar…). Con «/» se sigue
                        insertando igual que siempre.
                    </p>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label class="grid gap-1 text-xs font-semibold">
                            Resultado
                            <select
                                v-model="form.completion_outcome"
                                class="h-9 rounded-md border bg-background px-2 text-sm font-normal"
                            >
                                <option
                                    v-for="option in COMPLETION_OUTCOMES"
                                    :key="option.value"
                                    :value="option.value"
                                >
                                    {{ option.label }}
                                </option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-xs font-semibold">
                            Tipo de crédito
                            <select
                                :value="form.completion_types[0] ?? ''"
                                class="h-9 rounded-md border bg-background px-2 text-sm font-normal disabled:opacity-50"
                                :disabled="!form.completion_outcome"
                                @change="
                                    (event) => {
                                        const value = (
                                            event.target as HTMLSelectElement
                                        ).value;
                                        form.completion_types = value
                                            ? [value]
                                            : [];
                                    }
                                "
                            >
                                <option value="">Cualquier tipo</option>
                                <option
                                    v-for="type in completionTypes"
                                    :key="type"
                                    :value="type"
                                >
                                    {{ type }}
                                </option>
                            </select>
                        </label>
                    </div>
                    <InputError
                        :message="
                            validation.error('completion_outcome') ??
                            validation.error('completion_types')
                        "
                    />
                </fieldset>
            </div>

            <aside
                class="grid content-start gap-2 rounded-2xl border bg-surface-sunken/40 p-3 lg:sticky lg:top-0"
            >
                <p class="text-sm font-medium">Vista previa</p>
                <p class="text-xs text-muted-foreground">
                    Con valores de ejemplo. En el chat se usarán los datos
                    reales de la conversación.
                </p>
                <QuickReplyPreview
                    :text="preview.text"
                    :missing="preview.missing"
                    :variables="variables"
                    :max-length="bodyMaxLength"
                    :caption="form.shortcut ? `/${form.shortcut}` : undefined"
                />
                <Label
                    class="flex cursor-pointer items-center gap-2 text-xs font-normal text-muted-foreground"
                >
                    <Checkbox
                        :model-value="simulateMissingContactName"
                        @update:model-value="
                            (checked) =>
                                (simulateMissingContactName = checked === true)
                        "
                    />
                    Ver cómo queda si el cliente no tiene nombre guardado
                </Label>
                <p class="-mt-1 pl-6 text-xs text-muted-foreground">
                    Solo cambia esta vista previa; no crea ni modifica
                    contactos.
                </p>
            </aside>
        </div>
    </FormDialog>
</template>
