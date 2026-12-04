<script setup lang="ts">
import {
    Building2,
    ChevronLeft,
    ChevronRight,
    CircleCheck,
    Layers,
    MapPin,
    Package,
    ShieldCheck,
    UserRound,
    X,
} from '@lucide/vue';
import type { Component } from 'vue';
import { computed, reactive, watch } from 'vue';
import FilterPill from '@/components/credits/FilterPill.vue';
import type {
    ControlDeskFilterOptions,
    ControlDeskFilters,
    ControlDeskPeriod,
    ControlDeskPeriodType,
} from '@/types';

/**
 * Period and filters of a board, without calendars or selects: Día / Semana /
 * Mes / Rango as pills, the period written out between ‹ › (plus «Hoy»),
 * quick ranges, and the dimensions as filter pills (analyst on the team
 * panel, department, branch, product, type, outcome and quality:
 * calidad a la primera or with retroalimentación). Every change emits the full filter set; the page reloads only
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

function today(): string {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: props.period.timezone,
    }).format(new Date());
}

const isCurrent = computed(() => props.period.open);

function goToday(): void {
    if (state.period === 'range') {
        return;
    }

    state.date = today();
    emitChange();
}

const presets = [
    { key: '7', label: '7 días', days: 7 },
    { key: '30', label: '30 días', days: 30 },
    { key: '90', label: '90 días', days: 90 },
    { key: 'year', label: 'Este año', days: 0 },
] as const;

function presetRange(days: number): { from: string; to: string } {
    const to = today();

    return {
        from: days > 0 ? shift(to, -(days - 1)) : `${to.slice(0, 4)}-01-01`,
        to,
    };
}

function presetActive(days: number): boolean {
    const range = presetRange(days);

    return props.period.from === range.from && props.period.to === range.to;
}

function applyPreset(days: number): void {
    const range = presetRange(days);
    state.from = range.from;
    state.to = range.to;
    emitChange();
}

type DimensionKey =
    | 'analyst'
    | 'department'
    | 'branch'
    | 'product'
    | 'type'
    | 'outcome'
    | 'quality';

const dimensions = computed(() => {
    const list: {
        key: DimensionKey;
        label: string;
        icon: Component;
        options: { value: string | number | null; label: string }[];
    }[] = [];

    if (props.showAnalyst && props.options.analysts.length > 0) {
        list.push({
            key: 'analyst',
            label: 'Analista',
            icon: UserRound,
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
            icon: Building2,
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
        icon: Component,
    ): void => {
        if (values.length > 0) {
            list.push({
                key,
                label,
                icon,
                options: [
                    { value: null, label: all },
                    ...values.map((value) => ({ value, label: value })),
                ],
            });
        }
    };

    text(
        'branch',
        'Sucursal',
        'Todas las sucursales',
        props.options.branches,
        MapPin,
    );
    text(
        'product',
        'Producto',
        'Todos los productos',
        props.options.products,
        Package,
    );
    text('type', 'Tipo', 'Todos los tipos', props.options.types, Layers);

    if (props.options.outcomes.length > 0) {
        list.push({
            key: 'outcome',
            label: 'Resultado',
            icon: CircleCheck,
            options: [
                { value: null, label: 'Todos los resultados' },
                ...props.options.outcomes.map((outcome) => ({
                    value: outcome.value,
                    label: outcome.label,
                })),
            ],
        });
    }

    // Retroalimentación: FPY (calidad a la primera) or with 1, 2, 3 or more retros.
    if ((props.options.qualities ?? []).length > 0) {
        list.push({
            key: 'quality',
            label: 'Calidad',
            icon: ShieldCheck,
            options: [
                { value: null, label: 'Toda la calidad' },
                ...props.options.qualities.map((quality) => ({
                    value: quality.value,
                    label: quality.label,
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

/** Labels of a dimension (without the «Todos» entry) for its pill. */
function pillOptions(key: DimensionKey): string[] {
    const dimension = dimensions.value.find((item) => item.key === key);

    return (dimension?.options ?? [])
        .filter((option) => option.value !== null)
        .map((option) => option.label);
}

function pillValue(key: DimensionKey): string | undefined {
    const dimension = dimensions.value.find((item) => item.key === key);
    const current = state[key];

    return current === null
        ? undefined
        : (dimension?.options.find((option) => option.value === current)
              ?.label ?? String(current));
}

