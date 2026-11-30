import { inject, provide } from 'vue';
import type { InjectionKey } from 'vue';
import type { ControlDeskDetailMetric, ControlDeskFilters } from '@/types';

/**
 * Drill-down of a board: any figure (cards, day cells, flow numbers) asks
 * the page to open the list of requests behind it, with the filters of the
 * board. The page provides the opener; the blocks inject it.
 */
export type DrillOpener = (
    metric: ControlDeskDetailMetric,
    title: string,
    /** Narrows the board filters for this list (e.g. one outcome of one day). */
    extra?: Partial<ControlDeskFilters>,
) => void;

const key: InjectionKey<DrillOpener> = Symbol('control-desk-drill');

export function provideDrill(opener: DrillOpener): void {
    provide(key, opener);
}

export function useDrill(): DrillOpener | null {
    return inject(key, null);
}
