<script setup lang="ts">
import {
    Download,
    ExternalLink,
    FileImage,
    FileText,
    LoaderCircle,
    Maximize2,
    ZoomIn,
} from '@lucide/vue';
import { useResizeObserver } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Segmented } from '@/components/ui/segmented';
import { useSheetDownload } from './download';

/**
 * The official one-page «Tablero» rendered by the server (the same HTML as
 * its PNG and PDF), in an iframe scaled to the width of the container with
 * the letter landscape ratio. «Ajustar» fits it; «100 %» shows it at real
 * size with scroll (phones). PNG and PDF are generated on the server.
 */
const props = defineProps<{
    src: string;
    pngUrl: string;
    pdfUrl: string;
    /** Base of the downloaded file name when the server does not send one. */
    name: string;
    title: string;
}>();

const WIDTH = 1600;
const HEIGHT = 1236;

const frame = ref<HTMLElement | null>(null);
const width = ref(0);
const zoom = ref<'fit' | 'full'>('fit');
const loaded = ref(false);
const { busy, download } = useSheetDownload();

useResizeObserver(frame, (entries) => {
    width.value = entries[0]?.contentRect.width ?? 0;
});

watch(
    () => props.src,
    () => {
        loaded.value = false;
    },
);

const scale = computed(() =>
    zoom.value === 'full' || width.value === 0 ? 1 : width.value / WIDTH,
);
</script>

<template>
    <div class="flex min-w-0 flex-col gap-3" data-sheet-viewer>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <Segmented
                v-model="zoom"
                size="sm"
                aria-label="Tamaño del tablero"
                :options="[
                    { value: 'fit', label: 'Ajustar', icon: Maximize2 },
                    { value: 'full', label: '100 %', icon: ZoomIn },
                ]"
            />
            <div class="flex flex-wrap items-center gap-2">
                <Button variant="ghost" size="sm" as-child>
                    <a :href="src" target="_blank" rel="noopener">
                        <ExternalLink class="size-4" aria-hidden="true" />
                        <span class="max-sm:sr-only">Abrir</span>
                    </a>
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="busy !== null"
                    data-sheet-download="png"
                    @click="download(pngUrl, 'png', name)"
                >
                    <LoaderCircle
                        v-if="busy === 'png'"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    <FileImage v-else class="size-4" aria-hidden="true" />
                    {{ busy === 'png' ? 'Generando…' : 'Descargar PNG' }}
                </Button>
                <Button
                    size="sm"
                    :disabled="busy !== null"
                    data-sheet-download="pdf"
                    @click="download(pdfUrl, 'pdf', name)"
                >
                    <LoaderCircle
                        v-if="busy === 'pdf'"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    <FileText v-else class="size-4" aria-hidden="true" />
                    {{ busy === 'pdf' ? 'Generando…' : 'Descargar PDF' }}
                </Button>
            </div>
        </div>

        <div
            ref="frame"
            class="relative w-full overflow-auto rounded-xl border bg-[#F2F4F3] shadow-(--shadow-control)"
            :class="zoom === 'full' && 'max-h-[80vh]'"
        >
            <div
                class="relative"
                :style="{
                    width: `${WIDTH * scale}px`,
                    height: `${HEIGHT * scale}px`,
                }"
            >
                <iframe
                    :key="src"
                    :src="src"
                    :title="title"
                    class="absolute top-0 left-0 origin-top-left border-0 bg-white"
                    :style="{
                        width: `${WIDTH}px`,
                        height: `${HEIGHT}px`,
                        transform: `scale(${scale})`,
                    }"
                    loading="lazy"
                    @load="loaded = true"
                />
                <div
                    v-if="!loaded"
                    class="absolute inset-0 flex items-center justify-center gap-2 bg-card/70 text-sm text-muted-foreground"
                >
                    <LoaderCircle
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    Preparando el tablero…
                </div>
            </div>
        </div>
        <p class="flex items-center gap-1.5 text-xs text-muted-foreground">
            <Download class="size-3.5" aria-hidden="true" />
            La descarga lleva folio y fecha de emisión; es la misma hoja que ves
            aquí.
        </p>
    </div>
</template>
