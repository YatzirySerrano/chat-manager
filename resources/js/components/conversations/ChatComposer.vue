<script setup lang="ts">
import { router, useHttp, usePage } from '@inertiajs/vue3';
import {
    BadgeCheck,
    LayoutTemplate,
    Lock,
    Send,
    Slash,
    StickyNote,
    TriangleAlert,
    X,
} from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import {
    COMPOSER_CARD,
    COMPOSER_DOCK,
    COMPOSER_TOOL,
} from '@/components/chat/bubble';
import ChatReplyPreview from '@/components/chat/ChatReplyPreview.vue';
import ChatSendButton from '@/components/chat/ChatSendButton.vue';
import CompletedBadge from '@/components/conversations/CompletedBadge.vue';
import AttachmentDraft from '@/components/conversations/AttachmentDraft.vue';
import AttachmentMenu from '@/components/conversations/AttachmentMenu.vue';
import EmojiPicker from '@/components/conversations/EmojiPicker.vue';
import {
    newClientReference,
    typeLabel,
} from '@/components/conversations/messageFormat';
import { requestFieldValue } from '@/components/conversations/requestFields';
import QuickReplyPicker from '@/components/quick-replies/QuickReplyPicker.vue';
import { Button } from '@/components/ui/button';
import { Switch } from '@/components/ui/switch';
import { useAboutRequest } from '@/composables/useAboutRequest';
import { useComposerDrafts } from '@/composables/useComposerDrafts';
import { usePermissions } from '@/composables/usePermissions';
import { useLiveCustomerWindow } from '@/composables/useLiveCustomerWindow';
import { useUploadProgress } from '@/composables/useUploadProgress';
import {
    conversationActionErrorMessage,
    conversationActionFailure,
    isConversationConflict,
} from '@/lib/conversations/actionErrors';
import {
    evaluateAttachment,
    fileFingerprint,
    rememberSentFile,
    wasFileSent,
} from '@/lib/conversations/attachments';
import type {
    AttachmentCategory,
    AttachmentState,
} from '@/lib/conversations/attachments';
import { pastedFileName } from '@/lib/conversations/media';
import { formatDuration, formatFileSize } from '@/lib/format';
import { UPLOAD_CODE_FIELD, isRetryableUpload } from '@/lib/uploads';
import { formatPhone } from '@/lib/phone';
import { show as draftRoute } from '@/routes/conversations/draft';
import { store as storeMessage } from '@/routes/conversations/messages';
import { store as storeNote } from '@/routes/conversations/notes';
import type {
    AvailableQuickReply,
    ComposerSettings,
    ConversationMessage,
    ConversationNote,
    ConversationSummary,
    CustomerWindow,
} from '@/types';

/**
 * Composer of the chat. Two clearly separated modes:
 *
 * - "Responder": a message to the customer through the conversation's
 *   channel (text, or one file with an optional caption). Only the
 *   responsible agent can use it. On WhatsApp it also needs the customer
 *   service window open; when it closed, the approved template flow is
 *   offered. Channels without that window (web chat) show neither the
 *   window nor the templates. Nothing (text,
 *   file or template) can be sent through a paused, deleted or misconfigured
 *   connection: the reason is shown instead and notes stay available.
 * - "Nota interna": a private note for the team, in another color and with
 *   an explicit label. It goes to a different endpoint and never reaches
 *   the customer.
 *
 * Every send attempt carries a client reference: retrying after a network
 * error reuses it, so the server stores the message once; the button is
 * disabled while a request runs.
 *
 * Attachments follow the policy of the conversation's channel sent by the
 * server (ChannelAttachmentPolicy): the clip opens a menu of the kinds the
 * channel can send (AttachmentMenu) and the chosen file is checked here
 * against that kind before uploading, and again by the server. A file is
 * never sent as another kind to get around a limit; files the channel only
 * carries as a secure download link (ZIP on WhatsApp) need the agent's
 * explicit choice. The upload shows its progress and can be cancelled
 * while it runs (AttachmentDraft).
 *
 * The chosen file goes through explicit states (AttachmentState): checked
 * here (ready, or invalid with its reason, including a file larger than
 * this server's PHP upload limit), uploading, and refused by the server
 * (rejected) with the server's own explanation of the attachment (or of a
 * 413), never the "write a message" one: the draft stays marked as
 * refused until the file is removed or changed. A file alone can be sent.
 *
 * Files also arrive without the clip: an image pasted from the clipboard
 * (a screenshot taken with the Snipping Tool, Ctrl+V) and files dropped on
 * the conversation (ConversationChat hands them over through addFiles).
 * The channel carries one file per message, so several files wait in a
 * short queue under the draft and go out one after another, each as its own
 * message; the text travels with the first one. The queue stops at the
 * first file that is refused, which stays as the draft with its reason.
 */
const props = defineProps<{
    conversation: ConversationSummary;
    window: CustomerWindow;
    settings: ComposerSettings;
    replyTo: ConversationMessage | null;
}>();

const emit = defineEmits<{
    sent: [message: ConversationMessage];
    noteSaved: [note: ConversationNote];
    openTemplates: [];
    'update:replyTo': [message: ConversationMessage | null];
}>();

type Mode = 'reply' | 'note';

const page = usePage();
const { can: holdsPermission } = usePermissions();
const userId = computed(() => page.props.auth?.user?.id ?? 0);

/*
 * A completed request is written to without reopening it («Mensaje sobre
 * esta solicitud»): a correction or a missing document for the field
 * manager, never a reason to reopen it or reuse it for another request.
 */
const aboutRequestStore = useAboutRequest();
/* The completed request may be written to (its button is offered)… */
const mayWriteAbout = computed(
    () =>
        props.conversation.status === 'closed' &&
        props.conversation.can.reply_about_request === true,
);
/* …and the analyst asked for it: «Enviar mensaje sobre esta solicitud». */
const aboutRequest = computed(
    () =>
        mayWriteAbout.value &&
        aboutRequestStore.isUnlocked(props.conversation.id),
);
const canReply = computed(
    () => props.conversation.can.reply || aboutRequest.value,
);
const channelLabel = computed(
    () => props.conversation.connection.channel_label,
);
const isWhatsApp = computed(
    () => props.conversation.connection.channel === 'whatsapp',
);
/*
 * The window counts down in the browser from the server's snapshot, so the
 * composer switches to "closed" (and offers templates) right at expiry.
 */
