<script setup lang="ts">
import { Link, router } from "@inertiajs/vue3";
import {
    CircleHelp,
    Copy,
    ExternalLink,
    History,
    Mail,
    Megaphone,
    MessagesSquare,
    NotebookPen,
    PenLine,
    Phone,
    UserPlus,
    UserRound,
    X,
} from "@lucide/vue";
import { computed, defineAsyncComponent, ref, watch } from "vue";
import { toast } from "vue-sonner";
import ChannelIcon from "@/components/connections/ChannelIcon.vue";
import RenameContactDialog from "@/components/contacts/RenameContactDialog.vue";
import SaveContactDialog from "@/components/contacts/SaveContactDialog.vue";
import UnsavedContactBadge from "@/components/contacts/UnsavedContactBadge.vue";
import WhatsAppProfileCard from "@/components/contacts/WhatsAppProfileCard.vue";
import CompletedBadge from "@/components/conversations/CompletedBadge.vue";
import ConversationStatusBadge from "@/components/conversations/ConversationStatusBadge.vue";
import SlaBadge from "@/components/sla/SlaBadge.vue";
import CustomerWindowIndicator from "@/components/conversations/CustomerWindowIndicator.vue";
import CategoryBadge from "@/components/categories/CategoryBadge.vue";
import ReadinessBadge from "@/components/conversations/ReadinessBadge.vue";
import RequestOutcomeCard from "@/components/conversations/RequestOutcomeCard.vue";
import RequestReprocessCard from "@/components/conversations/RequestReprocessCard.vue";
import MultipleRequestsCard from "@/components/conversations/MultipleRequestsCard.vue";
import DepartmentTag from "@/components/DepartmentTag.vue";
import ExportMenu from "@/components/ExportMenu.vue";
import TagPicker from "@/components/tags/TagPicker.vue";
import { AppSelect } from "@/components/ui/app-select";
import { Button } from "@/components/ui/button";
import { useInitials } from "@/composables/useInitials";
import type { ViewerItem } from "@/lib/conversations/media";
import { formatDate, formatDateTime } from "@/lib/format";
import "@/components/chat/chat.css";
import { formatPhone } from "@/lib/phone";
import {
    rename as renameContact,
    save as saveContact,
} from "@/routes/conversations/contact";
import { update as updateCategory } from "@/routes/conversations/category";
import RequestFieldsSection from "@/components/conversations/RequestFieldsSection.vue";
import {
    requestFacts,
    requestTitle,
    resultClasses,
    resultLabel,
} from "@/components/conversations/requestSummary";
import { update as updateTags } from "@/routes/conversations/tags";
import type {
    ConversationCategoryRef,
    ConversationDetails,
    ConversationSummary,
    CustomerWindow,
} from "@/types";

// Loaded the first time it is shown: it is not needed to paint the page.
const MediaViewer = defineAsyncComponent(
    () => import("@/components/conversations/MediaViewer.vue"),
);
const ContactFullHistoryDialog = defineAsyncComponent(
    () => import("@/components/conversations/ContactFullHistoryDialog.vue"),
);

/**
 * Right panel of the inbox: who the customer is, where they verifiably came
 * from, the tags, who attends the conversation, its previous conversations
 * (only those the viewer may see) and the contact's latest private notes.
 */
const props = defineProps<{
    conversation: ConversationSummary;
    window: CustomerWindow;
    details: ConversationDetails;
    contactUrl: string | null;
    /** Active request categories the conversation can be classified with. */
    categories?: ConversationCategoryRef[];
}>();

/*
 * Request category: chosen from the active catalog by whoever may
 * (can.categorize). A deleted category the conversation still carries stays
 * listed as history until it is changed.
 */
const categoryOptions = computed(() => {
    const options = [...(props.categories ?? [])];
    const current = props.conversation.category;

    if (current && !options.some((option) => option.id === current.id)) {
        options.unshift(current);
    }

    return options;
});
const savingCategory = ref(false);

