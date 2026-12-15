<script setup lang="ts">
import {
    ArrowLeft,
    ArrowRight,
    ChevronRight,
    Clock,
    FileSearch,
    Maximize2,
    Minimize2,
    ScrollText,
    Search,
    SearchX,
    X,
} from '@lucide/vue';
import { onKeyStroke, useMediaQuery } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import PolicyBlock from '@/components/policies/PolicyBlock.vue';
import PolicyRichText from '@/components/policies/PolicyRichText.vue';
import { Spinner } from '@/components/ui/spinner';
import { useDockedComposer } from '@/composables/useDockedComposer';
import { usePolicyFinder } from '@/composables/usePolicyFinder';
import {
    etiquetaCategoria,
    etiquetaPaginas,
    normalizar,
    referencia,
    textoPlano,
} from '@/lib/policies';
import type { BloquePolitica, SeccionIndice } from '@/lib/policies';

/**
 * Floating policy finder panel. Non-modal on purpose: the conversations behind it stay usable
 * (an operator keeps typing to the customer while reading a policy). Type and it filters live;
 * a result opens its chapter at that block, with «Copiar texto» / «Copiar referencia» to paste
 * into the chat. Escape goes back, then closes. It sits above the floating buttons, or above the
 * docked composer of an open chat, never over the send button.
 */
const f = usePolicyFinder();
const { clearance, docked } = useDockedComposer();
const narrow = useMediaQuery('(max-width: 639px)');

const input = ref<HTMLInputElement | null>(null);
const scroller = ref<HTMLElement | null>(null);
const panel = ref<HTMLElement | null>(null);
const abiertos = ref<Set<string>>(new Set());

const panelStyle = computed(() => {
    if (narrow.value) {
        return {};
    }
    const bottom = docked.value
        ? Math.max(16, clearance.value)
        : Math.max(16, clearance.value) + 48 + 12;

    return { bottom: `calc(${bottom}px + env(safe-area-inset-bottom))` };
});

const hijos = computed(() => {
    const mapa = new Map<string, SeccionIndice[]>();
    for (const s of f.indice.value) {
        if (s.padre && s.nivel === 2) {
            mapa.set(s.padre, [...(mapa.get(s.padre) ?? []), s]);
        }
    }

    return mapa;
});

const porClave = computed(
    () => new Map(f.indice.value.map((s) => [s.clave, s])),
);

/* ---------- Open / close, focus and the Alt+P shortcut ---------- */

watch(
    f.open,
    async (abierto) => {
        if (!abierto) {
            return;
        }
        void f.cargarIndice();
        await nextTick();
        if (!f.lectura.value) {
            input.value?.focus();
            input.value?.select();
        }
    },
    { immediate: true },
);

onKeyStroke(
    (e) => e.altKey && !e.ctrlKey && !e.metaKey && e.code === 'KeyP',
    (e) => {
        e.preventDefault();
        f.toggle();
    },
);

onKeyStroke('Escape', (e) => {
    if (!f.open.value || !panel.value?.contains(document.activeElement)) {
        return;
    }
    e.preventDefault();
    if (f.lectura.value) {
        volver();
    } else if (f.query.value !== '') {
        f.limpiar();
    } else {
        f.close();
    }
});

/* ---------- Search ---------- */

function alEscribir(): void {
    if (f.lectura.value) {
        f.volver();
    }
    f.programarBusqueda();
}

function elegirProducto(p: string): void {
    f.producto.value = f.producto.value === p ? '' : p;
    void f.buscar(1);
}

function usarReciente(q: string): void {
    f.query.value = q;
    void f.buscar(1);
    input.value?.focus();
}

/** Enter opens the first result: the fastest path for someone in a hurry. */
function alEnter(): void {
    const primero = f.resultados.value[0];
    if (primero) {
        void abrirResultado(primero.unidad, primero.clave);
    }
}

/* ---------- Reading ---------- */