const liveWindow = useLiveCustomerWindow(() => props.window);
/* Channels without a customer service window (web chat): no window and no templates. */
const windowApplies = computed(
    () => liveWindow.value.status !== 'not_applicable',
);
const canNote = computed(() => props.conversation.can.addNote);
/* Always opens on «Responder»; «Nota interna» is chosen on purpose. */
const mode = ref<Mode>('reply');

/* Drafts survive switching between conversations during the session. */
const drafts = new Map<string, string>();
const draftKey = (id: number, draftMode: Mode): string => `${id}:${draftMode}`;

/*
 * The unsent text is also kept on the server (per agent, conversation and
 * mode), so a reply started on the phone is waiting on the computer and
 * the other way around. `known` is the text of each mode as last loaded or
 * saved: only real changes are saved, and a draft read from the server
 * never replaces what the agent already started typing here.
 */
const serverDrafts = useComposerDrafts(() =>
    draftRoute.url(props.conversation.id),
);
const known = new Map<Mode, string>();
let typedHere = false;

const text = ref('');
const attachment = ref<File | null>(null);
/* The menu entry the file was chosen from (null: set without the menu). */
const attachmentCategory = ref<AttachmentCategory | null>(null);
/* The agent chose to send a file the channel only carries as a link. */
const linkConfirmed = ref(false);
const attachmentNotice = ref<string | null>(null);
/* The server refused the attached file (its explanation); cleared with the file. */
const attachmentRejection = ref<string | null>(null);
/* Files waiting behind the draft (pasted or dropped several at once). */
const queued = ref<File[]>([]);
const MAX_QUEUED = 9;
const error = ref<string | null>(null);
const sending = ref(false);
let clientReference = newClientReference();

watch(
    () => [props.conversation.id, mode.value] as const,
    ([id, currentMode], previous) => {
        if (previous) {
            drafts.set(draftKey(previous[0], previous[1]), text.value);
        }

        text.value = drafts.get(draftKey(id, currentMode)) ?? '';
        known.set(currentMode, text.value);
        error.value = null;

        if (!previous || previous[0] !== id) {
            queued.value = [];
            clearAttachment();
            clientReference = newClientReference();
            typedHere = false;
            void loadServerDrafts(id);
        }
    },
    { immediate: true },
);

watch(text, (value) => {
    if (known.get(mode.value) === value) {
        return;
    }

    known.set(mode.value, value);
    typedHere = true;
    serverDrafts.save(mode.value, value);
});

async function loadServerDrafts(id: number): Promise<void> {
    const saved = await serverDrafts.load();

    if (props.conversation.id !== id) {
        return;
    }

    for (const draftMode of ['reply', 'note'] as const) {
        const body = saved[draftMode]?.body;

        if (body === undefined) {
            continue;
        }

        if (draftMode === mode.value) {
            // What the agent already typed here wins over the saved copy.
            if (!typedHere && text.value === '') {
                known.set(draftMode, body);
                text.value = body;
            }
        } else if (!drafts.get(draftKey(id, draftMode))) {
            drafts.set(draftKey(id, draftMode), body);
        }
    }
}

/* The message or note left: its draft is gone here and on the server. */
function draftSent(sentMode: Mode): void {
    known.set(sentMode, '');
    serverDrafts.sent(sentMode);
}

watch(
    () => props.conversation.id,
    () => {
        mode.value = 'reply';
    },
);

/*
 * The viewer just became able to reply (accepted or was assigned the open
 * conversation): an untouched composer switches from "Nota interna" to
 * "Responder", so the first reply is not saved as a note by mistake.
 */
watch(canReply, (now, before) => {
    if (now && !before && mode.value === 'note' && text.value.trim() === '') {
        mode.value = 'reply';
    }
});

/*
 * On a phone (touch screen, no room for the «Enter para enviar» switch)
 * the on-screen keyboard's Enter adds a line break, as in WhatsApp: the
 * message goes out with the send button.
 */
const phoneKeyboard = useMediaQuery('(pointer: coarse) and (max-width: 639px)');

/* Enter to send: a per-user preference kept in this browser. */
const enterKey = computed(() => `chat-manager:composer-enter:${userId.value}`);
const enterSends = ref(true);

watch(
    enterKey,
    (key) => {
        try {
            enterSends.value = globalThis.localStorage.getItem(key) !== '0';
        } catch {
            enterSends.value = true;
        }
    },
    { immediate: true },
);

watch(enterSends, (value) => {
    try {
        globalThis.localStorage.setItem(enterKey.value, value ? '1' : '0');
    } catch {
        // Storage may be unavailable (private mode); the toggle still works.
    }
});

/** Why the customer cannot be written to right now, if they cannot. */
const replyBlock = computed<string | null>(() => {
    const conversation = props.conversation;

    if (conversation.status === 'closed' && !aboutRequest.value) {
        return 'La conversación está cerrada. Reábrela para volver a atender al cliente.';
    }

    if (conversation.status === 'pending') {
        return conversation.can.accept
            ? 'La conversación está pendiente: acéptala para responder.'
            : 'La conversación está pendiente de que alguien la acepte.';
    }

    /* Retired state, only on old conversations not migrated yet. */
    if (conversation.status === 'on_hold') {
        return 'Estado «En espera» retirado: pide a un administrador pasarla a «Pendiente».';
    }

    if (!canReply.value) {
        return conversation.assignee
            ? `La atiende ${conversation.assignee.name}: solo esa persona puede escribirle al cliente. Tú puedes leer el chat.`
            : 'No tienes permiso para responder aquí.';
    }

    if (!conversation.connection.can_send) {
        const reason =
            conversation.connection.send_block_reason ??
            `La conexión de ${channelLabel.value} «${conversation.connection.name}» no puede enviar mensajes en este momento.`;

        return canNote.value
            ? `${reason} Puedes seguir agregando notas internas.`
            : reason;
    }

    if (!liveWindow.value.allows_free_form) {
        return (
            liveWindow.value.block_reason ??
            (windowApplies.value
                ? conversation.can.send_templates
                    ? 'Ventana de 24 h cerrada: envía una plantilla aprobada.'
                    : 'Ventana de 24 h cerrada: responde cuando el cliente vuelva a escribir.'
                : 'Esta conexión no puede enviar mensajes ahora.')
        );
    }

    return null;
});

