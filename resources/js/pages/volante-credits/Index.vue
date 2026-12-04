<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import {
    ArrowUpRight,
    ChevronLeft,
    ChevronRight,
    ExternalLink,
    FileText,
    MapPin,
    Receipt,
    Store,
    UsersRound,
} from "@lucide/vue";
import { computed } from "vue";
import PageHeader from "@/components/PageHeader.vue";
import SheetDownloads from "@/components/control-desk/SheetDownloads.vue";
import { Button } from "@/components/ui/button";
import { index as controlDeskIndex } from "@/routes/control-desk";
import {
    download as downloadRoute,
    index as indexRoute,
    sheet as sheetRoute,
} from "@/routes/volante-credits";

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

type Report = {
    period: Period;
    tag_exists: boolean;
    rows: Row[];
    branches: Branch[];
    totals: {
        count: number;
        amount: number;
        volantes: number;
        sucursales: number;
    };
};

const props = defineProps<{ report: Report }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: "Mesa de control", href: controlDeskIndex() },
            { title: "Créditos de volantes", href: indexRoute() },
        ],
    },
});

const period = computed(() => props.report.period);
const hasData = computed(() => props.report.branches.length > 0);

const moneyFormat = new Intl.NumberFormat("es-MX", {
    style: "currency",
    currency: "MXN",
    minimumFractionDigits: 2,
});
const money = (amount: number): string => moneyFormat.format(amount);

const sheetUrl = computed(() =>
    sheetRoute.url({ query: { date: period.value.from } }),
);
const pngUrl = computed(() =>
    downloadRoute.url({ query: { date: period.value.from, format: "png" } }),
);
const pdfUrl = computed(() =>
    downloadRoute.url({ query: { date: period.value.from, format: "pdf" } }),
);

const UNKNOWN = "—";

function branchName(branch: Branch): string {
    return branch.sucursal === UNKNOWN ? "Sin sucursal" : branch.sucursal;
}

/** Share of the week's amount, for the bar under each sucursal. */
function share(amount: number): number {
    const total = props.report.totals.amount;

    return total > 0 ? Math.max(2, Math.round((amount / total) * 100)) : 0;
}

function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join("")
        .toUpperCase();
}

/** Tipo de solicitud → badge colors. */
function tipoClass(tipo: string): string {
    const value = tipo.toLowerCase();

    if (value === "nuevo") {
        return "bg-lime-100 text-lime-800 ring-lime-600/20 dark:bg-lime-400/10 dark:text-lime-300 dark:ring-lime-400/20";
    }
    if (value.startsWith("reactiv")) {
        return "bg-cyan-100 text-cyan-800 ring-cyan-600/20 dark:bg-cyan-400/10 dark:text-cyan-300 dark:ring-cyan-400/20";
    }
    if (value.startsWith("renov") || value.startsWith("refinan")) {
        return "bg-amber-100 text-amber-800 ring-amber-600/20 dark:bg-amber-400/10 dark:text-amber-300 dark:ring-amber-400/20";
    }

    return "bg-muted text-muted-foreground ring-border";
}
</script>

