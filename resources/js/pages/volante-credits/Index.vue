<script setup lang="ts">
import { Head, Link, router } from "@inertiajs/vue3";
import {
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    ExternalLink,
    FileSpreadsheet,
    MapPin,
    Store,
    Users,
    Wallet,
} from "@lucide/vue";
import { computed, onMounted, onUnmounted, ref, watch } from "vue";
import SheetDownloads from "@/components/control-desk/SheetDownloads.vue";
import { Button } from "@/components/ui/button";
import { index as controlDeskIndex } from "@/routes/control-desk";
import * as authorizedRoutes from "@/routes/authorized-credits";
import * as volanteRoutes from "@/routes/volante-credits";

type Row = {
    folio: string;
    conversation_id: number;
    url: string;
    date: string;
    date_iso: string;
    sucursal: string;
    cliente: string;
    volante: string;
    tipo: string;
    monto: number;
    producto: string;
    /** volantes | gestores | gerentes | subgerentes */
    section: string;
    /** «Gestor volante», «Gestor», «Gerente», «Subgerente». */
    role: string;
    /** The Mesa de Control analyst who authorized it. */
    analyst: string;
};

type Section = {
    key: string;
    label: string;
    count: number;
    amount: number;
    branches: Branch[];
};

type VolanteGroup = {
    volante: string;
    rows: Row[];
    count: number;
    amount: number;
};

type Branch = {
    sucursal: string;
    count: number;
    amount: number;
    volantes: VolanteGroup[];
};

type Period = {
    type: string;
    from: string;
    to: string;
    label: string;
    open: boolean;
    timezone: string;
    iso_week: number;
    iso_year: number;
    week_label: string;
    span_label: string;
    prev: string;
    next: string;
};

type FilterKey = "person" | "analyst" | "branch" | "role" | "tipo" | "producto";

type Report = {
    segment: "volantes" | "gestores";
    filters: Partial<Record<FilterKey, string>>;
    options: Record<FilterKey, string[]>;
    period: Period;
    tag_exists: boolean;
    rows: Row[];
    branches: Branch[];
    sections: Section[];
    totals: {
        count: number;
        amount: number;
        volantes: number;
        sucursales: number;
    };
};

const props = defineProps<{ report: Report }>();

/* While a filter or another week loads: a clear «Cargando» over the page. */
const loading = ref(false);
const removeStart = router.on("start", (event) => {
    if (!event.detail.visit.prefetch && !event.detail.visit.async) {
        loading.value = true;
    }
});
const removeFinish = router.on("finish", () => {
    loading.value = false;
});

onUnmounted(() => {
    removeStart();
    removeFinish();
});

defineOptions({
    layout: {
        breadcrumbs: [{ title: "Mesa de control", href: controlDeskIndex() }],
    },
});

/** «Créditos autorizados» (every other gestor) or «Créditos de volantes». */
const gestores = computed(() => props.report.segment === "gestores");
const routes = computed(() =>
    gestores.value ? authorizedRoutes : volanteRoutes,
);

const period = computed(() => props.report.period);
const hasData = computed(() => props.report.branches.length > 0);

const moneyFormat = new Intl.NumberFormat("es-MX", {
    style: "currency",
    currency: "MXN",
    minimumFractionDigits: 2,
});
const money = (amount: number): string => moneyFormat.format(amount);
const number = (value: number): string =>
    new Intl.NumberFormat("es-MX").format(Math.round(value));

/* ---------- Filters: the screen, the sheet, the PDF and the PNG show the same rows */

const filterFields = computed<{ key: FilterKey; label: string }[]>(() => [
    { key: "branch", label: "Sucursal" },
    { key: "person", label: gestores.value ? "Quién la pidió" : "Gestor" },
    ...(gestores.value
        ? [
              { key: "role", label: "Puesto" } as const,
              { key: "analyst", label: "Autorizó (MC)" } as const,
          ]
        : []),
    { key: "tipo", label: "Tipo" },
    { key: "producto", label: "Producto" },
]);

const activeFilters = computed(() =>
    Object.fromEntries(
        Object.entries(props.report.filters ?? {}).filter(
            ([, value]) => typeof value === "string" && value !== "",
        ),
    ) as Record<string, string>,
);
const hasFilters = computed(() => Object.keys(activeFilters.value).length > 0);

