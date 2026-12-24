import { toast } from 'vue-sonner';
import { formatMoney, normalizeAmount } from '@/lib/outcomes';
import type {
    ConversationOutcomeValue,
    ConversationRequestField,
} from '@/types';

/**
 * «Datos de la solicitud»: the request data kept on the conversation. The
 * server reads it by itself from the field manager's message
 * (RequestFieldParser) and the analyst confirms or completes it in the
 * completion form («Solicitud completada», CompleteRequestPanel); the strip
 * under the chat header shows it and its pencil corrects it.
 */

/** Known labels offered by «Marcar como…» (RequestFieldCatalog). */
export const REQUEST_FIELD_LABELS = [
    'Cliente',
    'Grupo',
    'Sucursal',
    'Monto anterior',
    'Monto solicitado',
    'Ciclo',
    'Producto',
    'Giro de negocio',
    'Teléfono',
    'Día de pago',
    'Tipo',
    'Monto autorizado',
    'Desembolso',
    'Cantidad a pagar',
    'Plazo',
] as const;

/**
 * «Resolución»: the amounts of the authorization, typed inline in the
 * details panel and also taken from the authorization the team sends
 * (RequestResolutionCapture). Quick replies fill their lines from them.
 */
export const RESOLUTION_FIELDS = [
    { key: 'monto_autorizado', label: 'Monto autorizado' },
    { key: 'desembolso', label: 'Desembolso' },
    { key: 'cantidad_a_pagar', label: 'Cantidad a pagar' },
] as const;

export const RESOLUTION_KEYS: ReadonlySet<string> = new Set(
    RESOLUTION_FIELDS.map((field) => field.key),
);

export const REQUEST_FIELDS_MAX = 20;
export const REQUEST_FIELD_LABEL_MAX = 40;
export const REQUEST_FIELD_VALUE_MAX = 255;

/** A row of the edit dialog. */
export type RequestFieldRow = {
    id: number;
    selected: boolean;
    label: string;
    value: string;
    message_id: number | null;
};

export async function copyRequestField(
    field: Pick<ConversationRequestField, 'label' | 'value'>,
): Promise<void> {
    try {
        await navigator.clipboard.writeText(field.value);
        toast.success(`${field.label} copiado`);
    } catch {
        toast.error(
            'No se pudo copiar. Selecciona el texto y cópialo con Ctrl+C.',
        );
    }
}

/** Request fields that hold an amount of money (QuickReplyRenderer). */
export const MONEY_FIELD_KEYS: ReadonlySet<string> = new Set([
    'monto_solicitado',
    'monto_anterior',
    'monto_autorizado',
    'desembolso',
    'cantidad_a_pagar',
]);

/**
 * A field value as shown: amounts with the sign and thousands separators
 * («3000» → «$3,000»); the stored value is not changed.
 */
export function displayRequestFieldValue(
    field: Pick<ConversationRequestField, 'key' | 'value'>,
): string {
    if (!MONEY_FIELD_KEYS.has(field.key)) {
        return field.value;
    }

    const amount = normalizeAmount(field.value);

    return amount ? formatMoney(amount) : field.value;
}

/**
 * «Tipo» of a credit request, offered by the forms (as
 * RequestFieldCatalog::offeredTypes()). «Renovación» is no longer offered;
 * a request that already has it keeps it.
 */
export const REQUEST_TYPE_OPTIONS = [
    'Nuevo',
    'Reactivación',
    'Refinanciamiento',
    'Adicional',
    'Reestructura',
] as const;

/**
 * An amount as it is typed: only digits, separators and the decimal point
 * stay, so a letter never gets into it («3,0a0» → «3,00»).
 */
export function amountTyped(input: string): string {
    return input.replace(/[^\d.,]/g, '');
}

/**
 * The amount typed in an input, its letters dropped from the input itself
 * too (the model may not change, so the field is corrected here).
 */
export function amountFromInput(event: Event): string {
    const input = event.target as HTMLInputElement;
    const clean = amountTyped(input.value);

    if (input.value !== clean) {
        input.value = clean;
    }

    return clean;
}

/**
 * Whether a «Tipo» is a restructuring («Reestructura», «restructuración»):
 * it has no product nor requested amount, and no amount is authorized.
 */
export function isRestructureType(type: string): boolean {
    return /^re?e?structura/.test(
        type
            .normalize('NFD')
            .replace(/\p{Diacritic}/gu, '')
            .toLowerCase()
            .trim(),
    );
}

/** The value of a kept field by its key ('' when there is none). */
export function requestFieldValue(
    fields: ConversationRequestField[] | undefined,
    key: string,
): string {
    return fields?.find((field) => field.key === key)?.value.trim() ?? '';
}

/**
 * An amount as shown in a money input: a valid one with thousands
 * separators and no sign («$3000» → «3,000»), anything else as typed so the
 * person sees what to fix.
 */
export function amountInputValue(input: string): string {
    const amount = normalizeAmount(input);

    if (!amount) {
        return input.trim();
    }

    return Number(amount).toLocaleString('es-MX', {
        maximumFractionDigits: 2,
    });
}

/** The request data confirmed when completing (CompleteRequestPanel). */
export type CompletedRequestFields = {
    cliente: string;
    /** The group of a group credit, kept as it came. */
    grupo?: string;
    sucursal: string;
    producto: string;
    tipo: string;
    monto_solicitado: string;
    /* What was resolved, as the requests sheet records it. */
    desembolso?: string;
    cantidad_a_pagar?: string;
    /** «SI», «NO», «RETRO» or «NA» (a restructuring). */
    video_desembolso?: string;
    observaciones?: string;
    telefono?: string;
};

/** «STATUS DE VIDEO DESEMBOLSO» of the requests sheet. */
export const VIDEO_OPTIONS = ['SI', 'NO', 'RETRO', 'NA'] as const;

/** What «Solicitud completada» sends besides `completed` and `farewell`. */
export type CompleteRequestPayload = {
    outcome: ConversationOutcomeValue | null;
    outcome_amount: string | null;
    /** «¿Fue reproceso?»: 0 for «No», otherwise how many times. */
    feedback_count?: number;
    form_version?: number;
    request_fields?: CompletedRequestFields;
    /** «Mensaje al asesor»: sent before completing, once (`message_reference`). */
    advisor_message?: string;
    message_reference?: string;
};