/* Closed as «Solicitud completada»: the end of the request, told in green. */
const completedClosed = computed(
    () =>
        mode.value === 'reply' &&
        props.conversation.status === 'closed' &&
        Boolean(props.conversation.completed_at),
);

const windowClosed = computed(
    () =>
        props.conversation.status === 'open' &&
        canReply.value &&
        props.conversation.connection.can_send &&
        !liveWindow.value.allows_free_form,
);

/*
 * Sending may work, but Meta has not accepted the credentials (e.g. a
 * restored connection). The web chat has no Meta credentials to verify.
 */
const unverifiedConnection = computed(
    () =>
        isWhatsApp.value &&
        props.conversation.connection.can_send &&
        !props.conversation.connection.credentials_verified,
);
/* Templates are an administrative send (templates.send), resolved by the server. */
const canUseTemplates = computed(
    () =>
        windowClosed.value &&
        windowApplies.value &&
        isWhatsApp.value &&
        props.conversation.can.send_templates,
);
const canUseQuickReplies = computed(() => holdsPermission('quick-replies.use'));

const disabledReason = computed<string | null>(() => {
    if (mode.value === 'note') {
        return canNote.value
            ? null
            : 'No tienes permiso para agregar notas internas.';
    }

    return replyBlock.value;
});

const maxLength = computed(() => {
    if (mode.value === 'note') {
        return props.settings.note_max;
    }

    return attachment.value
        ? props.settings.caption_max
        : props.settings.body_max;
});

const trimmed = computed(() => text.value.trim());
const tooLong = computed(() => text.value.length > maxLength.value);
const canSubmit = computed(
    () =>
        disabledReason.value === null &&
        !sending.value &&
        !tooLong.value &&
        (mode.value === 'note' ||
            (attachmentError.value === null &&
                attachmentRejection.value === null &&
                captionBlock.value === null &&
                (attachmentEvaluation.value?.delivery !== 'link' ||
                    linkConfirmed.value))) &&
        (trimmed.value !== '' ||
            (mode.value === 'reply' && attachment.value !== null)),
);

/* Attachments: validated here for a fast answer, again by the server. */
const channelRules = computed(
    () =>
        // A WhatsApp Web (QR) connection takes larger files than Meta's API.
        (props.conversation.connection.provider === 'whatsapp_web'
            ? props.settings.attachments.whatsapp_web
            : undefined) ??
        props.settings.attachments[props.conversation.connection.channel] ??
        null,
);

const attachmentEvaluation = computed(() =>
    attachment.value
        ? evaluateAttachment(
              attachment.value,
              channelRules.value,
              attachmentCategory.value,
              channelLabel.value,
          )
        : null,
);
const attachmentError = computed(
    () => attachmentEvaluation.value?.error ?? null,
);

const attachmentState = computed<AttachmentState | null>(() => {
    if (!attachment.value) {
        return null;
    }

    if (attachmentRejection.value !== null) {
        return 'rejected';
    }

    if (attachmentError.value !== null) {
        return 'invalid';
    }

    return sending.value && mode.value === 'reply' ? 'uploading' : 'ready';
});

function clearAttachment(): void {
    attachment.value = null;
    attachmentCategory.value = null;
    linkConfirmed.value = false;
    attachmentNotice.value = null;
    attachmentRejection.value = null;
}

function chooseFile(file: File, category: AttachmentCategory | null): void {
    if (
        attachmentRejection.value === null &&
        attachment.value &&
        fileFingerprint(attachment.value) === fileFingerprint(file) &&
        (category === null || category === attachmentCategory.value)
    ) {
        attachmentNotice.value =
            'Este archivo ya está adjunto: no se agregó otra vez.';

        return;
    }

    clearAttachment();
    attachment.value = file;
    attachmentCategory.value = category;
    attachmentNotice.value = wasFileSent(props.conversation.id, file)
        ? 'Ya enviaste este mismo archivo en esta conversación. Revisa que no sea un duplicado antes de enviarlo.'
        : null;
    clientReference = newClientReference();
}

/**
 * Files that came without the clip (pasted or dropped). The first one
 * becomes the draft when there is none; the rest wait their turn. Returns
 * a sentence when nothing could be added, for the caller to show.
 */
function addFiles(files: File[]): string | null {
    if (files.length === 0) {
        return null;
    }

    if (mode.value !== 'reply') {
        return 'Las notas internas no llevan archivos. Cambia a «Responder» para adjuntarlo.';
    }

    if (disabledReason.value !== null) {
        return disabledReason.value;
    }

    if (sending.value) {
        return 'Espera a que termine el envío en curso para adjuntar otro archivo.';
    }

    const known = new Set(
        [attachment.value, ...queued.value]
            .filter((file): file is File => file !== null)
            .map(fileFingerprint),
    );
    let skipped = 0;

    for (const file of files) {
        const fingerprint = fileFingerprint(file);

        if (known.has(fingerprint)) {
            continue;
        }

        if (attachment.value === null) {
            chooseFile(file, null);
        } else if (queued.value.length < MAX_QUEUED) {
            queued.value = [...queued.value, file];
        } else {
            skipped++;
            continue;
        }

        known.add(fingerprint);
    }

    error.value =
        skipped > 0
            ? `Solo se pueden preparar ${MAX_QUEUED + 1} archivos a la vez: ${skipped === 1 ? 'uno quedó' : `${skipped} quedaron`} fuera.`
            : null;

    void nextTick(() => textarea.value?.focus());

    return null;
}

