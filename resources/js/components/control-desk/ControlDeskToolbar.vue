<script setup lang="ts">
import { CalendarRange, ChevronLeft, ChevronRight, X } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import { AppSelect } from '@/components/ui/app-select';
import type { AppSelectOption } from '@/components/ui/app-select';
import { DatePicker, DateRangePicker } from '@/components/ui/date-picker';
import { Segmented } from '@/components/ui/segmented';
import type {
    ControlDeskFilterOptions,
    ControlDeskFilters,
    ControlDeskPeriod,
    ControlDeskPeriodType,
} from '@/types';

/**
 * Period and filters of a board: Día / Semana / Mes / Rango with the
 * previous and next period, a date (or range) picker, and the dimensions
 * (analyst on the team panel, department, branch, product, type and
 * outcome). Every change emits the full filter set; the page reloads only
 * the board with Inertia.
 */
const props = withDefaults(
    defineProps<{
        filters: ControlDeskFilters;
        options: ControlDeskFilterOptions;
        period: ControlDeskPeriod;
        showAnalyst?: boolean;
    }>(),
    { showAnalyst: false },
);

const emit = defineEmits<{ change: [filters: ControlDeskFilters] }>();

const state = reactive<ControlDeskFilters>({ ...props.filters });

watch(
    () => props.filters,
    (filters) => Object.assign(state, filters),
    { deep: true },
);

const periodOptions: { value: ControlDeskPeriodType; label: string }[] = [
    { value: 'day', label: 'Día' },
    { value: 'week', label: 'Semana' },
    { value: 'month', label: 'Mes' },
    { value: 'range', label: 'Rango' },
];

function emitChange(): void {
    emit('change', { ...state });
}

function parse(iso: string): Date {
    const [year, month, day] = iso.slice(0, 10).split('-').map(Number);

    return new Date(Date.UTC(year ?? 1970, (month ?? 1) - 1, day ?? 1));
}

function iso(date: Date): string {
    return date.toISOString().slice(0, 10);
}

function shift(base: string, days: number): string {
    const date = parse(base);
    date.setUTCDate(date.getUTCDate() + days);

    return iso(date);
}

function shiftMonth(base: string, months: number): string {
    const date = parse(base);
    date.setUTCDate(1);
    date.setUTCMonth(date.getUTCMonth() + months);

    return iso(date);
}

function changePeriod(type: ControlDeskPeriodType): void {
    state.period = type;

    if (type === 'range') {
        state.from = props.period.from;
        state.to = props.period.to;
    } else {
        state.date = state.date ?? props.period.to;
        state.from = null;
        state.to = null;
    }

    emitChange();
}

/** Previous (−1) or next (+1) period of the same length. */
function step(direction: -1 | 1): void {
    if (state.period === 'day') {
        state.date = shift(props.period.from, direction);
    } else if (state.period === 'week') {
        state.date = shift(props.period.from, 7 * direction);
    } else if (state.period === 'month') {
        state.date = shiftMonth(props.period.from, direction);
    } else {
        const length =
            Math.round(
                (parse(props.period.to).getTime() -
                    parse(props.period.from).getTime()) /
                    86_400_000,
            ) + 1;
        state.from = shift(props.period.from, length * direction);
        state.to = shift(props.period.to, length * direction);
    }

    emitChange();
}

const stepNoun = computed(
    () =>
        ({
            day: 'día',
            week: 'semana',
            month: 'mes',
            range: 'rango',
        })[state.period],
);

function changeDate(value: string | null): void {
    if (value) {
        state.date = value;
        emitChange();
    }
}

function changeRange(range: { from: string | null; to: string | null }): void {
    if (range.from && range.to) {
        state.from = range.from;
        state.to = range.to;
        emitChange();
    }
}

type DimensionKey =
    | 'analyst'
    | 'department'
    | 'branch'
    | 'product'
    | 'type'
    | 'outcome';

const dimensions = computed(() => {
    const list: {
        key: DimensionKey;
        label: string;
        options: AppSelectOption<string | number | null>[];
    }[] = [];

    if (props.showAnalyst && props.options.analysts.length > 0) {
        list.push({
            key: 'analyst',
            label: 'Analista',
            options: [
                { value: null, label: 'Todas las analistas' },
                ...props.options.analysts.map((analyst) => ({
                    value: analyst.id,
                    label: analyst.name,
                })),
            ],
        });
    }

    if (props.options.departments.length > 1) {
        list.push({
            key: 'department',
            label: 'Departamento',
            options: [
                { value: null, label: 'Todos los departamentos' },
                ...props.options.departments.map((department) => ({
                    value: department.id,
                    label: department.name,
                })),
            ],
        });
    }

    const text = (
        key: DimensionKey,
        label: string,
        all: string,
        values: string[],
    ): void => {
        if (values.length > 0) {
            list.push({
                key,
                label,
                options: [
                    { value: null, label: all },
                    ...values.map((value) => ({ value, label: value })),
                ],
            });
        }
    };

    text('branch', 'Sucursal', 'Todas las sucursales', props.options.branches);
    text('product', 'Producto', 'Todos los productos', props.options.products);
    text('type', 'Tipo', 'Todos los tipos', props.options.types);

    if (props.options.outcomes.length > 0) {
        list.push({
            key: 'outcome',
            label: 'Resultado',
            options: [
                { value: null, label: 'Todos los resultados' },
                ...props.options.outcomes.map((outcome) => ({
                    value: outcome.value,
                    label: outcome.label,
                })),
            ],
        });
    }

    return list;
});

