<?php

namespace App\Reports\VolanteCredits;

use App\Reports\Rendering\PdfRenderer;
use App\Reports\Rendering\PdfRenderingFailed;
use Closure;
use Spatie\Browsershot\Browsershot;
use Throwable;

/**
 * Prints the «Créditos de volantes» sheet (VolanteCreditsSheet) with headless
 * Chrome, reusing the Chrome/Node/sandbox setup of the report PDFs
 * (PdfRenderer::baseBrowsershot):
 *
 * - PDF: letter landscape with margins and backgrounds, the table flowing
 *   across as many pages as it needs (unlike the fixed one-page boards);
 * - PNG: one full-page image (the whole document, not a fixed canvas), so a
 *   long week still shares as a single picture.
 *
 * A sandbox failure is retried once without the sandbox (the document is
 * built here and loads nothing remote); any other failure becomes a
 * PdfRenderingFailed whose cause stays in the log.
 */
class VolanteSheetRenderer
{
    public function __construct(private PdfRenderer $renderer) {}

    public function pdf(string $html): string
    {
        return $this->run($html, fn (Browsershot $browsershot): string => $browsershot
            ->format('Letter')
            ->landscape()
            ->margins(10, 10, 14, 10)
            ->showBackground()
            ->pdf());
    }

    public function png(string $html): string
    {
        return $this->run($html, fn (Browsershot $browsershot): string => $browsershot
            ->windowSize(1240, 800)
            ->deviceScaleFactor(2)
            ->fullPage()
            ->setScreenshotType('png')
            ->screenshot());
    }

    /**
     * @param  Closure(Browsershot): string  $print
     *
     * @throws PdfRenderingFailed
     */
    private function run(string $html, Closure $print): string
    {
        try {
            return $print($this->renderer->baseBrowsershot($html));
        } catch (Throwable $exception) {
            $failure = PdfRenderingFailed::from($exception);
        }

        if ($failure->reason === 'sandbox' && ! (bool) config('exports.pdf.no_sandbox')) {
            try {
                return $print($this->renderer->baseBrowsershot($html, noSandbox: true));
            } catch (Throwable $exception) {
                $failure = PdfRenderingFailed::from($exception);
            }
        }

        throw $failure;
    }
}
