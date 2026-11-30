<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { MessageCircle, MessagesSquare } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { show as showConversation } from '@/routes/conversations';

/**
 * The two ways to read a contact's conversations straight from the list,
 * always visible on its row (never only on hover):
 * - «Conversación completa»: every message, request by request, in a
 *   dialog (read only);
 * - «Abrir chat»: the newest conversation in «Conversaciones», as a chat;
 *   if someone else attends it, it is read only and says who attends it.
 * Neither takes the request. `anchor` is the newest conversation the viewer
 * may consult, or null (no buttons).
 */
defineProps<{ anchor: number | null }>();

const emit = defineEmits<{ 'full-history': [] }>();
</script>

<template>
    <div
        v-if="anchor !== null"
        class="relative z-10 flex shrink-0 items-center gap-1.5"
        data-contact-conversation-buttons
    >
        <Button
            type="button"
            variant="outline"
            size="sm"
            class="h-8 rounded-full px-2.5 text-xs pointer-coarse:h-11"
            title="Ver todos los mensajes del contacto, solicitud por solicitud. Solo lectura: no toma la solicitud."
            aria-label="Conversación completa"
            data-contact-row-full-history
            @click.stop.prevent="emit('full-history')"
        >
            <MessagesSquare aria-hidden="true" />
            <span class="hidden md:inline">Conversación completa</span>
        </Button>
        <Button
            as-child
            variant="outline"
            size="sm"
            class="h-8 rounded-full px-2.5 text-xs pointer-coarse:h-11"
        >
            <Link
                :href="showConversation.url(anchor)"
                title="Abrir su conversación más reciente como chat en Conversaciones. Si la atiende otra persona, solo puedes leerla."
                aria-label="Abrir chat"
                data-contact-row-open-chat
                @click.stop
            >
                <MessageCircle aria-hidden="true" />
                <span class="hidden md:inline">Abrir chat</span>
            </Link>
        </Button>
    </div>
</template>
