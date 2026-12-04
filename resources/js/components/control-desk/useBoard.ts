import { router } from '@inertiajs/vue3';
import { onUnmounted, reactive, ref } from 'vue';
import type { ControlDeskDetailMetric, ControlDeskFilters } from '@/types';
import type { DrillOpener } from './drill';

/** The filters as a query string: nulls dropped, date or from/to by period type. */
export function boardQuery(
    filters: ControlDeskFilters,
): Record<string, string | number> {
    const query: Record<string, string | number> = {};

    for (const [key, value] of Object.entries(filters)) {
        if (value === null || value === undefined || value === '') {
            continue;
        }

        if (filters.period === 'range' && key === 'date') {
            continue;
        }

        if (filters.period !== 'range' && (key === 'from' || key === 'to')) {
            continue;
        }

        query[key] = value as string | number;
    }

    return query;
}

/**
 * State shared by both boards: reloading only the board when the filters
 * change (Inertia, keeping scroll and state), a loading flag for the dim
 * while it reloads, and the drill-down sheet.
 */
export function useBoard(
    url: (query: Record<string, string | number>) => string,
) {
    const loading = ref(false);

    const removeStart = router.on('start', (event) => {
        if (!event.detail.visit.async && event.detail.visit.method === 'get') {
            loading.value = true;
        }
    });
    const removeFinish = router.on('finish', () => {
        loading.value = false;
    });

    onUnmounted(() => {
        removeStart();
        removeFinish();
    });

    function apply(filters: ControlDeskFilters): void {
        router.get(url(boardQuery(filters)), undefined, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['board', 'filters', 'breakdown'],
        });
    }

    const drill = reactive<{
        open: boolean;
        metric: ControlDeskDetailMetric | null;
        title: string;
        extra: Partial<ControlDeskFilters>;
    }>({ open: false, metric: null, title: '', extra: {} });

    const openDrill: DrillOpener = (metric, title, extra) => {
        drill.metric = metric;
        drill.title = title;
        drill.extra = extra ?? {};
        drill.open = true;
    };

    return { loading, apply, drill, openDrill };
}
