<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    AlertCircle,
    ArrowLeft,
    Clock,
    FileText,
    Loader2,
    MessagesSquare,
    Paperclip,
    SendHorizontal,
    X,
} from '@lucide/vue';
import { useEventListener, useIntervalFn } from '@vueuse/core';
import { computed, nextTick, onMounted, ref } from 'vue';
import { newClientReference } from '@/components/conversations/messageFormat';
import { Button } from '@/components/ui/button';
import { useUserChannel } from '@/composables/useUserChannel';
import { formatDateTime, formatFileSize } from '@/lib/format';
import { cn } from '@/lib/utils';
import { index as teamChatIndex } from '@/routes/team-chat';
import {
    index as internalIndex,
    read as readRoute,
} from '@/routes/team-chat/internal';
import { store as storeFile } from '@/routes/team-chat/internal/files';
import {
    index as messagesRoute,
    store as storeMessage,
} from '@/routes/team-chat/internal/messages';
import type {
    InternalChatConnection,
    InternalChatLimits,
    InternalChatMessage,
    InternalChatPage,
    InternalConversationState,
} from '@/types/internal-chat';

/**
 * «Escribir a analistas»: the Chat interno channel of Conversaciones, seen by
 * the field staff who write (fallback of WhatsApp). What they write reaches
 * the analysts' Conversaciones inbox with every rule; this page only shows
 * their own conversation, who attends it and its state. It refreshes with
 * the `.internal-chat.changed` signal of their personal channel and polls
 * every 15 s as a fallback.
 */
defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Chat interno', href: teamChatIndex() },
            { title: 'Escribir a analistas', href: internalIndex() },
        ],
    },
});

const props = defineProps<{
    connections: InternalChatConnection[];
    connection: InternalChatConnection | null;
    initial: InternalChatPage | null;
    limits: InternalChatLimits;
}>();

type Pending = {
    clientId: string;
    body: string;
    fileName: string | null;
    file: File | null;
    failed: string | null;
};

const messages = ref<InternalChatMessage[]>(props.initial?.data ?? []);
const hasMoreBefore = ref(props.initial?.has_more_before ?? false);
const conversation = ref<InternalConversationState | null>(
    props.initial?.conversation ?? null,
);
const pending = ref<Pending[]>([]);
const draft = ref('');
const attached = ref<File | null>(null);
const loadingOlder = ref(false);
const error = ref<string | null>(null);
const scroller = ref<HTMLElement | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);
let lastReadSent = 0;

const statusLine = computed(() => {
    const state = conversation.value;

    if (state === null) {
        return 'Escribe tu solicitud: la recibe el equipo de analistas.';
    }

    switch (state.status) {
        case 'pending':
            return 'Tu solicitud está en espera de un analista.';
        case 'open':
        case 'on_hold':
            return state.agent_name
                ? `Te atiende ${state.agent_name}.`
                : 'Un analista atiende tu solicitud.';
        default:
            return 'Tu última solicitud se completó. Si escribes de nuevo, se abre otra.';
    }
});

const canSend = computed(
    () =>
        props.connection !== null &&
        (draft.value.trim() !== '' || attached.value !== null),
);

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function headers(json: boolean): Record<string, string> {
    return {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': xsrfToken(),
        ...(json ? { 'Content-Type': 'application/json' } : {}),
    };
}

async function readError(response: Response): Promise<string> {
    try {
        const body = (await response.json()) as {
            message?: string;
            errors?: Record<string, string[]>;
        };
        const first = body.errors ? Object.values(body.errors)[0]?.[0] : null;

        return (
            first ?? body.message ?? 'No se pudo enviar. Inténtalo de nuevo.'
        );
    } catch {
        return 'No se pudo enviar. Revisa tu conexión e inténtalo de nuevo.';
    }
}

function merge(incoming: InternalChatMessage[]): void {
    const byId = new Map(
        messages.value.map((message) => [message.id, message]),
    );

    for (const message of incoming) {
        byId.set(message.id, message);
    }

    messages.value = [...byId.values()].sort((a, b) => a.id - b.id);
}

function isNearBottom(): boolean {
    const element = scroller.value;

    return (
        element === null ||
        element.scrollHeight - element.scrollTop - element.clientHeight < 120
    );
}

async function scrollToBottom(): Promise<void> {
    await nextTick();
    scroller.value?.scrollTo({ top: scroller.value.scrollHeight });
}