async function abrirResultado(
    unidad: string,
    bloque: string | null,
    seccion: string | null = null,
): Promise<void> {
    await f.abrirUnidad(unidad, bloque);
    if (!bloque && seccion && seccion !== unidad) {
        f.resaltado.value = f.primerBloqueDe(seccion);
    }
    await nextTick();
    const destino = f.resaltado.value
        ? scroller.value?.querySelector<HTMLElement>(
              `#b-${CSS.escape(f.resaltado.value)}`,
          )
        : null;
    if (destino) {
        destino.scrollIntoView({ block: 'center' });
    } else {
        scroller.value?.scrollTo({ top: 0 });
    }
}

function volver(): void {
    f.volver();
    void nextTick(() => input.value?.focus());
}

function alternarCapitulo(s: SeccionIndice): void {
    const sub = hijos.value.get(s.clave) ?? [];
    if (sub.length === 0) {
        void abrirResultado(s.unidad, null, s.clave);

        return;
    }
    const nuevo = new Set(abiertos.value);
    if (nuevo.has(s.clave)) {
        nuevo.delete(s.clave);
    } else {
        nuevo.add(s.clave);
    }
    abiertos.value = nuevo;
}

/** The first heading repeats the chapter title: it is not shown twice. */
const bloquesLectura = computed(() => {
    const u = f.lectura.value;
    if (!u) {
        return [];
    }
    const [primero, ...resto] = u.bloques;
    if (
        primero &&
        primero.tipo === 'encabezado' &&
        primero.seccion === u.clave &&
        normalizar(textoPlano(primero.texto)) === normalizar(u.titulo)
    ) {
        return resto;
    }

    return u.bloques;
});

function referenciaDe(b: BloquePolitica): string {
    const u = f.lectura.value!;
    const ruta = [...u.ruta.map((r) => r.titulo), u.titulo];
    const seccion =
        b.seccion !== u.clave ? porClave.value.get(b.seccion)?.titulo : null;

    return referencia(
        f.documento.value,
        seccion ? [...ruta, seccion] : ruta,
        b.pagina_inicio,
        b.pagina_fin,
    );
}

const tipo: Record<string, string> = {
    encabezado: 'Título',
    parrafo: 'Párrafo',
    lista: 'Lista',
    tabla: 'Tabla',
    imagen: 'Imagen',
};
</script>

