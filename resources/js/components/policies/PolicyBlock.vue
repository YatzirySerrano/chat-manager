<script setup lang="ts">
import { Copy, Link2, ScanText, ZoomIn } from '@lucide/vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import TextoRico from '@/components/policies/PolicyRichText.vue';
import { textoDeBloque } from '@/lib/policies';
import type { BloquePolitica } from '@/lib/policies';
import { recurso } from '@/routes/politicas';

/**
 * One block of a chapter, rendered literally: heading, paragraph, list, table (scrolls inside its
 * own frame) or image (lazy, opens enlarged in a new tab). «Copiar texto» and «Copiar referencia»
 * appear on hover or focus (on touch screens, after tapping the block): the operator pastes the
 * policy straight into a chat.
 */
const props = withDefaults(
    defineProps<{
        bloque: BloquePolitica;
        terminos?: string[];
        referencia: string;
        resaltado?: boolean;
    }>(),
    { terminos: () => [], resaltado: false },
);

const d = computed(() => props.bloque.datos ?? {});
const activo = ref(false);

const etiquetaTipo: Record<string, string> = {
    encabezado: 'título',
    parrafo: 'párrafo',
    lista: 'lista',
    tabla: 'tabla',
    imagen: 'imagen',
};

/** Heading tag: the chapter title is h2, so document levels 2/3/4 become h3/h4/h5. */
const etiquetaEncabezado = computed(
    () => `h${Math.min(6, Math.max(3, (props.bloque.nivel ?? 2) + 1))}`,
);
const claseEncabezado = computed(() => {
    switch (props.bloque.nivel) {
        case 2:
            return 'text-base font-bold tracking-tight pt-3';
        case 3:
            return 'text-[0.9375rem] font-bold pt-2';
        default:
            return 'text-sm font-semibold pt-1';
    }
});

async function copiar(texto: string, aviso: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(texto);
        toast.success(aviso);
    } catch {
        toast.error('No se pudo copiar. Selecciona el texto y cópialo a mano.');
    }
}

function alTocar(e: MouseEvent): void {
    if ((e.target as HTMLElement).closest('button, a, summary')) {
        return;
    }
    activo.value = !activo.value;
}
</script>

