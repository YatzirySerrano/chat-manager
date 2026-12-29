import type { FileSaveOptions, VideoSaveOptions } from '@/lib/videoExports';
import type { AppColor } from './admin';
import type { ConnectionChannel } from './connections';
import type {
    ContactAttribution,
    ConversationOriginInfo,
    WhatsAppProfile,
} from './contacts';
import type { ViewerChatAppearance } from './personalization';
import type { ConversationReadinessValue } from './service-rules';
import type { TagOption } from './tags';

/**
 * `on_hold` is a retired state: it only arrives for old conversations not
 * migrated yet (conversations:retire-on-hold); nothing offers it.
 */
export type ConversationStatusValue = 'pending' | 'open' | 'on_hold' | 'closed';

export type ConversationStatusFilter =
    | ConversationStatusValue
    | 'active'
    | 'all'
    /** Closed as «Solicitud completada» (completed_at set). */
    | 'completed'
    /** «Esperando información del cliente»: returned for missing information, outside «Pendientes». */
    | 'awaiting_info';

/** Operations the viewer may perform, resolved by the server's policy. */
export type ConversationAbilities = {
    view: boolean;
    accept: boolean;
    assign: boolean;
    transfer: boolean;
    release: boolean;
    close: boolean;
    /** «No es solicitud»: close it without sending anything and outside the reports (no need to accept it first). */
    mark_not_request?: boolean;
    /** «Deshacer» of «No es solicitud», a few minutes after marking it. */
    undo_not_request?: boolean;
    reopen: boolean;
    addNote: boolean;
    reply: boolean;
    /** A completed request is written to without reopening it. */
    reply_about_request?: boolean;
    viewHistory: boolean;
    tag: boolean;
    /** Read-only supervision of the viewer's reach; never grants operations. */
    supervise: boolean;
    /** May send WhatsApp templates (reply + administrative templates.send). */
    send_templates: boolean;
    /** May confirm the request as complete or return it to «Necesita información». */
    confirm_ready: boolean;
    /** May justify an exception to the queue rules (needs_info, min_wait, queue_order). */
    override_queue_rules: boolean;
    /** May set or clear the request category. */
    categorize: boolean;
    /** May record or correct the credit result of the completed request. */
    record_outcome?: boolean;
    /** May correct the resolution amounts (monto autorizado, desembolso, cantidad a pagar) of the completed request. */
    correct_resolution?: boolean;
    /** «Registrar reproceso» (Mesa de Control) and its undo. */
    record_reprocess?: boolean;
    /** May erase the chat for good (permanent-deletion.conversations, Superadministrador). */
    delete_permanently?: boolean;
};

/**
 * One «Dato de la solicitud» (Cliente, Producto, Monto solicitado...) kept
 * on the conversation. `key` comes from the label (known labels have a
 * fixed one); `message_id` is the message it was taken from, if any.
 */
export type ConversationRequestField = {
    key: string;
    label: string;
    value: string;
    message_id: number | null;
    captured_at: string | null;
};

/** Why a request was reworked («Registrar reproceso», Mesa de Control). */
export type ReprocessCauseValue = 'analyst' | 'branch' | 'customer' | 'system';

/** One rework registered on the request (open conversation only), newest first. */
export type ConversationReprocessItem = {
    id: number;
    cause: ReprocessCauseValue;
    cause_label: string;
    note: string | null;
    /** Null for a deleted (or protected) account. */
    author: string | null;
    created_at: string | null;
};

/** Credit result of a request: only an approval commissions; «Cancelada» was worked and withdrawn. */
export type ConversationOutcomeValue = 'approved' | 'rejected' | 'cancelled';

/** The result recorded on a completed request; `amount` is a decimal string («3000.00»). */
export type ConversationOutcome = {
    value: ConversationOutcomeValue;
    label: string;
    amount: string | null;
    at: string | null;
};

/** What the completion dialog pre-selects, read from the conversation. */
export type ConversationOutcomeSuggestion = {
    outcome: ConversationOutcomeValue;
    label: string;
    amount: string | null;
    /** A reply written by the team, or the captured «Monto autorizado». */
    source: 'message' | 'request_fields';
    /** First line of the reply it was read from. */
    excerpt: string | null;
};

/** Request category (type). `is_active` false: deleted, kept as history. */
export type ConversationCategoryRef = {
    id: number;
    name: string;
    color: AppColor;
    is_active?: boolean;
};

