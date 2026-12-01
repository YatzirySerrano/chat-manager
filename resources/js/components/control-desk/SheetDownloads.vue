<script setup lang="ts">
import { FileImage, FileText, LoaderCircle } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useSheetDownload } from './download';

/**
 * «Descargar PNG» / «Descargar PDF» of the official one-page «Tablero»
 * (generated on the server, with folio and issue date), for the page
 * header.
 */
defineProps<{
    pngUrl: string;
    pdfUrl: string;
    /** Base of the file name when the server does not send one. */
    name: string;
}>();

const { busy, download } = useSheetDownload();
</script>

<template>
    <Button
        variant="outline"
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
        variant="outline"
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
</template>
