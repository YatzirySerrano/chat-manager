<?php

namespace App\Http\Controllers\ControlDesk;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Reports\ControlDesk\BoardSheet;
use App\Reports\ControlDesk\SheetRenderer;
use App\Reports\Definitions\ControlDeskReport;
use App\Reports\Rendering\PdfRenderingFailed;
use App\Services\ControlDesk\ControlDeskAccess;
use App\Services\ControlDesk\ControlDeskDetail;
use App\Services\ControlDesk\ControlDeskFilters;
use App\Services\ControlDesk\ControlDeskMetrics;
use App\Services\ControlDesk\ControlDeskPeriod;
use App\Services\ControlDesk\ControlDeskReach;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * «Mesa de Control» (docs/mesa-de-control.md): the team panel of the
 * management, the board of each analyst and the requests behind any figure.
 * Filters live in the query string; invalid values fall back to the
 * defaults on the pages (never applied nor echoed back) and answer 422 on
 * the JSON detail.
 */
class ControlDeskController extends Controller
{
    public function __construct(
        private ControlDeskAccess $access,
        private ControlDeskMetrics $metrics,
    ) {}

    /**
     * The team panel for whoever may see it, otherwise the own board.
     */
    public function index(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        return match (true) {
            $this->access->canViewTeam($user) => to_route('control-desk.team', $request->query()),
            $this->access->canViewOwn($user) => to_route('control-desk.mine', $request->query()),
            default => abort(403),
        };
    }

    public function team(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($this->access->canViewTeam($user), 403);

        $filters = $this->filters($request);
        $board = $this->metrics->teamBoard($filters, ControlDeskReach::forUser($user));

        return Inertia::render('control-desk/Team', [
            // By sucursal, producto and tipo; its own group so it never delays the board.
            'breakdown' => Inertia::defer(fn () => $this->metrics->breakdown(ControlDeskReach::forUser($user), $filters), 'breakdown'),
            'board' => [
                ...$board,
                'can' => [
                    'edit_findings' => true,
                    'export' => $this->access->canExport($user),
                    'configure' => $this->access->canConfigure($user),
                ],
            ],
            'filters' => $filters->toArray(),
            'filterOptions' => $this->access->filterOptions($user),
        ]);
    }

    public function mine(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return $this->analystPage($request, $user, $user);
    }

    public function analyst(Request $request, User $user): Response
    {
        /** @var User $viewer */
        $viewer = $request->user();

        return $this->analystPage($request, $viewer, $user);
    }

    /**
     * The requests behind a figure, paginated (JSON).
     */
    public function detail(Request $request, ControlDeskDetail $detail): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($this->access->canViewOwn($user), 403);