/**
 * Why a pending request cannot be taken, by stable code:
 * - queue rules (the request's own reason, reported first, in this order):
 *   `needs_info`, `min_wait`, `queue_order`;
 * - the viewer's own reason: `capacity`, `pending_attention`, or
 *   `not_permitted` (the viewer may not accept from that queue).
 */
export type AcceptanceCode =
    | 'service_blocked'
    | 'needs_info'
    | 'min_wait'
    | 'queue_order'
    | 'capacity'
    | 'pending_attention'
    | 'not_permitted';

/**
 * Whether the viewer can take a pending request right now (pending,
 * unassigned rows only; the server decides again under lock on every
 * accept). The countdown of `min_wait` is rendered from `available_at`
 * against the server clock (useServerNow), never from `message`.
 */
export type ConversationAcceptance = {
    /** The viewer can accept it now. */
    allowed: boolean;
    /** The request itself is available (queue rules pass), whoever looks. */
    available: boolean;
    code: AcceptanceCode | null;
    message: string | null;
    /** `min_wait`: the exact moment it becomes available (ISO 8601). */
    available_at: string | null;
    /** `queue_order`: the earlier request that must be taken first. */
    blocking_conversation_id: number | null;
    /** The viewer may justify an exception to this rule (queue rules only). */
    overridable: boolean;
};

export type ConversationSummary = {
    id: number;
    status: ConversationStatusValue;
    status_label: string;
    /** Sent back with every operation so decisions on stale data are rejected. */
    version: number;
    contact: {
        id: number;
        name: string;
        profile_name: string | null;
        phone_e164: string | null;
        /** The viewer's own private alias (never another user's). */
        alias: string | null;
        /** Name shown to the viewer: alias, else name, profile name or phone. */
        display_name: string;
        /** False while the customer is a provisional contact (not in the directory). */
        is_saved: boolean;
        /** WhatsApp profile picture (private copy, WhatsApp Web only); null shows the initials. */
        avatar_url?: string | null;
    };
    connection: ConversationConnection;
    department: {
        id: number;
        name: string;
        color: AppColor;
        is_active: boolean;
    } | null;
    assignee: { id: number | null; name: string; is_active: boolean } | null;
    last_message_at: string | null;
    last_inbound_at: string | null;
    assigned_at: string | null;
    closed_at: string | null;
    /** Closed as «Solicitud completada»: a new message enters «Pendientes». */
    completed_at?: string | null;
    /** Closed as «No es solicitud»: outside the reports; a new message starts a new conversation. */
    not_request_at?: string | null;
    /** Credit result of the completed request (null without one). */
    outcome?: ConversationOutcome | null;
    reopen_count: number;
    created_at: string | null;
    /** Request type; shown to every viewer. */
    category?: ConversationCategoryRef | null;
    /** «Datos de la solicitud» taken from the messages (empty when none). */
    request_fields?: ConversationRequestField[];
    /** Basic data missing to complete it as a request («Cliente», «Producto»); empty when it may be completed. */
    request_missing?: string[];
    /**
     * Completing asks for the request data (Cliente, Sucursal, Producto,
     * Monto solicitado) and whether it was reworked: Mesa de Control
     * departments. False elsewhere: only the optional credit result.
     */
    request_form?: boolean;
    readiness?: {
        value: ConversationReadinessValue;
        label: string;
        /** The confirmation rule applies to it right now. */
        tracked: boolean;
    };
    /** When it entered the ready queue (clock of the minimum wait and the order). */
    queued_at?: string | null;
    /** «Esperando información del cliente»: since when it waits for the customer, outside «Pendientes»; null otherwise. */
    awaiting_info_at?: string | null;
    /** What the customer was asked for (open conversation only). */
    awaiting_info_missing?: string[];
    /** Pending, unassigned rows only; null otherwise. */
    acceptance?: ConversationAcceptance | null;
    tags?: TagOption[];
    /** The contact carries a tag that blocks the attention («No dar atención»); null otherwise. */
    service_block?: { tag: string; completion_blocked: boolean } | null;
    /** Customer messages after the viewer's read marker (list rows only). */
    unread_count?: number;
    last_message?: ConversationMessagePreview | null;
    /** The customer wrote last and nobody answered yet. */
    awaiting_reply: boolean;
    /** Open response cycle with an objective (SLA badge); null when nobody waits or no objective applies. */
    sla?: ConversationSla | null;
    can: ConversationAbilities;
    /** The viewer's own chat colors (open conversation only). */
    appearance?: ViewerChatAppearance;
    /** Reworks registered on the request (open conversation only). */
    reprocesses?: number;
    /** The reworks themselves, to list and undo them (open conversation only). */
    reprocess_items?: ConversationReprocessItem[];
};

