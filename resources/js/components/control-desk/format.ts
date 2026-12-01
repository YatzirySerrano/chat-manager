import type { ControlDeskMetric, ControlDeskReason } from '@/types';
import { platformTimezone } from '@/lib/format';

/**
 * Presentation of the «Mesa de Control» figures (es-MX). The server sends
 * full precision; these only round to show. A null figure reads «No aplica»
 * (zero denominator) or «No disponible» (missing data), never 0.
 */

const integer = new Intl.NumberFormat('es-MX', { maximumFractionDigits: 0 });
const twoDecimals = new Intl.NumberFormat('es-MX', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});
const upToTwo = new Intl.NumberFormat('es-MX', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const money = new Intl.NumberFormat('es-MX', {
    style: 'currency',
    currency: 'MXN',
    currencyDisplay: 'narrowSymbol',
    minimumFractionDigits: 0,
    maximumFractionDigits: 0,
});
const moneyCents = new Intl.NumberFormat('es-MX', {
    style: 'currency',
    currency: 'MXN',
    currencyDisplay: 'narrowSymbol',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

export function reasonLabel(reason: ControlDeskReason): string {
    return reason === 'not_applicable' ? 'No aplica' : 'No disponible';
}

export function reasonHint(reason: ControlDeskReason): string {
    return reason === 'not_applicable'
        ? 'No aplica: no hay base para calcularlo en este periodo (denominador cero).'
        : 'No disponible: faltan datos o marcas de tiempo para calcularlo.';
}

export function count(value: number): string {
    return integer.format(value);
}

/** «98.99 %»: up to two decimals, no trailing zeros beyond one («100 %», «62.2 %»). */
export function percent(value: number): string {
    return `${upToTwo.format(value)} %`;
}

/** «99.0%»: a fixed number of decimals, no space (compact cells and bars). */
export function percentFixed(value: number, digits = 1): string {
    return `${new Intl.NumberFormat('es-MX', {
        minimumFractionDigits: digits,
        maximumFractionDigits: digits,
    }).format(value)}%`;
}

/** «Lun 24» from a local YYYY-MM-DD date. */
export function shortDay(iso: string): string {
    const [year, month, day] = iso.split('-').map(Number);

    if (!year || !month || !day) {
        return iso;
    }

    const weekday = new Intl.DateTimeFormat('es-MX', {
        weekday: 'short',
        timeZone: 'UTC',
    })
        .format(new Date(Date.UTC(year, month - 1, day)))
        .replace('.', '');

    return `${weekday.charAt(0).toUpperCase()}${weekday.slice(1)} ${day}`;
}

/** «$719,200» (whole pesos unless there are cents). */
export function currency(value: number): string {
    return Number.isInteger(value)
        ? money.format(value)
        : moneyCents.format(value);
}

/** «$11,790.16» (always cents). */
export function currencyCents(value: number): string {
    return moneyCents.format(value);
}

export function decimal(value: number): string {
    return twoDecimals.format(value);
}

/** «32 min», «24.49 min», «11.2 min». */
export function minutes(value: number): string {
    return `${upToTwo.format(value)} min`;
}

export function hours(value: number): string {
    return `${upToTwo.format(value)} h`;
}

/** Signed gap: «+3», «−1», «0». */
export function signed(value: number): string {
    if (value > 0) {
        return `+${integer.format(value)}`;
    }

    if (value < 0) {
        return `−${integer.format(Math.abs(value))}`;
    }

    return '0';
}

export type MetricFormat =
    | 'percent'
    | 'decimal'
    | 'minutes'
    | 'hours'
    | 'currency'
    | 'currencyCents'
    | 'count';

export function formatValue(value: number, format: MetricFormat): string {
    switch (format) {
        case 'percent':
            return percent(value);
        case 'decimal':
            return decimal(value);
        case 'minutes':
            return minutes(value);
        case 'hours':
            return hours(value);
        case 'currency':
            return currency(value);
        case 'currencyCents':
            return currencyCents(value);
        default:
            return count(value);
    }
}

/** A metric as text: its formatted value or the reason it is missing. */
export function metricText(
    metric: ControlDeskMetric | null | undefined,
    format: MetricFormat,
): string {
    if (!metric || metric.value === null) {
        return reasonLabel(metric?.reason ?? 'not_available');
    }

    return formatValue(metric.value, format);
}

export type ComplianceTone = 'success' | 'warning' | 'destructive' | 'muted';

/** Compliance colors of the requirement: ≥ 100 green, 90–99.99 amber, < 90 red. */
export function complianceTone(
    value: number | null | undefined,
): ComplianceTone {
    if (value === null || value === undefined) {
        return 'muted';
    }

    if (value >= 100) {
        return 'success';
    }

    return value >= 90 ? 'warning' : 'destructive';
}

export const toneColor: Record<ComplianceTone, string> = {
    success: 'var(--success)',
    warning: 'var(--warning)',
    destructive: 'var(--destructive)',
    muted: 'var(--muted-foreground)',
};

export const toneText: Record<ComplianceTone, string> = {
    success: 'text-success',
    warning: 'text-warning',
    destructive: 'text-destructive',
    muted: 'text-muted-foreground',
};

/** Colors of the three outcomes (always shown with their label). */
export const outcomeColor = {
    approved: 'var(--success)',
    rejected: 'var(--destructive)',
    cancelled: 'var(--warning)',
} as const;

/** «lunes 24 de noviembre» from a local YYYY-MM-DD date. */
export function longDay(iso: string): string {
    const [year, month, day] = iso.split('-').map(Number);

    if (!year || !month || !day) {
        return iso;
    }

    return new Intl.DateTimeFormat('es-MX', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

/** «24 nov 2026» from a local YYYY-MM-DD date. */
export function shortDate(iso: string | null): string {
    if (!iso) {
        return '—';
    }

    const [year, month, day] = iso.slice(0, 10).split('-').map(Number);

    if (!year || !month || !day) {
        return iso;
    }

    return new Intl.DateTimeFormat('es-MX', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    })
        .format(new Date(Date.UTC(year, month - 1, day)))
        .replace(/\./g, '');
}

/** «Actualizado: 30 nov 2026, 10:42 (periodo en curso)». */
export function updatedText(period: {
    generated_at: string;
    open: boolean;
    timezone?: string;
}): string {
    const when = new Intl.DateTimeFormat('es-MX', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: period.timezone || platformZone(),
    }).format(new Date(period.generated_at));

    return `Actualizado: ${when}${period.open ? ' (avance al momento)' : ''}`;
}

function platformZone(): string | undefined {
    try {
        return platformTimezone();
    } catch {
        return undefined;
    }
}