        $validated = $request->validate([
            ...ControlDeskFilters::rules(),
            'metric' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! ControlDeskDetail::validMetric($value)) {
                    $fail('La cifra solicitada no existe.');
                }
            }],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], [], ControlDeskFilters::attributes());
        self::ensureRange($validated);

        // Without the team permission the detail is always the own board.
        $analyst = $this->access->canViewTeam($user) ? null : $user->id;
        $filters = ControlDeskFilters::from($validated, $this->access->timezone(), $analyst);

        if ($filters->analyst !== null && $filters->analyst !== $user->id) {
            $target = User::query()->find($filters->analyst);
            abort_unless($target !== null && $this->access->canViewAnalyst($user, $target), 404);
        }

        $page = $detail->query(ControlDeskReach::forUser($user), $filters, (string) $validated['metric'])
            ->paginate((int) ($validated['per_page'] ?? 25));

        return response()->json([
            'data' => $detail->rows($page->items(), $user),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * The one-page «Tablero gerencial» (HTML, shown in the iframe of the panel).
     */
    public function teamSheet(Request $request, BoardSheet $sheet): HttpResponse
    {
        return $this->sheetPage($sheet->team($this->teamSheetBoard($request)));
    }

    /**
     * The one-page «Tablero individual» of an analyst (HTML).
     */
    public function analystSheet(Request $request, User $user, BoardSheet $sheet): HttpResponse
    {
        return $this->sheetPage($sheet->analyst($this->analystSheetBoard($request, $user)));
    }

    /**
     * The Pareto of the team alone (HTML).
     */
    public function paretoSheet(Request $request, BoardSheet $sheet): HttpResponse
    {
        return $this->sheetPage($sheet->pareto($this->teamSheetBoard($request)));
    }

    public function downloadTeamSheet(Request $request, BoardSheet $sheet, SheetRenderer $renderer): HttpResponse
    {
        $format = $this->sheetFormat($request);
        $board = $this->teamSheetBoard($request);

        return $this->sheetDownload($request, $renderer, fn (array $meta): string => $sheet->team($board, $meta), BoardSheet::filename('team', $board['period'], null, $format), $format);
    }

    public function downloadAnalystSheet(Request $request, User $user, BoardSheet $sheet, SheetRenderer $renderer): HttpResponse
    {
        $format = $this->sheetFormat($request);
        $board = $this->analystSheetBoard($request, $user);

        return $this->sheetDownload($request, $renderer, fn (array $meta): string => $sheet->analyst($board, $meta), BoardSheet::filename('analyst', $board['period'], $user->name, $format), $format);
    }

    public function downloadParetoSheet(Request $request, BoardSheet $sheet, SheetRenderer $renderer): HttpResponse
    {
        $format = $this->sheetFormat($request);
        $board = $this->teamSheetBoard($request);

        return $this->sheetDownload($request, $renderer, fn (array $meta): string => $sheet->pareto($board, $meta), BoardSheet::filename('pareto', $board['period'], null, $format), $format);
    }

    /**
     * The team board behind the gerencial and Pareto sheets (view-team).
     *
     * @return array<string, mixed>
     */
    private function teamSheetBoard(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($this->access->canViewTeam($user), 403);

        return $this->metrics->teamBoard($this->filters($request), ControlDeskReach::forUser($user));
    }

    /**
     * The board behind an individual sheet: the analyst themself (view-own)
     * or the team within reach, exactly like the interactive board.
     *
     * @return array<string, mixed>
     */
    private function analystSheetBoard(Request $request, User $analyst): array
    {
        /** @var User $viewer */
        $viewer = $request->user();

        $this->authorizeAnalyst($viewer, $analyst);

        return $this->metrics->analystBoard($analyst, $this->filters($request, $analyst->id), ControlDeskReach::forUser($viewer));
    }

    private function sheetFormat(Request $request): string
    {
        $validated = $request->validate(['format' => ['required', Rule::in(['png', 'pdf'])]], [], ['format' => 'formato']);

        return (string) $validated['format'];
    }

    /**
     * The sheet as a page of its own: no scripts, inline styles, the logo
     * as data:, framed only by the application.
     */
    private function sheetPage(string $html): HttpResponse
    {
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; frame-ancestors 'self'",
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * Print the sheet with a new folio and send it. When Chrome fails, the
     * cause goes to the log and the person gets a clear message.
     *
     * @param  Closure(array{folio: string, issued_at: CarbonImmutable, mode: string}): string  $html
     */
    private function sheetDownload(Request $request, SheetRenderer $renderer, Closure $html, string $filename, string $format): HttpResponse
    {
        $issuedAt = CarbonImmutable::now($this->access->timezone());
        $document = $html(['folio' => ControlDeskReport::folio($issuedAt), 'issued_at' => $issuedAt, 'mode' => $format]);

        try {
            $binary = $format === 'pdf' ? $renderer->pdf($document) : $renderer->png($document);
        } catch (PdfRenderingFailed $exception) {
            report($exception);
            $message = 'No se pudo generar el '.($format === 'pdf' ? 'PDF' : 'PNG').' del tablero en el servidor. Inténtalo de nuevo en unos minutos; si persiste, avisa al administrador.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 503);
            }

            Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

            return back();
        }

        return response($binary, 200, [
            'Content-Type' => $format === 'pdf' ? 'application/pdf' : 'image/png',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * Its own board needs view-own; someone else's, view-team and the reach.
     */
    private function authorizeAnalyst(User $viewer, User $analyst): void
    {
        if ($viewer->is($analyst)) {
            abort_unless($this->access->canViewOwn($viewer), 403);
        } else {
            abort_unless($this->access->canViewTeam($viewer), 403);
            // Outside the reach looks exactly like a person that does not exist.
            abort_unless($this->access->canViewAnalyst($viewer, $analyst), 404);
        }
    }

    private function analystPage(Request $request, User $viewer, User $analyst): Response
    {
        $this->authorizeAnalyst($viewer, $analyst);

        $filters = $this->filters($request, $analyst->id);
        $board = $this->metrics->analystBoard($analyst, $filters, ControlDeskReach::forUser($viewer));

        return Inertia::render('control-desk/Analyst', [
            'breakdown' => Inertia::defer(fn () => $this->metrics->breakdown(ControlDeskReach::forUser($viewer), $filters), 'breakdown'),
            'board' => [
                ...$board,
                'can' => [
                    'edit_findings' => $this->access->canEditFindings($viewer, 'analyst', $analyst->id),
                    'export' => $this->access->canExport($viewer),
                ],
            ],
            'filters' => $filters->toArray(),
            'filterOptions' => $this->access->filterOptions($viewer),
            'canSeeTeam' => $this->access->canViewTeam($viewer),
        ]);
    }

    /**
     * The filters of a page: invalid input falls back to the defaults.
     */
    private function filters(Request $request, ?int $analyst = null): ControlDeskFilters
    {
        $validator = Validator::make($request->query(), ControlDeskFilters::rules());
        $input = $validator->fails() ? [] : $validator->validated();

        try {
            self::ensureRange($input);
        } catch (ValidationException) {
            $input = [];
        }

        return ControlDeskFilters::from($input, $this->access->timezone(), $analyst);
    }

    /**
     * A range spans 366 days at most.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public static function ensureRange(array $input): void
    {
        if (($input['period'] ?? null) !== 'range' || ! is_string($input['from'] ?? null) || ! is_string($input['to'] ?? null)) {
            return;
        }

        $days = (int) round((strtotime($input['to']) - strtotime($input['from'])) / 86400) + 1;

        if ($days > ControlDeskPeriod::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'El rango puede abarcar hasta '.ControlDeskPeriod::MAX_DAYS.' días.']);
        }
    }
}
