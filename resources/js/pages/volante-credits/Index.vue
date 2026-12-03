<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import {
    ChevronLeft,
    ChevronRight,
    ExternalLink,
    FileSpreadsheet,
    Users,
    Wallet,
} from "@lucide/vue";
import { computed, onMounted, ref, watch } from "vue";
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
    date: string;
    date_iso: string;
    sucursal: string;
    cliente: string;
    volante: string;
    tipo: string;
    monto: number;
    producto: string;
};

type Branch = {
    sucursal: string;
    rows: Row[];
    count: number;
    amount: number;
};

type VolanteGroup = {
    volante: string;
    count: number;
    amount: number;
    branches: Branch[];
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
    volantes: VolanteGroup[];
    totals: { count: number; amount: number; volantes: number };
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
const hasData = computed(() => props.report.volantes.length > 0);

const money = (amount: number): string =>
    new Intl.NumberFormat("es-MX", {
        style: "currency",
        currency: "MXN",
        minimumFractionDigits: 2,
    }).format(amount);

const number = (value: number): string =>
    new Intl.NumberFormat("es-MX").format(value);

/** The branded sheet of the week being viewed (same figures, for sharing). */
const sheetUrl = computed(() =>
    sheetRoute.url({ query: { date: period.value.from } }),
);
const pngUrl = computed(() =>
    downloadRoute.url({ query: { date: period.value.from, format: "png" } }),
);
const pdfUrl = computed(() =>
    downloadRoute.url({ query: { date: period.value.from, format: "pdf" } }),
);

/** Tipo de solicitud → badge colors, on brand with the printed sheet. */
function tipoClass(tipo: string): string {
    const value = tipo.toLowerCase();

    if (value === "nuevo") {
        return "bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300";
    }
    if (value.startsWith("reactiv")) {
        return "bg-cyan-100 text-cyan-700 dark:bg-cyan-500/15 dark:text-cyan-300";
    }
    if (value.startsWith("renov")) {
        return "bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300";
    }

    return "bg-slate-100 text-slate-600 dark:bg-slate-500/15 dark:text-slate-300";
}

/* A short count-up so the headline figures feel alive when the week loads. */
function useCountUp(target: () => number) {
    const display = ref(0);

    function run() {
        const to = target();
        const from = 0;
        const start = performance.now();
        const duration = 600;

        function step(now: number) {
            const t = Math.min(1, (now - start) / duration);
            const eased = 1 - Math.pow(1 - t, 3);
            display.value = from + (to - from) * eased;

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
const volantesUp = useCountUp(() => props.report.totals.volantes);
</script>

<template>
    <Head title="Créditos de volantes · Mesa de control" />

    <div class="page-shell space-y-6">
        <PageHeader
            help="mesa-de-control"
            title="Créditos autorizados · Asesores volante"
            :description="`${period.week_label} · ${period.span_label}`"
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

        <!-- Week navigation -->
        <nav
            class="flex items-center justify-between gap-3 rounded-xl border border-border bg-card p-2"
            aria-label="Semana del reporte"
        >
            <Button variant="ghost" size="sm" as-child>
                <Link :href="indexRoute.url({ query: { date: period.prev } })">
                    <ChevronLeft class="size-4" aria-hidden="true" />
                    Semana anterior
                </Link>
            </Button>
            <div class="text-center">
                <div
                    class="text-base font-semibold tracking-tight text-foreground"
                >
                    {{ period.week_label }}
                </div>
                <div class="text-xs text-muted-foreground">
                    {{ period.span_label }}
                </div>
            </div>
            <Button variant="ghost" size="sm" as-child>
                <Link :href="indexRoute.url({ query: { date: period.next } })">
                    Semana siguiente
                    <ChevronRight class="size-4" aria-hidden="true" />
                </Link>
            </Button>
        </nav>

        <template v-if="hasData">
            <!-- Summary chips -->
            <section class="grid gap-4 sm:grid-cols-3">
                <div
                    class="enter-rise rounded-xl border border-border border-l-4 border-l-teal-500 bg-card p-4 shadow-sm"
                >
                    <div
                        class="flex items-center gap-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        <Wallet
                            class="size-4 text-teal-500"
                            aria-hidden="true"
                        />
                        Monto autorizado
                    </div>
                    <div
                        class="mt-1 text-2xl font-bold text-teal-700 tabular-nums dark:text-teal-300"
                    >
                        {{ money(amountUp) }}
                    </div>
                </div>
                <div
                    class="enter-rise rounded-xl border border-border border-l-4 border-l-cyan-500 bg-card p-4 shadow-sm"
                    style="animation-delay: 60ms"
                >
                    <div
                        class="flex items-center gap-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        <FileSpreadsheet
                            class="size-4 text-cyan-500"
                            aria-hidden="true"
                        />
                        Créditos autorizados
                    </div>
                    <div
                        class="mt-1 text-2xl font-bold text-foreground tabular-nums"
                    >
                        {{ number(Math.round(countUp)) }}
                    </div>
                </div>
                <div
                    class="enter-rise rounded-xl border border-border border-l-4 border-l-emerald-500 bg-card p-4 shadow-sm"
                    style="animation-delay: 120ms"
                >
                    <div
                        class="flex items-center gap-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        <Users
                            class="size-4 text-emerald-500"
                            aria-hidden="true"
                        />
                        Asesores volante
                    </div>
                    <div
                        class="mt-1 text-2xl font-bold text-foreground tabular-nums"
                    >
                        {{ number(Math.round(volantesUp)) }}
                    </div>
                </div>
            </section>

            <!-- Volante blocks -->
            <section class="space-y-5">
                <article
                    v-for="(vol, index) in report.volantes"
                    :key="vol.volante"
                    class="enter-rise overflow-hidden rounded-xl border border-border bg-card shadow-sm"
                    :style="{ animationDelay: `${index * 70}ms` }"
                >
                    <header
                        class="flex flex-wrap items-center justify-between gap-2 border-b border-emerald-200 bg-emerald-50 px-4 py-2.5 dark:border-emerald-500/20 dark:bg-emerald-500/10"
                    >
                        <h2
                            class="text-sm font-bold tracking-wide text-emerald-800 dark:text-emerald-300"
                        >
                            ▸ {{ vol.volante }}
                        </h2>
                        <div class="text-xs font-medium text-muted-foreground">
                            {{ vol.count }}
                            {{ vol.count === 1 ? "crédito" : "créditos" }} ·
                            <span
                                class="font-bold text-emerald-700 dark:text-emerald-300"
                                >{{ money(vol.amount) }}</span
                            >
                        </div>
                    </header>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr
                                    class="bg-teal-700 text-left text-[0.7rem] font-semibold tracking-wide text-white uppercase"
                                >
                                    <th class="px-3 py-2">Fecha</th>
                                    <th class="px-3 py-2">Sucursal</th>
                                    <th class="px-3 py-2">Cliente</th>
                                    <th class="px-3 py-2">Tipo</th>
                                    <th class="px-3 py-2">Producto</th>
                                    <th class="px-3 py-2 text-right">Monto</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template
                                    v-for="branch in vol.branches"
                                    :key="branch.sucursal"
                                >
                                    <tr
                                        v-for="row in branch.rows"
                                        :key="row.folio"
                                        class="border-b border-border/60 odd:bg-muted/30"
                                    >
                                        <td
                                            class="px-3 py-2 font-medium whitespace-nowrap text-muted-foreground"
                                        >
                                            {{ row.date }}
                                        </td>
                                        <td class="px-3 py-2">
                                            <span
                                                class="inline-block rounded-md bg-cyan-100 px-2 py-0.5 text-[0.7rem] font-bold tracking-wide text-cyan-700 uppercase dark:bg-cyan-500/15 dark:text-cyan-300"
                                            >
                                                {{ row.sucursal }}
                                            </span>
                                        </td>
                                        <td
                                            class="px-3 py-2 font-medium text-foreground"
                                        >
                                            {{ row.cliente }}
                                        </td>
                                        <td class="px-3 py-2">
                                            <span
                                                class="inline-block rounded-full px-2.5 py-0.5 text-[0.7rem] font-semibold"
                                                :class="tipoClass(row.tipo)"
                                            >
                                                {{ row.tipo }}
                                            </span>
                                        </td>
                                        <td class="px-3 py-2">
                                            <span
                                                class="inline-block rounded-md bg-slate-100 px-2 py-0.5 text-[0.7rem] font-bold text-slate-600 dark:bg-slate-500/15 dark:text-slate-300"
                                            >
                                                {{ row.producto }}
                                            </span>
                                        </td>
                                        <td
                                            class="px-3 py-2 text-right font-bold whitespace-nowrap text-emerald-700 tabular-nums dark:text-emerald-300"
                                        >
                                            {{ money(row.monto) }}
                                        </td>
                                    </tr>
                                </template>
                                <tr
                                    class="bg-emerald-50 font-bold text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300"
                                >
                                    <td class="px-3 py-2" colspan="5">
                                        Subtotal {{ vol.volante }}
                                    </td>
                                    <td
                                        class="px-3 py-2 text-right tabular-nums"
                                    >
                                        {{ money(vol.amount) }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </article>
            </section>

            <!-- Grand total -->
            <section class="flex justify-end">
                <div
                    class="enter-rise flex items-baseline gap-4 rounded-xl bg-gradient-to-r from-teal-700 to-teal-900 px-6 py-3 text-white shadow-md"
                >
                    <span
                        class="text-xs font-semibold tracking-wide uppercase opacity-90"
                    >
                        Total autorizado · {{ period.week_label }}
                    </span>
                    <span class="text-2xl font-bold tabular-nums">
                        {{ money(amountUp) }}
                    </span>
                </div>
            </section>
        </template>

        <!-- Empty state -->
        <section
            v-else
            class="enter-rise rounded-xl border border-dashed border-border bg-card px-6 py-16 text-center"
        >
            <div class="text-5xl">🧾</div>
            <h2 class="mt-3 text-lg font-semibold text-foreground">
                Sin créditos autorizados esta semana
            </h2>
            <p
                v-if="!report.tag_exists"
                class="mx-auto mt-2 max-w-md text-sm text-muted-foreground"
            >
                Aún no existe la etiqueta
                <strong class="text-foreground">VOLANTE</strong>, así que no hay
                asesores volante marcados. Créala en «Etiquetas» y asígnala a
                los contactos de los asesores volante.
            </p>
            <p
                v-else
                class="mx-auto mt-2 max-w-md text-sm text-muted-foreground"
            >
                No hay créditos autorizados a asesores volante en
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

.enter-rise {
    animation: enter-rise 0.45s cubic-bezier(0.22, 1, 0.36, 1) both;
}

@media (prefers-reduced-motion: reduce) {
    .enter-rise {
        animation: none;
    }
}
</style>
