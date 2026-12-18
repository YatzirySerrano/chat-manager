import { computed, reactive } from 'vue';
import type { ConversationOutcomeValue } from '@/types';

/**
 * «Esto es otra solicitud», marked right in the chat: as when choosing
 * messages to forward in WhatsApp, the analyst ticks the messages of
 * another request, the system reads them and proposes that request's
 * form, and the analyst confirms it. Each confirmed one is kept here
 * (per conversation, in sessionStorage so a reload does not lose it) until
 * the conversation is completed: the completion form then sends the main
 * request and these together, as the split of the conversation
 * (conversation_requests).
 *
 * One store for the whole page: the timeline ticks the messages, the bar
 * under it acts on them, and the completion form reads what was marked.
 */

/** Another request found in the conversation, as the split saves it. */
export type ExtraRequest = {
    key: number;
    client: string;
    branch: string;
    type: string;
    product: string;
    /** «Monto solicitado», plain («3000»). */
    requested: string;
    outcome: ConversationOutcomeValue | null;
    /** «Monto autorizado» (approved only), plain. */
    amount: string;
    disbursement: string;
    payment: string;
    video: string;
    observations: string;
    phone: string;
    message_ids: number[];
};

const STORAGE_PREFIX = 'request-selection:';

const state = reactive({
    conversationId: null as number | null,
    /** Ticking messages right now. */
    active: false,
    selected: [] as number[],
    extras: [] as ExtraRequest[],
    /** Started from «Solicitud completada»: «Listo» goes back to it. */
    fromComplete: false,
    /** Bumped to ask the completion form to open again. */
    reopenComplete: 0,
});

function storageKey(id: number): string {
    return `${STORAGE_PREFIX}${id}`;
}

function load(id: number): ExtraRequest[] {
    try {
        const raw = sessionStorage.getItem(storageKey(id));
        const parsed: unknown = raw ? JSON.parse(raw) : [];

        return Array.isArray(parsed) ? (parsed as ExtraRequest[]) : [];
    } catch {
        return [];
    }
}

function persist(): void {
    if (state.conversationId === null) {
        return;
    }

    try {
        if (state.extras.length === 0) {
            sessionStorage.removeItem(storageKey(state.conversationId));
        } else {
            sessionStorage.setItem(
                storageKey(state.conversationId),
                JSON.stringify(state.extras),
            );
        }
    } catch {
        // Only a convenience across reloads.
    }
}

/** The store, on the conversation shown. */
function use(id: number): void {
    if (state.conversationId === id) {
        return;
    }

    state.conversationId = id;
    state.active = false;
    state.selected = [];
    state.fromComplete = false;
    state.extras = load(id);
}

function start(id: number, fromComplete = false): void {
    use(id);
    state.active = true;
    state.selected = [];
    state.fromComplete = fromComplete;
}

/** Leaves the ticking; «Listo» from the completion form opens it again. */
function stop(backToComplete = state.fromComplete): void {
    state.active = false;
    state.selected = [];

    if (backToComplete) {
        state.reopenComplete++;
    }

    state.fromComplete = false;
}

/** The position of the other request a message was given to, or -1. */
function ownerOf(messageId: number): number {
    return state.extras.findIndex((extra) =>
        extra.message_ids.includes(messageId),
    );
}

function toggle(messageId: number): void {
    if (ownerOf(messageId) !== -1) {
        return;
    }

    state.selected = state.selected.includes(messageId)
        ? state.selected.filter((id) => id !== messageId)
        : [...state.selected, messageId];
}

function save(extra: Omit<ExtraRequest, 'key'> & { key?: number }): void {
    const key = extra.key ?? Date.now();
    const index = state.extras.findIndex((item) => item.key === key);
    const value = { ...extra, key };

    if (index === -1) {
        state.extras = [...state.extras, value];
    } else {
        state.extras = state.extras.map((item, i) =>
            i === index ? value : item,
        );
    }

    state.selected = [];
    persist();
}

function remove(key: number): void {
    state.extras = state.extras.filter((extra) => extra.key !== key);
    persist();
}

/** Completed: what was marked is now saved on the server. */
function clear(id: number): void {
    try {
        sessionStorage.removeItem(storageKey(id));
    } catch {
        // Nothing kept.
    }

    if (state.conversationId === id) {
        state.extras = [];
        state.selected = [];
        state.active = false;
        state.fromComplete = false;
    }
}

export function useRequestSelection() {
    return {
        state,
        selectedCount: computed(() => state.selected.length),
        use,
        start,
        stop,
        toggle,
        ownerOf,
        save,
        remove,
        clear,
    };
}