/** Connection a conversation arrived through. */
export type ConversationConnection = {
    id: number;
    name: string;
    phone: string | null;
    /** Channel of the connection (ConnectionChannel on the server). */
    channel: ConnectionChannel;
    channel_label: string;
    /** How the connection is operated (`meta_cloud_api`, `whatsapp_web`…), when the server sends it. */
    provider?: string;
    /** Paused (inactive) and deleted connections are told apart. */
    state: 'active' | 'inactive' | 'deleted';
    /** Whether a reply can be sent now; the server checks it again. */
    can_send: boolean;
    /** Why nothing can be sent through the connection, if so. */
    send_block_reason: string | null;
    /** Closing sends the connection's farewell (it can be skipped). */
    farewell?: boolean;
    /** Credentials accepted by Meta (a restored connection is not; always false for the web chat). */
    credentials_verified: boolean;
};

export type ConversationMessagePreview = {
    id: number;
    direction: MessageDirection;
    type: MessageTypeValue;
    body: string | null;
    status: MessageStatusValue;
    automatic: boolean;
    /** Error code of a failed message (e.g. delivery_unknown), null otherwise. */
    error_code: string | null;
    sent_at: string | null;
    /** Version of the delivery state (messages.updated_at). */
    updated_at?: string | null;
};

export type ConversationSort = 'priority' | 'recent' | 'oldest';

/**
 * A page of the inbox list. `next_cursor` points after its last row; the
 * rows that follow come from the list endpoint with `after`.
 */
export type ConversationList = {
    data: ConversationSummary[];
    /** Server time when the rows were read (ISO 8601): anchors the countdowns. */
    server_time?: string;
    has_more: boolean;
    next_cursor: string | null;
};

/** Where the inbox search looks: the contact, or the messages' content. */
export type ConversationSearchScope = 'contact' | 'messages';

/**
 * Views of the inbox: the general inbox of whoever attends conversations
 * (pending ones they may accept and their own open ones), the viewer's own
 * ones, every authorized conversation (team inboxes; the default of
 * supervisors) and 'queue', kept as an alias of general with
 * status=pending.
 */
export type InboxView = 'general' | 'mine' | 'queue' | 'all';

/** @deprecated Use InboxView ('general' is the default view of whoever attends conversations). */
export type ConversationInboxView = InboxView;

/** Counters of the inbox chips, computed in one query by the server. */
export type InboxCounts = {
    general: number;
    mine: number;
    pending: number;
    attending: number;
    /** «Esperando información»: requests returned for missing information. */
    awaiting_info?: number;
};

/** How several tags of the filter combine: any of them (OR) or all (AND). */
export type InboxTagMatch = 'any' | 'all';

/** What the inbox list shows the viewer. */
export type InboxViewer = {
    /**
     * Supervises or distributes conversations (or has global reach): the
     * rows show department, responsible agent and connection.
     */
    can_supervise: boolean;
};

export type ConversationInbox = {
    /** The viewer's reach does not go beyond their own assignments. */
    personal: boolean;
    /** Views the viewer may open; the first one is the default. */
    views: InboxView[];
    /** Data scope of the viewer's role, null without an active role. */
    scope: 'global' | 'departments' | 'assigned' | null;
    /**
     * Supervises a team reach: the inbox opens on every conversation of it
     * ('all'), whoever attends it.
     */
    supervises: boolean;
};

export type ConversationFilters = {
    view: InboxView;
    status: ConversationStatusFilter;
    department: string | null;
    agent: string | null;
    connection: number | null;
    /** ConnectionChannel value, or null for every channel. */
    channel: ConnectionChannel | null;
    /** «web»: the «Mensajes web» inbox (web chat only); «main»: every other channel. */
    space: 'web' | 'main';
    search: string;
    search_in: ConversationSearchScope;
    /** The message search has no word it can look for (short words, stopwords). */
    search_ignored: boolean;
    /** Conversation tags of the filter (at most 10). */
    tags: number[];
    tag_match: InboxTagMatch;
    sort: ConversationSort;
    /** Only conversations with messages unread for the viewer. */
    unread: boolean;
    /** Only conversations where the customer wrote last and nobody answered. */
    awaiting?: boolean;
    /** Request category id (`category=<id>`), or null for every one. */
    category: number | null;
    /** Preparation state (`readiness=ready|needs_info`), or null for both. */
    readiness: ConversationReadinessValue | null;
};

