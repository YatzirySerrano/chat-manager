<?php

namespace App\Console\Commands;

use App\Notifications\NotificationRecipients;
use App\Notifications\VolanteReportReadyNotification;
use App\Reports\Rendering\PdfRenderingFailed;
use App\Reports\VolanteCredits\VolanteCreditsSheet;
use App\Reports\VolanteCredits\VolanteSheetRenderer;
use App\Services\VolanteCredits\VolanteCreditsReport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * Generates the branded «Créditos autorizados de asesores volante» sheet of a
 * week (last week by default) as PDF and PNG and stores it on the exports
 * disk, so each week leaves a ready file to download and forward. Scheduled
 * on Monday mornings (routes/console.php); the screen already serves any week
 * on demand.
 */
class GenerateVolanteCreditsReport extends Command
{
    protected $signature = 'reports:volante-weekly
        {--date= : Anchor date (Y-m-d) of the week; last week by default}
        {--no-notify : Generate the files without notifying the management}';

    protected $description = 'Genera y guarda el reporte semanal de créditos autorizados de asesores volante (PDF y PNG)';

    public function handle(VolanteCreditsReport $report, VolanteCreditsSheet $sheet, VolanteSheetRenderer $renderer, NotificationRecipients $recipients): int
    {
        $timezone = $report->timezone();
        $anchor = $this->option('date') ?: CarbonImmutable::now($timezone)->subWeek()->toDateString();
        $data = $report->build($report->period(is_string($anchor) ? $anchor : null));
        $week = (string) $data['period']['week_label'];

        if ($data['volantes'] === []) {
            $this->info("Sin créditos de volantes en {$week}; no se generó archivo.");

            return self::SUCCESS;
        }

        $issuedAt = CarbonImmutable::now($timezone);
        $meta = ['folio' => VolanteCreditsSheet::folio($issuedAt), 'issued_at' => $issuedAt];
        $disk = Storage::disk((string) config('exports.disk'));
        $directory = trim((string) config('exports.directory', 'exports'), '/').'/volante-credits';

        try {
            $pdf = $renderer->pdf($sheet->render($data, [...$meta, 'mode' => 'pdf']));
            $png = $renderer->png($sheet->render($data, [...$meta, 'mode' => 'png']));
        } catch (PdfRenderingFailed $exception) {
            report($exception);
            $this->error("No se pudo generar el reporte de {$week}: ".$exception->getMessage());

            return self::FAILURE;
        }

        $pdfPath = $directory.'/'.VolanteCreditsSheet::filename((array) $data['period'], 'pdf');
        $pngPath = $directory.'/'.VolanteCreditsSheet::filename((array) $data['period'], 'png');
        $disk->put($pdfPath, $pdf);
        $disk->put($pngPath, $png);

        $totals = (array) $data['totals'];
        $this->info("{$week}: {$totals['count']} crédito(s), \${$totals['amount']} de {$totals['volantes']} volante(s).");
        $this->line("PDF: {$pdfPath}");
        $this->line("PNG: {$pngPath}");

        if (! $this->option('no-notify')) {
            $this->notify($recipients, $data, (int) $totals['count'], (float) $totals['amount']);
        }

        return self::SUCCESS;
    }

    /**
     * Tell the management of Mesa de Control the week's report is ready.
     *
     * @param  array<string, mixed>  $data  VolanteCreditsReport::build()
     */
    private function notify(NotificationRecipients $recipients, array $data, int $count, float $amount): void
    {
        $managers = $recipients->controlDeskManagers();

        if ($managers->isEmpty()) {
            return;
        }

        $period = (array) $data['period'];
        Notification::send($managers, new VolanteReportReadyNotification(
            (string) $period['from'],
            (string) $period['week_label'],
            $count,
            $amount,
            (int) $period['iso_week'],
            (int) $period['iso_year'],
        ));

        $this->line("Aviso enviado a {$managers->count()} persona(s) de Gerencia.");
    }
}
