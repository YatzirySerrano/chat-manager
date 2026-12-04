<?php

namespace App\Http\Controllers\VolanteCredits;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Reports\Rendering\PdfRenderingFailed;
use App\Reports\VolanteCredits\VolanteCreditsSheet;
use App\Reports\VolanteCredits\VolanteSheetRenderer;
use App\Services\VolanteCredits\VolanteCreditsReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * «Créditos autorizados de asesores volante» (Mesa de Control): the weekly
 * report of every credit authorized this week to a request written by a
 * contact tagged «VOLANTE». The same branded document is shown on screen, in
 * PNG and in PDF. Management-level (control-desk.view-team).
 */
class VolanteCreditsController extends Controller
{
    public function __construct(private VolanteCreditsReport $report) {}

    public function index(Request $request): Response
    {
        $this->authorizeView($request);

        $report = $this->report->build($this->report->period($this->date($request)), $this->segment($request), $this->filters($request));

        return Inertia::render('volante-credits/Index', [
            'report' => $report,
        ]);
    }

    /**
     * The branded sheet as a page of its own (shown in the preview iframe).
     */
    public function sheet(Request $request, VolanteCreditsSheet $sheet): HttpResponse
    {
        $this->authorizeView($request);

        $report = $this->report->build($this->report->period($this->date($request)), $this->segment($request), $this->filters($request));

        return response($sheet->render($report), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; frame-ancestors 'self'",
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * The sheet as PDF or PNG, with a fresh folio.
     */
    public function download(Request $request, VolanteCreditsSheet $sheet, VolanteSheetRenderer $renderer): HttpResponse
    {
        $this->authorizeView($request);

        $format = $this->format($request);
        $report = $this->report->build($this->report->period($this->date($request)), $this->segment($request), $this->filters($request));
        $issuedAt = CarbonImmutable::now($this->report->timezone());
        $html = $sheet->render($report, ['folio' => VolanteCreditsSheet::folio($issuedAt), 'issued_at' => $issuedAt, 'mode' => $format]);

        try {
            $binary = $format === 'pdf' ? $renderer->pdf($html) : $renderer->png($html);
        } catch (PdfRenderingFailed $exception) {
            report($exception);
            $message = 'No se pudo generar el '.mb_strtoupper($format).' del reporte en el servidor. Inténtalo de nuevo en unos minutos; si persiste, avisa al administrador.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 503);
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            return back();
        }

        return response($binary, 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'image/png',
            'Content-Disposition' => 'attachment; filename="'.VolanteCreditsSheet::filename((array) $report['period'], $format, (string) $report['segment']).'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function authorizeView(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->holdsPermission(Permission::ViewTeamControlDesk), 403);
    }

    /**
     * The anchor date (Y-m-d) of the week; today's week when absent or invalid.
     */
    private function date(Request $request): ?string
    {
        $validator = Validator::make($request->query(), ['date' => ['nullable', 'date_format:Y-m-d']]);

        return $validator->fails() ? null : ($validator->validated()['date'] ?? null);
    }

    /**
     * «volantes» (contacts tagged VOLANTE) or «gestores» (everyone else), set
     * by the route.
     */
    private function segment(Request $request): string
    {
        return $request->route('segment') === VolanteCreditsReport::SEGMENT_GESTORES
            ? VolanteCreditsReport::SEGMENT_GESTORES
            : VolanteCreditsReport::SEGMENT_VOLANTES;
    }

    /**
     * Filters of the report (exact values from its options); invalid ones are ignored.
     *
     * @return array<string, string>
     */
    private function filters(Request $request): array
    {
        $rules = array_fill_keys(array_keys(VolanteCreditsReport::FILTERS), ['nullable', 'string', 'max:150']);
        $validator = Validator::make($request->query(), $rules);

        return $validator->fails() ? [] : array_filter(
            array_intersect_key($validator->validated(), $rules),
            fn (mixed $value): bool => is_string($value) && $value !== '',
        );
    }

    private function format(Request $request): string
    {
        $validated = $request->validate(['format' => ['required', Rule::in(['png', 'pdf'])]], [], ['format' => 'formato']);

        return (string) $validated['format'];
    }
}