export type MessageDirection = 'inbound' | 'outbound';

export type MessageTypeValue =
    | 'text'
    | 'image'
    | 'audio'
    | 'video'
    | 'document'
    | 'sticker'
    | 'location'
    | 'contacts'
    | 'template'
    | 'interactive'
    | 'reaction'
    | 'unsupported'
    | 'button'
    | 'poll';

/**
 * Delivery states: received (inbound), queued, sending, accepted (by the
 * provider), sent, delivered, read (only from Meta evidence) and failed.
 */
export type MessageStatusValue =
    | 'received'
    | 'queued'
    | 'sending'
    | 'accepted'
    | 'sent'
    | 'delivered'
    | 'read'
    | 'failed';

export type MessageAttachment = {
    id: number;
    mime_type: string;
    file_name: string | null;
    size_bytes: number | null;
    /** False while the file has not been downloaded from the provider. */
    available: boolean;
    status: string | null;
    /** Why the file is unavailable ('historical_missing', 'storage_unavailable', 'download_failed', ...). */
    error_code?: string | null;
    url: string;
    download_url: string;
    /** Small preview of an image for the bubble; null when the file is its own preview. */
    thumb_url?: string | null;
    /** Pixels of an image once measured (reserves its box before it loads). */
    width?: number | null;
    height?: number | null;
    /** 'link': the customer received a secure download link instead of the file. */
    delivery_method?: 'native' | 'link';
    /** Until when the customer's download link works (link delivery only). */
    link_expires_at?: string | null;
    /** When the download link was revoked (it no longer works). */
    link_revoked_at?: string | null;
    /** POST endpoint that revokes the customer's download link (outbound link deliveries). */
    link_revoke_url?: string | null;
    /** «Guardar archivo» (videos.save-to-nas): absent or null when the viewer may not save it. */
    file_save?: FileSaveOptions | null;
    /** The original «Guardar video» options (videos only; same shape as file_save). */
    video_save?: VideoSaveOptions | null;
};

export type MessageContent =
    | {
          latitude: number | null;
          longitude: number | null;
          name: string | null;
          address: string | null;
      }
    | { contacts: { name: string | null; phones: string[] }[] }
    | { kind: string | null; title: string | null; description: string | null }
    | { emoji: string | null; reacted_message_id: number | null }
    | { animated: boolean }
    /* Media details some channels add (voice note, length, GIF playback). */
    | {
          voice?: boolean;
          seconds?: number | null;
          gif?: boolean;
          gif_playback?: boolean;
      }
    /* A poll: its question and options (votes when the channel reports them). */
    | {
          question?: string | null;
          name?: string | null;
          options?: (
              | string
              | { name?: string | null; votes?: number | null }
          )[];
      }
    /* A type this version does not draw: a readable hint of what it was. */
    | { hint?: string | null; original_type?: string | null }
    /* What an unsupported message was, in words ("Llamada perdida"). */
    | { kind?: string | null; label?: string | null }
    /* Sent to be seen once, and the small preview WhatsApp embeds (data URI). */
    | { view_once?: boolean; thumbnail?: string | null }
    | { multiple?: boolean; live?: boolean };

/** A reaction left on a message. */
export type MessageReaction = { emoji: string; from_me: boolean };

/**
 * The quoted message as the WhatsApp Web history exposes it: a text preview
 * and whose it was. `id` is null when the original is not stored here.
 */
export type MessageQuotePreview = {
    id: number | null;
    preview: string;
    from_me: boolean;
};

