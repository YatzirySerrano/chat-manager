<?php

namespace App\Reports\VolanteCredits;

use App\Reports\ControlDesk\BoardSheet;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory as ViewFactory;

/**
 * The branded «Créditos autorizados de asesores volante» sheet (Mr. Lana):
 * a self-contained HTML document (inline CSS, the logo embedded as base64,
 * no scripts, nothing remote) shown on screen, printed to PDF (letter
 * landscape, the table flowing across pages) and captured as a full-page PNG
 * to share. The figures come from VolanteCreditsReport; this class only
 * prepares the document.
 *
 * @phpstan-type SheetMeta array{folio?: string|null, issued_at?: CarbonImmutable|null, mode?: string}
 */
class VolanteCreditsSheet
{
    public function __construct(private ViewFactory $view) {}

    /**
     * @param  array<string, mixed>  $report  VolanteCreditsReport::build().
     * @param  SheetMeta  $meta
     */
    public function render(array $report, array $meta = []): string
    {
        $period = (array) $report['period'];
        $issuedAt = ($meta['issued_at'] ?? null) ?? CarbonImmutable::now((string) ($period['timezone'] ?? config('app.timezone')));

        return $this->view->make('volante-credits.sheet', [
            'period' => $period,
            'branches' => array_values((array) $report['branches']),
            'sections' => array_values((array) ($report['sections'] ?? [])),
            'gestores' => ($report['segment'] ?? null) === 'gestores',
            'activeFilters' => self::filterLabels((array) ($report['filters'] ?? [])),
            'totals' => (array) $report['totals'],
            'tagExists' => (bool) $report['tag_exists'],
            'weekLabel' => (string) $period['week_label'],
            'spanLabel' => (string) $period['span_label'],
            'periodOpen' => (bool) ($period['open'] ?? false),
            'folio' => $meta['folio'] ?? null,
            'issuedAt' => $issuedAt->format('d/m/Y H:i'),
            'mode' => $meta['mode'] ?? 'screen',
            'logo' => BoardSheet::logo(),
        ])->render();
    }

    /**
     * The active filters as «Sucursal: ORIZABA» texts, printed under the header.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private static function filterLabels(array $filters): array
    {
        $names = ['branch' => 'Sucursal', 'person' => 'Quién la pidió', 'role' => 'Puesto', 'analyst' => 'Autorizó (MC)', 'tipo' => 'Tipo', 'producto' => 'Producto'];
        $labels = [];

        foreach ($names as $key => $name) {
            if (is_string($filters[$key] ?? null) && $filters[$key] !== '') {
                $labels[] = $name.': '.($filters[$key] === '—' ? 'Sin dato' : $filters[$key]);
            }
        }

        return $labels;
    }

    /**
     * «creditos-volantes-semana-48-2026.pdf».
     *
     * @param  array<string, mixed>  $period  VolanteCreditsReport period meta.
     */
    public static function filename(array $period, string $extension, string $segment = 'volantes'): string
    {
        return 'creditos-'.($segment === 'gestores' ? 'autorizados' : 'volantes').'-semana-'.((int) $period['iso_week']).'-'.((int) $period['iso_year']).'.'.$extension;
    }

    /**
     * «CV-20261130-7KQ2»: the issue date and four dictable characters (no 0/O
     * or 1/I), the folio stamped on a downloaded or generated sheet.
     */
    public static function folio(CarbonImmutable $issuedAt): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $suffix = '';

        for ($i = 0; $i < 4; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return 'CV-'.$issuedAt->format('Ymd').'-'.$suffix;
    }
}