function removeQueued(index: number): void {
    queued.value = queued.value.filter((_, position) => position !== index);
}

/* The draft was removed: the next file in line takes its place. */
function removeDraft(): void {
    const [next, ...rest] = queued.value;

    clearAttachment();

    if (next) {
        queued.value = rest;
        chooseFile(next, null);
    }
}

/**
 * Ctrl+V with files in the clipboard (a screenshot, files copied from the
 * file explorer) attaches them. A clipboard that also carries text (a cell
 * range copied from a spreadsheet comes with a picture of itself) pastes
 * as text, as always.
 */
function onPaste(event: ClipboardEvent): void {
    const data = event.clipboardData;

    if (!data) {
        return;
    }

    const files = [...data.items]
        .filter((item) => item.kind === 'file')
        .map((item) => item.getAsFile())
        .filter((file): file is File => file !== null && file.size > 0);

    if (files.length === 0 || data.getData('text/plain').trim() !== '') {
        return;
    }

    event.preventDefault();

    const refusal = addFiles(
        files.map((file) => {
            const name = pastedFileName(file);

            return name === file.name
                ? file
                : new File([file], name, {
                      type: file.type,
                      lastModified: file.lastModified,
                  });
        }),
    );

    if (refusal) {
        error.value = refusal;
    }
}

/* Text cannot travel with some files (audio on WhatsApp, any file on Messenger and Instagram). */
const captionBlock = computed<string | null>(() => {
    const rule = attachmentEvaluation.value?.rule;

    return mode.value === 'reply' &&
        attachment.value &&
        rule &&
        !rule.caption &&
        trimmed.value !== ''
        ? `${channelLabel.value} no permite texto junto a ${rule.type === 'audio' ? 'un audio' : 'un archivo'}: envía el texto en otro mensaje.`
        : null;
});

/* The customer service window, always in sight while replying. */
const windowBadge = computed(() => {
    const current = liveWindow.value;

    if (
        props.conversation.status === 'closed' ||
        current.status === 'none' ||
        current.status === 'not_applicable'
    ) {
        return null;
    }

    const tone = {
        open: 'border-success/30 bg-success/10 text-success',
        expiring: 'border-warning/40 bg-warning/10 text-warning',
        expired: 'border-destructive/30 bg-destructive/10 text-destructive',
    }[current.status];

    return {
        tone,
        text: current.allows_free_form
            ? `Ventana abierta · quedan ${formatDuration(current.remaining_seconds)}`
            : 'Ventana de atención cerrada',
        title: current.label,
    };
});

/* Quick replies through "/". */
const textarea = ref<HTMLTextAreaElement | null>(null);
const picker = ref<InstanceType<typeof QuickReplyPicker> | null>(null);
const trigger = ref<{ start: number; query: string } | null>(null);
const dismissedAt = ref<number | null>(null);

function updateTrigger(): void {
    const element = textarea.value;

    if (
        !canUseQuickReplies.value ||
        mode.value !== 'reply' ||
        !element ||
        element.selectionStart !== element.selectionEnd
    ) {
        trigger.value = null;

        return;
    }

    const caret = element.selectionStart;
    const match = /(^|\s)\/([a-z0-9_-]*)$/i.exec(text.value.slice(0, caret));

    if (!match) {
        trigger.value = null;
        dismissedAt.value = null;

        return;
    }

    const start = caret - match[2].length - 1;

    trigger.value =
        dismissedAt.value === start
            ? null
            : { start, query: match[2].toLowerCase() };
}

function closePicker(): void {
    dismissedAt.value = trigger.value?.start ?? null;
    trigger.value = null;
}

async function insertAtCaret(value: string, from?: number): Promise<void> {
    const element = textarea.value;
    const caret = element?.selectionStart ?? text.value.length;
    const start = from ?? caret;

    text.value = text.value.slice(0, start) + value + text.value.slice(caret);

    await nextTick();

    const position = start + value.length;
    element?.focus();
    element?.setSelectionRange(position, position);
}