const categorySelectOptions = computed(() => [
    { value: null, label: "Sin categoría" },
    ...categoryOptions.value.map((category) => ({
        value: category.id,
        label: `${category.name}${category.is_active === false ? " (eliminada)" : ""}`,
        disabled: category.is_active === false,
    })),
]);

function changeCategory(selected: number | null | undefined): void {
    const value = selected ?? null;

    if (value === (props.conversation.category?.id ?? null)) {
        return;
    }

    router.put(
        updateCategory.url(props.conversation.id),
        { category_id: value },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (savingCategory.value = true),
            onError: (errors) =>
                toast.error(
                    errors.category_id ??
                        errors.conversation ??
                        "No se pudo cambiar la categoría. Inténtalo de nuevo.",
                ),
            onFinish: () => (savingCategory.value = false),
        },
    );
}

const isWebChat = computed(
    () => props.conversation.connection.channel === "web_chat",
);
const windowApplies = computed(() => props.window.status !== "not_applicable");
const differentProfileName = computed(
    () =>
        props.details.contact.profile_name !== null &&
        props.details.contact.profile_name !== "" &&
        props.details.contact.profile_name !== props.details.contact.name,
);

const emit = defineEmits<{
    close: [];
    select: [conversationId: number];
}>();

/*
 * «Solicitudes del contacto»: every request of the contact the viewer may
 * see, the one being viewed included and marked «Estás aquí». The latest few
 * at a glance (the current one always among them, kept in its place at the
 * end when it is older), «Ver todas (N)» for the rest the panel received,
 * and «Conversación completa» for the whole history read as one chat
 * (mounted the first time it is opened).
 */
const PREVIOUS_VISIBLE = 5;
const showAllPrevious = ref(false);
const fullHistoryOpen = ref(false);
const fullHistoryMounted = ref(false);
const previousTotal = computed(
    () => props.details.historyTotal ?? props.details.history.length,
);

/** The request being viewed (older payloads without `current`: by id). */
function isCurrentRequest(request: { id: number; current?: boolean }): boolean {
    return request.current ?? request.id === props.conversation.id;
}

const visiblePrevious = computed(() => {
    if (showAllPrevious.value) {
        return props.details.history;
    }

    const shown = props.details.history.slice(0, PREVIOUS_VISIBLE);
    const current = props.details.history.find(isCurrentRequest);

    return current && !shown.includes(current) ? [...shown, current] : shown;
});

function openFullHistory(): void {
    fullHistoryMounted.value = true;
    fullHistoryOpen.value = true;
}

watch(
    () => props.conversation.id,
    () => {
        showAllPrevious.value = false;
        fullHistoryOpen.value = false;
    },
);

/* "Guardar contacto": a provisional customer enters the directory. */
const saveContactOpen = ref(false);
/* "Editar nombre": the official name, for the whole team. */
const renameContactOpen = ref(false);
const panel = ref<HTMLElement | null>(null);

/**
 * Once saved, the "Guardar contacto" button is gone: focus moves to the
 * contact's link (or the panel) instead of falling back to the page body.
 * While the contact is still unsaved the dialog returns to its trigger.
 */
function contactLinkElement(): HTMLElement | null {
    if (props.details.contact.can_save) {
        return null;
    }

    return (
        panel.value?.querySelector<HTMLElement>("[data-contact-link]") ??
        panel.value
    );
}

/**
 * Origin links come from the provider; only web links are rendered.
 */
const { getInitials } = useInitials();
const initials = computed(() =>
    getInitials(props.details.contact.display_name),
);

/*
 * The customer's WhatsApp profile picture (a private copy, WhatsApp Web
 * only): it covers the initials and opens larger in the media viewer.
 * Without it, or when it fails to load, the initials stay.
 */