<template>
    <Transition
        enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
        enter-from-class="translate-y-3 scale-[0.98] opacity-0"
        leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
        leave-to-class="translate-y-2 scale-[0.98] opacity-0"
    >
        <section
            v-if="f.open.value"
            id="policy-finder"
            ref="panel"
            role="dialog"
            aria-modal="false"
            aria-labelledby="policy-finder-title"
            data-tour-layer
            class="fixed inset-2 z-50 flex origin-bottom-right flex-col overflow-hidden rounded-2xl border bg-popover text-popover-foreground shadow-popover sm:inset-auto sm:top-[4.5rem] sm:right-[max(1rem,env(safe-area-inset-right))] sm:transition-[width] sm:duration-(--duration-base) sm:ease-standard print:hidden"
            :class="
                f.expanded.value
                    ? 'sm:w-[min(46rem,calc(100vw-2rem))]'
                    : 'sm:w-[min(27rem,calc(100vw-2rem))]'
            "
            :style="panelStyle"
        >
            <!-- Header -->
            <header
                class="relative flex items-center gap-2.5 border-b bg-gradient-to-b from-primary-soft/60 to-transparent px-4 pt-3.5 pb-3"
            >
                <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-foreground text-background shadow-card dark:bg-primary dark:text-primary-foreground"
                    aria-hidden="true"
                >
                    <ScrollText class="size-[18px]" />
                </span>
                <div class="min-w-0 flex-1">
                    <h2
                        id="policy-finder-title"
                        class="truncate text-sm leading-tight font-semibold"
                    >
                        Políticas MR LANA
                    </h2>
                    <p class="truncate text-xs text-muted-foreground">
                        <template v-if="f.documento.value">
                            Edición {{ f.documento.value.edicion }} ·
                            {{ f.documento.value.paginas }} páginas
                        </template>
                        <template v-else>Consulta rápida</template>
                    </p>
                </div>
                <button
                    type="button"
                    class="hidden size-8 items-center justify-center rounded-lg text-muted-foreground transition-colors outline-none hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring sm:inline-flex"
                    :aria-label="
                        f.expanded.value
                            ? 'Hacer el panel angosto'
                            : 'Ampliar el panel'
                    "
                    :title="f.expanded.value ? 'Angosto' : 'Ampliar'"
                    @click="f.expanded.value = !f.expanded.value"
                >
                    <Minimize2 v-if="f.expanded.value" class="size-4" />
                    <Maximize2 v-else class="size-4" />
                </button>
                <button
                    type="button"
                    class="inline-flex size-8 items-center justify-center rounded-lg text-muted-foreground transition-colors outline-none hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                    aria-label="Cerrar el buscador de políticas"
                    title="Cerrar (Esc)"
                    @click="f.close()"
                >
                    <X class="size-4" />
                </button>
            </header>

            <!-- Search box: always at hand, also while reading -->
            <div class="space-y-2 border-b px-4 py-3">
                <label class="relative block">
                    <span class="sr-only">Buscar en las políticas</span>
                    <Search
                        class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <input
                        ref="input"
                        v-model="f.query.value"
                        type="search"
                        autocomplete="off"
                        spellcheck="false"
                        maxlength="120"
                        placeholder="Aval, 2.5, mora, reestructura…"
                        class="h-10 w-full rounded-xl border bg-background pr-9 pl-9 text-sm shadow-card transition-[border-color,box-shadow] outline-none placeholder:text-muted-foreground/80 focus:border-primary/50 focus:ring-[3px] focus:ring-ring/30 [&::-webkit-search-cancel-button]:hidden"
                        @input="alEscribir"
                        @keydown.enter.prevent="alEnter"
                    />
                    <span
                        class="absolute top-1/2 right-2.5 flex -translate-y-1/2 items-center"
                    >
                        <Spinner
                            v-if="f.buscando.value"
                            class="size-4 text-muted-foreground"
                        />
                        <button
                            v-else-if="f.query.value"
                            type="button"
                            class="inline-flex size-6 items-center justify-center rounded-md text-muted-foreground hover:bg-accent hover:text-foreground"
                            aria-label="Borrar la búsqueda"
                            @click="
                                f.limpiar();
                                input?.focus();
                            "
                        >
                            <X class="size-3.5" />
                        </button>
                    </span>
                </label>
                <div
                    v-if="f.productos.value.length && !f.lectura.value"
                    class="flex flex-wrap items-center gap-1.5"
                    role="group"
                    aria-label="Filtrar por producto"
                >
                    <button
                        v-for="p in f.productos.value"
                        :key="p"
                        type="button"
                        class="h-7 rounded-full border px-2.5 text-xs font-medium transition-colors outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        :class="
                            f.producto.value === p
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'bg-card text-muted-foreground hover:border-primary/40 hover:text-foreground'
                        "
                        :aria-pressed="f.producto.value === p"
                        @click="elegirProducto(p)"
                    >
                        {{ p }}
                    </button>
                </div>
            </div>

            <!-- Body -->
            <div
                ref="scroller"
                class="min-h-0 flex-1 overflow-y-auto overscroll-contain"
            >
                <p
                    v-if="f.error.value"
                    class="m-4 rounded-lg border border-destructive/30 bg-destructive-soft px-3 py-2 text-sm text-destructive-soft-foreground"
                    role="alert"
                >
                    {{ f.error.value }}
                </p>

                <!-- Reading a chapter -->
                <article v-if="f.lectura.value" class="px-4 pt-3 pb-6">
                    <button
                        type="button"
                        class="mb-2 -ml-1.5 inline-flex items-center gap-1 rounded-md px-1.5 py-1 text-xs font-medium text-primary outline-none hover:bg-primary-soft focus-visible:ring-2 focus-visible:ring-ring"
                        @click="volver"
                    >
                        <ArrowLeft class="size-3.5" aria-hidden="true" />
                        {{
                            f.buscado.value
                                ? 'Volver a los resultados'
                                : 'Volver'
                        }}
                    </button>
                    <p
                        v-if="f.lectura.value.ruta.length"
                        class="truncate text-xs text-muted-foreground"
                    >
                        {{
                            f.lectura.value.ruta
                                .map((r) => r.titulo)
                                .join(' › ')
                        }}
                    </p>
                    <h3
                        class="mt-0.5 text-lg leading-snug font-bold tracking-tight"
                    >
                        {{ textoPlano(f.lectura.value.titulo) }}
                    </h3>
                    <p class="mt-1 mb-3 flex flex-wrap gap-1.5 text-xs">
                        <span
                            v-if="f.lectura.value.producto"
                            class="rounded-full bg-primary-soft px-2 py-0.5 font-semibold text-primary-soft-foreground"
                            >Producto {{ f.lectura.value.producto }}</span
                        >
                        <span
                            class="rounded-full bg-muted px-2 py-0.5 text-muted-foreground tabular-nums"
                            >{{
                                etiquetaPaginas(
                                    f.lectura.value.pagina_inicio,
                                    f.lectura.value.pagina_fin,
                                )
                            }}</span
                        >
                    </p>
                    <div class="space-y-2.5">
                        <PolicyBlock
                            v-for="b in bloquesLectura"
                            :key="b.clave"
                            :bloque="b"
                            :terminos="f.terminos.value"
                            :referencia="referenciaDe(b)"
                            :resaltado="b.clave === f.resaltado.value"
                        />
                    </div>
                    <nav
                        class="mt-6 grid grid-cols-2 gap-2 border-t pt-3"
                        aria-label="Capítulos vecinos"
                    >
                        <button
                            v-if="f.lectura.value.anterior"
                            type="button"
                            class="flex min-w-0 flex-col items-start rounded-lg border px-3 py-2 text-left text-xs hover:border-primary/40 hover:bg-primary-soft/50"
                            @click="
                                abrirResultado(
                                    f.lectura.value.anterior.clave,
                                    null,
                                )
                            "
                        >
                            <span
                                class="inline-flex items-center gap-1 text-muted-foreground"
                                ><ArrowLeft class="size-3" /> Anterior</span
                            >
                            <span class="w-full truncate font-medium">{{
                                textoPlano(f.lectura.value.anterior.titulo)
                            }}</span>
                        </button>
                        <span v-else />
                        <button
                            v-if="f.lectura.value.siguiente"
                            type="button"
                            class="flex min-w-0 flex-col items-end rounded-lg border px-3 py-2 text-right text-xs hover:border-primary/40 hover:bg-primary-soft/50"
                            @click="
                                abrirResultado(
                                    f.lectura.value.siguiente.clave,
                                    null,
                                )
                            "
                        >
                            <span
                                class="inline-flex items-center gap-1 text-muted-foreground"
                                >Siguiente <ArrowRight class="size-3"
                            /></span>
                            <span class="w-full truncate font-medium">{{
                                textoPlano(f.lectura.value.siguiente.titulo)
                            }}</span>
                        </button>
                    </nav>
                </article>

                <div
                    v-else-if="f.cargandoUnidad.value"
                    class="flex items-center justify-center gap-2 py-16 text-sm text-muted-foreground"
                >
                    <Spinner class="size-4" /> Abriendo…
                </div>

                <!-- First search on its way: placeholders, not the chapter list (a click there
                     would open a chapter the person did not ask for) -->
                <div
                    v-else-if="f.buscando.value && !f.buscado.value"
                    class="space-y-1.5 px-3 pt-2.5 pb-4"
                    role="status"
                    aria-label="Buscando en las políticas"
                >
                    <div class="h-4 w-32 animate-pulse rounded bg-muted" />
                    <div
                        v-for="i in 4"
                        :key="i"
                        class="flex gap-2.5 rounded-xl p-2.5"
                    >
                        <div
                            class="size-7 shrink-0 animate-pulse rounded-lg bg-muted"
                        />
                        <div class="flex-1 space-y-1.5">
                            <div
                                class="h-3.5 w-2/3 animate-pulse rounded bg-muted"
                            />
                            <div
                                class="h-3 w-full animate-pulse rounded bg-muted"
                            />
                            <div
                                class="h-3 w-1/3 animate-pulse rounded bg-muted"
                            />
                        </div>
                    </div>
                </div>

                <!-- Results -->
                <section
                    v-else-if="f.buscado.value"
                    class="px-3 pt-2.5 pb-4"
                    aria-live="polite"
                >
                    <p class="px-1 pb-2 text-xs text-muted-foreground">
                        <span
                            class="font-semibold text-foreground tabular-nums"
                            >{{ f.total.value.toLocaleString('es-MX') }}</span
                        >
                        {{
                            f.total.value === 1
                                ? 'coincidencia'
                                : 'coincidencias'
                        }}
                        <template v-if="f.total.value > 0">
                            · Enter abre la primera</template
                        >
                    </p>

                    <div
                        v-if="f.total.value === 0"
                        class="flex flex-col items-center px-6 py-10 text-center"
                    >
                        <span
                            class="mb-3 flex size-11 items-center justify-center rounded-2xl bg-muted text-muted-foreground"
                        >
                            <SearchX class="size-5" aria-hidden="true" />
                        </span>
                        <p class="text-sm font-semibold">Sin coincidencias</p>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Prueba con menos palabras
                            <template v-if="f.producto.value">
                                o quita el filtro
                                {{ f.producto.value }}</template
                            >.
                        </p>
                    </div>

                    <ul v-else class="space-y-1.5">
                        <li v-for="r in f.resultados.value" :key="r.clave">
                            <button
                                type="button"
                                class="group flex w-full min-w-0 items-start gap-2.5 rounded-xl border border-transparent p-2.5 text-left transition-colors outline-none hover:border-border hover:bg-accent/60 focus-visible:border-primary/40 focus-visible:bg-accent/60 focus-visible:ring-2 focus-visible:ring-ring/40"
                                @click="abrirResultado(r.unidad, r.clave)"
                            >
                                <span
                                    class="mt-0.5 flex size-7 shrink-0 items-center justify-center rounded-lg bg-primary-soft text-primary"
                                    aria-hidden="true"
                                >
                                    <FileSearch class="size-3.5" />
                                </span>
                                <span class="min-w-0 flex-1 space-y-1">
                                    <span
                                        class="flex flex-wrap items-center gap-x-1.5 gap-y-0.5"
                                    >
                                        <span
                                            class="text-[0.8125rem] leading-tight font-semibold"
                                            >{{
                                                textoPlano(
                                                    r.unidad_titulo ??
                                                        'Sin capítulo',
                                                )
                                            }}</span
                                        >
                                        <span
                                            v-if="r.numero"
                                            class="rounded-full bg-muted px-1.5 text-[0.6875rem] font-semibold tabular-nums"
                                            >{{ r.numero }}</span
                                        >
                                        <span
                                            v-if="r.producto"
                                            class="rounded-full bg-primary-soft px-1.5 text-[0.6875rem] font-semibold text-primary-soft-foreground"
                                            >{{ r.producto }}</span
                                        >
                                    </span>
                                    <span
                                        class="line-clamp-3 block text-xs leading-relaxed break-words text-foreground/80"
                                    >
                                        <PolicyRichText
                                            :texto="r.fragmento"
                                            :terminos="f.terminos.value"
                                        />
                                    </span>
                                    <span
                                        class="block truncate text-[0.6875rem] text-muted-foreground"
                                    >
                                        {{ tipo[r.tipo] ?? r.tipo }} ·
                                        {{
                                            etiquetaPaginas(
                                                r.pagina_inicio,
                                                r.pagina_fin,
                                            )
                                        }}
                                        <template
                                            v-if="
                                                r.seccion_titulo &&
                                                r.seccion_titulo !==
                                                    r.unidad_titulo
                                            "
                                        >
                                            ·
                                            {{
                                                textoPlano(r.seccion_titulo)
                                            }}</template
                                        >
                                    </span>
                                </span>
                                <ChevronRight
                                    class="mt-1 size-4 shrink-0 text-muted-foreground opacity-0 transition-[opacity,transform] group-hover:translate-x-0.5 group-hover:opacity-100"
                                    aria-hidden="true"
                                />
                            </button>
                        </li>
                    </ul>

                    <div v-if="f.hayMas.value" class="flex justify-center pt-2">
                        <button
                            type="button"
                            class="inline-flex h-8 items-center gap-1.5 rounded-lg border px-3 text-xs font-medium hover:bg-accent disabled:opacity-60"
                            :disabled="f.cargandoMas.value"
                            @click="f.buscar(f.pagina.value + 1)"
                        >
                            <Spinner
                                v-if="f.cargandoMas.value"
                                class="size-3.5"
                            />
                            Ver más
                        </button>
                    </div>
                </section>

                <!-- Start: recents and the chapters -->
                <div v-else class="px-3 pt-3 pb-4">
                    <template v-if="f.recientes.value.length">
                        <h3
                            class="px-1 pb-1.5 text-[0.6875rem] font-semibold tracking-wide text-muted-foreground uppercase"
                        >
                            Búsquedas recientes
                        </h3>
                        <div class="mb-4 flex flex-wrap gap-1.5 px-1">
                            <button
                                v-for="q in f.recientes.value"
                                :key="q"
                                type="button"
                                class="inline-flex h-7 items-center gap-1 rounded-full border bg-card px-2.5 text-xs text-foreground/80 hover:border-primary/40 hover:text-foreground"
                                @click="usarReciente(q)"
                            >
                                <Clock
                                    class="size-3 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                {{ q }}
                            </button>
                        </div>
                    </template>

                    <h3
                        class="px-1 pb-1.5 text-[0.6875rem] font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        Capítulos
                    </h3>
                    <div
                        v-if="
                            f.indexState.value === 'loading' ||
                            f.indexState.value === 'idle'
                        "
                        class="space-y-1.5 px-1"
                    >
                        <div
                            v-for="i in 6"
                            :key="i"
                            class="h-8 animate-pulse rounded-lg bg-muted"
                        />
                    </div>
                    <p
                        v-else-if="
                            f.indexState.value === 'error' || !f.documento.value
                        "
                        class="px-1 text-xs text-muted-foreground"
                    >
                        {{
                            f.indexState.value === 'error'
                                ? 'No se pudo cargar el índice. Puedes buscar igualmente.'
                                : 'Las políticas aún no están cargadas en el sistema.'
                        }}
                    </p>
                    <ul v-else class="space-y-0.5">
                        <li v-for="c in f.capitulos.value" :key="c.clave">
                            <button
                                type="button"
                                class="flex w-full items-center gap-2 rounded-lg px-2 py-1.5 text-left text-[0.8125rem] font-medium transition-colors outline-none hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring/40"
                                :aria-expanded="
                                    (hijos.get(c.clave)?.length ?? 0) > 0
                                        ? abiertos.has(c.clave)
                                        : undefined
                                "
                                @click="alternarCapitulo(c)"
                            >
                                <ChevronRight
                                    class="size-3.5 shrink-0 text-muted-foreground transition-transform"
                                    :class="[
                                        abiertos.has(c.clave)
                                            ? 'rotate-90'
                                            : '',
                                        (hijos.get(c.clave)?.length ?? 0) === 0
                                            ? 'opacity-0'
                                            : '',
                                    ]"
                                    aria-hidden="true"
                                />
                                <span class="min-w-0 flex-1 truncate">{{
                                    textoPlano(c.titulo)
                                }}</span>
                                <span
                                    v-if="etiquetaCategoria(c.categoria)"
                                    class="hidden shrink-0 text-[0.6875rem] font-normal text-muted-foreground sm:inline"
                                    >{{ etiquetaCategoria(c.categoria) }}</span
                                >
                            </button>
                            <ul
                                v-if="abiertos.has(c.clave)"
                                class="mt-0.5 mb-1 ml-[1.15rem] space-y-0.5 border-l pl-2"
                            >
                                <li
                                    v-for="s in hijos.get(c.clave)"
                                    :key="s.clave"
                                >
                                    <button
                                        type="button"
                                        class="w-full truncate rounded-md px-2 py-1 text-left text-xs text-foreground/80 hover:bg-accent hover:text-foreground"
                                        @click="
                                            abrirResultado(
                                                s.unidad,
                                                null,
                                                s.clave,
                                            )
                                        "
                                    >
                                        {{ textoPlano(s.titulo) }}
                                    </button>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </div>
            </div>
        </section>
    </Transition>
</template>
