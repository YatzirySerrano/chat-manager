<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { CalendarOff, CopyCheck, Plus, Trash2 } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import { shortDate } from '@/components/control-desk/format';
import { colorPresentations } from '@/lib/colors';
import FormField from '@/components/FormField.vue';
import FormSection from '@/components/FormSection.vue';
import PageHeader from '@/components/PageHeader.vue';
import { AppSelect } from '@/components/ui/app-select';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Input } from '@/components/ui/input';
import { index as controlDeskIndex } from '@/routes/control-desk';
import {
    show as settingsShow,
    update as settingsUpdate,
} from '@/routes/control-desk/settings';
import {
    destroy as overrideDestroy,
    store as overrideStore,
} from '@/routes/control-desk/settings/overrides';
import { update as scheduleUpdate } from '@/routes/control-desk/settings/schedules';
import type {
    AppColor,
    ControlDeskDayOverride,
    ControlDeskScheduleDay,
    ControlDeskSettingsAnalyst,
    ControlDeskSettingsValues,
} from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Mesa de control', href: controlDeskIndex() },
            { title: 'Metas y jornadas', href: settingsShow() },
        ],
    },
});

const props = defineProps<{
    analysts: ControlDeskSettingsAnalyst[];
    settings: ControlDeskSettingsValues;
    departments: { id: number; name: string; color?: string | null }[];
}>();

const weekdays = [
    { day: 1, short: 'Lun', long: 'Lunes' },
    { day: 2, short: 'Mar', long: 'Martes' },
    { day: 3, short: 'Mié', long: 'Miércoles' },
    { day: 4, short: 'Jue', long: 'Jueves' },
    { day: 5, short: 'Vie', long: 'Viernes' },
    { day: 6, short: 'Sáb', long: 'Sábado' },
    { day: 7, short: 'Dom', long: 'Domingo' },
] as const;

function toHours(minutes: number | null | undefined): string {
    if (minutes === null || minutes === undefined) {
        return '';
    }

    return String(Math.round((minutes / 60) * 100) / 100);
}

function toMinutes(hours: string | number): number {
    const value = Number(String(hours).replace(',', '.'));

    return Number.isFinite(value) && value > 0 ? Math.round(value * 60) : 0;
}

function toInt(value: string | number): number {
    const number = Number(value);

    return Number.isFinite(number) && number > 0 ? Math.round(number) : 0;
}

/* ---------- Settings (SLA, opening, departments) */

const settingsForm = useForm({
    sla_minutes: props.settings.sla_minutes,
    opening_minutes_per_day: props.settings.opening_minutes_per_day,
    opening_days: [...props.settings.opening_days],
    department_ids: [...props.settings.department_ids],
});

function toggleList(list: number[], value: number): number[] {
    return list.includes(value)
        ? list.filter((item) => item !== value)
        : [...list, value].sort((a, b) => a - b);
}

function saveSettings(): void {
    settingsForm.submit(settingsUpdate(), { preserveScroll: true });
}

const openingHint = computed(() => {
    const hours =
        Math.round((Number(settingsForm.opening_minutes_per_day) / 60) * 100) /
        100;

    return `${hours} h por día · ${settingsForm.opening_days.length} ${settingsForm.opening_days.length === 1 ? 'día' : 'días'} a la semana`;
});

/* ---------- Weekly schedule of one analyst */

const analystId = ref<number | null>(props.analysts[0]?.id ?? null);
const analyst = computed(
    () => props.analysts.find((item) => item.id === analystId.value) ?? null,
);

const analystOptions = computed(() =>
    props.analysts.map((item) => ({ value: item.id, label: item.name })),
);

type DayDraft = { goal: string; net: string; available: string };

const week = reactive<Record<number, DayDraft>>({});

