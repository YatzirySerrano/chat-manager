import { reactive } from 'vue';

/**
 * «Enviar mensaje sobre esta solicitud»: a completed request is written to
 * without reopening it, only after the analyst asks for it with its button
 * (in the chat, or choosing the request in «Iniciar chat»). Kept for the
 * page: going to that request from «Iniciar chat» arrives with it unlocked.
 */
const state = reactive({ conversationId: null as number | null });

export function useAboutRequest() {
    return {
        state,
        unlock(conversationId: number): void {
            state.conversationId = conversationId;
        },
        lock(): void {
            state.conversationId = null;
        },
        isUnlocked(conversationId: number): boolean {
            return state.conversationId === conversationId;
        },
    };
}
