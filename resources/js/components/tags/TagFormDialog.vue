<script setup lang="ts">
import { Tag } from '@lucide/vue';
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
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

const form = useForm<{
    name: string;
    description: string;
    color: AppColor;
    is_branch: boolean;
}>({
    name: '',
    description: '',
    color: 'blue',
    is_branch: false,
});

const validation = useFormValidation(form, {
    rules: {
        name: [required('Escribe el nombre.'), maxLength(60)],
        description: [maxLength(255)],
        color: [required('Elige un color.')],
    },
    normalize: { name: normalizers.squish },
    requireChanges: isEditing,
});

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }

    validation.load({
        name: props.tag?.name ?? '',
        description: props.tag?.description ?? '',
        color: props.tag?.color ?? 'blue',
        is_branch: props.tag?.is_branch ?? false,
    });
});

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
        description="Las etiquetas clasifican contactos y conversaciones. No otorgan permisos ni cambian estados."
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
