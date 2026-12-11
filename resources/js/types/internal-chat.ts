/** An active connection of the Chat interno channel the user may write to. */
export type InternalChatConnection = {
    id: number;
    name: string;
};

export type InternalChatAttachment = {
    id: number;
    name: string;
    mime_type: string | null;
    size_bytes: number | null;
    url: string;
};

/** A message of the writer's conversation (InternalMessageResource). */
export type InternalChatMessage = {
    id: number;
    direction: 'inbound' | 'outbound';
    author: 'me' | 'agent' | 'system';
    agent_name: string | null;
    assistant: boolean;
    body: string | null;
    status: string;
    attachments: InternalChatAttachment[];
    created_at: string | null;
};

export type InternalConversationState = {
    status: 'pending' | 'open' | 'on_hold' | 'closed';
    agent_name: string | null;
};

export type InternalChatPage = {
    data: InternalChatMessage[];
    has_more_before: boolean;
    conversation: InternalConversationState | null;
};

export type InternalChatLimits = {
    messageMaxLength: number;
    captionMaxLength: number;
    maxBytes: number;
};
