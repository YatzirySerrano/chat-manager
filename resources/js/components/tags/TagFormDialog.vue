<script setup lang="ts">
import { Tag } from '@lucide/vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import ColorPicker from '@/components/ColorPicker.vue';
import DirectoryAvatar from '@/components/directory/DirectoryAvatar.vue';
import FormDialog from '@/components/FormDialog.vue';
import FormField from '@/components/FormField.vue';
import TagBadge from '@/components/tags/TagBadge.vue';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useFormValidation } from '@/composables/useFormValidation';
import { maxLength, normalizers, required } from '@/lib/validation';
import { store, update } from '@/routes/tags';
import type { AppColor, ColorSwatch, TagSummary } from '@/types';

const props = defineProps<{
    tag: TagSummary | null;
    colors: ColorSwatch[];
}>();

const open = defineModel<boolean>('open', { required: true });

const isEditing = computed(() => props.tag !== null);

/** Offered when the notice is turned on; {{motivo}} is the tag's name (SendServiceBlockedNotice). */
const DEFAULT_BLOCK_MESSAGE =
    'Hola, {{nombre}}. Por el momento no podemos recibir ni validar tus solicitudes. Motivo: {{motivo}}. Comunícate con tu gerente para más información.';

/** «Avisar al gestor el motivo»: off, the tag is saved without a message. */
const notifies = ref(false);

const form = useForm<{
    name: string;
    description: string;
    color: AppColor;
    is_branch: boolean;
    blocks_service: boolean;
    block_message: string;
}>({
    name: '',
    description: '',
    color: 'blue',
    is_branch: false,
    blocks_service: false,
    block_message: '',
});

const validation = useFormValidation(form, {
    rules: {
        name: [required('Escribe el nombre.'), maxLength(60)],
        description: [maxLength(255)],
        block_message: [
            (value) =>
                form.blocks_service &&
                notifies.value &&
                String(value ?? '').trim() === ''
                    ? 'Escribe el mensaje o apaga el aviso.'
                    : null,
            maxLength(1000),
        ],
        color: [required('Elige un color.')],
    },
    normalize: { name: normalizers.squish },
    requireChanges: isEditing,
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    notifies.value = Boolean(props.tag?.block_message);
    validation.load({
        name: props.tag?.name ?? '',
        description: props.tag?.description ?? '',
        color: props.tag?.color ?? 'blue',
        is_branch: props.tag?.is_branch ?? false,
        blocks_service: props.tag?.blocks_service ?? false,
        block_message: props.tag?.block_message ?? '',
    });
});

function toggleBlock(value: boolean): void {
    form.blocks_service = value;

    // Blocking offers the notice already on.
    toggleNotice(value);
}

function toggleNotice(value: boolean): void {
    notifies.value = value;
    form.block_message = value
        ? props.tag?.block_message || DEFAULT_BLOCK_MESSAGE
        : '';
}

