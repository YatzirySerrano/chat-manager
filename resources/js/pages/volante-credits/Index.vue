<script setup lang="ts">
import { Head, Link } from "@inertiajs/vue3";
import { ChevronLeft, ChevronRight, ExternalLink } from "@lucide/vue";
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

const summary = computed(() => [
    { label: "Autorizado", value: money(props.report.totals.amount) },
    { label: "Créditos", value: String(props.report.totals.count) },
    { label: "Sucursales", value: String(props.report.totals.sucursales) },
    { label: "Gestores", value: String(props.report.totals.volantes) },
]);

/**
 * The table as a ledger: each row knows whether it opens its sucursal or its
 * gestor block and how many rows that block spans, so both cells merge like
 * the sheet the team fills by hand.
 */
type Line =
    | {
          kind: "row";
          key: string;
          row: Row;
          branch: Branch;
          branchSpan: number;
          volante: VolanteGroup;
          volanteSpan: number;
      }
    | { kind: "subtotal"; key: string; branch: Branch };

const lines = computed<Line[]>(() => {
    const out: Line[] = [];

    for (const branch of props.report.branches) {
        let firstOfBranch = true;

        for (const volante of branch.volantes) {
            volante.rows.forEach((row, index) => {
                out.push({
                    kind: "row",
                    key: row.folio,
                    row,
                    branch,
                    branchSpan: firstOfBranch ? branch.count : 0,
                    volante,
                    volanteSpan: index === 0 ? volante.rows.length : 0,
                });
                firstOfBranch = false;
            });
        }

        out.push({ kind: "subtotal", key: `t-${branch.sucursal}`, branch });
    }

    return out;
});

/** A small marker for the type of request, the text carrying the meaning. */
function tipoDot(tipo: string): string {
    const value = tipo.toLowerCase();

    if (value === "nuevo") {
        return "bg-emerald-500";
    }
    if (value.startsWith("reactiv")) {
        return "bg-sky-500";
    }
    if (value.startsWith("renov")) {
        return "bg-amber-500";
    }

    return "bg-muted-foreground/40";
}
</script>

