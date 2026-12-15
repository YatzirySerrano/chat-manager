import { buscar, unidad } from '@/routes/politicas';
import type { RespuestaBusqueda, UnidadPoliticas } from '@/lib/policies';

/**
 * On-demand reads of «Consultar políticas MR LANA» (JSON, same session as the page). Chapters
 * already read stay in memory for the whole visit (module scope: they survive Back/Forward, which
 * remounts the page). Errors carry a short Spanish message; an aborted request is `AbortError`.
 */
const unidades = new Map<string, UnidadPoliticas>();

export class ErrorPoliticas extends Error {
    constructor(
        message: string,
        readonly estado: number,
    ) {
        super(message);
    }
}

async function leer<T>(url: string, signal?: AbortSignal): Promise<T> {
    const r = await fetch(url, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        signal,
    });
    if (!r.ok) {
        const mensaje =
            r.status === 404
                ? 'Esta sección ya no existe en el documento.'
                : r.status === 401 || r.status === 419
                  ? 'Tu sesión terminó. Vuelve a iniciar sesión.'
                  : r.status === 429
                    ? 'Demasiadas consultas seguidas. Espera un momento.'
                    : 'No se pudo consultar el documento. Inténtalo de nuevo.';
        throw new ErrorPoliticas(mensaje, r.status);
    }

    return (await r.json()) as T;
}

export const unidadEnCache = (clave: string): UnidadPoliticas | null =>
    unidades.get(clave) ?? null;

export async function cargarUnidad(
    clave: string,
    signal?: AbortSignal,
): Promise<UnidadPoliticas> {
    const guardada = unidades.get(clave);
    if (guardada) {
        return guardada;
    }
    const datos = await leer<UnidadPoliticas>(unidad.url(clave), signal);
    unidades.set(clave, datos);

    return datos;
}

export type FiltrosBusqueda = {
    q: string;
    categoria: string;
    producto: string;
    seccion: string;
};

export function buscarPoliticas(
    filtros: FiltrosBusqueda,
    pagina: number,
    signal?: AbortSignal,
): Promise<RespuestaBusqueda> {
    const query: Record<string, string | number> = { pagina };
    for (const [k, v] of Object.entries(filtros)) {
        if (v.trim() !== '') {
            query[k] = v.trim();
        }
    }

    return leer<RespuestaBusqueda>(buscar.url({ query }), signal);
}

export const esCancelacion = (e: unknown): boolean =>
    e instanceof DOMException && e.name === 'AbortError';