<template>
    <div
        :id="`b-${bloque.clave}`"
        class="group/bloque relative -mx-2 scroll-mt-24 rounded-lg px-2 py-1 transition-colors duration-700"
        :class="resaltado ? 'bg-primary-soft ring-2 ring-primary/40' : ''"
        :data-activo="activo || undefined"
        @click="alTocar"
    >
        <component
            :is="etiquetaEncabezado"
            v-if="bloque.tipo === 'encabezado'"
            class="pr-20 leading-snug text-foreground"
            :class="claseEncabezado"
        >
            <TextoRico :texto="bloque.texto" :terminos="terminos" />
        </component>

        <p
            v-else-if="bloque.tipo === 'parrafo'"
            class="text-sm leading-relaxed break-words whitespace-pre-line text-foreground/90"
        >
            <TextoRico :texto="bloque.texto" :terminos="terminos" />
        </p>

        <component
            :is="d.ordenada ? 'ol' : 'ul'"
            v-else-if="bloque.tipo === 'lista'"
            class="space-y-1 pl-5 text-sm leading-relaxed break-words text-foreground/90"
            :class="
                d.ordenada ? 'list-decimal' : 'list-disc marker:text-primary'
            "
        >
            <li v-for="(item, i) in d.items ?? []" :key="i" class="pl-1">
                <TextoRico :texto="item" :terminos="terminos" />
            </li>
        </component>

        <figure v-else-if="bloque.tipo === 'tabla'" class="min-w-0 space-y-2">
            <figcaption
                v-if="d.titulo"
                class="text-xs font-semibold text-foreground"
            >
                <TextoRico :texto="d.titulo" :terminos="terminos" />
            </figcaption>
            <div
                class="max-w-full overflow-x-auto rounded-xl border bg-card"
                tabindex="0"
                role="region"
                :aria-label="
                    d.titulo
                        ? `Tabla: ${d.titulo.replaceAll('**', '')}`
                        : 'Tabla del documento'
                "
            >
                <table class="w-full min-w-max border-collapse text-xs">
                    <thead v-if="d.encabezados?.length" class="bg-muted/60">
                        <tr>
                            <th
                                v-for="(h, i) in d.encabezados"
                                :key="i"
                                scope="col"
                                class="border-b px-2.5 py-1.5 text-left align-bottom font-semibold whitespace-pre-line"
                            >
                                <TextoRico :texto="h" :terminos="terminos" />
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(fila, i) in d.filas ?? []"
                            :key="i"
                            class="border-b last:border-b-0 even:bg-muted/25"
                        >
                            <td
                                v-for="(celda, j) in fila"
                                :key="j"
                                class="max-w-[20rem] px-2.5 py-1.5 align-top whitespace-pre-line"
                            >
                                <TextoRico
                                    :texto="celda"
                                    :terminos="terminos"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </figure>

        <figure v-else-if="bloque.tipo === 'imagen'" class="min-w-0 space-y-2">
            <a
                v-if="d.recurso"
                :href="recurso.url(d.recurso)"
                target="_blank"
                rel="noopener"
                class="group/img relative block w-full max-w-2xl overflow-hidden rounded-xl border bg-white outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                :aria-label="`Ampliar imagen: ${d.descripcion ?? 'imagen del documento'}`"
            >
                <img
                    :src="recurso.url(d.recurso)"
                    :alt="d.descripcion ?? ''"
                    loading="lazy"
                    decoding="async"
                    class="aspect-[4/3] h-auto w-full object-contain"
                />
                <span
                    class="absolute right-2 bottom-2 inline-flex items-center gap-1 rounded-full bg-black/70 px-2.5 py-1 text-xs font-medium text-white opacity-90 transition-opacity group-hover/img:opacity-100"
                    aria-hidden="true"
                >
                    <ZoomIn class="size-3.5" /> Ampliar
                </span>
            </a>
            <figcaption
                v-if="d.descripcion"
                class="text-xs text-muted-foreground"
            >
                <TextoRico :texto="d.descripcion" :terminos="terminos" />
            </figcaption>
            <details
                v-if="bloque.texto"
                class="max-w-2xl rounded-lg border bg-muted/50 px-3 py-2 text-sm"
            >
                <summary
                    class="cursor-pointer font-medium text-primary outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                    Texto de la imagen
                </summary>
                <p class="mt-2 whitespace-pre-line text-foreground/90">
                    <TextoRico :texto="bloque.texto" :terminos="terminos" />
                </p>
            </details>
        </figure>

        <p
            v-if="bloque.origen === 'visual' && bloque.tipo !== 'imagen'"
            class="mt-1 inline-flex items-center gap-1 text-xs text-muted-foreground"
        >
            <ScanText class="size-3.5" aria-hidden="true" />
            Transcrito de una imagen del documento
        </p>

        <div
            class="absolute top-0.5 right-1 z-[1] flex gap-0.5 rounded-lg border bg-card/95 p-0.5 opacity-0 shadow-popover transition-opacity duration-150 group-focus-within/bloque:opacity-100 group-hover/bloque:opacity-100 group-data-activo/bloque:opacity-100 [@media(hover:none)]:pointer-events-none [@media(hover:none)]:group-data-activo/bloque:pointer-events-auto"
        >
            <button
                type="button"
                class="inline-flex size-8 items-center justify-center rounded-md text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                :aria-label="`Copiar texto del ${etiquetaTipo[bloque.tipo] ?? 'bloque'}`"
                title="Copiar texto"
                @click="copiar(textoDeBloque(bloque), 'Texto copiado')"
            >
                <Copy class="size-4" aria-hidden="true" />
            </button>
            <button
                type="button"
                class="inline-flex size-8 items-center justify-center rounded-md text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                aria-label="Copiar referencia"
                title="Copiar referencia"
                @click="copiar(referencia, 'Referencia copiada')"
            >
                <Link2 class="size-4" aria-hidden="true" />
            </button>
        </div>
    </div>
</template>