function scheduleOf(
    item: ControlDeskSettingsAnalyst,
    day: number,
): ControlDeskScheduleDay | null {
    const schedules = item.schedules as unknown;

    if (Array.isArray(schedules)) {
        const found = (
            schedules as (ControlDeskScheduleDay & { weekday?: number })[]
        ).find((entry, index) => (entry.weekday ?? index + 1) === day);

        return found ?? null;
    }

    const record = schedules as Record<string, ControlDeskScheduleDay> | null;

    return record?.[String(day)] ?? null;
}

function loadWeek(): void {
    for (const { day } of weekdays) {
        const schedule = analyst.value ? scheduleOf(analyst.value, day) : null;
        // Without a schedule the inputs start empty (the «0» is only a hint):
        // nothing is filled in for the person.
        week[day] = {
            goal: schedule ? String(schedule.goal) : '',
            net: schedule ? toHours(schedule.net_minutes) : '',
            available: schedule ? toHours(schedule.available_minutes) : '',
        };
    }
}

watch(analyst, loadWeek, { immediate: true });

const weekTotals = computed(() => {
    let goal = 0;
    let net = 0;
    let available = 0;

    for (const { day } of weekdays) {
        const draft = week[day];

        if (draft) {
            goal += toInt(draft.goal);
            net += toMinutes(draft.net);
            available += toMinutes(draft.available);
        }
    }

    return { goal, net: toHours(net), available: toHours(available) };
});

function copyMonday(): void {
    const monday = week[1];

    if (!monday) {
        return;
    }

    for (const day of [2, 3, 4, 5]) {
        week[day] = { ...monday };
    }
}

const savingWeek = ref(false);
const weekErrors = ref<Record<string, string>>({});

function saveWeek(): void {
    if (!analyst.value) {
        return;
    }

    savingWeek.value = true;
    weekErrors.value = {};
    router.put(
        scheduleUpdate.url(analyst.value.id),
        {
            schedules: Object.fromEntries(
                weekdays.map(({ day }) => [
                    String(day),
                    {
                        goal: toInt(week[day]?.goal ?? 0),
                        net_minutes: toMinutes(week[day]?.net ?? 0),
                        available_minutes: toMinutes(week[day]?.available ?? 0),
                    },
                ]),
            ),
        },
        {
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => {
                weekErrors.value = errors;
            },
            onFinish: () => {
                savingWeek.value = false;
            },
        },
    );
}

/* ---------- Day overrides (incidences) */

const overrideForm = useForm({
    date: '',
    goal: '',
    net_hours: '',
    available_hours: '',
    reason: '',
});

const reasonOptions = [
    'Vacaciones',
    'Permiso',
    'Falta',
    'Media jornada',
    'Incapacidad',
    'Capacitación',
    'Día festivo',
].map((value) => ({ value, label: value }));

function addOverride(): void {
    if (!analyst.value) {
        return;
    }

    const userId = analyst.value.id;
    overrideForm
        .transform((data) => ({
            user_id: userId,
            date: data.date,
            goal: data.goal === '' ? null : toInt(data.goal),
            net_minutes:
                data.net_hours === '' ? null : toMinutes(data.net_hours),
            available_minutes:
                data.available_hours === ''
                    ? null
                    : toMinutes(data.available_hours),
            reason: data.reason.trim() || null,
        }))
        .submit(overrideStore(), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => overrideForm.reset(),
        });
}

const removing = ref<ControlDeskDayOverride | null>(null);
const removingOpen = computed({
    get: () => removing.value !== null,
    set: (value: boolean) => {
        if (!value) {
            removing.value = null;
        }
    },
});
const deleting = ref(false);

function removeOverride(): void {
    if (!removing.value) {
        return;
    }

    deleting.value = true;
    router.visit(overrideDestroy(removing.value.id), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            removing.value = null;
        },
        onFinish: () => {
            deleting.value = false;
        },
    });
}

const overrides = computed(() =>
    [...(analyst.value?.overrides ?? [])].sort((a, b) =>
        a.date.localeCompare(b.date),
    ),
);

function overrideValue(minutes: number | null): string {
    return minutes === null ? 'De la jornada' : `${toHours(minutes)} h`;
}
</script>

