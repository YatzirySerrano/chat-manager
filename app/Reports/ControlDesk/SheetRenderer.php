<?php

namespace App\Reports\ControlDesk;

use App\Reports\Rendering\PdfRenderer;
use App\Reports\Rendering\PdfRenderingFailed;
use Closure;
use Spatie\Browsershot\Browsershot;
use Throwable;

/**
 * Prints a one-page sheet (BoardSheet) with headless Chrome, using the
 * Chrome/Node/sandbox configuration of the report PDFs (PdfRenderer):
 *
 * - PDF: letter landscape, no margins, backgrounds, printed at 0.66 so the
 *   1600 × 1236 px canvas fills exactly one page (only page 1 is kept);
 * - PNG: the 1600 × 1236 canvas at device scale factor 2.
 *
 * A sandbox failure is retried once without the sandbox (the document is
 * built by this application and loads nothing remote); any other failure
 * becomes a PdfRenderingFailed whose cause stays in the log.
 */
class SheetRenderer
{
    /** Letter landscape is 1056 CSS px wide: 1056 / 1600. */
    public const PDF_SCALE = 0.66;

    public function __construct(private PdfRenderer $renderer) {}

    public function pdf(string $html): string
    {
        return $this->run($html, fn (Browsershot $browsershot): string => $browsershot
            ->windowSize(BoardSheet::WIDTH, BoardSheet::HEIGHT)
            ->format('Letter')
            ->landscape()
            ->margins(0, 0, 0, 0)
            ->showBackground()
            ->scale(self::PDF_SCALE)
            ->pages('1')
            ->pdf());
    }

    public function png(string $html): string
    {
        return $this->run($html, fn (Browsershot $browsershot): string => $browsershot
            ->windowSize(BoardSheet::WIDTH, BoardSheet::HEIGHT)
            ->deviceScaleFactor(2)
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