async function refresh(): Promise<void> {
    if (props.connection === null) {
        return;
    }

    const after = messages.value.at(-1)?.id ?? 0;
    const stick = isNearBottom();

    try {
        const response = await fetch(
            messagesRoute.url(props.connection.id, { query: { after } }),
            { headers: headers(false), credentials: 'same-origin' },
        );

        if (!response.ok) {
            return;
        }

        const page = (await response.json()) as InternalChatPage;
        const before = messages.value.length;

        merge(page.data);
        conversation.value = page.conversation;

        if (messages.value.length !== before && stick) {
            await scrollToBottom();
        }

        void markRead();
    } catch {
        // Offline for a moment: the next poll or signal tries again.
    }
}

async function loadOlder(): Promise<void> {
    if (props.connection === null || loadingOlder.value) {
        return;
    }

    const first = messages.value[0]?.id;
    loadingOlder.value = true;

    try {
        const response = await fetch(
            messagesRoute.url(props.connection.id, {
                query: first ? { before: first } : {},
            }),
            { headers: headers(false), credentials: 'same-origin' },
        );

        if (response.ok) {
            const page = (await response.json()) as InternalChatPage;

            merge(page.data);
            hasMoreBefore.value = page.has_more_before;
        }
    } finally {
        loadingOlder.value = false;
    }
}

/** Marks the analysts' replies as read while the page is visible. */
async function markRead(): Promise<void> {
    if (props.connection === null || document.visibilityState !== 'visible') {
        return;
    }

    const latest = [...messages.value]
        .reverse()
        .find((message) => message.direction === 'outbound');

    if (!latest || latest.id <= lastReadSent || latest.status === 'read') {
        return;
    }

    lastReadSent = latest.id;

    await fetch(readRoute.url(props.connection.id), {
        method: 'POST',
        headers: headers(true),
        credentials: 'same-origin',
        body: JSON.stringify({ read_up_to: latest.id }),
    }).catch(() => {
        lastReadSent = 0;
    });
}

async function deliver(item: Pending): Promise<void> {
    if (props.connection === null) {
        return;
    }

    item.failed = null;

    let response: Response;

    try {
        if (item.file) {
            const form = new FormData();
            form.append('client_message_id', item.clientId);
            form.append('file', item.file);

            if (item.body !== '') {
                form.append('body', item.body);
            }

            response = await fetch(storeFile.url(props.connection.id), {
                method: 'POST',
                headers: headers(false),
                credentials: 'same-origin',
                body: form,
            });
        } else {
            response = await fetch(storeMessage.url(props.connection.id), {
                method: 'POST',
                headers: headers(true),
                credentials: 'same-origin',
                body: JSON.stringify({
                    client_message_id: item.clientId,
                    body: item.body,
                }),
            });
        }
    } catch {
        item.failed = 'Sin conexión. Toca «Reintentar» para enviarlo.';

        return;
    }

    if (!response.ok) {
        item.failed = await readError(response);

        return;
    }

    const { data } = (await response.json()) as { data: InternalChatMessage };

    pending.value = pending.value.filter(
        (candidate) => candidate.clientId !== item.clientId,
    );
    merge([data]);
    await scrollToBottom();
    void refresh();
}

function send(): void {
    if (!canSend.value) {
        return;
    }

    const body = draft.value.trim();
    const file = attached.value;

    if (file === null && body.length > props.limits.messageMaxLength) {
        error.value = `El mensaje supera ${props.limits.messageMaxLength} caracteres.`;

        return;
    }

    const item: Pending = {
        clientId: newClientReference(),
        body,
        fileName: file?.name ?? null,
        file,
        failed: null,
    };

    error.value = null;
    draft.value = '';
    attached.value = null;
    pending.value.push(item);
    void scrollToBottom();
    void deliver(pending.value[pending.value.length - 1]);
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        send();
    }
}

function pickFile(event: Event): void {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0] ?? null;
    input.value = '';

    if (file === null) {
        return;
    }

    if (file.size > props.limits.maxBytes) {
        error.value = `El archivo supera ${formatFileSize(props.limits.maxBytes)}.`;

        return;
    }

    error.value = null;
    attached.value = file;
}

function discard(item: Pending): void {
    pending.value = pending.value.filter(
        (candidate) => candidate.clientId !== item.clientId,
    );
}

function isImage(mime: string | null): boolean {
    return mime !== null && mime.startsWith('image/');
}