export type ConversationMessage = {
    id: number;
    direction: MessageDirection;
    type: MessageTypeValue;
    body: string | null;
    /** Where the card of its first link is read (null: no link; absent while unsent). */
    link_preview_url?: string | null;
    status: MessageStatusValue;
    sender?: { id: number | null; name: string } | null;
    error_code: string | null;
    error_message: string | null;
    /** Partial delivery note (e.g. the file went out but its text did not). */
    delivery_warning?: string | null;
    automatic: boolean;
    /** Which automatic message (e.g. «Respuesta de IA»), null otherwise. */
    automatic_kind_label?: string | null;
    /** Sent through the integration API (no human author). */
    integration?: { name: string } | null;
    /** Brought from another system (Whaticket): no delivery state to show. */
    imported?: {
        source: string;
        sender_name: string | null;
        from_me: boolean;
        /** A Whaticket operation line («Jennifer resuelto la conversación»). */
        event?: { actor: string; action: string } | null;
    } | null;
    /** Sent by the explicitly labelled simulated transport (development). */
    simulated: boolean;
    template: { name: string; language: string | null } | null;
    content: MessageContent | null;
    /**
     * The quoted message. "conversation": of this conversation (jump to it).
     * "previous_conversation": of an earlier conversation the viewer may
     * open (url). "restricted": of an earlier conversation the viewer may
     * not see; nothing of it is sent.
     */
    reply_to?:
        | {
              id: number;
              direction: MessageDirection;
              type: MessageTypeValue;
              body: string | null;
              origin: 'conversation' | 'previous_conversation';
              conversation_id: number | null;
              url: string | null;
          }
        | {
              id: null;
              direction: null;
              type: null;
              body: null;
              origin: 'restricted';
              conversation_id: null;
              url: null;
          }
        /* The original is not stored here: only the excerpt WhatsApp sent. */
        | {
              id: null;
              direction: MessageDirection | null;
              type: null;
              body: string;
              origin: 'external';
              conversation_id: null;
              url: null;
              preview?: string;
              from_me?: boolean;
          }
        | MessageQuotePreview
        | null;
    /** When the sender edited the message afterwards. */
    edited_at?: string | null;
    /** When the sender deleted the message for everyone. */
    revoked_at?: string | null;
    /** The team may still edit it in WhatsApp (QR connection, text, within 15 minutes). */
    can_edit?: boolean;
    /** The team may still delete it for everyone in WhatsApp (QR connection, within 48 hours). */
    can_delete?: boolean;
    /** Reactions left on the message. */
    reactions?: MessageReaction[] | null;
    /** Brought in with the history of the linked WhatsApp, not received live. */
    is_historical?: boolean;
    /** Written on the phone of the linked number, not in Chat Manager. */
    sent_from_phone?: boolean;
    attachments: MessageAttachment[];
    sent_at: string | null;
    created_at: string | null;
    delivered_at: string | null;
    read_at: string | null;
    failed_at: string | null;
    /** Last change of the stored message (delivery state version). */
    updated_at?: string | null;
    /** Calls made to the provider; breaks a tie of updated_at between delivery states. */
    delivery_attempts?: number;
    /** Manual retries; a retry requeues without a new attempt, so it breaks the tie first. */
    delivery_retries?: number;
};

export type ConversationNote = {
    id: number;
    body: string;
    /** Where the card of its first link is read (null: no link). */
    link_preview_url?: string | null;
    author?: { id: number | null; name: string } | null;
    created_at: string | null;
    edited_at: string | null;
    can: { update: boolean };
};

export type ConversationEvent = {
    id: number;
    type: string;
    label: string;
    /** What the actor did («cerró la conversación»), read after their name. */
    action?: string | null;
    actor: string | null;
    from_user: string | null;
    to_user: string | null;
    from_department: string | null;
    to_department: string | null;
    note: string | null;
    trigger: string | null;
    message_id: number | null;
    /** Error code of a failed or blocked message (e.g. delivery_unknown). */
    reason: string | null;
    /** A justified exception to the queue rules made with this operation. */
    queue_override?: { rules: string[]; reason: string | null } | null;
    /** Category change: names as they were when it happened. */
    category?: { from: string | null; to: string | null } | null;
    /** Credit result recorded with a completion or corrected («Crédito aprobado por $3,000»). */
    outcome?: string | null;
    created_at: string;
};

/** One page (or update) of the chat: messages, notes and events. */
export type ConversationTimelinePage = {
    messages: ConversationMessage[];
    notes: ConversationNote[];
    events: ConversationEvent[];
    has_more: boolean;
    /**
     * Set when the page was shortened because its span held too many notes
     * or events: the next older page must be asked with it.
     */
    until?: string | null;
};

/**
 * Where a request ended: «No es solicitud», «Crédito aprobado» (with the
 * authorized amount), «Rechazada», «Completada», «Cerrada» or, still in
 * attention, its status label (`open`).
 */