<template>
    <Head title="Créditos de volantes · Mesa de control" />

    <div class="page-shell space-y-5">
        <PageHeader
            help="mesa-de-control"
            title="Créditos de volantes"
            description="Créditos autorizados en la semana a solicitudes de gestores con la etiqueta VOLANTE. La sucursal sale de las etiquetas del contacto."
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

        <div
            class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between"
        >
            <nav
                class="flex items-center gap-1"
                aria-label="Semana del reporte"
            >
                <Button variant="outline" size="icon" class="size-8" as-child>
                    <Link
                        :href="indexRoute.url({ query: { date: period.prev } })"
                        aria-label="Semana anterior"
                    >
                        <ChevronLeft class="size-4" aria-hidden="true" />
                    </Link>
                </Button>
                <div class="px-3 leading-tight">
                    <div class="text-sm font-semibold text-foreground">
                        {{ period.week_label }}
                        <span
                            v-if="period.open"
                            class="ml-1.5 text-xs font-normal text-amber-600 dark:text-amber-400"
                            >en curso</span
                        >
                    </div>
                    <div class="text-xs text-muted-foreground capitalize">
                        {{ period.span_label.toLowerCase() }}
                    </div>
                </div>
                <Button variant="outline" size="icon" class="size-8" as-child>
                    <Link
                        :href="indexRoute.url({ query: { date: period.next } })"
                        aria-label="Semana siguiente"
                    >
                        <ChevronRight class="size-4" aria-hidden="true" />
                    </Link>
                </Button>
            </nav>

            <dl
                v-if="hasData"
                class="grid grid-cols-2 divide-border rounded-lg border border-border bg-card sm:grid-cols-4 sm:divide-x"
            >
                <div
                    v-for="item in summary"
                    :key="item.label"
                    class="px-4 py-2"
                >
                    <dt class="text-[0.7rem] text-muted-foreground">
                        {{ item.label }}
                    </dt>
                    <dd
                        class="text-sm font-semibold text-foreground tabular-nums"
                    >
                        {{ item.value }}
                    </dd>
                </div>
            </dl>
        </div>

        <div
            v-if="hasData"
            class="overflow-x-auto rounded-lg border border-border bg-card"
        >
            <table class="w-full min-w-[760px] border-collapse text-sm">
                <thead>
                    <tr
                        class="border-b border-border text-left text-xs font-medium text-muted-foreground"
                    >
                        <th class="w-40 px-4 py-2.5 font-medium">Sucursal</th>
                        <th class="w-52 px-4 py-2.5 font-medium">Gestor</th>
                        <th class="w-28 px-4 py-2.5 font-medium">Fecha</th>
                        <th class="px-4 py-2.5 font-medium">Cliente</th>
                        <th class="w-32 px-4 py-2.5 font-medium">Tipo</th>
                        <th class="w-24 px-4 py-2.5 font-medium">Producto</th>
                        <th class="w-32 px-4 py-2.5 text-right font-medium">
                            Monto
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="line in lines" :key="line.key">
                        <tr
                            v-if="line.kind === 'row'"
                            class="border-b border-border/60"
                        >
                            <td
                                v-if="line.branchSpan"
                                :rowspan="line.branchSpan"
                                class="border-r border-border/60 px-4 py-2.5 align-top font-semibold tracking-wide text-foreground uppercase"
                                :class="{
                                    'text-muted-foreground':
                                        line.branch.sucursal === '—',
                                }"
                            >
                                {{
                                    line.branch.sucursal === "—"
                                        ? "Sin sucursal"
                                        : line.branch.sucursal
                                }}
                            </td>
                            <td
                                v-if="line.volanteSpan"
                                :rowspan="line.volanteSpan"
                                class="border-r border-border/60 px-4 py-2.5 align-top text-foreground"
                            >
                                {{ line.volante.volante }}
                            </td>
                            <td
                                class="px-4 py-2.5 whitespace-nowrap text-muted-foreground tabular-nums"
                            >
                                {{ line.row.date }}
                            </td>
                            <td class="px-4 py-2.5 text-foreground">
                                {{ line.row.cliente }}
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap">
                                <span
                                    class="mr-2 inline-block size-1.5 rounded-full align-middle"
                                    :class="tipoDot(line.row.tipo)"
                                    aria-hidden="true"
                                />{{ line.row.tipo }}
                            </td>
                            <td
                                class="px-4 py-2.5 text-muted-foreground tabular-nums"
                            >
                                {{ line.row.producto }}
                            </td>
                            <td
                                class="px-4 py-2.5 text-right whitespace-nowrap text-foreground tabular-nums"
                            >
                                {{ money(line.row.monto) }}
                            </td>
                        </tr>
                        <tr
                            v-else
                            class="border-b border-border bg-muted/40 text-xs"
                        >
                            <td
                                colspan="6"
                                class="px-4 py-2 text-muted-foreground"
                            >
                                Subtotal
                                <span class="font-medium text-foreground">{{
                                    line.branch.sucursal === "—"
                                        ? "sin sucursal"
                                        : line.branch.sucursal
                                }}</span>
                                · {{ line.branch.count }}
                                {{
                                    line.branch.count === 1
                                        ? "crédito"
                                        : "créditos"
                                }}
                            </td>
                            <td
                                class="px-4 py-2 text-right text-sm font-semibold whitespace-nowrap text-foreground tabular-nums"
                            >
                                {{ money(line.branch.amount) }}
                            </td>
                        </tr>
                    </template>
                </tbody>
                <tfoot>
                    <tr>
                        <td
                            colspan="6"
                            class="px-4 py-3 text-sm font-medium text-foreground"
                        >
                            Total {{ period.week_label.toLowerCase() }}
                        </td>
                        <td
                            class="px-4 py-3 text-right text-base font-semibold whitespace-nowrap text-foreground tabular-nums"
                        >
                            {{ money(report.totals.amount) }}
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div
            v-else
            class="rounded-lg border border-dashed border-border bg-card px-6 py-12 text-center"
        >
            <p class="text-sm font-medium text-foreground">
                Sin créditos autorizados en
                {{ period.week_label.toLowerCase() }}
            </p>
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
                No hay créditos autorizados a gestores volante entre
                {{ period.span_label.toLowerCase() }}.
            </p>
        </div>
    </div>
</template>