<template>
    <Head title="Créditos de volantes · Mesa de control" />

    <div class="page-shell space-y-6">
        <PageHeader
            help="mesa-de-control"
            title="Créditos de volantes"
            description="Créditos autorizados en la semana a los gestores con la etiqueta VOLANTE, por sucursal."
        >
            <template #actions>
                <Button variant="outline" as-child>
                    <a :href="sheetUrl" target="_blank" rel="noopener">
                        <ExternalLink class="size-4" aria-hidden="true" />
                        Ver hoja
                    </a>
                </Button>
                <SheetDownloads
                    :png-url="pngUrl"
                    :pdf-url="pdfUrl"
                    name="creditos-volantes"
                />
            </template>
        </PageHeader>

        <!-- Week + headline figures -->
        <section
            class="relative overflow-hidden rounded-2xl border border-border bg-card shadow-sm"
        >
            <div
                class="h-1.5 bg-gradient-to-r from-[#9BDD4F] via-[#80D8E8] to-[#1E6672]"
                aria-hidden="true"
            />
            <div
                class="grid gap-6 p-5 sm:p-6 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center"
            >
                <div class="flex items-center gap-4">
                    <Button
                        variant="outline"
                        size="icon"
                        class="size-9 rounded-full"
                        as-child
                    >
                        <Link
                            :href="
                                indexRoute.url({ query: { date: period.prev } })
                            "
                            aria-label="Semana anterior"
                        >
                            <ChevronLeft class="size-4" aria-hidden="true" />
                        </Link>
                    </Button>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span
                                class="rounded-full bg-gradient-to-r from-[#9BDD4F] to-[#80D8E8] px-3 py-1 text-sm font-extrabold tracking-wide text-[#0F2F38]"
                            >
                                {{ period.week_label }}
                            </span>
                            <span
                                v-if="period.open"
                                class="rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-semibold text-amber-800 dark:bg-amber-400/10 dark:text-amber-300"
                            >
                                En curso · cifras al momento
                            </span>
                        </div>
                        <p class="mt-1.5 text-sm text-muted-foreground">
                            {{ period.span_label }}
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        size="icon"
                        class="size-9 rounded-full"
                        as-child
                    >
                        <Link
                            :href="
                                indexRoute.url({ query: { date: period.next } })
                            "
                            aria-label="Semana siguiente"
                        >
                            <ChevronRight class="size-4" aria-hidden="true" />
                        </Link>
                    </Button>
                </div>

                <div
                    v-if="hasData"
                    class="flex flex-wrap items-end gap-x-8 gap-y-4"
                >
                    <div>
                        <p
                            class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                        >
                            Monto autorizado
                        </p>
                        <p
                            class="mt-1 text-3xl font-extrabold tracking-tight text-[#1E6672] tabular-nums dark:text-[#80D8E8]"
                        >
                            {{ money(report.totals.amount) }}
                        </p>
                    </div>
                    <dl class="flex gap-6">
                        <div class="flex items-center gap-2.5">
                            <span
                                class="grid size-9 place-items-center rounded-xl bg-lime-100 text-lime-700 dark:bg-lime-400/10 dark:text-lime-300"
                            >
                                <Receipt class="size-4" aria-hidden="true" />
                            </span>
                            <div>
                                <dt class="text-xs text-muted-foreground">
                                    Créditos
                                </dt>
                                <dd
                                    class="text-lg leading-tight font-bold tabular-nums"
                                >
                                    {{ report.totals.count }}
                                </dd>
                            </div>
                        </div>
                        <div class="flex items-center gap-2.5">
                            <span
                                class="grid size-9 place-items-center rounded-xl bg-cyan-100 text-cyan-700 dark:bg-cyan-400/10 dark:text-cyan-300"
                            >
                                <Store class="size-4" aria-hidden="true" />
                            </span>
                            <div>
                                <dt class="text-xs text-muted-foreground">
                                    Sucursales
                                </dt>
                                <dd
                                    class="text-lg leading-tight font-bold tabular-nums"
                                >
                                    {{ report.totals.sucursales }}
                                </dd>
                            </div>
                        </div>
                        <div class="flex items-center gap-2.5">
                            <span
                                class="grid size-9 place-items-center rounded-xl bg-teal-100 text-teal-700 dark:bg-teal-400/10 dark:text-teal-300"
                            >
                                <UsersRound class="size-4" aria-hidden="true" />
                            </span>
                            <div>
                                <dt class="text-xs text-muted-foreground">
                                    Gestores
                                </dt>
                                <dd
                                    class="text-lg leading-tight font-bold tabular-nums"
                                >
                                    {{ report.totals.volantes }}
                                </dd>
                            </div>
                        </div>
                    </dl>
                </div>
            </div>
        </section>

        <!-- One card per sucursal, gestores inside -->
        <template v-if="hasData">
            <section
                v-for="branch in report.branches"
                :key="branch.sucursal"
                class="overflow-hidden rounded-2xl border border-border bg-card shadow-sm"
            >
                <header class="border-b border-border px-5 py-4 sm:px-6">
                    <div
                        class="flex flex-wrap items-center justify-between gap-3"
                    >
                        <div class="flex items-center gap-3">
                            <span
                                class="grid size-10 place-items-center rounded-xl shadow-sm"
                                :class="
                                    branch.sucursal === UNKNOWN
                                        ? 'bg-muted text-muted-foreground'
                                        : 'bg-[#1E6672] text-white'
                                "
                            >
                                <MapPin class="size-5" aria-hidden="true" />
                            </span>
                            <div>
                                <p
                                    class="text-[0.7rem] font-semibold tracking-wider text-muted-foreground uppercase"
                                >
                                    Sucursal
                                </p>
                                <h2
                                    class="text-lg leading-tight font-extrabold tracking-tight text-foreground"
                                >
                                    {{ branchName(branch) }}
                                </h2>
                            </div>
                        </div>
                        <div class="text-right">
                            <p
                                class="text-xl font-extrabold text-[#1E6672] tabular-nums dark:text-[#80D8E8]"
                            >
                                {{ money(branch.amount) }}
                            </p>
                            <p class="text-xs text-muted-foreground">
                                {{ branch.count }}
                                {{
                                    branch.count === 1 ? "crédito" : "créditos"
                                }}
                                · {{ share(branch.amount) }}% de la semana
                            </p>
                        </div>
                    </div>
                    <div
                        class="mt-3 h-1.5 overflow-hidden rounded-full bg-muted"
                        aria-hidden="true"
                    >
                        <div
                            class="h-full rounded-full bg-gradient-to-r from-[#9BDD4F] to-[#80D8E8]"
                            :style="{ width: `${share(branch.amount)}%` }"
                        />
                    </div>
                </header>

                <div class="divide-y divide-border">
                    <div
                        v-for="vol in branch.volantes"
                        :key="vol.volante"
                        class="px-5 py-4 sm:px-6"
                    >
                        <div
                            class="mb-2 flex flex-wrap items-center justify-between gap-2"
                        >
                            <div class="flex items-center gap-2.5">
                                <span
                                    class="grid size-8 place-items-center rounded-full bg-gradient-to-br from-[#9BDD4F] to-[#80D8E8] text-xs font-bold text-[#0F2F38]"
                                    aria-hidden="true"
                                >
                                    {{ initials(vol.volante) }}
                                </span>
                                <div>
                                    <p
                                        class="text-sm leading-tight font-bold text-foreground"
                                    >
                                        {{ vol.volante }}
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        Gestor volante · {{ vol.count }}
                                        {{
                                            vol.count === 1
                                                ? "crédito"
                                                : "créditos"
                                        }}
                                    </p>
                                </div>
                            </div>
                            <p
                                class="text-sm font-bold text-foreground tabular-nums"
                            >
                                {{ money(vol.amount) }}
                            </p>
                        </div>

                        <ul class="space-y-1.5">
                            <li v-for="row in vol.rows" :key="row.folio">
                                <Link
                                    :href="row.url"
                                    class="group grid grid-cols-[1fr_auto] items-center gap-x-4 gap-y-1 rounded-xl border border-transparent bg-muted/40 px-4 py-2.5 transition-colors hover:border-[#80D8E8] hover:bg-cyan-50/60 focus-visible:border-[#80D8E8] focus-visible:outline-none sm:grid-cols-[6.5rem_minmax(0,1fr)_8.5rem_5rem_8rem] dark:hover:bg-cyan-400/5"
                                    :title="`Abrir la conversación de ${row.cliente}`"
                                >
                                    <span
                                        class="order-3 text-xs text-muted-foreground tabular-nums sm:order-none sm:text-sm"
                                    >
                                        {{ row.date }}
                                    </span>
                                    <span
                                        class="flex min-w-0 items-center gap-1.5 text-sm font-semibold text-foreground"
                                    >
                                        <span
                                            class="truncate group-hover:text-[#1E6672] group-hover:underline dark:group-hover:text-[#80D8E8]"
                                        >
                                            {{ row.cliente }}
                                        </span>
                                        <ArrowUpRight
                                            class="size-3.5 shrink-0 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <span class="order-4 sm:order-none">
                                        <span
                                            class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset"
                                            :class="tipoClass(row.tipo)"
                                        >
                                            {{ row.tipo }}
                                        </span>
                                    </span>
                                    <span
                                        class="order-5 hidden text-xs font-bold text-muted-foreground sm:order-none sm:inline"
                                    >
                                        {{ row.producto }}
                                    </span>
                                    <span
                                        class="order-2 text-right text-sm font-bold text-foreground tabular-nums sm:order-none"
                                    >
                                        {{ money(row.monto) }}
                                    </span>
                                </Link>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

            <!-- Grand total -->
            <section
                class="flex flex-wrap items-center justify-between gap-4 rounded-2xl bg-[#1E6672] px-6 py-4 text-white shadow-sm"
            >
                <div class="flex items-center gap-3">
                    <FileText class="size-5 opacity-80" aria-hidden="true" />
                    <div>
                        <p class="text-sm font-semibold">
                            Total autorizado · {{ period.week_label }}
                        </p>
                        <p class="text-xs opacity-80">
                            {{ report.totals.count }} créditos ·
                            {{ report.totals.sucursales }} sucursales ·
                            {{ report.totals.volantes }} gestores
                        </p>
                    </div>
                </div>
                <p class="text-2xl font-extrabold tracking-tight tabular-nums">
                    {{ money(report.totals.amount) }}
                </p>
            </section>
        </template>

        <!-- Empty state -->
        <section
            v-else
            class="rounded-2xl border border-dashed border-border bg-card px-6 py-14 text-center"
        >
            <span
                class="mx-auto grid size-12 place-items-center rounded-2xl bg-gradient-to-br from-[#9BDD4F] to-[#80D8E8] text-[#0F2F38]"
            >
                <Receipt class="size-6" aria-hidden="true" />
            </span>
            <h2 class="mt-4 text-base font-bold text-foreground">
                Sin créditos autorizados en
                {{ period.week_label.toLowerCase() }}
            </h2>
            <p
                v-if="!report.tag_exists"
                class="mx-auto mt-1 max-w-md text-sm text-muted-foreground"
            >
                Aún no existe la etiqueta VOLANTE. Créala en «Etiquetas» y
                asígnala a cada gestor junto con la etiqueta de su sucursal.
            </p>
            <p
                v-else
                class="mx-auto mt-1 max-w-md text-sm text-muted-foreground"
            >
                No hay créditos autorizados a gestores volante
                {{ period.span_label.toLowerCase() }}.
            </p>
        </section>
    </div>
</template>