async function insertQuickReply(reply: AvailableQuickReply): Promise<void> {
    const current = trigger.value;

    trigger.value = null;
    await insertAtCaret(reply.text, current?.start);

    // Lines completed from «Datos de la solicitud»: inserted, never sent alone.
    const filled = reply.filled?.length ?? 0;

    if (filled > 0) {
        toast.info(
            filled === 1
                ? 'Se completó 1 dato de la solicitud. Revísalo antes de enviar.'
                : `Se completaron ${filled} datos de la solicitud. Revísalos antes de enviar.`,
        );
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (trigger.value && picker.value?.handleKeydown(event)) {
        event.preventDefault();

        return;
    }

    if (event.key !== 'Enter' || event.isComposing) {
        return;
    }

    const shortcut = event.ctrlKey || event.metaKey;

    const enterSendsHere = enterSends.value && !phoneKeyboard.value;

    if ((enterSendsHere && !event.shiftKey && !event.altKey) || shortcut) {
        event.preventDefault();
        submit();
    }
}

const sendHttp = useHttp<
    {
        body: string;
        client_reference: string;
        attachment: File | null;
        reply_to_message_id: number | null;
    },
    { data: ConversationMessage }
>({
    body: '',
    client_reference: '',
    attachment: null,
    reply_to_message_id: null,
});

const noteHttp = useHttp<{ body: string }, { data: ConversationNote }>({
    body: '',
});

/* Upload progress and «Cancelar envío» (shared with the team chat composer). */
const {
    progress: uploadProgress,
    canCancel: canCancelUpload,
    cancel: cancelUpload,
    wasCancelled: uploadWasCancelled,
} = useUploadProgress(
    sendHttp,
    () => sending.value && mode.value === 'reply' && attachment.value !== null,
);

function responseMessage(failure: unknown): string {
    const refused = conversationActionFailure(failure);

    if (!refused) {
        return 'No hay conexión con el servidor. Revisa tu red e inténtalo de nuevo: el mensaje no se duplicará.';
    }

    const { status, body } = refused;

    if (status === 403 || isConversationConflict(status)) {
        return conversationActionErrorMessage(status, body);
    }

    // 503: files cannot be stored right now (the server explains why).
    if (status === 503 && body?.message) {
        return body.message;
    }

    if (status === 404) {
        return 'Ya no tienes acceso a esta conversación (pudo transferirse o asignarse a otra persona). Actualiza la bandeja.';
    }

    if (status === 429) {
        return 'Estás enviando demasiado rápido. Espera unos segundos e inténtalo de nuevo.';
    }

    // 413: larger than this server's post_max_size (its configuration).
    // A development server may print a PHP warning before the JSON body.
    if (status === 413) {
        return (
            body?.message ??
            channelRules.value?.server?.message ??
            'El servidor de Chat Manager no pudo recibir el archivo: su límite de subida es menor que el tamaño del archivo. Pide a un administrador que amplíe el límite de subida del servidor.'
        );
    }

    return 'No se pudo enviar el mensaje; el cliente no lo recibió. Inténtalo de nuevo y, si se repite, avisa a un administrador.';
}

async function submit(): Promise<void> {
    if (!canSubmit.value) {
        return;
    }

    /* The file went out and others wait: send the next one afterwards. */
    let continueQueue = false;

    sending.value = true;
    error.value = null;
    /* The mode tabs are locked while sending; this guards the draft anyway. */
    const submittedMode = mode.value;

    try {
        if (submittedMode === 'note') {
            noteHttp.body = text.value;
            const response = await noteHttp.post(
                storeNote.url(props.conversation.id),
                {
                    onError: (errors) => {
                        error.value = Object.values(errors)[0] ?? null;
                    },
                },
            );

            if (response) {
                emit('noteSaved', response.data);
                draftSent('note');

                if (mode.value === submittedMode) {
                    text.value = '';
                }

                drafts.delete(draftKey(props.conversation.id, 'note'));
            }

            return;
        }

        uploadWasCancelled();
        sendHttp.body = text.value;
        sendHttp.client_reference = clientReference;
        sendHttp.attachment = attachment.value;
        sendHttp.reply_to_message_id = props.replyTo?.id ?? null;

        let rejected = false;
        const response = await sendHttp.post(
            storeMessage.url(props.conversation.id),
            {
                onError: (errors) => {
                    rejected = true;

                    const others = Object.entries(errors).filter(
                        ([field]) =>
                            field !== 'attachment' &&
                            field !== UPLOAD_CODE_FIELD,
                    );

                    // A temporary failure (interrupted upload, server
                    // trouble) keeps the file ready to send again; a
                    // definitive refusal (type, size, server limit) is
                    // explained on its card, by its own cause.
                    if (attachment.value && errors.attachment) {
                        if (isRetryableUpload(errors)) {
                            error.value = errors.attachment;

                            return;
                        }

                        attachmentRejection.value = errors.attachment;
                        error.value = others[0]?.[1] ?? null;

                        return;
                    }

                    error.value = others[0]?.[1] ?? null;
                },
            },
        );

        if (rejected) {
            // Refused by validation: nothing was stored, a new attempt is new.
            clientReference = newClientReference();

            return;
        }

        if (response) {
            if (attachment.value) {
                rememberSentFile(props.conversation.id, attachment.value);
            }

            emit('sent', response.data);
            draftSent('reply');

            if (mode.value === submittedMode) {
                text.value = '';
            }

            drafts.delete(draftKey(props.conversation.id, 'reply'));
            clearAttachment();
            emit('update:replyTo', null);
            clientReference = newClientReference();
            continueQueue = queued.value.length > 0;
        }
    } catch (failure) {
        if (uploadWasCancelled()) {
            // Nothing reached the server completely: a new attempt is new.
            clientReference = newClientReference();
            error.value =
                'Se canceló el envío. El archivo sigue adjunto: puedes volver a enviarlo o quitarlo.';

            return;
        }

        const status = conversationActionFailure(failure)?.status ?? null;

        // The server could not receive the file (413, its configuration):
        // the card says why and the draft stays refused. Storage that is
        // not available (503) is temporary: the same file can be retried.
        if (attachment.value && status === 413) {
            attachmentRejection.value = responseMessage(failure);
        } else {
            error.value = responseMessage(failure);
        }

        // A conflict or refusal stored nothing; a network error might have.
        if (status !== null && status >= 400 && status < 500) {
            clientReference = newClientReference();
        }

        // The conversation or its connection changed meanwhile: show the
        // current state (the draft stays in the composer).
        if (status === 409) {
            router.reload({ only: ['conversation', 'window'] });
        }
    } finally {
        sending.value = false;
        await nextTick();
        textarea.value?.focus();
    }

    if (continueQueue && mode.value === 'reply') {
        const [next, ...rest] = queued.value;

        queued.value = rest;
        chooseFile(next, null);
        await nextTick();

        // A refused file stays as the draft, with its reason, and the rest wait.
        if (canSubmit.value) {
            await submit();
        }
    }
}

/* Opens the quick replies as typing «/» would. */
async function openQuickReplies(): Promise<void> {
    const element = textarea.value;
    const caret = element?.selectionStart ?? text.value.length;
    const before = text.value.slice(0, caret);

    await insertAtCaret(before === '' || /\s$/u.test(before) ? '/' : ' /');
    dismissedAt.value = null;
    updateTrigger();
}

const recipient = computed(() => {
    const contact = props.conversation.contact;
    const phone = contact.phone_e164 ? formatPhone(contact.phone_e164) : null;

    return phone ? `${contact.name} (${phone})` : contact.name;
});

const placeholder = computed(() => {
    if (disabledReason.value) {
        return '';
    }

    if (mode.value === 'note') {
        return 'Escribe una nota para el equipo. El cliente no la verá.';
    }

    return attachment.value
        ? 'Agrega un texto para el archivo (opcional)'
        : canUseQuickReplies.value
          ? 'Escribe un mensaje. «/» abre las respuestas rápidas.'
          : 'Escribe un mensaje';
});

const hint = computed(() =>
    enterSends.value
        ? 'Enter envía · Shift+Enter agrega un salto de línea'
        : 'Ctrl+Enter (⌘+Enter) envía · Enter agrega un salto de línea',
);

/*
 * «Enviar mensaje sobre esta solicitud»: unlocks the composer on the
 * completed request (it is not reopened) with a reference to it, so the
 * field manager knows which request the message is about.
 */
function writeAboutRequest(): void {
    aboutRequestStore.unlock(props.conversation.id);
    mode.value = 'reply';

    const fields = props.conversation.request_fields;
    const client =
        requestFieldValue(fields, 'cliente') ||
        requestFieldValue(fields, 'grupo');
    const date = props.conversation.completed_at
        ? new Date(props.conversation.completed_at).toLocaleDateString(
              'es-MX',
              { day: 'numeric', month: 'short' },
          )
        : '';
    const reference = `*Sobre la solicitud${client ? ` de ${client.toUpperCase()}` : ''}${date ? ` (${date})` : ''}:*\n`;

    if (!text.value.startsWith('*Sobre la solicitud')) {
        text.value = reference + text.value;
    }

    void nextTick(focus);
}

function cancelAboutRequest(): void {
    aboutRequestStore.lock();
    text.value = text.value.replace(/^\*Sobre la solicitud[^\n]*\n/, '');
}

function focus(): void {
    textarea.value?.focus();
}

/* Whether a file dropped on the conversation can be taken right now. */
const acceptsFiles = computed(
    () => mode.value === 'reply' && disabledReason.value === null,
);

defineExpose({ focus, addFiles, acceptsFiles });
</script>

<template>
    <!--
        A size container: in narrow panes the message-type switch uses its
        short labels («Responder» / «Nota») and stays on one row.
    -->
    <div
        class="@container"
        :class="[
            COMPOSER_DOCK,
            '[@media(max-height:32rem)]:pt-1 [@media(max-height:32rem)]:pb-1.5',
        ]"
        data-safe-bottom
        data-composer-dock
    >
        <!--
            One floating card for the whole composer: the switch, what is
            attached, the text and its tools. In «Nota» mode the card takes
            the note colour (chat.css).
        -->
        <div :class="COMPOSER_CARD" :data-mode="mode" data-composer-surface>
            <!--
            The card's top row: «Responder / Nota» (a switch whose thumb
            slides between both options) and who the message goes to.
        -->
            <div
                class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5 px-2.5 pt-2.5 [@media(max-height:32rem)]:flex-nowrap [@media(max-height:32rem)]:pt-1.5"
            >
                <div
                    class="relative grid shrink-0 rounded-lg bg-muted p-0.5 text-[0.8125rem]"
                    :class="canNote ? 'grid-cols-2' : 'grid-cols-1'"
                    role="group"
                    aria-label="Tipo de mensaje"
                >
                    <span
                        class="chat-mode-thumb pointer-events-none absolute inset-y-0.5 left-0.5 rounded-md"
                        :class="[
                            canNote ? 'w-[calc(50%-0.125rem)]' : 'right-0.5',
                            mode === 'note'
                                ? 'translate-x-full bg-warning text-background'
                                : 'bg-background shadow-(--shadow-control)',
                        ]"
                        aria-hidden="true"
                    />
                    <button
                        type="button"
                        :aria-pressed="mode === 'reply'"
                        aria-label="Responder al cliente"
                        :disabled="sending"
                        class="relative z-[1] inline-flex items-center justify-center gap-1.5 rounded-md px-2.5 py-1 font-medium transition-colors duration-(--duration-base) ease-(--ease-out-quint) outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed pointer-coarse:min-h-11 [@media(max-height:32rem)]:py-0.5 [@media(max-height:32rem)]:pointer-coarse:min-h-8"
                        :class="
                            mode === 'reply'
                                ? 'text-foreground'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        @click="mode = 'reply'"
                    >
                        <Send class="size-3.5" aria-hidden="true" />
                        <span class="whitespace-nowrap"
                            >Responder<span class="hidden @min-[30rem]:inline">
                                al cliente</span
                            ></span
                        >
                    </button>
                    <button
                        v-if="canNote"
                        type="button"
                        :aria-pressed="mode === 'note'"
                        aria-label="Nota interna"
                        :disabled="sending"
                        class="relative z-[1] inline-flex items-center justify-center gap-1.5 rounded-md px-2.5 py-1 font-medium transition-colors duration-(--duration-base) ease-(--ease-out-quint) outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed pointer-coarse:min-h-11 [@media(max-height:32rem)]:py-0.5 [@media(max-height:32rem)]:pointer-coarse:min-h-8"
                        :class="
                            mode === 'note'
                                ? 'text-background'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        @click="mode = 'note'"
                    >
                        <StickyNote class="size-3.5" aria-hidden="true" />
                        <span class="whitespace-nowrap"
                            >Nota<span class="hidden @min-[30rem]:inline">
                                interna</span
                            ></span
                        >
                    </button>
                </div>
                <Transition name="chat-attach" mode="out-in">
                    <p
                        :key="mode"
                        class="line-clamp-2 min-w-0 basis-full px-1 text-xs wrap-anywhere text-muted-foreground sm:line-clamp-none sm:basis-auto sm:truncate [@media(max-height:32rem)]:flex-1 [@media(max-height:32rem)]:basis-auto [@media(max-height:32rem)]:truncate"
                        :title="
                            mode === 'reply' ? `Para: ${recipient}` : undefined
                        "
                    >
                        <template v-if="mode === 'reply'">
                            <span
                                v-if="windowBadge"
                                class="mr-1.5 inline-flex items-center rounded-full border px-1.5 py-px text-xs font-medium"
                                :class="windowBadge.tone"
                                :title="windowBadge.title"
                                >{{ windowBadge.text }}</span
                            >
                            <span
                                v-if="aboutRequest"
                                class="mr-1.5 inline-flex items-center gap-0.5 rounded-full border border-success/30 bg-success/10 py-px pr-0.5 pl-1.5 text-xs font-medium text-success"
                                title="La solicitud sigue completada: el mensaje se envía sin reabrirla ni tocar la solicitud nueva"
                                data-composer-about-request
                                >Sobre esta solicitud · no se reabre<button
                                    type="button"
                                    class="grid size-4 place-items-center rounded-full hover:bg-success/20"
                                    aria-label="Cancelar el mensaje sobre esta solicitud"
                                    @click="cancelAboutRequest"
                                >
                                    <X
                                        class="size-3"
                                        aria-hidden="true"
                                    /></button
                            ></span>
                            Para:
                            <span class="font-medium text-foreground">{{
                                recipient
                            }}</span>
                            por {{ channelLabel }} ·
                            {{ conversation.connection.name }}
                        </template>
                        <span
                            v-else
                            class="inline-flex items-center gap-1 font-semibold text-warning-soft-foreground"
                        >
                            <Lock class="size-3.5" aria-hidden="true" />
                            Nota interna — no se envía al cliente
                        </span>
                    </p>
                </Transition>
            </div>

            <div
                v-if="disabledReason"
                class="m-2.5 mt-2 flex flex-wrap items-center gap-3 rounded-2xl border px-3 py-2.5 text-sm motion-safe:animate-in motion-safe:fade-in [@media(max-height:32rem)]:gap-2 [@media(max-height:32rem)]:py-1.5"
                :class="
                    completedClosed
                        ? 'border-success/30 bg-success-soft/50 text-muted-foreground'
                        : 'border-dashed bg-surface-sunken/70 text-muted-foreground'
                "
                role="status"
                :data-composer-completed="completedClosed || undefined"
            >
                <span
                    class="grid size-9 shrink-0 place-items-center rounded-full"
                    :class="
                        completedClosed
                            ? 'bg-success text-background'
                            : 'bg-card ring-1 ring-border'
                    "
                    aria-hidden="true"
                >
                    <BadgeCheck v-if="completedClosed" class="size-4.5" />
                    <Lock v-else class="size-4" />
                </span>
                <div class="min-w-0 flex-1">
                    <!-- A refused send (the state changed meanwhile) stays explained. -->
                    <p
                        v-if="error"
                        class="mb-1 text-xs text-destructive"
                        role="alert"
                    >
                        {{ error }}
                    </p>
                    <CompletedBadge
                        v-if="completedClosed"
                        class="mb-1"
                        :at="conversation.completed_at"
                    />
                    <p :class="completedClosed && 'text-xs'">
                        {{
                            mayWriteAbout && mode === 'reply'
                                ? 'Solicitud completada. Si necesitas decirle algo al asesor sobre esta solicitud, envíale un mensaje desde aquí: no se reabre ni toca la solicitud nueva.'
                                : disabledReason
                        }}
                    </p>
                </div>
                <Button
                    v-if="mayWriteAbout && mode === 'reply' && !aboutRequest"
                    size="sm"
                    class="shrink-0 rounded-full pointer-coarse:h-10"
                    data-composer-write-about
                    @click="writeAboutRequest"
                >
                    <Send aria-hidden="true" />
                    Enviar mensaje sobre esta solicitud
                </Button>
                <Button
                    v-if="mode === 'reply' && canUseTemplates"
                    size="sm"
                    class="rounded-full pointer-coarse:h-10"
                    @click="emit('openTemplates')"
                >
                    <LayoutTemplate aria-hidden="true" />
                    Enviar plantilla
                </Button>
            </div>

            <form
                v-else
                novalidate
                class="grid grid-cols-1"
                @submit.prevent="submit"
            >
                <div
                    v-if="
                        mode === 'reply' &&
                        ((attachment && attachmentEvaluation) ||
                            queued.length > 0)
                    "
                    class="grid gap-2 px-2.5 pt-2.5"
                >
                    <AttachmentDraft
                        v-if="attachment && attachmentEvaluation"
                        :file="attachment"
                        :evaluation="attachmentEvaluation"
                        :channel-label="channelLabel"
                        :link-ttl-days="channelRules?.link_ttl_days ?? 7"
                        :link-confirmed="linkConfirmed"
                        :progress="uploadProgress"
                        :sending="sending"
                        :can-cancel="canCancelUpload"
                        :problem="captionBlock"
                        :notice="attachmentNotice"
                        :state="attachmentState ?? 'ready'"
                        :rejection="attachmentRejection"
                        class="motion-safe:animate-in motion-safe:fade-in motion-safe:slide-in-from-bottom-2"
                        @remove="removeDraft"
                        @cancel="cancelUpload"
                        @confirm-link="linkConfirmed = true"
                        @undo-link="linkConfirmed = false"
                    />

                    <ul
                        v-if="queued.length > 0"
                        class="flex flex-wrap items-center gap-1.5"
                        aria-label="Archivos en espera"
                        data-attachment-queue
                    >
                        <li class="text-xs text-muted-foreground">
                            {{
                                queued.length === 1
                                    ? 'Después se envía:'
                                    : `Después se envían, uno por mensaje:`
                            }}
                        </li>
                        <li
                            v-for="(file, index) in queued"
                            :key="`${file.name}-${file.size}-${index}`"
                            class="inline-flex max-w-56 items-center gap-1 rounded-md border bg-card py-0.5 pr-0.5 pl-2 text-xs"
                            :title="`${file.name} (${formatFileSize(file.size)})`"
                        >
                            <span class="min-w-0 truncate">{{
                                file.name
                            }}</span>
                            <button
                                type="button"
                                class="grid size-6 shrink-0 place-items-center rounded-full text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50 pointer-coarse:size-9"
                                :aria-label="`Quitar ${file.name} de la espera`"
                                :disabled="sending"
                                @click="removeQueued(index)"
                            >
                                <X class="size-3" aria-hidden="true" />
                            </button>
                        </li>
                    </ul>
                </div>

                <Transition name="chat-attach">
                    <ChatReplyPreview
                        v-if="replyTo && mode === 'reply'"
                        :title="`Respondiendo a ${
                            replyTo.direction === 'inbound'
                                ? conversation.contact.name
                                : 'un mensaje del equipo'
                        }`"
                        :excerpt="replyTo.body ?? typeLabel(replyTo.type)"
                        data-layout-box="quote"
                        @cancel="emit('update:replyTo', null)"
                    />
                </Transition>
                <div class="relative">
                    <label for="chat-composer" class="sr-only">{{
                        mode === 'reply'
                            ? `Mensaje para ${conversation.contact.name}`
                            : 'Nota interna para el equipo'
                    }}</label>
                    <textarea
                        id="chat-composer"
                        ref="textarea"
                        v-model="text"
                        rows="2"
                        :enterkeyhint="
                            enterSends && !phoneKeyboard ? 'send' : 'enter'
                        "
                        role="combobox"
                        aria-autocomplete="list"
                        :aria-expanded="trigger !== null"
                        :aria-controls="
                            trigger !== null ? picker?.listId : undefined
                        "
                        :aria-activedescendant="
                            trigger !== null
                                ? picker?.activeOptionId
                                : undefined
                        "
                        :aria-describedby="
                            error ? 'chat-composer-error' : 'chat-composer-hint'
                        "
                        :aria-invalid="tooLong || error !== null"
                        :placeholder="placeholder"
                        class="flex field-sizing-content max-h-48 min-h-12 w-full resize-none border-0 bg-transparent px-4 pt-2.5 pb-1.5 text-base leading-relaxed outline-none placeholder:text-muted-foreground md:text-sm md:leading-6 [@media(max-height:32rem)]:max-h-20 [@media(max-height:32rem)]:min-h-9 [@media(max-height:32rem)]:py-1.5"
                        @input="updateTrigger"
                        @click="updateTrigger"
                        @keyup="
                            (event) =>
                                [
                                    'ArrowLeft',
                                    'ArrowRight',
                                    'Home',
                                    'End',
                                ].includes(event.key) && updateTrigger()
                        "
                        @keydown="onKeydown"
                        @paste="onPaste"
                        @blur="trigger = null"
                    />
                    <div
                        v-if="trigger"
                        class="absolute inset-x-0 bottom-full z-20 mb-1"
                    >
                        <QuickReplyPicker
                            ref="picker"
                            :query="trigger.query"
                            :contact-id="conversation.contact.id"
                            :department-id="conversation.department?.id ?? null"
                            :conversation-id="conversation.id"
                            @select="insertQuickReply"
                            @close="closePicker"
                        />
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-0.5 px-2 pb-2">
                    <AttachmentMenu
                        v-if="mode === 'reply'"
                        :rules="channelRules"
                        :channel-label="channelLabel"
                        :busy="sending"
                        @choose="chooseFile"
                    />
                    <EmojiPicker
                        :disabled="sending"
                        @select="(emoji) => insertAtCaret(emoji)"
                    />
                    <Button
                        v-if="mode === 'reply' && canUseQuickReplies"
                        type="button"
                        variant="ghost"
                        size="icon"
                        :class="COMPOSER_TOOL"
                        title="Respuestas rápidas (/)"
                        aria-label="Abrir las respuestas rápidas"
                        :disabled="sending"
                        @mousedown.prevent
                        @click="openQuickReplies"
                    >
                        <Slash aria-hidden="true" />
                    </Button>
                    <label
                        class="ml-1 hidden cursor-pointer items-center gap-1.5 text-xs text-muted-foreground sm:inline-flex"
                    >
                        <Switch
                            v-model="enterSends"
                            aria-label="Enviar con Enter"
                        />
                        Enter para enviar
                    </label>
                    <!-- The count only matters once the limit is near. -->
                    <span
                        class="ml-auto text-xs tabular-nums transition-opacity duration-(--duration-fast)"
                        :class="[
                            tooLong
                                ? 'text-destructive'
                                : 'text-muted-foreground',
                            text.length < maxLength * 0.8 && 'opacity-0',
                        ]"
                        :aria-hidden="!tooLong"
                        :role="tooLong ? 'alert' : undefined"
                    >
                        {{ text.length }}/{{ maxLength }}
                    </span>
                    <ChatSendButton
                        type="submit"
                        :ready="canSubmit"
                        :sending="sending"
                        :tone="mode === 'note' ? 'note' : 'primary'"
                        :label="mode === 'note' ? 'Guardar nota' : 'Enviar'"
                        :sending-label="
                            mode === 'note' ? 'Guardando…' : 'Enviando…'
                        "
                        :title="
                            mode === 'note'
                                ? 'Guardar la nota interna'
                                : `Enviar a ${conversation.contact.name}`
                        "
                        show-label
                    >
                        <template v-if="mode === 'note'" #icon>
                            <StickyNote class="size-4" aria-hidden="true" />
                        </template>
                    </ChatSendButton>
                </div>
            </form>
        </div>

        <!-- What the composer says under its card (error, warning or hint). -->
        <div
            v-if="!disabledReason"
            class="mx-auto mt-1.5 max-w-[60rem] px-3 [@media(max-height:32rem)]:mt-0.5"
        >
            <p
                v-if="error"
                id="chat-composer-error"
                class="text-xs text-destructive"
                role="alert"
            >
                {{ error }}
            </p>
            <p
                v-else-if="mode === 'reply' && unverifiedConnection"
                id="chat-composer-hint"
                class="flex items-start gap-1 text-xs text-warning [@media(max-height:32rem)]:line-clamp-1"
                role="status"
            >
                <TriangleAlert
                    class="mt-px size-3.5 shrink-0"
                    aria-hidden="true"
                />
                Las credenciales de la conexión «{{
                    conversation.connection.name
                }}» aún no se han verificado con Meta: el envío podría fallar.
            </p>
            <p
                v-else
                id="chat-composer-hint"
                class="text-xs text-muted-foreground pointer-coarse:sr-only [@media(max-height:32rem)]:sr-only"
            >
                {{ hint }}
            </p>
        </div>
    </div>
</template>