function query(extra: Record<string, string> = {}): Record<string, string> {
    return { date: period.value.from, ...activeFilters.value, ...extra };
}

function setFilter(key: FilterKey, value: string): void {
    const next = { ...activeFilters.value };

    if (value === "") {
        delete next[key];
    } else {
        next[key] = value;
    }

    router.get(
        routes.value.index.url({ query: { date: period.value.from, ...next } }),
        undefined,
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

function clearFilters(): void {
    router.get(
        routes.value.index.url({ query: { date: period.value.from } }),
        undefined,
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

function weekUrl(date: string): string {
    return routes.value.index.url({ query: { ...activeFilters.value, date } });
}

const sheetUrl = computed(() => routes.value.sheet.url({ query: query() }));
const pngUrl = computed(() =>
    routes.value.download.url({ query: query({ format: "png" }) }),
);
const pdfUrl = computed(() =>
    routes.value.download.url({ query: query({ format: "pdf" }) }),
);

const UNKNOWN = "—";

/**
 * The table: Sucursal and Gestor side by side, both merged down their rows
 * (the gestor's subtotal row included), like the sheet the team fills by hand.
 */
type Line =
    | { kind: "section"; key: string; section: Section }
    | {
          kind: "row";
          key: string;
          row: Row;
          sucursal: string;
          branchSpan: number;
          volante: string;
          role: string;
          volanteSpan: number;
          index: number;
      }
    | { kind: "subtotal"; key: string; group: VolanteGroup; sucursal: string };

const lines = computed<Line[]>(() => {
    const out: Line[] = [];
    let index = 0;

    for (const section of props.report.sections) {
        if (gestores.value) {
            out.push({ kind: "section", key: `s-${section.key}`, section });
        }

    for (const branch of section.branches) {
        const branchSpan = branch.volantes.reduce(
            (sum, vol) => sum + vol.rows.length + 1,
            0,
        );
        let firstOfBranch = true;

        for (const vol of branch.volantes) {
            vol.rows.forEach((row, position) => {
                out.push({
                    kind: "row",
                    key: row.folio,
                    row,
                    sucursal: branch.sucursal,
                    branchSpan: firstOfBranch ? branchSpan : 0,
                    volante: vol.volante,
                    role: row.role,
                    volanteSpan: position === 0 ? vol.rows.length + 1 : 0,
                    index: index++,
                });
                firstOfBranch = false;
            });

            out.push({
                kind: "subtotal",
                key: `t-${section.key}-${branch.sucursal}-${vol.volante}`,
                group: vol,
                sucursal: branch.sucursal,
            });
        }
    }
    }

    return out;
});

function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join("")
        .toUpperCase();
}

/** Tipo de solicitud → badge colors, on brand with the printed sheet. */
function tipoClass(tipo: string): string {
    const value = tipo.toLowerCase();

    if (value === "nuevo") {
        return "bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300";
    }
    if (value.startsWith("reactiv")) {
        return "bg-cyan-100 text-cyan-700 dark:bg-cyan-500/15 dark:text-cyan-300";
    }
    if (value.startsWith("renov") || value.startsWith("refinan")) {
        return "bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300";
    }

    return "bg-slate-100 text-slate-600 dark:bg-slate-500/15 dark:text-slate-300";
}

/* A short count-up so the headline figures feel alive when the week loads. */
function useCountUp(target: () => number) {
    const display = ref(0);

    function run() {
        const to = target();
        const start = performance.now();
        const duration = 700;

        function step(now: number) {
            const t = Math.min(1, (now - start) / duration);
            display.value = to * (1 - Math.pow(1 - t, 3));

            if (t < 1) {
                requestAnimationFrame(step);
            } else {
                display.value = to;
            }
        }

        requestAnimationFrame(step);
    }

    onMounted(run);
    watch(target, run);

    return display;
}

const amountUp = useCountUp(() => props.report.totals.amount);
const countUp = useCountUp(() => props.report.totals.count);
const branchesUp = useCountUp(() => props.report.totals.sucursales);
const volantesUp = useCountUp(() => props.report.totals.volantes);

const cards = computed(() => [
    {
        label: "Monto autorizado",
        value: money(amountUp.value),
        icon: Wallet,
        border: "border-l-teal-500",
        iconClass: "text-teal-500",
        valueClass: "text-teal-700 dark:text-teal-300",
    },
    {
        label: "Créditos autorizados",
        value: number(countUp.value),
        icon: FileSpreadsheet,
        border: "border-l-cyan-500",
        iconClass: "text-cyan-500",
        valueClass: "text-foreground",
    },
    {
        label: "Sucursales",
        value: number(branchesUp.value),
        icon: Store,
        border: "border-l-lime-500",
        iconClass: "text-lime-600",
        valueClass: "text-foreground",
    },
    {
        label: gestores.value ? "Personas" : "Gestores volante",
        value: number(volantesUp.value),
        icon: Users,
        border: "border-l-emerald-500",
        iconClass: "text-emerald-500",
        valueClass: "text-foreground",
    },
]);
</script>

<template>
    <Head
        :title="`${gestores ? 'Créditos autorizados' : 'Créditos de volantes'} · Mesa de control`"
    />

    <div
        class="page-shell space-y-6"
        :aria-busy="loading"
        :class="{ 'pointer-events-none': loading }"
    >
        <Transition
            enter-active-class="transition-opacity duration-150"
            enter-from-class="opacity-0"
            leave-active-class="transition-opacity duration-150"
            leave-to-class="opacity-0"
        >
            <div
                v-if="loading"
                class="fixed inset-0 z-50 grid place-items-center bg-background/60 backdrop-blur-[2px]"
                role="status"
                aria-live="polite"
            >
                <div
                    class="flex items-center gap-3 rounded-2xl border border-border bg-card px-6 py-4 shadow-lg"
                >
                    <span
                        class="size-6 animate-spin rounded-full border-[3px] border-[#80D8E8] border-t-[#1E6672]"
                        aria-hidden="true"
                    />
                    <div>
                        <p class="text-sm font-bold text-foreground">
                            Cargando créditos…
                        </p>
                        <p class="text-xs text-muted-foreground">
                            Espera un momento
                        </p>
                    </div>
                </div>
            </div>
        </Transition>

        <!-- Header: the same as the exported sheet (logo, title, week) -->
        <header
            class="enter-rise overflow-hidden rounded-2xl bg-[#0F2F38] text-white shadow-md"
        >
            <div
                class="flex flex-col gap-5 bg-gradient-to-r from-[#0F2F38] via-[#164a54] to-[#1E6672] px-5 py-5 md:flex-row md:items-center md:px-7"
            >
                <div
                    class="flex shrink-0 items-center justify-center rounded-xl bg-white px-4 py-2.5 shadow-sm"
                >
                    <img
                        src="/images/brand/mr-lana-logo.png"
                        alt="Mr. Lana"
                        class="h-12 w-auto md:h-14"
                    />
                </div>
                <div class="min-w-0 flex-1">
                    <p class="text-xs font-semibold text-[#80D8E8]">
                        Mesa de Control
                    </p>
                    <h1
                        class="mt-0.5 text-2xl leading-tight font-extrabold text-balance md:text-[1.75rem]"
                    >
                        Créditos autorizados
                        <span class="text-[#9BDD4F]">{{
                            gestores ? "gestores" : "asesores volante"
                        }}</span>
                    </h1>
                </div>
                <div class="flex items-center gap-2 md:gap-3">
                    <Link
                        :href="weekUrl(period.prev)"
                        class="inline-flex size-9 items-center justify-center rounded-full bg-white/10 transition-colors hover:bg-white/20 focus-visible:ring-2 focus-visible:ring-[#80D8E8] focus-visible:outline-none"
                        aria-label="Semana anterior"
                    >
                        <ChevronLeft class="size-5" aria-hidden="true" />
                    </Link>
                    <div class="text-center">
                        <span
                            class="inline-block rounded-full bg-gradient-to-r from-[#9BDD4F] to-[#80D8E8] px-5 py-1.5 text-base font-extrabold tracking-wide text-[#0F2F38]"
                        >
                            {{ period.week_label }}
                        </span>
                        <div class="mt-1.5 text-xs font-medium text-white/80">
                            {{ period.span_label }}
                            <span
                                v-if="period.open"
                                class="ml-1 rounded-full bg-amber-300/20 px-2 py-0.5 font-semibold text-amber-200"
                                >En curso</span
                            >
                        </div>
                    </div>
                    <Link
                        :href="weekUrl(period.next)"
                        class="inline-flex size-9 items-center justify-center rounded-full bg-white/10 transition-colors hover:bg-white/20 focus-visible:ring-2 focus-visible:ring-[#80D8E8] focus-visible:outline-none"
                        aria-label="Semana siguiente"
                    >
                        <ChevronRight class="size-5" aria-hidden="true" />
                    </Link>
                </div>
            </div>
            <div
                class="h-1.5 bg-gradient-to-r from-[#9BDD4F] to-[#80D8E8]"
                aria-hidden="true"
            />
        </header>

        <!-- Filters -->
        <section
            class="-mt-2 flex flex-wrap items-end gap-3 rounded-xl border border-border bg-card px-4 py-3"
            aria-label="Filtros del reporte"
        >
            <label
                v-for="field in filterFields"
                :key="field.key"
                class="flex min-w-[9.5rem] flex-1 flex-col gap-1 text-xs font-semibold text-muted-foreground"
            >
                {{ field.label }}
                <select
                    class="h-9 rounded-lg border border-border bg-background px-2.5 text-sm font-medium text-foreground focus-visible:ring-2 focus-visible:ring-[#80D8E8] focus-visible:outline-none"
                    :class="
                        activeFilters[field.key]
                            ? 'border-[#1E6672] bg-cyan-50 dark:bg-cyan-500/10'
                            : ''
                    "
                    :value="activeFilters[field.key] ?? ''"
                    @change="
                        setFilter(
                            field.key,
                            ($event.target as HTMLSelectElement).value,
                        )
                    "
                >
                    <option value="">Todos</option>
                    <option
                        v-for="option in report.options?.[field.key] ?? []"
                        :key="option"
                        :value="option"
                    >
                        {{ option === UNKNOWN ? "Sin dato" : option }}
                    </option>
                </select>
            </label>
            <Button
                v-if="hasFilters"
                variant="ghost"
                size="sm"
                class="h-9"
                @click="clearFilters"
            >
                Quitar filtros
            </Button>
        </section>

        <div class="-mt-3 flex flex-wrap items-center justify-end gap-2">
            <Button variant="outline" as-child>
                <a :href="sheetUrl" target="_blank" rel="noopener">
                    <ExternalLink class="size-4" aria-hidden="true" />
                    Ver hoja
                </a>
            </Button>
            <SheetDownloads
                :png-url="pngUrl"
                :pdf-url="pdfUrl"
                :name="gestores ? 'creditos-autorizados' : 'creditos-volantes'"
            />
        </div>

        <template v-if="hasData">
            <!-- Summary cards -->
            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div
                    v-for="(card, index) in cards"
                    :key="card.label"
                    class="enter-rise rounded-xl border border-l-4 border-border bg-card p-4 shadow-sm transition-transform hover:-translate-y-0.5"
                    :class="card.border"
                    :style="{ animationDelay: `${index * 60}ms` }"
                >
                    <div
                        class="flex items-center gap-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        <component
                            :is="card.icon"
                            class="size-4"
                            :class="card.iconClass"
                            aria-hidden="true"
                        />
                        {{ card.label }}
                    </div>
                    <div
                        class="mt-1 text-2xl font-bold tabular-nums"
                        :class="card.valueClass"
                    >
                        {{ card.value }}
                    </div>
                </div>
            </section>

            <!-- The table -->
            <section
                class="enter-rise overflow-hidden rounded-2xl border border-border bg-card shadow-sm"
                style="animation-delay: 160ms"
            >
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[1020px] text-sm">
                        <thead>
                            <tr
                                class="bg-gradient-to-r from-teal-700 to-[#1E6672] text-left text-[0.7rem] font-semibold tracking-wide text-white uppercase"
                            >
                                <th class="px-4 py-3">Sucursal</th>
                                <th class="px-4 py-3">
                                    {{ gestores ? "Quién la pidió" : "Gestor" }}
                                </th>
                                <th class="px-4 py-3">Fecha</th>
                                <th class="px-4 py-3">Cliente</th>
                                <th class="px-4 py-3">Tipo</th>
                                <th class="px-4 py-3">Producto</th>
                                <th v-if="gestores" class="px-4 py-3">
                                    Autorizó (MC)
                                </th>
                                <th class="px-4 py-3 text-right">Monto</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="line in lines" :key="line.key">
                                <tr
                                    v-if="line.kind === 'section'"
                                    class="border-b-[3px] border-[#9BDD4F] bg-[#0F2F38] text-white"
                                >
                                    <td colspan="8" class="px-4 py-2.5">
                                        <span class="text-sm font-extrabold">
                                            {{ line.section.label }}
                                        </span>
                                        <span
                                            class="ml-3 text-xs font-semibold text-[#80D8E8] tabular-nums"
                                        >
                                            {{ line.section.count }}
                                            {{
                                                line.section.count === 1
                                                    ? "crédito"
                                                    : "créditos"
                                            }}
                                            ·
                                            {{ money(line.section.amount) }}
                                        </span>
                                    </td>
                                </tr>
                                <tr
                                    v-else-if="line.kind === 'row'"
                                    class="group/row border-b border-border/60 transition-colors hover:bg-cyan-50/70 dark:hover:bg-cyan-500/5"
                                    :class="{ 'row-in': line.index < 12 }"
                                    :style="
                                        line.index < 12
                                            ? {
                                                  animationDelay: `${120 + line.index * 30}ms`,
                                              }
                                            : undefined
                                    "
                                >
                                    <td
                                        v-if="line.branchSpan"
                                        :rowspan="line.branchSpan"
                                        class="border-r border-border/60 bg-cyan-50/60 px-4 py-3 align-middle dark:bg-cyan-500/5"
                                    >
                                        <span
                                            class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1 text-xs font-extrabold tracking-wide uppercase"
                                            :class="
                                                line.sucursal === UNKNOWN
                                                    ? 'bg-muted text-muted-foreground'
                                                    : 'bg-cyan-100 text-cyan-800 dark:bg-cyan-500/15 dark:text-cyan-300'
                                            "
                                        >
                                            <MapPin
                                                class="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {{
                                                line.sucursal === UNKNOWN
                                                    ? "Sin sucursal"
                                                    : line.sucursal
                                            }}
                                        </span>
                                    </td>
                                    <td
                                        v-if="line.volanteSpan"
                                        :rowspan="line.volanteSpan"
                                        class="border-r border-border/60 px-4 py-3 align-middle"
                                    >
                                        <div class="flex items-center gap-2.5">
                                            <span
                                                class="grid size-8 shrink-0 place-items-center rounded-full bg-gradient-to-br from-[#9BDD4F] to-[#80D8E8] text-[0.7rem] font-bold text-[#0F2F38] shadow-sm"
                                                aria-hidden="true"
                                            >
                                                {{ initials(line.volante) }}
                                            </span>
                                            <span class="leading-tight">
                                                <span
                                                    class="block text-sm font-bold text-foreground"
                                                >
                                                    {{ line.volante }}
                                                </span>
                                                <span
                                                    class="text-[0.7rem] font-medium text-muted-foreground"
                                                    >{{ line.role }}</span
                                                >
                                            </span>
                                        </div>
                                    </td>
                                    <td
                                        class="px-4 py-3 font-medium whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {{ line.row.date }}
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            class="mr-1.5 text-[0.7rem] font-semibold tracking-wide text-muted-foreground uppercase"
                                            >Cliente:</span
                                        >
                                        <Link
                                            :href="line.row.url"
                                            class="group inline-flex items-center gap-1 font-semibold text-foreground hover:text-teal-700 hover:underline dark:hover:text-teal-300"
                                            :title="`Abrir la conversación de ${line.row.cliente}`"
                                        >
                                            {{ line.row.cliente }}
                                            <ArrowUpRight
                                                class="size-3.5 shrink-0 text-teal-600 opacity-40 transition-opacity group-hover:opacity-100"
                                                aria-hidden="true"
                                            />
                                        </Link>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            class="inline-block rounded-full px-2.5 py-0.5 text-[0.7rem] font-semibold whitespace-nowrap"
                                            :class="tipoClass(line.row.tipo)"
                                        >
                                            {{ line.row.tipo }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span
                                            class="inline-block rounded-md bg-slate-100 px-2 py-0.5 text-[0.7rem] font-bold whitespace-nowrap text-slate-600 dark:bg-slate-500/15 dark:text-slate-300"
                                        >
                                            {{ line.row.producto }}
                                        </span>
                                    </td>
                                    <td
                                        v-if="gestores"
                                        class="px-4 py-3 text-xs font-semibold whitespace-nowrap text-teal-700 dark:text-teal-300"
                                    >
                                        {{ line.row.analyst }}
                                    </td>
                                    <td
                                        class="px-4 py-3 text-right font-bold whitespace-nowrap text-emerald-700 tabular-nums dark:text-emerald-300"
                                    >
                                        <span
                                            v-if="line.row.monto <= 0"
                                            class="rounded-full bg-amber-100 px-2 py-0.5 text-[0.7rem] font-semibold text-amber-700 dark:bg-amber-500/15 dark:text-amber-300"
                                            title="Se marcó como aprobado sin capturar el monto"
                                            >Sin monto</span
                                        >
                                        <template v-else>{{
                                            money(line.row.monto)
                                        }}</template>
                                    </td>
                                </tr>
                                <tr
                                    v-else
                                    class="border-b-2 border-lime-300/70 bg-lime-50 text-emerald-800 dark:border-lime-500/20 dark:bg-lime-500/10 dark:text-emerald-300"
                                >
                                    <td
                                        :colspan="gestores ? 5 : 4"
                                        class="px-4 py-2 text-xs font-bold tracking-wide uppercase"
                                    >
                                        Subtotal · {{ line.group.count }}
                                        {{
                                            line.group.count === 1
                                                ? "crédito"
                                                : "créditos"
                                        }}
                                    </td>
                                    <td
                                        class="px-4 py-2 text-right font-extrabold whitespace-nowrap tabular-nums"
                                    >
                                        {{ money(line.group.amount) }}
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Grand total -->
            <section class="flex justify-end">
                <div
                    class="enter-rise flex items-baseline gap-4 rounded-2xl bg-gradient-to-r from-teal-700 to-[#114b55] px-6 py-3.5 text-white shadow-md"
                    style="animation-delay: 240ms"
                >
                    <span
                        class="text-xs font-semibold tracking-wide uppercase opacity-90"
                    >
                        Total autorizado · {{ period.week_label }}
                    </span>
                    <span class="text-2xl font-extrabold tabular-nums">
                        {{ money(amountUp) }}
                    </span>
                </div>
            </section>
        </template>

        <!-- Empty state -->
        <section
            v-else
            class="enter-rise rounded-2xl border border-dashed border-border bg-card px-6 py-14 text-center"
        >
            <span
                class="mx-auto grid size-12 place-items-center rounded-2xl bg-gradient-to-br from-[#9BDD4F] to-[#80D8E8] text-[#0F2F38]"
            >
                <FileSpreadsheet class="size-6" aria-hidden="true" />
            </span>
            <h2 class="mt-4 text-lg font-semibold text-foreground">
                {{
                    hasFilters
                        ? "Ningún crédito coincide con los filtros"
                        : "Sin créditos autorizados esta semana"
                }}
            </h2>
            <p
                v-if="!report.tag_exists"
                class="mx-auto mt-2 max-w-md text-sm text-muted-foreground"
            >
                Aún no existe la etiqueta
                <strong class="text-foreground">VOLANTE</strong>. Créala en
                «Etiquetas» y asígnala a cada gestor junto con la etiqueta de su
                sucursal.
            </p>
            <p
                v-else
                class="mx-auto mt-2 max-w-md text-sm text-muted-foreground"
            >
                No hay créditos autorizados
                {{ gestores ? "a gestores" : "a gestores volante" }} en
                {{ period.week_label }} ({{ period.span_label }}).
            </p>
        </section>
    </div>
</template>

<style scoped>
@keyframes enter-rise {
    from {
        opacity: 0;
        transform: translateY(10px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

@keyframes row-in {
    from {
        opacity: 0;
        transform: translateX(-6px);
    }
    to {
        opacity: 1;
        transform: translateX(0);
    }
}

.enter-rise {
    animation: enter-rise 0.45s cubic-bezier(0.22, 1, 0.36, 1) both;
}

.row-in {
    animation: row-in 0.4s cubic-bezier(0.22, 1, 0.36, 1) both;
}

@media (prefers-reduced-motion: reduce) {
    .enter-rise,
    .row-in {
        animation: none;
    }
}
</style>
