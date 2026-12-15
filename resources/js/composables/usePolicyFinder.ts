import { computed, ref, shallowRef } from 'vue';
import {
    agregarReciente,
    normalizar,
    productosDelIndice,
} from '@/lib/policies';
import type {
    DocumentoPoliticas,
    ResultadoBusqueda,
    SeccionIndice,
    UnidadPoliticas,
} from '@/lib/policies';
import {
    buscarPoliticas,
    cargarUnidad,
    ErrorPoliticas,
    esCancelacion,
} from '@/lib/policiesApi';
import { index as indiceRuta } from '@/routes/politicas';

/**
 * Floating policy finder: one panel for the whole tab, opened from the button on every screen
 * (or Alt+P). State lives at module scope, so the search, its results and the chapter being read
 * survive navigating between screens (the layout remounts) and closing / reopening the panel.
 */

const DEBOUNCE_MS = 220;
const RECENT_KEY = 'chatmanager.politicas.recientes';

const open = ref(false);
const expanded = ref(false);

const documento = shallowRef<DocumentoPoliticas | null>(null);
const indice = shallowRef<SeccionIndice[]>([]);
const indexState = ref<'idle' | 'loading' | 'ready' | 'error'>('idle');

const query = ref('');
const producto = ref('');
const resultados = shallowRef<ResultadoBusqueda[]>([]);
const total = ref(0);
const pagina = ref(1);
const terminos = ref<string[]>([]);
const buscando = ref(false);
const cargandoMas = ref(false);
const buscado = ref(false);
const error = ref<string | null>(null);

const lectura = shallowRef<UnidadPoliticas | null>(null);
const resaltado = ref<string | null>(null);
const cargandoUnidad = ref(false);

const recientes = ref<string[]>(leerRecientes());

let timer: ReturnType<typeof setTimeout> | undefined;
let controller: AbortController | null = null;
let unidadController: AbortController | null = null;

function leerRecientes(): string[] {
    try {
        const v = JSON.parse(
            window.localStorage.getItem(RECENT_KEY) ?? '[]',
        ) as unknown;

        return Array.isArray(v)
            ? v.filter((x): x is string => typeof x === 'string').slice(0, 6)
            : [];
    } catch {
        return [];
    }
}

function recordar(consulta: string): void {
    recientes.value = agregarReciente(recientes.value, consulta, 6);
    try {
        window.localStorage.setItem(
            RECENT_KEY,
            JSON.stringify(recientes.value),
        );
    } catch {
        // Private mode or full storage: recents are a convenience only.
    }
}

const mensaje = (e: unknown): string =>
    e instanceof ErrorPoliticas
        ? e.message
        : 'No se pudo consultar el documento. Revisa tu conexión.';

async function cargarIndice(): Promise<void> {
    if (indexState.value === 'loading' || indexState.value === 'ready') {
        return;
    }
    indexState.value = 'loading';
    try {
        const r = await fetch(indiceRuta.url(), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        if (!r.ok) {
            throw new Error(String(r.status));
        }
        const datos = (await r.json()) as {
            documento: DocumentoPoliticas | null;
            indice: SeccionIndice[];
        };
        documento.value = datos.documento;
        indice.value = datos.indice;
        indexState.value = 'ready';
    } catch {
        indexState.value = 'error';
    }
}

async function buscar(nuevaPagina = 1): Promise<void> {
    clearTimeout(timer);
    controller?.abort();
    const q = query.value.trim();
    if (q === '' && producto.value === '') {
        resultados.value = [];
        total.value = 0;
        terminos.value = [];
        buscado.value = false;
        buscando.value = false;
        error.value = null;

        return;
    }
    controller = new AbortController();
    const signal = controller.signal;
    if (nuevaPagina === 1) {
        buscando.value = true;
    } else {
        cargandoMas.value = true;
    }
    try {
        const r = await buscarPoliticas(
            { q, categoria: '', producto: producto.value, seccion: '' },
            nuevaPagina,
            signal,
        );
        resultados.value =
            nuevaPagina === 1
                ? r.resultados
                : [...resultados.value, ...r.resultados];
        total.value = r.total;
        pagina.value = r.pagina;
        terminos.value = r.terminos;
        buscado.value = true;
        error.value = null;
    } catch (e) {
        if (!esCancelacion(e)) {
            error.value = mensaje(e);
        }
    } finally {
        if (!signal.aborted) {
            buscando.value = false;
            cargandoMas.value = false;
        }
    }
}

/** Live filter: every keystroke restarts a short wait, then searches. */
function programarBusqueda(): void {
    clearTimeout(timer);
    if (query.value.trim() === '' && producto.value === '') {
        void buscar(1);

        return;
    }
    buscando.value = true;
    timer = setTimeout(() => void buscar(1), DEBOUNCE_MS);
}

async function abrirUnidad(
    clave: string,
    bloque: string | null = null,
): Promise<void> {
    unidadController?.abort();
    unidadController = new AbortController();
    cargandoUnidad.value = true;
    error.value = null;
    try {
        lectura.value = await cargarUnidad(clave, unidadController.signal);
        resaltado.value = bloque;
        if (query.value.trim() !== '') {
            recordar(query.value);
        }
    } catch (e) {
        if (!esCancelacion(e)) {
            error.value = mensaje(e);
        }
    } finally {
        cargandoUnidad.value = false;
    }
}

function volver(): void {
    lectura.value = null;
    resaltado.value = null;
}

function limpiar(): void {
    query.value = '';
    producto.value = '';
    void buscar(1);
}

const hayMas = computed(() => resultados.value.length < total.value);
const productos = computed(() => productosDelIndice(indice.value));
const capitulos = computed(() => indice.value.filter((s) => s.nivel === 1));

/** First block of a section inside the chapter being read (to scroll to it from the index). */
function primerBloqueDe(seccion: string): string | null {
    return (
        lectura.value?.bloques.find((b) => b.seccion === seccion)?.clave ?? null
    );
}

export function usePolicyFinder() {
    return {
        open,
        expanded,
        documento,
        indice,
        indexState,
        query,
        producto,
        resultados,
        total,
        pagina,
        terminos,
        buscando,
        cargandoMas,
        buscado,
        error,
        lectura,
        resaltado,
        cargandoUnidad,
        recientes,
        hayMas,
        productos,
        capitulos,
        cargarIndice,
        buscar,
        programarBusqueda,
        abrirUnidad,
        volver,
        limpiar,
        primerBloqueDe,
        normalizar,
        toggle: () => (open.value = !open.value),
        show: () => (open.value = true),
        close: () => (open.value = false),
    };
}