const narrowed = computed(() =>
    dimensions.value.some((dimension) => state[dimension.key] !== null),
);

function clearAll(): void {
    for (const dimension of dimensions.value) {
        state[dimension.key] = null;
    }

    emitChange();
}

function setDimension(
    key: DimensionKey,
    value: string | number | boolean | null,
): void {
    (state as Record<DimensionKey, string | number | null>)[key] =
        value === '' || value === false || value === true ? null : value;
    emitChange();
}
</script>

<template>
    <div
        class="flex flex-col gap-2.5"
        role="toolbar"
        aria-label="Periodo y filtros del tablero"
        data-control-desk-filters
    >
        <div class="flex flex-wrap items-center gap-2">
            <Segmented
                :model-value="state.period"
                :options="periodOptions"
                aria-label="Tipo de periodo"
                size="sm"
                class="w-full sm:w-80"
                block
                @change="changePeriod"
            />

            <div class="flex min-w-0 items-center gap-1 max-sm:w-full">
                <button
                    type="button"
                    class="inline-flex size-9 shrink-0 items-center justify-center rounded-md border bg-card text-muted-foreground shadow-(--shadow-control) outline-none hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:size-11"
                    :aria-label="`${stepNoun === 'semana' ? 'Semana anterior' : stepNoun === 'día' ? 'Día anterior' : stepNoun === 'mes' ? 'Mes anterior' : 'Rango anterior'}`"
                    data-period-prev
                    @click="step(-1)"
                >
                    <ChevronLeft class="size-4" aria-hidden="true" />
                </button>

                <div class="min-w-0 flex-1 sm:w-60 sm:flex-none">
                    <DateRangePicker
                        v-if="state.period === 'range'"
                        :from="state.from ?? period.from"
                        :to="state.to ?? period.to"
                        size="sm"
                        required
                        aria-label="Rango de fechas (hasta 366 días)"
                        @change="changeRange"
                    />
                    <DatePicker
                        v-else
                        :model-value="state.date ?? period.to"
                        size="sm"
                        required
                        :aria-label="
                            state.period === 'day'
                                ? 'Día'
                                : state.period === 'week'
                                  ? 'Un día de la semana'
                                  : 'Un día del mes'
                        "
                        @change="changeDate"
                    />
                </div>

                <button
                    type="button"
                    class="inline-flex size-9 shrink-0 items-center justify-center rounded-md border bg-card text-muted-foreground shadow-(--shadow-control) outline-none hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-40 pointer-coarse:size-11"
                    :aria-label="`${stepNoun === 'semana' ? 'Semana siguiente' : stepNoun === 'día' ? 'Día siguiente' : stepNoun === 'mes' ? 'Mes siguiente' : 'Rango siguiente'}`"
                    :disabled="period.open"
                    :title="
                        period.open
                            ? 'El periodo actual sigue abierto'
                            : undefined
                    "
                    data-period-next
                    @click="step(1)"
                >
                    <ChevronRight class="size-4" aria-hidden="true" />
                </button>
            </div>

            <p
                class="flex min-w-0 items-center gap-1.5 text-sm font-medium sm:ml-1"
                data-period-label
            >
                <CalendarRange
                    class="size-4 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <span class="min-w-0 truncate first-letter:uppercase">{{
                    period.label
                }}</span>
                <span
                    v-if="period.open"
                    class="inline-flex shrink-0 items-center gap-1 rounded-sm bg-success-soft px-1.5 py-0.5 text-[0.6875rem] font-medium text-success-soft-foreground"
                    title="Periodo abierto: avance al momento"
                >
                    <span
                        class="live-dot size-1.5 rounded-full bg-current"
                        aria-hidden="true"
                    />
                    En curso
                </span>
            </p>
        </div>

        <div
            v-if="dimensions.length > 0"
            class="flex flex-wrap items-center gap-2"
        >
            <div
                v-for="dimension in dimensions"
                :key="dimension.key"
                class="desk-filter min-w-0 basis-[calc(50%-0.25rem)] sm:max-w-56 sm:basis-auto"
                :data-applied="state[dimension.key] !== null || undefined"
            >
                <AppSelect
                    :model-value="state[dimension.key]"
                    :options="dimension.options"
                    :placeholder="dimension.label"
                    size="sm"
                    :aria-label="dimension.label"
                    :data-filter="dimension.key"
                    @change="setDimension(dimension.key, $event ?? null)"
                />
            </div>
            <button
                v-if="narrowed"
                type="button"
                class="inline-flex h-8 items-center gap-1 rounded-md px-2 text-xs font-medium text-foreground outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:h-10"
                data-filter-clear
                @click="clearAll"
            >
                <X class="size-3.5" aria-hidden="true" />
                Limpiar filtros
            </button>
        </div>
    </div>
</template>

<style scoped>
.desk-filter[data-applied] :deep(button[data-slot='select-trigger']),
.desk-filter[data-applied] :deep(button.group\/select-trigger) {
    border-color: color-mix(in oklch, var(--primary) 45%, var(--border));
    background: var(--primary-soft);
    color: var(--primary-soft-foreground);
    font-weight: 500;
}
</style>