export type RequestSummaryResult = {
    value:
        | 'not_request'
        | 'approved'
        | 'rejected'
        | 'cancelled'
        | 'completed'
        | 'closed'
        | 'open';
    label: string;
    amount: string | null;
};

/**
 * One conversation told as the credit request it was (RequestSummary):
 * whose request it was («Cliente»; the contact is usually the field manager
 * who sends requests for many clients) and where it ended.
 */
export type RequestSummary = {
    id: number;
    status: ConversationStatusValue;
    status_label: string;
    client: string | null;
    type: string | null;
    product: string | null;
    requested_amount: string | null;
    result: RequestSummaryResult;
    department: {
        id: number;
        name: string;
        color: AppColor;
        is_active: boolean;
    } | null;
    assignee: string | null;
    created_at: string | null;
    closed_at: string | null;
    completed_at: string | null;
};

/** One conversation of «Conversación completa», with its messages of the page. */
export type FullHistorySegment = {
    conversation: RequestSummary & { is_current: boolean };
    messages: ConversationMessage[];
    /** The page reached the conversation's first message. */
    starts: boolean;
    /** «Corregir tamaño»: the viewer may move the boundary with the request before this one. */
    can_adjust_boundary?: boolean;
};

/** One compact row of «Corregir tamaño de la solicitud». */
export type RequestBoundaryMessage = {
    id: number;
    conversation_id: number;
    direction: 'inbound' | 'outbound';
    type: string;
    at: string | null;
    sender: string | null;
    text: string | null;
    file_name: string | null;
    revoked: boolean;
};

/** What «Corregir tamaño de la solicitud» shows around the boundary (RequestBoundary::window()). */
export type RequestBoundaryWindow = {
    previous: RequestSummary & { version: number };
    current: RequestSummary & { version: number };
    /** The last messages of the earlier request and the first of the later one, oldest first. */
    messages: RequestBoundaryMessage[];
    previous_total: number;
    current_total: number;
    /** The earlier request has older messages than the ones listed. */
    previous_more: boolean;
    /** The later request has newer messages than the ones listed. */
    current_more: boolean;
};

export type RequestBoundaryResult = {
    previous_id: number;
    current_id: number;
    moved_to_previous: number;
    moved_to_current: number;
    merged: 'into_previous' | 'into_current' | null;
    survivor_id: number | null;
    message: string;
};

export type FullHistoryPage = {
    segments: FullHistorySegment[];
    /** Where the next older page continues; null at the beginning of the history. */
    next: { conversation: number; message: number | null } | null;
    contact: { display_name: string };
    appearance: Pick<ViewerChatAppearance, 'source' | 'colors'>;
};

export type ConversationDetails = {
    contact: {
        id: number;
        name: string;
        profile_name: string | null;
        phone_e164: string | null;
        /** The viewer's own private alias (never another user's). */
        alias: string | null;
        display_name: string;
        email: string | null;
        first_interaction_at: string | null;
        last_interaction_at: string | null;
        tags: TagOption[];
        /** False while the customer is a provisional contact (not in the directory). */
        is_saved: boolean;
        /** The viewer may save this provisional contact into the directory. */
        can_save: boolean;
        /** Edit the official name (seen by everybody) from the panel. */
        can_rename: boolean;
        /** WhatsApp profile picture (private copy, WhatsApp Web only); null shows the initials. */
        avatar_url?: string | null;
    };
    /** «Perfil de WhatsApp»; null when the contact has no WhatsApp identity. */
    whatsappProfile?: WhatsAppProfile | null;
    origin: ContactAttribution[];
    /**
     * «Solicitudes del contacto»: the latest ones the viewer may see, newest
     * first, the one being viewed included (`current`) even past the limit.
     */
    history: (RequestSummary &
        ConversationOriginInfo & { current?: boolean })[];
    /** How many of the contact's conversations the viewer may see, this one included. */
    historyTotal?: number;
    contactNotes:
        | {
              id: number;
              body: string;
              author: string | null;
              created_at: string | null;
          }[]
        | null;
    availableTags: TagOption[];
    canExportDossier: boolean;
};

