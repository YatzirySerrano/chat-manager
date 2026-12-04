<script setup lang="ts">
import { Link, useHttp } from '@inertiajs/vue3';
import { useMediaQuery } from '@vueuse/core';
import {
    ChevronLeft,
    ChevronRight,
    ExternalLink,
    FileSearch,
    RotateCcw,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { formatDateTime } from '@/lib/format';
import { detail } from '@/routes/control-desk';
import type {
    ControlDeskDetailMetric,
    ControlDeskDetailRow,
    ControlDeskFilters,
} from '@/types';
import { count, currency, minutes } from './format';

/**
 * Drill-down of a figure: the requests behind it, fetched from
 * `control-desk.detail` with the same filters as the board plus the metric,
 * paginated. A side sheet on desktop, a bottom sheet on phones (cards
 * instead of a table). The folio opens the conversation.
 */
const props = defineProps<{
    metric: ControlDeskDetailMetric | null;
    title: string;
    filters: ControlDeskFilters;
    periodLabel: string;
}>();

const open = defineModel<boolean>('open', { required: true });

type Listing = {
    data: ControlDeskDetailRow[];
    page: number;
    lastPage: number;
    total: number;
};

type RawListing = {
    data?: ControlDeskDetailRow[];
    meta?: { current_page?: number; last_page?: number; total?: number };
    current_page?: number;
    last_page?: number;
    total?: number;
};

const http = useHttp<Record<string, never>, RawListing>({});
const desktop = useMediaQuery('(min-width: 768px)');

const page = ref(1);
const listing = ref<Listing | null>(null);
const loading = ref(false);
const failed = ref(false);
let latest = 0;

function query(): Record<string, string | number> {
    const result: Record<string, string | number> = {};

    for (const [key, value] of Object.entries(props.filters)) {
        if (value !== null && value !== undefined && value !== '') {
            result[key] = value as string | number;
        }
    }

    if (props.metric) {
        result.metric = props.metric;
    }

    result.page = page.value;

    return result;
}

async function load(): Promise<void> {
    if (!props.metric) {
        return;
    }

    const request = ++latest;
    loading.value = true;
    failed.value = false;
    http.cancel();

    try {
        const raw = await http.get(detail.url({ query: query() }));

        if (request === latest) {
            listing.value = {
                data: raw.data ?? [],
                page: raw.meta?.current_page ?? raw.current_page ?? page.value,
                lastPage: raw.meta?.last_page ?? raw.last_page ?? 1,
                total: raw.meta?.total ?? raw.total ?? raw.data?.length ?? 0,
            };
        }
    } catch {
        if (request === latest) {
            failed.value = true;
        }
    } finally {
        if (request === latest) {
            loading.value = false;
        }
    }
}

watch(
    () => [open.value, props.metric, props.filters] as const,
    ([isOpen]) => {
        if (isOpen) {
            page.value = 1;
            listing.value = null;
            void load();
        }
    },
    { deep: true },
);

function go(next: number): void {
    page.value = next;
    void load();
}

const rows = computed(() => listing.value?.data ?? []);

function outcomeClass(outcome: string | null): string {
    return (
        {
            approved: 'bg-success-soft text-success-soft-foreground',
            rejected: 'bg-destructive-soft text-destructive-soft-foreground',
            cancelled: 'bg-warning-soft text-warning-soft-foreground',
        }[outcome ?? ''] ?? 'bg-muted text-muted-foreground'
    );
}

function time(value: number | null): string {
    return value === null ? '—' : minutes(value);
}

function stamp(value: string | null): string {
    return value
        ? formatDateTime(value, { dateStyle: 'short', timeStyle: 'short' })
        : '—';
}
</script>

<template>
    <Sheet v-model:open="open">
        <SheetContent
            :side="desktop ? 'right' : 'bottom'"
            class="gap-0 p-0"
            :class="
                desktop
                    ? 'w-full sm:max-w-3xl xl:max-w-5xl'
                    : 'h-[90dvh] rounded-t-2xl'
            "
            data-drill-sheet
        >
            <SheetHeader class="border-b px-4 py-4 pr-12 sm:px-5">
                <SheetTitle class="font-display text-lg">{{
                    title
                }}</SheetTitle>
                <SheetDescription class="text-xs">
                    <span class="inline-block first-letter:uppercase">{{
                        periodLabel
                    }}</span>
                    <template v-if="listing">
                        · {{ count(listing.total) }}
                        {{ listing.total === 1 ? 'solicitud' : 'solicitudes' }}
                    </template>
                </SheetDescription>
            </SheetHeader>

            <div class="min-h-0 flex-1 overflow-y-auto" :aria-busy="loading">
                <div
                    v-if="loading && !listing"
                    class="flex flex-col gap-2 p-4 sm:p-5"
                    role="status"
                    aria-label="Cargando solicitudes"
                >
                    <Skeleton
                        v-for="index in 6"
                        :key="index"
                        class="h-12 w-full rounded-lg"
                    />
                </div>

                <div
                    v-else-if="failed"
                    class="flex flex-col items-start gap-3 p-5"
                >
                    <p class="text-sm text-muted-foreground">
                        No se pudo cargar el detalle. Revisa tu conexión e
                        inténtalo de nuevo.
                    </p>
                    <Button variant="outline" size="sm" @click="load">
                        <RotateCcw class="size-4" aria-hidden="true" />
                        Reintentar
                    </Button>
                </div>

                <div
                    v-else-if="listing && rows.length === 0"
                    class="flex items-start gap-3 p-5"
                >
                    <FileSearch
                        class="mt-0.5 size-5 shrink-0 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <p class="text-sm text-muted-foreground">
                        No hay solicitudes detrás de esta cifra con los filtros
                        actuales.
                    </p>
                </div>

                <template v-else-if="listing">
                    <!-- Desktop: table -->
                    <div
                        v-if="desktop"
                        class="transition-opacity"
                        :class="loading && 'opacity-60'"
                    >
                        <table class="w-full text-sm">
                            <caption class="sr-only">
                                {{
                                    title
                                }}
                            </caption>
                            <thead
                                class="sticky top-0 z-10 bg-surface-sunken text-xs text-muted-foreground"
                            >
                                <tr>
                                    <th
                                        scope="col"
                                        class="px-4 py-2 text-left font-medium sm:pl-5"
                                    >
                                        Folio
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-left font-medium"
                                    >
                                        Cliente
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-left font-medium"
                                    >
                                        Sucursal
                                    </th>
                                    <th
                                        scope="col"
                                        class="hidden px-3 py-2 text-left font-medium xl:table-cell"
                                    >
                                        Analista
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-left font-medium"
                                    >
                                        Resultado
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                    >
                                        Monto
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 text-right font-medium"
                                        title="Lead Time · en cola · atención activa"
                                    >
                                        Tiempos
                                    </th>
                                    <th
                                        scope="col"
                                        class="px-3 py-2 pr-5 text-right font-medium"
                                        title="Retroalimentación confirmada al completar: veces que se tuvo que volver a trabajar"
                                    >
                                        Retros
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr
                                    v-for="row in rows"
                                    :key="row.id"
                                    class="row-accent border-b align-top"
                                    data-drill-row
                                >
                                    <td class="px-4 py-2.5 sm:pl-5">
                                        <Link
                                            :href="row.url"
                                            class="inline-flex items-center gap-1 font-medium text-primary underline-offset-4 hover:underline"
                                            :title="`Abrir la conversación ${row.folio}`"
                                        >
                                            {{ row.folio }}
                                            <ExternalLink
                                                class="size-3"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                        <span
                                            class="block text-[0.6875rem] text-muted-foreground tabular-nums"
                                            >{{ stamp(row.received_at) }}</span
                                        >
                                    </td>
                                    <td class="max-w-[12rem] px-3 py-2.5">
                                        <span class="block truncate">{{
                                            row.client ?? '—'
                                        }}</span>
                                        <span
                                            v-if="row.manager"
                                            class="block truncate text-[0.6875rem] text-muted-foreground"
                                            :title="`Gestor: ${row.manager}`"
                                            >Gestor: {{ row.manager }}</span
                                        >
                                        <span
                                            v-if="row.product || row.type"
                                            class="block truncate text-[0.6875rem] text-muted-foreground"
                                        >
                                            {{
                                                [row.product, row.type]
                                                    .filter(Boolean)
                                                    .join(' · ')
                                            }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2.5">
                                        {{ row.branch ?? '—' }}
                                    </td>
                                    <td
                                        class="hidden px-3 py-2.5 xl:table-cell"
                                    >
                                        {{ row.analyst ?? '—' }}
                                    </td>
                                    <td class="px-3 py-2.5">
                                        <span
                                            class="inline-flex rounded-sm px-1.5 py-0.5 text-xs font-medium whitespace-nowrap"
                                            :class="outcomeClass(row.outcome)"
                                        >
                                            {{
                                                row.outcome_label ?? row.status
                                            }}
                                        </span>
                                    </td>
                                    <td
                                        class="px-3 py-2.5 text-right tabular-nums"
                                    >
                                        {{
                                            row.amount === null
                                                ? '—'
                                                : currency(row.amount)
                                        }}
                                    </td>
                                    <td
                                        class="px-3 py-2.5 text-right text-xs whitespace-nowrap tabular-nums"
                                    >
                                        <span class="block font-medium">{{
                                            time(row.lead_minutes)
                                        }}</span>
                                        <span
                                            class="block text-muted-foreground"
                                            >cola
                                            {{ time(row.queue_minutes) }} ·
                                            activa
                                            {{ time(row.active_minutes) }}</span
                                        >
                                    </td>
                                    <td
                                        class="px-3 py-2.5 pr-5 text-right tabular-nums"
                                        :class="
                                            row.feedback > 0
                                                ? 'font-semibold text-warning'
                                                : 'text-success'
                                        "
                                        :title="row.feedback_label"
                                    >
                                        {{ count(row.feedback) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Phone: cards -->
                    <ul
                        v-else
                        class="flex flex-col gap-2 p-3 transition-opacity"
                        :class="loading && 'opacity-60'"
                    >
                        <li
                            v-for="row in rows"
                            :key="row.id"
                            class="rounded-lg border bg-card p-3"
                            data-drill-row
                        >
                            <div class="flex items-start justify-between gap-2">
                                <Link
                                    :href="row.url"
                                    class="inline-flex items-center gap-1 font-medium text-primary underline-offset-4 hover:underline"
                                >
                                    {{ row.folio }}
                                    <ExternalLink
                                        class="size-3"
                                        aria-hidden="true"
                                    />
                                </Link>
                                <span
                                    class="inline-flex shrink-0 rounded-sm px-1.5 py-0.5 text-xs font-medium"
                                    :class="outcomeClass(row.outcome)"
                                >
                                    {{ row.outcome_label ?? row.status }}
                                </span>
                            </div>
                            <p class="mt-1 truncate text-sm">
                                {{ row.client ?? 'Sin cliente' }}
                            </p>
                            <p
                                v-if="row.manager"
                                class="truncate text-xs text-muted-foreground"
                            >
                                Gestor: {{ row.manager }}
                            </p>
                            <dl
                                class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs"
                            >
                                <div>
                                    <dt class="text-muted-foreground">
                                        Sucursal
                                    </dt>
                                    <dd class="truncate">
                                        {{ row.branch ?? '—' }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground">
                                        Analista
                                    </dt>
                                    <dd class="truncate">
                                        {{ row.analyst ?? '—' }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground">Monto</dt>
                                    <dd class="tabular-nums">
                                        {{
                                            row.amount === null
                                                ? '—'
                                                : currency(row.amount)
                                        }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground">
                                        Lead Time
                                    </dt>
                                    <dd class="tabular-nums">
                                        {{ time(row.lead_minutes) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground">
                                        En cola
                                    </dt>
                                    <dd class="tabular-nums">
                                        {{ time(row.queue_minutes) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground">
                                        Retros
                                    </dt>
                                    <dd class="tabular-nums">
                                        {{ row.feedback_label }}
                                    </dd>
                                </div>
                            </dl>
                        </li>
                    </ul>
                </template>
            </div>

            <footer
                v-if="listing && listing.lastPage > 1"
                class="flex items-center justify-between gap-2 border-t bg-surface-sunken/50 px-4 py-2.5 text-xs text-muted-foreground sm:px-5"
            >
                <span class="tabular-nums"
                    >Página {{ listing.page }} de {{ listing.lastPage }}</span
                >
                <div class="flex gap-1.5">
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="listing.page <= 1 || loading"
                        @click="go(listing.page - 1)"
                    >
                        <ChevronLeft class="size-4" aria-hidden="true" />
                        Anterior
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="listing.page >= listing.lastPage || loading"
                        @click="go(listing.page + 1)"
                    >
                        Siguiente
                        <ChevronRight class="size-4" aria-hidden="true" />
                    </Button>
                </div>
            </footer>
        </SheetContent>
    </Sheet>
</template>