useUserChannel({
    'internal-chat.changed': (payload) => {
        const data = payload as { connection_id?: number } | undefined;

        if (
            !data?.connection_id ||
            data.connection_id === props.connection?.id
        ) {
            void refresh();
        }
    },
});

useIntervalFn(() => void refresh(), 15000);

onMounted(() => {
    void scrollToBottom();
    void markRead();
});

useEventListener(document, 'visibilitychange', () => void markRead());
</script>

<template>
    <Head title="Escribir a analistas" />

    <div
        class="flex h-[calc(100svh-4rem)] min-h-0 flex-col gap-3 p-3 sm:p-4"
        data-test="internal-chat"
    >
        <div
            v-if="connection === null"
            class="m-auto flex max-w-md flex-col items-center gap-3 text-center"
        >
            <MessagesSquare class="size-10 text-muted-foreground" />
            <h1 class="text-lg font-semibold">
                El chat con los analistas no está disponible
            </h1>
            <p class="text-sm text-muted-foreground">
                Un administrador debe activar una conexión de «Chat interno».
                Mientras tanto, sigue usando WhatsApp.
            </p>
            <Button variant="outline" as-child>
                <Link :href="teamChatIndex()">
                    <ArrowLeft class="size-4" /> Volver al chat interno
                </Link>
            </Button>
        </div>

        <section
            v-else
            class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border bg-card"
        >
            <header
                class="flex flex-wrap items-center gap-3 border-b px-4 py-3"
            >
                <span
                    class="flex size-9 items-center justify-center rounded-full bg-primary/10 text-primary"
                >
                    <MessagesSquare class="size-5" />
                </span>
                <div class="min-w-0 flex-1">
                    <h1 class="truncate text-base font-semibold">
                        {{ connection.name }}
                    </h1>
                    <p
                        class="truncate text-sm text-muted-foreground"
                        data-test="internal-chat-status"
                    >
                        {{ statusLine }}
                    </p>
                </div>
                <nav
                    v-if="connections.length > 1"
                    class="flex flex-wrap gap-1"
                    aria-label="Mesas disponibles"
                >
                    <Link
                        v-for="option in connections"
                        :key="option.id"
                        :href="
                            internalIndex({ query: { connection: option.id } })
                        "
                        :class="
                            cn(
                                'rounded-md px-2.5 py-1 text-sm',
                                option.id === connection.id
                                    ? 'bg-primary text-primary-foreground'
                                    : 'text-muted-foreground hover:bg-muted',
                            )
                        "
                    >
                        {{ option.name }}
                    </Link>
                </nav>
            </header>

            <div
                ref="scroller"
                class="flex min-h-0 flex-1 flex-col gap-2 overflow-y-auto px-3 py-4 sm:px-6"
            >
                <div v-if="hasMoreBefore" class="flex justify-center">
                    <Button
                        variant="ghost"
                        size="sm"
                        :disabled="loadingOlder"
                        @click="loadOlder"
                    >
                        <Loader2
                            v-if="loadingOlder"
                            class="size-4 animate-spin"
                        />
                        Ver mensajes anteriores
                    </Button>
                </div>

                <p
                    v-if="messages.length === 0 && pending.length === 0"
                    class="m-auto max-w-sm text-center text-sm text-muted-foreground"
                >
                    Escribe aquí tus solicitudes como lo harías por WhatsApp.
                    Puedes adjuntar fotos y documentos.
                </p>

                <div
                    v-for="message in messages"
                    :key="message.id"
                    :class="
                        cn(
                            'flex max-w-[85%] flex-col gap-1 sm:max-w-[70%]',
                            message.author === 'me'
                                ? 'items-end self-end'
                                : 'items-start self-start',
                        )
                    "
                    data-test="internal-chat-message"
                >
                    <span
                        v-if="message.author !== 'me'"
                        class="px-1 text-xs font-medium text-muted-foreground"
                    >
                        {{
                            message.agent_name ??
                            (message.assistant
                                ? 'Asistente virtual'
                                : 'Analistas')
                        }}
                    </span>
                    <div
                        :class="
                            cn(
                                'rounded-2xl px-3 py-2 text-sm whitespace-pre-wrap break-words',
                                message.author === 'me'
                                    ? 'rounded-br-md bg-primary text-primary-foreground'
                                    : 'rounded-bl-md bg-muted',
                            )
                        "
                    >
                        <div
                            v-for="file in message.attachments"
                            :key="file.id"
                            class="mb-1"
                        >
                            <a
                                v-if="isImage(file.mime_type)"
                                :href="file.url"
                                target="_blank"
                                rel="noopener"
                            >
                                <img
                                    :src="file.url"
                                    :alt="file.name"
                                    class="max-h-64 rounded-lg object-contain"
                                    loading="lazy"
                                />
                            </a>
                            <a
                                v-else
                                :href="file.url"
                                target="_blank"
                                rel="noopener"
                                class="flex items-center gap-2 underline-offset-2 hover:underline"
                            >
                                <FileText class="size-4 shrink-0" />
                                <span class="truncate">{{ file.name }}</span>
                                <span
                                    v-if="file.size_bytes"
                                    class="shrink-0 text-xs opacity-75"
                                    >{{ formatFileSize(file.size_bytes) }}</span
                                >
                            </a>
                        </div>
                        <template v-if="message.body">{{
                            message.body
                        }}</template>
                    </div>
                    <span
                        class="flex items-center gap-1 px-1 text-[11px] text-muted-foreground"
                    >
                        {{
                            message.created_at
                                ? formatDateTime(message.created_at)
                                : ''
                        }}
                    </span>
                </div>

                <div
                    v-for="item in pending"
                    :key="item.clientId"
                    class="flex max-w-[85%] flex-col items-end gap-1 self-end sm:max-w-[70%]"
                >
                    <div
                        class="rounded-2xl rounded-br-md bg-primary/70 px-3 py-2 text-sm whitespace-pre-wrap break-words text-primary-foreground"
                    >
                        <span
                            v-if="item.fileName"
                            class="mb-1 flex items-center gap-2"
                        >
                            <Paperclip class="size-4" /> {{ item.fileName }}
                        </span>
                        {{ item.body }}
                    </div>
                    <span
                        v-if="item.failed === null"
                        class="flex items-center gap-1 px-1 text-[11px] text-muted-foreground"
                    >
                        <Clock class="size-3" /> Enviando…
                    </span>
                    <span
                        v-else
                        class="flex flex-wrap items-center justify-end gap-2 px-1 text-xs text-destructive"
                        role="alert"
                    >
                        <AlertCircle class="size-3.5" /> {{ item.failed }}
                        <button
                            type="button"
                            class="font-medium underline"
                            @click="deliver(item)"
                        >
                            Reintentar
                        </button>
                        <button
                            type="button"
                            class="text-muted-foreground underline"
                            @click="discard(item)"
                        >
                            Descartar
                        </button>
                    </span>
                </div>
            </div>

            <footer class="border-t p-3">
                <p
                    v-if="error"
                    class="mb-2 flex items-center gap-1 text-xs text-destructive"
                    role="alert"
                >
                    <AlertCircle class="size-3.5" /> {{ error }}
                </p>
                <div
                    v-if="attached"
                    class="mb-2 flex items-center gap-2 rounded-md bg-muted px-2 py-1 text-sm"
                >
                    <Paperclip class="size-4 shrink-0" />
                    <span class="truncate">{{ attached.name }}</span>
                    <span class="shrink-0 text-xs text-muted-foreground">{{
                        formatFileSize(attached.size)
                    }}</span>
                    <button
                        type="button"
                        class="ml-auto rounded p-0.5 hover:bg-background"
                        aria-label="Quitar archivo"
                        @click="attached = null"
                    >
                        <X class="size-4" />
                    </button>
                </div>
                <form class="flex items-end gap-2" @submit.prevent="send">
                    <input
                        ref="fileInput"
                        type="file"
                        class="hidden"
                        @change="pickFile"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Adjuntar archivo"
                        @click="fileInput?.click()"
                    >
                        <Paperclip class="size-5" />
                    </Button>
                    <textarea
                        v-model="draft"
                        rows="1"
                        :maxlength="
                            attached
                                ? limits.captionMaxLength
                                : limits.messageMaxLength
                        "
                        :placeholder="
                            attached
                                ? 'Agrega un comentario (opcional)'
                                : 'Escribe tu mensaje'
                        "
                        class="max-h-40 min-h-10 flex-1 resize-none rounded-md border bg-background px-3 py-2 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        aria-label="Mensaje"
                        data-test="internal-chat-input"
                        @keydown="onKeydown"
                    />
                    <Button
                        type="submit"
                        size="icon"
                        :disabled="!canSend"
                        aria-label="Enviar"
                        data-test="internal-chat-send"
                    >
                        <SendHorizontal class="size-5" />
                    </Button>
                </form>
            </footer>
        </section>
    </div>
</template>