function pickPill(key: DimensionKey, label: string): void {
    const dimension = dimensions.value.find((item) => item.key === key);
    const option = dimension?.options.find(
        (item) => item.value !== null && item.label === label,
    );
    setDimension(key, label === '' ? null : (option?.value ?? null));
}
</script>

<template>
    <div
        class="flex flex-wrap items-center gap-2"
        role="toolbar"
        aria-label="Periodo y filtros del tablero"
        data-control-desk-filters
    >
        <div
            role="radiogroup"
            aria-label="Tipo de periodo"
            class="inline-flex h-9 shrink-0 items-center rounded-full bg-muted p-0.5"
        >
            <button
                v-for="option in periodOptions"
                :key="option.value"
                type="button"
                role="radio"
                :aria-checked="state.period === option.value"
                class="h-8 rounded-full px-3.5 text-sm font-semibold transition-colors"
                :class="
                    state.period === option.value
                        ? 'bg-[#1E6672] text-white shadow-sm'
                        : 'text-muted-foreground hover:text-foreground'
                "
                @click="changePeriod(option.value)"
            >
                {{ option.label }}
            </button>
        </div>

        <div
            class="inline-flex h-9 shrink-0 items-center rounded-full border bg-card"
        >
            <button
                type="button"
                class="grid size-9 place-items-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-[#80D8E8] focus-visible:outline-none"
                :aria-label="`${stepNoun} anterior`"
                data-period-prev
                @click="step(-1)"
            >
                <ChevronLeft class="size-4" aria-hidden="true" />
            </button>
            <span
                class="flex min-w-36 items-center justify-center gap-1.5 px-1 text-sm font-bold text-foreground tabular-nums first-letter:uppercase"
                aria-live="polite"
                data-period-label
            >
                {{ period.label }}
                <span
                    v-if="period.open"
                    class="live-dot size-2 rounded-full bg-[#7CC23A]"
                    title="Periodo en curso: avance al momento"
                />
            </span>
            <button
                type="button"
                class="grid size-9 place-items-center rounded-full text-muted-foreground hover:bg-muted hover:text-foreground focus-visible:ring-2 focus-visible:ring-[#80D8E8] focus-visible:outline-none disabled:pointer-events-none disabled:opacity-35"
                :aria-label="`${stepNoun} siguiente`"
                :disabled="period.open"
                data-period-next
                @click="step(1)"
            >
                <ChevronRight class="size-4" aria-hidden="true" />
            </button>
        </div>

        <button
            v-if="state.period !== 'range' && !isCurrent"
            type="button"
            class="h-9 shrink-0 rounded-full border bg-card px-3.5 text-sm font-semibold text-[#1E6672] hover:border-[#1E6672]/50 dark:text-[#80D8E8]"
            @click="goToday"
        >
            Hoy
        </button>
        <template v-if="state.period === 'range'">
            <button
                v-for="preset in presets"
                :key="preset.key"
                type="button"
                class="h-9 shrink-0 rounded-full border px-3.5 text-sm font-semibold transition"
                :class="
                    presetActive(preset.days)
                        ? 'border-[#1E6672] bg-[#1E6672] text-white'
                        : 'bg-card text-foreground hover:border-[#1E6672]/50'
                "
                :aria-pressed="presetActive(preset.days)"
                @click="applyPreset(preset.days)"
            >
                {{ preset.label }}
            </button>
        </template>

        <span
            v-if="dimensions.length > 0"
            class="mx-1 hidden h-6 w-px bg-border lg:block"
            aria-hidden="true"
        />

        <FilterPill
            v-for="dimension in dimensions"
            :key="dimension.key"
            :label="dimension.label"
            :icon="dimension.icon"
            :options="pillOptions(dimension.key)"
            :value="pillValue(dimension.key)"
            :data-filter="dimension.key"
            @change="pickPill(dimension.key, $event)"
        />
        <button
            v-if="narrowed"
            type="button"
            class="inline-flex h-9 shrink-0 items-center gap-1 rounded-full px-3 text-sm font-semibold text-muted-foreground hover:text-foreground"
            data-filter-clear
            @click="clearAll"
        >
            <X class="size-3.5" aria-hidden="true" />
            Quitar filtros
        </button>
    </div>
</template>
