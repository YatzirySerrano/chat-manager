/**
 * Accents of the official «Tableros» (lime, cyan, red, amber, grey), as
 * Tailwind classes over the `--desk-*` tokens (light and dark).
 */
export type DeskAccent = 'lime' | 'cyan' | 'red' | 'amber' | 'grey';

const CHIP: Record<DeskAccent, string> = {
    lime: 'bg-desk-lime-soft text-desk-lime-ink',
    cyan: 'bg-desk-cyan-soft text-desk-cyan-ink',
    red: 'bg-desk-red-soft text-desk-red-ink',
    amber: 'bg-desk-amber-soft text-desk-amber-ink',
    grey: 'bg-desk-grey-soft text-desk-grey-ink',
};

const BORDER: Record<DeskAccent, string> = {
    lime: 'border-l-desk-lime',
    cyan: 'border-l-desk-cyan',
    red: 'border-l-desk-red',
    amber: 'border-l-desk-amber',
    grey: 'border-l-desk-grey',
};

/** Icon chip: soft background, strong icon. */
export function accentChip(accent: DeskAccent): string {
    return CHIP[accent];
}

/** Thick colored left border of a KPI card. */
export function accentBorder(accent: DeskAccent): string {
    return `border-l-[5px] ${BORDER[accent]}`;
}

/** Compliance accent: ≥ 100 lime, < 100 red, missing grey. */
export function complianceAccent(value: number | null): DeskAccent {
    if (value === null) {
        return 'grey';
    }

    return value >= 100 ? 'lime' : 'red';
}