const previewName = computed(
    () => form.name.trim().replace(/\s+/g, ' ') || 'Nombre de la etiqueta',
);

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
        },
    };

    if (props.tag) {
        form.submit(update(props.tag.id), options);
    } else {
        form.submit(store(), options);
    }
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="isEditing ? 'Editar etiqueta' : 'Nueva etiqueta'"
        description="Las etiquetas clasifican contactos y conversaciones. No otorgan permisos."
        :processing="form.processing"
        :validation="validation"
        :submit-label="isEditing ? 'Guardar cambios' : 'Crear etiqueta'"
        @submit="submit"
    >
        <div class="grid gap-5">
            <FormField
                id="tag-name"
                label="Nombre"
                :error="validation.error('name')"
                :help="{
                    description:
                        'Texto corto que verá el equipo en contactos y conversaciones.',
                    howTo: 'Usa una o dos palabras. No se distinguen mayúsculas de minúsculas: «VIP» y «vip» son la misma etiqueta.',
                    example: 'Cliente frecuente',
                }"
            >
                <Input
                    id="tag-name"
                    v-model="form.name"
                    maxlength="60"
                    v-bind="validation.field('name', 'tag-name')"
                />
            </FormField>

            <FormField
                id="tag-description"
                label="Descripción (opcional)"
                :error="validation.error('description')"
                hint="Explica cuándo aplicarla para que todos la usen igual."
            >
                <Textarea
                    id="tag-description"
                    v-model="form.description"
                    rows="2"
                    maxlength="255"
                    v-bind="validation.field('description', 'tag-description')"
                />
            </FormField>

            <label
                for="tag-is-branch"
                class="flex cursor-pointer items-start gap-3 rounded-lg border p-3"
            >
                <Switch
                    id="tag-is-branch"
                    v-model="form.is_branch"
                    class="mt-0.5"
                    aria-describedby="tag-is-branch-hint"
                />
                <span class="grid gap-0.5">
                    <span class="text-sm font-medium">Es sucursal</span>
                    <span
                        id="tag-is-branch-hint"
                        class="text-xs text-muted-foreground"
                    >
                        Los contactos con esta etiqueta pertenecen a esa
                        sucursal. Mesa de Control, los reportes y la API toman
                        la sucursal de aquí, aunque la solicitud diga otra.
                    </span>
                </span>
            </label>

            <div class="grid gap-3 rounded-lg border p-3">
                <label
                    for="tag-blocks-service"
                    class="flex cursor-pointer items-start gap-3"
                >
                    <Switch
                        id="tag-blocks-service"
                        :model-value="form.blocks_service"
                        class="mt-0.5"
                        aria-describedby="tag-blocks-service-hint"
                        @update:model-value="toggleBlock"
                    />
                    <span class="grid gap-0.5">
                        <span class="text-sm font-medium"
                            >Bloquea la atención</span
                        >
                        <span
                            id="tag-blocks-service-hint"
                            class="text-xs text-muted-foreground"
                        >
                            Las solicitudes de los contactos con esta etiqueta
                            no se pueden aceptar ni completar, y el chat muestra
                            un aviso rojo. Al quitarles la etiqueta se vuelven a
                            atender.
                        </span>
                    </span>
                </label>
                <label
                    v-if="form.blocks_service"
                    for="tag-block-notifies"
                    class="flex cursor-pointer items-start gap-3 border-t pt-3"
                >
                    <Switch
                        id="tag-block-notifies"
                        :model-value="notifies"
                        class="mt-0.5"
                        aria-describedby="tag-block-notifies-hint"
                        @update:model-value="toggleNotice"
                    />
                    <span class="grid gap-0.5">
                        <span class="text-sm font-medium"
                            >Avisar al gestor el motivo</span
                        >
                        <span
                            id="tag-block-notifies-hint"
                            class="text-xs text-muted-foreground"
                        >
                            Cuando escriba, el sistema le responde solo por qué
                            no se le atiende, una vez al día por conversación.
                        </span>
                    </span>
                </label>
                <FormField
                    v-if="form.blocks_service && notifies"
                    id="tag-block-message"
                    label="Mensaje para el gestor"
                    :error="validation.error('block_message')"
                    hint="{{nombre}} pone su nombre y {{motivo}} el nombre de esta etiqueta."
                >
                    <Textarea
                        id="tag-block-message"
                        v-model="form.block_message"
                        rows="3"
                        maxlength="1000"
                        v-bind="
                            validation.field(
                                'block_message',
                                'tag-block-message',
                            )
                        "
                    />
                </FormField>
            </div>

            <ColorPicker
                v-model="form.color"
                :colors="colors"
                group-label="Color de la etiqueta"
                :error="validation.error('color')"
            />

            <div
                class="flex items-center gap-3 rounded-xl border border-dashed bg-surface-sunken/60 p-3"
                aria-live="polite"
            >
                <DirectoryAvatar
                    :name="previewName"
                    :icon="Tag"
                    :color="form.color"
                    shape="square"
                    class="motion-safe:transition-[background] motion-safe:duration-(--duration-base)"
                />
                <div class="grid min-w-0 gap-1">
                    <p class="text-xs font-medium text-muted-foreground">
                        Así se verá la etiqueta
                    </p>
                    <TagBadge
                        :name="previewName"
                        :color="form.color"
                        size="md"
                        class="max-w-full"
                    />
                </div>
            </div>
        </div>
    </FormDialog>
</template>