/** One kind of file a channel accepts from the composer (ChannelAttachmentPolicy). */
export type AttachmentKindRule = {
    key: 'image' | 'document' | 'audio' | 'video' | 'archive';
    type: 'image' | 'document' | 'audio' | 'video';
    label: string;
    mimes: string[];
    extensions: string[];
    max_bytes: number;
    /** Whether text may travel with the file. */
    caption: boolean;
    /** 'link': sent as a secure expiring download link. */
    delivery: 'native' | 'link';
    /** Entry of the composer's attachment menu; defaults to `type`. */
    category?: 'image' | 'video' | 'document' | 'audio';
};

export type ChannelAttachmentRules = {
    channel: string;
    channel_label: string;
    max_bytes: number;
    /** Days a secure download link keeps working. */
    link_ttl_days: number;
    kinds: AttachmentKindRule[];
    /** The attachment menu entries, in order, with the chooser's `accept` hint. */
    categories?: {
        key: 'image' | 'video' | 'document' | 'audio';
        kinds: string[];
        mimes: string[];
        extensions: string[];
        accept: string;
        max_bytes: number;
        /** 'mixed': part of the category travels as a download link (ZIP among documents). */
        delivery: 'native' | 'link' | 'mixed';
        /** This server's upload limit is lower than the category's. */
        server_limited?: boolean;
    }[];
    /** Whether files can be stored right now (MediaDisk); the message explains why not. */
    storage?: { ready: boolean; message: string | null };
    /** This server's PHP upload limits (ServerUploadLimits; null: no limit). */
    server?: {
        max_file_bytes: number | null;
        max_request_bytes: number | null;
        upload_max_filesize: string;
        post_max_size: string;
        /** The explanation shown when a file exceeds it. */
        message: string;
    };
};

export type ComposerSettings = {
    body_max: number;
    caption_max: number;
    note_max: number;
    /** Attachment policy per channel (whatsapp, web_chat, messenger, instagram). */
    attachments: Record<string, ChannelAttachmentRules>;
};

/** State of the customer service window; 'not_applicable' for channels without one (web chat). */
export type CustomerWindowStatus =
    | 'none'
    | 'open'
    | 'expiring'
    | 'expired'
    | 'not_applicable';

/**
 * Catalog of «Marcar que necesita información» (Configuración ›
 * Información faltante): the items the agent picks and the first line of
 * the message sent to the customer.
 */
export type MissingInfoCatalog = {
    intro: string;
    items: string[];
};

/** WhatsApp's 24 hour customer service window, computed by the server in UTC. */
export type CustomerWindow = {
    status: CustomerWindowStatus;
    label: string;
    last_inbound_at: string | null;
    expires_at: string | null;
    remaining_seconds: number;
    allows_free_form: boolean;
    block_reason: string | null;
};

/**
 * A person who could receive the conversation. Only what is needed to
 * choose: never their conversations, email, role or load figures.
 */
export type TransferAgentOption = {
    id: number;
    name: string;
    /** Already attends their maximum of conversations for that department. */
    at_capacity: boolean;
};

/** Response of GET conversations/{id}/destinations. */
export type TransferOptions = {
    /** The viewer may hand it to someone unavailable or at their limit (with confirmation). */
    allows_exceptions: boolean;
    departments: { id: number; name: string; agents: TransferAgentOption[] }[];
    unrouted_agents: TransferAgentOption[];
};

/**
 * Control of new conversations for the viewer (PendingAttention::stateFor):
 * whether «Aceptar» is disabled because customers wait too long for them.
 */
export type AcceptBlock = {
    applies: boolean;
    blocked: boolean;
    overdue: number;
    awaiting: number;
    oldest_waiting_since: string | null;
    /** When the state changes by itself (a waiting customer crossing the tolerance). */
    next_change_at: string | null;
    tolerance_minutes: number;
    message: string | null;
    /** Oldest conversations waiting for the viewer's answer. */
    conversations: {
        id: number;
        contact: string;
        waiting_since: string | null;
        overdue: boolean;
    }[];
};

/**
 * SLA of the request in course: the open response cycle of a conversation,
 * with the objective frozen when the customer started waiting. The state
 * («En tiempo», «Por vencer», «Vencida») is classified in the browser from
 * `warn_at` / `due_at` against the shared server clock (useServerNow).
 */
export type ConversationSla = {
    kind: 'first_response' | 'response';
    kind_label: string;
    started_at: string;
    warn_at: string | null;
    due_at: string | null;
    target_seconds: number;
    /** The objective counts only the business hours of the department. */
    business_hours_only: boolean;
    /** The evaluator already recorded the breach. */
    breached: boolean;
};
