import type { AppColor } from './admin';
import type { RecordStateValue } from './ui';

/**
 * Minimal tag shape used by badges and pickers (structurally compatible with
 * ContactTag).
 */
export type TagOption = {
    id: number;
    name: string;
    color: AppColor;
    is_active: boolean;
};

export type TagSummary = TagOption & {
    is_deleted: boolean;
    slug: string;
    description: string | null;
    /** Names the sucursal of the contacts carrying it (Mesa de Control, reportes, API). */
    is_branch: boolean;
    contacts_count?: number;
    conversations_count?: number;
    created_at: string | null;
    can: {
        update: boolean;
        delete: boolean;
        restore: boolean;
        /** Erase for good (already deleted; Superadministrador). */
        purge?: boolean;
    };
};

export type TagFilters = {
    search: string;
    record: RecordStateValue;
};