<template>
    <Head title="Mesa de control · Metas y jornadas" />

    <div class="page-shell">
        <PageHeader
            help="mesa-de-control"
            title="Metas y jornadas"
            description="Metas diarias, horas netas y disponibles por analista, incidencias por día y los parámetros de servicio de Mesa de Control. Cada cambio queda registrado en la auditoría."
        />

        <!-- ============================== Schedules -->
        <FormSection
            title="Jornada y meta semanal"
            description="Por día de la semana: la meta de solicitudes, las horas netas de trabajo (base de la productividad) y las horas disponibles (capacidad). Un día en 0 no cuenta para la meta."
        >
            <div
                v-if="analysts.length === 0"
                class="text-sm text-muted-foreground"
            >
                No hay analistas en los departamentos de Mesa de Control.
            </div>
            <div v-else class="flex flex-col gap-4">
                <div class="flex flex-wrap items-end gap-3">
                    <FormField
                        id="schedule-analyst"
                        label="Analista"
                        class="min-w-0 basis-72"
                    >
                        <AppSelect
                            id="schedule-analyst"
                            v-model="analystId"
                            :options="analystOptions"
                            aria-label="Analista"
                        />
                    </FormField>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="copyMonday"
                    >
                        <CopyCheck class="size-4" aria-hidden="true" />
                        Copiar lunes a martes–viernes
                    </Button>
                </div>

                <!-- Desktop: grid of days -->
                <div class="hidden overflow-x-auto rounded-lg border md:block">
                    <table class="w-full text-sm">
                        <caption class="sr-only">
                            Jornada semanal de
                            {{
                                analyst?.name
                            }}
                        </caption>
                        <thead
                            class="bg-surface-sunken/70 text-xs text-muted-foreground"
                        >
                            <tr>
                                <th
                                    scope="col"
                                    class="px-3 py-2 text-left font-medium"
                                >
                                    Concepto
                                </th>
                                <th
                                    v-for="day in weekdays"
                                    :key="day.day"
                                    scope="col"
                                    class="px-1.5 py-2 text-center font-medium"
                                >
                                    <abbr
                                        :title="day.long"
                                        class="no-underline"
                                        >{{ day.short }}</abbr
                                    >
                                </th>
                                <th
                                    scope="col"
                                    class="px-3 py-2 text-right font-medium"
                                >
                                    Semana
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="border-t">
                                <th
                                    scope="row"
                                    class="px-3 py-2 text-left font-medium"
                                >
                                    Meta
                                    <span
                                        class="font-normal text-muted-foreground"
                                        >(solicitudes)</span
                                    >
                                </th>
                                <td
                                    v-for="day in weekdays"
                                    :key="day.day"
                                    class="px-1 py-1.5"
                                >
                                    <Input
                                        v-if="week[day.day]"
                                        v-model="week[day.day]!.goal"
                                        placeholder="0"
                                        type="number"
                                        min="0"
                                        max="999"
                                        inputmode="numeric"
                                        class="h-9 min-w-14 text-center tabular-nums"
                                        :aria-label="`Meta del ${day.long}`"
                                    />
                                </td>
                                <td
                                    class="px-3 py-2 text-right font-semibold tabular-nums"
                                >
                                    {{ weekTotals.goal }}
                                </td>
                            </tr>
                            <tr class="border-t">
                                <th
                                    scope="row"
                                    class="px-3 py-2 text-left font-medium"
                                >
                                    Horas netas
                                </th>
                                <td
                                    v-for="day in weekdays"
                                    :key="day.day"
                                    class="px-1 py-1.5"
                                >
                                    <Input
                                        v-if="week[day.day]"
                                        v-model="week[day.day]!.net"
                                        placeholder="0"
                                        type="number"
                                        min="0"
                                        max="24"
                                        step="0.25"
                                        inputmode="decimal"
                                        class="h-9 min-w-14 text-center tabular-nums"
                                        :aria-label="`Horas netas del ${day.long}`"
                                    />
                                </td>
                                <td
                                    class="px-3 py-2 text-right font-semibold tabular-nums"
                                >
                                    {{ weekTotals.net }} h
                                </td>
                            </tr>
                            <tr class="border-t">
                                <th
                                    scope="row"
                                    class="px-3 py-2 text-left font-medium"
                                >
                                    Horas disponibles
                                </th>
                                <td
                                    v-for="day in weekdays"
                                    :key="day.day"
                                    class="px-1 py-1.5"
                                >
                                    <Input
                                        v-if="week[day.day]"
                                        v-model="week[day.day]!.available"
                                        placeholder="0"
                                        type="number"
                                        min="0"
                                        step="0.25"
                                        inputmode="decimal"
                                        class="h-9 min-w-14 text-center tabular-nums"
                                        :aria-label="`Horas disponibles del ${day.long}`"
                                    />
                                </td>
                                <td
                                    class="px-3 py-2 text-right font-semibold tabular-nums"
                                >
                                    {{ weekTotals.available }} h
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Phone: one card per day -->
                <ul class="grid gap-2 md:hidden">
                    <li
                        v-for="day in weekdays"
                        :key="day.day"
                        class="rounded-lg border bg-card p-3"
                    >
                        <p class="mb-2 text-sm font-semibold">{{ day.long }}</p>
                        <div
                            v-if="week[day.day]"
                            class="grid grid-cols-3 gap-2"
                        >
                            <label
                                class="grid gap-1 text-xs text-muted-foreground"
                            >
                                Meta
                                <Input
                                    v-model="week[day.day]!.goal"
                                    placeholder="0"
                                    type="number"
                                    min="0"
                                    inputmode="numeric"
                                    class="h-10 text-center tabular-nums"
                                />
                            </label>
                            <label
                                class="grid gap-1 text-xs text-muted-foreground"
                            >
                                Horas netas
                                <Input
                                    v-model="week[day.day]!.net"
                                    placeholder="0"
                                    type="number"
                                    min="0"
                                    step="0.25"
                                    inputmode="decimal"
                                    class="h-10 text-center tabular-nums"
                                />
                            </label>
                            <label
                                class="grid gap-1 text-xs text-muted-foreground"
                            >
                                Disponibles
                                <Input
                                    v-model="week[day.day]!.available"
                                    placeholder="0"
                                    type="number"
                                    min="0"
                                    step="0.25"
                                    inputmode="decimal"
                                    class="h-10 text-center tabular-nums"
                                />
                            </label>
                        </div>
                    </li>
                    <li
                        class="flex justify-between rounded-lg bg-surface-sunken/70 px-3 py-2 text-xs tabular-nums"
                    >
                        <span>Semana</span>
                        <span class="font-semibold"
                            >Meta {{ weekTotals.goal }} · {{ weekTotals.net }} h
                            netas · {{ weekTotals.available }} h disp.</span
                        >
                    </li>
                </ul>

                <p
                    v-for="(message, key) in weekErrors"
                    :key="key"
                    class="text-sm text-destructive"
                >
                    {{ message }}
                </p>
            </div>
            <template v-if="analyst" #footer>
                <Button :loading="savingWeek" @click="saveWeek"
                    >Guardar jornada de {{ analyst.name }}</Button
                >
            </template>
        </FormSection>

        <!-- ============================== Overrides -->
        <FormSection
            v-if="analyst"
            :title="`Incidencias de ${analyst.name}`"
            description="Cambian la meta o las horas de un día concreto: vacaciones, permisos, faltas, medias jornadas. Un campo vacío toma el valor de la jornada."
        >
            <div class="flex flex-col gap-4">
                <form
                    class="grid gap-3 rounded-lg border border-dashed p-3 sm:grid-cols-2 lg:grid-cols-4 lg:items-end"
                    novalidate
                    @submit.prevent="addOverride"
                >
                    <FormField
                        id="override-date"
                        label="Fecha"
                        :error="overrideForm.errors.date"
                    >
                        <DatePicker
                            id="override-date"
                            v-model="overrideForm.date"
                            size="sm"
                        />
                    </FormField>
                    <FormField
                        id="override-goal"
                        label="Meta"
                        :error="overrideForm.errors.goal"
                    >
                        <Input
                            id="override-goal"
                            v-model="overrideForm.goal"
                            type="number"
                            min="0"
                            inputmode="numeric"
                            placeholder="—"
                            class="h-8"
                        />
                    </FormField>
                    <FormField
                        id="override-net"
                        label="Horas netas"
                        :error="
                            (overrideForm.errors as Record<string, string>)
                                .net_minutes
                        "
                    >
                        <Input
                            id="override-net"
                            v-model="overrideForm.net_hours"
                            type="number"
                            min="0"
                            step="0.25"
                            inputmode="decimal"
                            placeholder="—"
                            class="h-8"
                        />
                    </FormField>
                    <FormField
                        id="override-available"
                        label="Horas disp."
                        :error="
                            (overrideForm.errors as Record<string, string>)
                                .available_minutes
                        "
                    >
                        <Input
                            id="override-available"
                            v-model="overrideForm.available_hours"
                            type="number"
                            min="0"
                            step="0.25"
                            inputmode="decimal"
                            placeholder="—"
                            class="h-8"
                        />
                    </FormField>
                    <FormField
                        id="override-reason"
                        label="Motivo"
                        class="sm:col-span-2 lg:col-span-3"
                        :error="overrideForm.errors.reason"
                    >
                        <AppSelect
                            id="override-reason"
                            v-model="overrideForm.reason"
                            :options="reasonOptions"
                            placeholder="Elige un motivo"
                            size="sm"
                            aria-label="Motivo"
                        />
                    </FormField>
                    <Button
                        type="submit"
                        size="sm"
                        :loading="overrideForm.processing"
                        :disabled="overrideForm.date === ''"
                        class="sm:col-span-2 lg:col-span-1"
                    >
                        <Plus class="size-4" aria-hidden="true" />
                        Agregar
                    </Button>
                </form>

                <ul
                    v-if="overrides.length > 0"
                    class="divide-y rounded-lg border"
                >
                    <li
                        v-for="item in overrides"
                        :key="item.id"
                        class="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2.5 text-sm"
                    >
                        <span class="w-28 font-medium tabular-nums">{{
                            shortDate(item.date)
                        }}</span>
                        <span class="min-w-0 flex-1 truncate">{{
                            item.reason ?? 'Sin motivo'
                        }}</span>
                        <span
                            class="text-xs text-muted-foreground tabular-nums"
                        >
                            Meta {{ item.goal ?? 'de la jornada' }} · netas
                            {{ overrideValue(item.net_minutes) }} · disp.
                            {{ overrideValue(item.available_minutes) }}
                        </span>
                        <Button
                            variant="ghost"
                            size="icon"
                            class="size-8 text-muted-foreground hover:text-destructive pointer-coarse:size-10"
                            :aria-label="`Eliminar la incidencia del ${shortDate(item.date)}`"
                            @click="removing = item"
                        >
                            <Trash2 class="size-4" aria-hidden="true" />
                        </Button>
                    </li>
                </ul>
                <p
                    v-else
                    class="flex items-center gap-2 text-sm text-muted-foreground"
                >
                    <CalendarOff class="size-4" aria-hidden="true" />
                    Sin incidencias próximas.
                </p>
            </div>
        </FormSection>

        <!-- ============================== Settings -->
        <form novalidate @submit.prevent="saveSettings">
            <FormSection
                title="Parámetros de Mesa de Control"
                description="El SLA de cierre se mide sobre el Lead Time. La apertura diaria y los días de apertura dan el Takt Time del equipo."
            >
                <div class="grid gap-5">
                    <div class="field-grid [--col-min:16rem]">
                        <FormField
                            id="sla-minutes"
                            label="SLA de cierre (minutos)"
                            :error="settingsForm.errors.sla_minutes"
                            hint="Lead Time máximo para contar un cierre dentro del SLA."
                        >
                            <Input
                                id="sla-minutes"
                                v-model.number="settingsForm.sla_minutes"
                                type="number"
                                min="1"
                                max="10080"
                                inputmode="numeric"
                            />
                        </FormField>
                        <FormField
                            id="opening-minutes"
                            label="Minutos de apertura por día"
                            :error="settingsForm.errors.opening_minutes_per_day"
                            :hint="openingHint"
                        >
                            <Input
                                id="opening-minutes"
                                v-model.number="
                                    settingsForm.opening_minutes_per_day
                                "
                                type="number"
                                min="1"
                                max="1440"
                                inputmode="numeric"
                            />
                        </FormField>
                    </div>

                    <fieldset class="grid gap-2">
                        <legend class="mb-1 text-sm font-medium">
                            Días de apertura
                        </legend>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="day in weekdays"
                                :key="day.day"
                                type="button"
                                class="inline-flex h-9 min-w-12 items-center justify-center rounded-md border px-2.5 text-sm font-medium transition-colors duration-(--duration-fast) outline-none focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:h-11"
                                :class="
                                    settingsForm.opening_days.includes(day.day)
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'bg-card text-muted-foreground hover:bg-muted hover:text-foreground'
                                "
                                :aria-pressed="
                                    settingsForm.opening_days.includes(day.day)
                                "
                                :title="day.long"
                                @click="
                                    settingsForm.opening_days = toggleList(
                                        settingsForm.opening_days,
                                        day.day,
                                    )
                                "
                            >
                                {{ day.short }}
                            </button>
                        </div>
                        <p
                            v-if="settingsForm.errors.opening_days"
                            class="text-sm text-destructive"
                        >
                            {{ settingsForm.errors.opening_days }}
                        </p>
                    </fieldset>

                    <fieldset class="grid gap-2">
                        <legend class="mb-1 text-sm font-medium">
                            Departamentos de Mesa de Control
                        </legend>
                        <p class="-mt-1 text-xs text-muted-foreground">
                            Sus conversaciones son las solicitudes que se miden.
                            Sin ninguno elegido se toman todos.
                        </p>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="department in departments"
                                :key="department.id"
                                type="button"
                                class="inline-flex h-9 items-center gap-2 rounded-md border px-3 text-sm transition-colors duration-(--duration-fast) outline-none focus-visible:ring-2 focus-visible:ring-ring pointer-coarse:h-11"
                                :class="
                                    settingsForm.department_ids.includes(
                                        department.id,
                                    )
                                        ? 'border-[color-mix(in_oklch,var(--primary)_45%,var(--border))] bg-primary-soft font-medium text-primary-soft-foreground'
                                        : 'bg-card text-muted-foreground hover:bg-muted hover:text-foreground'
                                "
                                :aria-pressed="
                                    settingsForm.department_ids.includes(
                                        department.id,
                                    )
                                "
                                @click="
                                    settingsForm.department_ids = toggleList(
                                        settingsForm.department_ids,
                                        department.id,
                                    )
                                "
                            >
                                <span
                                    class="size-2.5 rounded-full"
                                    v-bind="
                                        colorPresentations(
                                            department.color as AppColor,
                                        ).dot
                                    "
                                    aria-hidden="true"
                                />
                                {{ department.name }}
                            </button>
                        </div>
                        <p
                            v-if="settingsForm.errors.department_ids"
                            class="text-sm text-destructive"
                        >
                            {{ settingsForm.errors.department_ids }}
                        </p>
                    </fieldset>
                </div>
                <template #footer>
                    <Button
                        type="submit"
                        :loading="settingsForm.processing"
                        :disabled="!settingsForm.isDirty"
                        >Guardar parámetros</Button
                    >
                </template>
            </FormSection>
        </form>

        <ConfirmDialog
            v-model:open="removingOpen"
            title="¿Eliminar esta incidencia?"
            description="El día volverá a tomar la meta y las horas de la jornada semanal."
            confirm-label="Eliminar"
            destructive
            :processing="deleting"
            @confirm="removeOverride"
        />
    </div>
</template>