const photoFailed = ref(false);
const photoOpen = ref(false);
const photo = computed(() =>
    photoFailed.value ? null : (props.details.contact.avatar_url ?? null),
);
const photoItems = computed<ViewerItem[]>(() =>
    photo.value
        ? [
              {
                  id: props.details.contact.id,
                  kind: "image",
                  src: photo.value,
                  downloadUrl: null,
                  name: `Foto de perfil de ${props.details.contact.display_name}`,
                  caption: null,
                  author: props.details.contact.display_name,
                  at: props.details.whatsappProfile?.fetched_at ?? null,
              },
          ]
        : [],
);

watch(
    () => props.details.contact.avatar_url,
    () => {
        photoFailed.value = false;
    },
);

/* Phone and e-mail are what gets pasted elsewhere most: one click copies them. */
async function copy(
    value: string | null | undefined,
    done: string,
): Promise<void> {
    if (!value) {
        return;
    }

    try {
        await navigator.clipboard.writeText(value);
        toast.success(done);
    } catch {
        toast.error(
            "No se pudo copiar. Selecciona el texto y cópialo con Ctrl+C.",
        );
    }
}

function safeUrl(url: string | null): string | null {
    return url !== null && /^https?:\/\//i.test(url) ? url : null;
}
</script>

<template>
    <aside
        ref="panel"
        tabindex="-1"
        class="flex h-full min-h-0 w-full min-w-0 flex-col border-l bg-surface-sunken outline-none motion-safe:animate-in motion-safe:duration-300 motion-safe:ease-(--ease-out-quint) motion-safe:fade-in motion-safe:slide-in-from-right-4"
        aria-label="Información del cliente y de la conversación"
    >
        <header
            class="relative z-10 flex min-h-14 shrink-0 items-center justify-between gap-2 glass-bar px-4 py-2 sm:min-h-16"
        >
            <h2 class="font-display text-lg font-semibold">Detalles</h2>
            <Button
                variant="ghost"
                size="icon-sm"
                class="rounded-full text-muted-foreground transition-[rotate,background-color,color] hover:rotate-90 pointer-coarse:size-10"
                title="Cerrar el panel de detalles"
                aria-label="Cerrar el panel de detalles"
                @click="emit('close')"
            >
                <X aria-hidden="true" />
            </Button>
        </header>

        <!--
            Each part of the panel is a card on the sunken canvas; they rise
            one after another when the panel opens.
        -->
        <div
            class="grid min-h-0 flex-1 reveal-stagger auto-rows-max grid-cols-1 content-start gap-3 overflow-x-hidden overflow-y-auto p-3"
        >
            <section
                class="relative grid grid-cols-1 gap-3 rounded-xl border bg-card px-4 pt-4 pb-4"
            >
                <div class="relative flex items-start gap-3.5">
                    <component
                        :is="photo ? 'button' : 'span'"
                        v-bind="
                            photo
                                ? {
                                      type: 'button',
                                      title: 'Ver la foto de perfil',
                                      'aria-label': `Ver la foto de perfil de ${details.contact.display_name}`,
                                  }
                                : { 'aria-hidden': 'true' }
                        "
                        class="relative flex size-14 shrink-0 items-center justify-center overflow-hidden rounded-full bg-primary-soft text-lg font-semibold text-primary-soft-foreground outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        :class="photo && 'cursor-zoom-in'"
                        data-details-avatar
                        @click="photo ? (photoOpen = true) : undefined"
                    >
                        <template v-if="initials">{{ initials }}</template>
                        <UserRound v-else class="size-5" />
                        <img
                            v-if="photo"
                            :src="photo"
                            alt=""
                            loading="lazy"
                            decoding="async"
                            referrerpolicy="no-referrer"
                            class="absolute inset-0 size-full object-cover"
                            data-details-avatar-photo
                            @error="photoFailed = true"
                        />
                    </component>
                    <div class="min-w-0 flex-1 pt-1">
                        <p
                            class="line-clamp-2 text-lg leading-snug font-semibold break-words"
                            :title="details.contact.name"
                        >
                            {{ details.contact.name }}
                        </p>
                        <UnsavedContactBadge
                            v-if="!details.contact.is_saved"
                            class="mt-1"
                            label="Contacto no guardado"
                        />
                        <p
                            v-if="isWebChat || differentProfileName"
                            class="truncate text-xs text-muted-foreground"
                        >
                            <template v-if="isWebChat"
                                >Visitante web<template
                                    v-if="differentProfileName"
                                >
                                    · se presentó como
                                    {{ details.contact.profile_name }}</template
                                ></template
                            >
                            <template v-else
                                >En {{ conversation.connection.channel_label }}:
                                {{ details.contact.profile_name }}</template
                            >
                        </p>
                    </div>
                </div>
                <dl
                    class="relative grid gap-1 rounded-xl bg-card/70 p-2 text-sm ring-1 ring-border/60"
                >
                    <div class="flex items-center gap-2">
                        <dt class="sr-only">Teléfono</dt>
                        <Phone
                            class="size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <dd class="min-w-0 flex-1">
                            <button
                                v-if="details.contact.phone_e164"
                                type="button"
                                class="group/copy -mx-1.5 flex max-w-full items-center gap-1.5 rounded-md px-1.5 py-0.5 tabular-nums outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:min-h-10"
                                title="Copiar el teléfono"
                                data-copy="phone"
                                @click="
                                    copy(
                                        details.contact.phone_e164,
                                        'Teléfono copiado',
                                    )
                                "
                            >
                                <span class="truncate">{{
                                    formatPhone(details.contact.phone_e164)
                                }}</span>
                                <Copy
                                    class="size-3.5 shrink-0 text-muted-foreground opacity-0 transition-opacity duration-(--duration-fast) group-hover/copy:opacity-100 group-focus-visible/copy:opacity-100 pointer-coarse:opacity-100"
                                    aria-hidden="true"
                                />
                            </button>
                            <span v-else class="text-muted-foreground"
                                >Sin teléfono</span
                            >
                        </dd>
                    </div>
                    <div
                        v-if="details.contact.email"
                        class="flex items-center gap-2"
                    >
                        <dt class="sr-only">Correo</dt>
                        <Mail
                            class="size-4 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <dd class="min-w-0 flex-1">
                            <button
                                type="button"
                                class="group/copy -mx-1.5 flex max-w-full items-center gap-1.5 rounded-md px-1.5 py-0.5 outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:min-h-10"
                                :title="`Copiar ${details.contact.email}`"
                                data-copy="email"
                                @click="
                                    copy(
                                        details.contact.email,
                                        'Correo copiado',
                                    )
                                "
                            >
                                <span class="truncate">{{
                                    details.contact.email
                                }}</span>
                                <Copy
                                    class="size-3.5 shrink-0 text-muted-foreground opacity-0 transition-opacity duration-(--duration-fast) group-hover/copy:opacity-100 group-focus-visible/copy:opacity-100 pointer-coarse:opacity-100"
                                    aria-hidden="true"
                                />
                            </button>
                        </dd>
                    </div>
                    <div
                        v-if="details.contact.first_interaction_at"
                        class="text-sm text-muted-foreground"
                    >
                        <dt class="inline">Cliente desde:</dt>
                        <dd class="ml-1 inline">
                            {{
                                formatDate(details.contact.first_interaction_at)
                            }}
                        </dd>
                    </div>
                </dl>
                <p
                    v-if="!details.contact.is_saved"
                    class="text-sm text-muted-foreground"
                >
                    Los datos técnicos de esta conversación (teléfono o
                    identificador del canal) se conservan aunque no lo guardes.
                </p>
                <div class="relative flex flex-wrap gap-2">
                    <Button
                        v-if="details.contact.can_rename"
                        variant="outline"
                        size="sm"
                        class="rounded-full pointer-coarse:h-10"
                        title="Cambiar el nombre que ve todo el equipo"
                        @click="renameContactOpen = true"
                    >
                        <PenLine aria-hidden="true" />
                        Editar nombre
                    </Button>
                    <Button
                        v-if="details.contact.can_save"
                        size="sm"
                        class="rounded-full pointer-coarse:h-10"
                        @click="saveContactOpen = true"
                    >
                        <UserPlus aria-hidden="true" />
                        Guardar contacto
                    </Button>
                    <Button
                        v-if="contactUrl"
                        variant="outline"
                        size="sm"
                        class="rounded-full pointer-coarse:h-10"
                        as-child
                    >
                        <Link :href="contactUrl" data-contact-link>
                            <ExternalLink aria-hidden="true" />
                            {{
                                details.contact.is_saved
                                    ? "Ver en Contactos"
                                    : "Ver ficha del contacto"
                            }}
                        </Link>
                    </Button>
                    <ExportMenu
                        v-if="details.canExportDossier"
                        report="conversation-dossier"
                        :filters="{ conversation: conversation.id }"
                        label="Exportar expediente"
                        heading="Expediente de esta conversación"
                    />
                </div>
            </section>

            <WhatsAppProfileCard
                v-if="details.whatsappProfile"
                :profile="details.whatsappProfile"
                :reload="['details', 'conversation', 'conversations']"
            />

            <section
                v-if="conversation.sla"
                class="grid min-w-0 grid-cols-1 gap-3 rounded-xl border bg-card px-4 pt-4 pb-5 text-sm"
                data-sla-details
            >
                <h3 class="section-title">Tiempo de respuesta (SLA)</h3>
                <SlaBadge :sla="conversation.sla" variant="detail" />
            </section>

            <section
                class="grid min-w-0 grid-cols-1 gap-3 rounded-xl border bg-card px-4 pt-4 pb-5 text-sm"
            >
                <h3 class="section-title">Conversación</h3>
                <dl
                    class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-2"
                >
                    <dt class="text-xs text-muted-foreground">Estado</dt>
                    <dd class="flex flex-wrap items-center gap-1.5">
                        <ConversationStatusBadge
                            :status="conversation.status"
                            :label="conversation.status_label"
                        />
                        <CompletedBadge
                            v-if="
                                conversation.status === 'closed' &&
                                conversation.completed_at
                            "
                            class="shrink-0"
                            :at="conversation.completed_at"
                        />
                    </dd>
                    <template
                        v-if="
                            conversation.status === 'closed' &&
                            conversation.completed_at
                        "
                    >
                        <dt class="text-xs text-muted-foreground">
                            Completada
                        </dt>
                        <dd class="text-success">
                            {{ formatDateTime(conversation.completed_at) }}
                        </dd>
                    </template>
                    <dt class="text-xs text-muted-foreground">Departamento</dt>
                    <dd class="min-w-0">
                        <DepartmentTag
                            v-if="conversation.department"
                            :name="conversation.department.name"
                            :color="conversation.department.color"
                            :muted="!conversation.department.is_active"
                        />
                        <span v-else class="text-muted-foreground"
                            >Sin departamento</span
                        >
                    </dd>
                    <dt class="text-xs text-muted-foreground">Responsable</dt>
                    <dd class="truncate">
                        {{ conversation.assignee?.name ?? "Sin agente" }}
                    </dd>
                    <dt class="text-xs text-muted-foreground">Conexión</dt>
                    <dd class="truncate" :title="conversation.connection.name">
                        {{ conversation.connection.name }}
                    </dd>
                    <dt class="text-xs text-muted-foreground">Canal</dt>
                    <dd class="flex min-w-0 items-center gap-1.5">
                        <ChannelIcon
                            :channel="conversation.connection.channel"
                            class="size-3.5 shrink-0 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <span class="truncate">{{
                            conversation.connection.channel_label
                        }}</span>
                    </dd>
                    <template v-if="!windowApplies">
                        <dt class="text-xs text-muted-foreground">
                            Ventana de atención
                        </dt>
                        <dd class="text-muted-foreground">
                            {{ window.label || "No aplica" }}
                        </dd>
                    </template>
                    <dt class="text-xs text-muted-foreground">Inicio</dt>
                    <dd>{{ formatDateTime(conversation.created_at) }}</dd>
                </dl>
                <CustomerWindowIndicator
                    v-if="conversation.status !== 'closed' && windowApplies"
                    :window="window"
                />
                <div class="grid gap-1.5" data-conversation-category>
                    <label
                        for="conversation-category"
                        class="text-xs text-muted-foreground"
                        >Categoría de la solicitud</label
                    >
                    <AppSelect
                        v-if="conversation.can.categorize"
                        id="conversation-category"
                        :model-value="conversation.category?.id ?? null"
                        :options="categorySelectOptions"
                        :disabled="savingCategory"
                        @update:model-value="changeCategory"
                    />
                    <p v-else id="conversation-category">
                        <CategoryBadge
                            v-if="conversation.category"
                            :name="conversation.category.name"
                            :color="conversation.category.color"
                            :deleted="conversation.category.is_active === false"
                        />
                        <span v-else class="text-muted-foreground"
                            >Sin categoría</span
                        >
                    </p>
                </div>
                <!-- Credit result of the completed request (record or correct it). -->
                <RequestOutcomeCard :conversation="conversation" />
                <!-- «Registrar reproceso» (Mesa de Control): reworks with their cause. -->
                <RequestReprocessCard :conversation="conversation" />
                <!-- «Aquí hay más de una solicitud»: split into sub-requests by message. -->
                <MultipleRequestsCard :conversation="conversation" />
                <div
                    v-if="
                        conversation.readiness &&
                        conversation.status !== 'closed' &&
                        (conversation.readiness.tracked ||
                            conversation.readiness.value === 'needs_info')
                    "
                    class="grid gap-1.5"
                >
                    <p class="text-xs text-muted-foreground">
                        Preparación de la solicitud
                    </p>
                    <p>
                        <ReadinessBadge
                            :value="conversation.readiness.value"
                            :label="conversation.readiness.label"
                        />
                    </p>
                </div>
                <div class="grid gap-1.5">
                    <p class="text-xs text-muted-foreground">Etiquetas</p>
                    <TagPicker
                        :contact-id="details.contact.id"
                        :selected="conversation.tags ?? []"
                        :available="details.availableTags"
                        :disabled="!conversation.can.tag"
                        :sync-url="updateTags.url(conversation.id)"
                        label="Editar etiquetas del contacto"
                    />
                </div>
            </section>

            <!-- «Datos de la solicitud» taken from the messages. -->
            <RequestFieldsSection :conversation="conversation" />

            <section
                class="grid min-w-0 grid-cols-1 gap-2.5 rounded-xl border bg-card px-4 pt-4 pb-5 text-sm"
            >
                <h3 class="flex items-center gap-1.5 section-title">
                    <Megaphone class="size-3.5" aria-hidden="true" />
                    Procedencia
                </h3>
                <template v-if="details.origin.length > 0">
                    <div
                        v-for="attribution in details.origin"
                        :key="attribution.id"
                        class="grid gap-0.5"
                    >
                        <p class="font-medium">
                            {{ attribution.origin_label }}
                        </p>
                        <p class="text-sm text-success">
                            {{ attribution.reliability_label }}
                        </p>
                        <p v-if="attribution.headline" class="text-sm">
                            {{ attribution.headline }}
                        </p>
                        <a
                            v-if="safeUrl(attribution.source_url)"
                            :href="safeUrl(attribution.source_url) ?? undefined"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="truncate text-sm text-primary underline-offset-2 hover:underline"
                            >{{ attribution.source_url }}</a
                        >
                    </div>
                </template>
                <p
                    v-else
                    class="flex items-center gap-2 text-sm text-muted-foreground"
                    :title="
                        isWebChat
                            ? undefined
                            : 'Meta no envió una referencia con esta conversación.'
                    "
                >
                    <CircleHelp class="size-4 shrink-0" aria-hidden="true" />
                    Origen no identificado
                </p>
            </section>

            <!--
                «Solicitudes del contacto»: each conversation of the contact
                told as the request it was (whose client, where it ended),
                newest first, the one being viewed marked «Estás aquí» and not
                clickable; «Conversación completa» reads them all as one chat.
            -->
            <section
                class="grid min-w-0 grid-cols-1 gap-2.5 rounded-xl border bg-card px-4 pt-4 pb-5 text-sm"
                data-previous-requests
            >
                <div
                    class="flex flex-wrap items-center justify-between gap-x-2 gap-y-1"
                >
                    <h3
                        class="flex items-center gap-1.5 section-title whitespace-nowrap"
                    >
                        <History class="size-3.5 shrink-0" aria-hidden="true" />
                        Solicitudes del contacto
                        <span
                            v-if="previousTotal > 0"
                            class="font-normal text-muted-foreground tabular-nums"
                            >({{ previousTotal }})</span
                        >
                    </h3>
                    <Button
                        variant="ghost"
                        size="sm"
                        class="-ml-2 h-7 shrink-0 rounded-full px-2 text-xs text-primary pointer-coarse:h-10"
                        title="Ver todos los mensajes del contacto, de todas sus solicitudes, en orden de fecha"
                        data-open-full-history
                        @click="openFullHistory"
                    >
                        <MessagesSquare aria-hidden="true" />
                        Conversación completa
                    </Button>
                </div>
                <ul
                    v-if="details.history.length > 0"
                    class="grid grid-cols-1 gap-1.5"
                >
                    <li
                        v-for="previous in visiblePrevious"
                        :key="previous.id"
                        data-previous-request
                        :data-current="
                            isCurrentRequest(previous) ? '' : undefined
                        "
                    >
                        <!--
                            The one being viewed is not a link; history archived
                            as read-only opens in «Historial de Whaticket».
                        -->
                        <component
                            :is="
                                isCurrentRequest(previous)
                                    ? 'div'
                                    : previous.history_only
                                      ? Link
                                      : 'button'
                            "
                            v-bind="
                                isCurrentRequest(previous)
                                    ? { 'aria-current': 'page' }
                                    : previous.history_only &&
                                        previous.history_url
                                      ? { href: previous.history_url }
                                      : { type: 'button' }
                            "
                            class="grid w-full min-w-0 grid-cols-1 gap-0.5 rounded-lg border px-2.5 py-2 text-left outline-none pointer-coarse:min-h-11"
                            :class="
                                isCurrentRequest(previous)
                                    ? 'border-primary/40 bg-primary-soft ring-1 ring-primary/30'
                                    : 'bg-surface-sunken/50 hover:border-border-strong hover:bg-card focus-visible:ring-2 focus-visible:ring-ring'
                            "
                            @click="
                                isCurrentRequest(previous) ||
                                previous.history_only
                                    ? undefined
                                    : emit('select', previous.id)
                            "
                        >
                            <span
                                v-if="isCurrentRequest(previous)"
                                class="justify-self-start rounded-full bg-primary px-1.5 py-px text-[0.6875rem] font-semibold text-primary-foreground"
                                data-current-badge
                                >Estás aquí</span
                            >
                            <span
                                class="flex min-w-0 flex-wrap items-start gap-x-2 gap-y-1"
                            >
                                <span
                                    class="line-clamp-2 min-w-0 flex-1 basis-40 text-sm font-medium break-words"
                                    :class="
                                        !previous.client &&
                                        'font-normal text-muted-foreground italic'
                                    "
                                    :title="requestTitle(previous)"
                                    >{{ requestTitle(previous) }}</span
                                >
                                <span
                                    class="shrink-0 rounded-full border px-1.5 py-px text-[0.6875rem] font-semibold whitespace-nowrap"
                                    :class="resultClasses(previous.result)"
                                    :data-result="previous.result.value"
                                    >{{ resultLabel(previous.result) }}</span
                                >
                            </span>
                            <span
                                class="block text-xs break-words text-muted-foreground"
                            >
                                <time
                                    :datetime="previous.created_at ?? undefined"
                                    >{{
                                        formatDateTime(previous.created_at)
                                    }}</time
                                >
                                <template
                                    v-for="fact in requestFacts(previous)"
                                    :key="fact"
                                >
                                    · {{ fact }}</template
                                >
                            </span>
                            <span
                                class="block text-xs break-words text-muted-foreground"
                            >
                                {{
                                    previous.department?.name ??
                                    "Sin departamento"
                                }}
                                ·
                                {{
                                    previous.assignee
                                        ? `Atendió ${previous.assignee}`
                                        : "Sin agente"
                                }}
                                <template v-if="previous.origin !== 'live'">
                                    · {{ previous.origin_label }}</template
                                >
                            </span>
                        </component>
                    </li>
                </ul>
                <p
                    v-else
                    class="flex items-center gap-2 text-sm text-muted-foreground"
                >
                    <History class="size-4 shrink-0" aria-hidden="true" />
                    Sin solicitudes del contacto
                </p>
                <p
                    v-if="previousTotal === 1 && details.history.length === 1"
                    class="text-xs text-muted-foreground"
                >
                    Es la única solicitud de este contacto.
                </p>
                <Button
                    v-if="details.history.length > PREVIOUS_VISIBLE"
                    variant="ghost"
                    size="sm"
                    class="justify-self-start rounded-full px-2 text-xs pointer-coarse:h-10"
                    :aria-expanded="showAllPrevious"
                    data-previous-toggle
                    @click="showAllPrevious = !showAllPrevious"
                >
                    {{
                        showAllPrevious
                            ? "Ver menos"
                            : `Ver todas (${previousTotal})`
                    }}
                </Button>
                <p
                    v-if="
                        showAllPrevious &&
                        previousTotal > details.history.length
                    "
                    class="text-xs text-muted-foreground"
                >
                    Se muestran las {{ details.history.length }} más recientes.
                    Las anteriores están en «Conversación completa».
                </p>
            </section>

            <section
                v-if="details.contactNotes !== null"
                class="grid min-w-0 grid-cols-1 gap-2 rounded-xl border bg-card px-4 py-4 text-sm"
            >
                <h3 class="flex items-center gap-1.5 section-title">
                    <NotebookPen class="size-3.5" aria-hidden="true" />
                    Notas del contacto
                </h3>
                <ul v-if="details.contactNotes.length > 0" class="grid gap-2">
                    <li
                        v-for="note in details.contactNotes"
                        :key="note.id"
                        class="chat-note rounded-xl border border-warning/35 bg-warning-soft/70 py-2 pr-3 pl-4 text-sm"
                    >
                        <p class="line-clamp-4 break-words whitespace-pre-line">
                            {{ note.body }}
                        </p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            {{ note.author ?? "Usuario eliminado" }} ·
                            {{ formatDate(note.created_at) }}
                        </p>
                    </li>
                </ul>
                <p v-else class="text-sm text-muted-foreground">
                    El contacto no tiene notas privadas.
                </p>
            </section>
        </div>

        <ContactFullHistoryDialog
            v-if="fullHistoryMounted"
            v-model:open="fullHistoryOpen"
            :conversation-id="conversation.id"
            :contact-name="details.contact.display_name"
        />
        <MediaViewer
            v-if="photoOpen && photoItems.length > 0"
            v-model:open="photoOpen"
            :items="photoItems"
        />
        <RenameContactDialog
            v-model:open="renameContactOpen"
            :name="details.contact.name"
            :profile-name="details.contact.profile_name"
            :action="renameContact(conversation.id)"
        />
        <!-- Kept mounted after saving (the trigger disappears): the dialog
             animates out and focus moves to the contact's link. -->
        <SaveContactDialog
            v-model:open="saveContactOpen"
            :return-focus="contactLinkElement"
            :contact="details.contact"
            :action="saveContact(conversation.id)"
            :can-add-note="details.contactNotes !== null"
        />
    </aside>
</template>
