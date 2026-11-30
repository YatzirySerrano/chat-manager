import { ref } from 'vue';
import { toast } from 'vue-sonner';

const FALLBACK: Record<number, string> = {
    0: 'No hay conexión con el servidor. Revisa tu red e inténtalo de nuevo.',
    403: 'No tienes permiso para descargar este tablero.',
    404: 'Este tablero ya no está disponible.',
    419: 'Tu sesión caducó. Recarga la página e inténtalo de nuevo.',
    429: 'Demasiadas descargas seguidas. Espera un momento e inténtalo de nuevo.',
};

function filenameOf(response: Response, fallback: string): string {
    const header = response.headers.get('Content-Disposition') ?? '';
    const match = header.match(/filename="?([^";]+)"?/i);

    return match?.[1] ?? fallback;
}

/**
 * Download a one-page sheet (PNG or PDF) generated on the server: the file
 * arrives as a blob so the button can show its progress; a failure (Chrome
 * unavailable, permissions, throttling) becomes a toast with the server
 * message.
 */
export async function downloadSheet(
    url: string,
    fallbackName: string,
): Promise<void> {
    let response: Response;

    try {
        response = await fetch(url, {
            credentials: 'same-origin',
            headers: {
                Accept: 'application/pdf, image/png, application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
    } catch {
        throw new Error(FALLBACK[0]);
    }

    if (!response.ok) {
        const data = (await response.json().catch(() => null)) as {
            message?: string;
        } | null;

        throw new Error(
            data?.message ??
                FALLBACK[response.status] ??
                'No se pudo descargar el tablero. Inténtalo de nuevo.',
        );
    }

    const blob = await response.blob();
    const href = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = href;
    link.download = filenameOf(response, fallbackName);
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(href), 10_000);
}

/** Which format is downloading, and the action that downloads it. */
export function useSheetDownload() {
    const busy = ref<'png' | 'pdf' | null>(null);

    async function download(
        url: string,
        format: 'png' | 'pdf',
        name: string,
    ): Promise<void> {
        if (busy.value !== null) {
            return;
        }

        busy.value = format;

        try {
            await downloadSheet(url, `${name}.${format}`);
        } catch (error) {
            toast.error(
                error instanceof Error
                    ? error.message
                    : 'No se pudo descargar el tablero.',
            );
        } finally {
            busy.value = null;
        }
    }

    return { busy, download };
}
