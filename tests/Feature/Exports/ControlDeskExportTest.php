<?php

use App\Enums\AuditAction;
use App\Enums\DataScope;
use App\Enums\ExportFormat;
use App\Enums\Permission;
use App\Models\AuditLog;
use App\Models\ControlDesk\ControlDeskFinding;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Reports\Definitions\ControlDeskAnalystReport;
use App\Reports\Definitions\ControlDeskReport;
use App\Reports\Definitions\ControlDeskTeamReport;
use App\Reports\Rendering\PdfRenderer;
use App\Reports\ReportRegistry;
use App\Services\Exports\ReportExporter;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Browsershot\Browsershot;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Support\ControlDeskFixtures;

/*
| Exports of Mesa de Control through the reports registry: the letter
| landscape PDF of each board (folio, findings, signatures) and the Excel
| detail of the requests behind it, with the reach of the board.
| "Now" is 2026-11-25; the week of Monday 2026-11-16 is closed.
*/

beforeEach(function () {
    ControlDeskFixtures::reset();
    $this->travelTo(CarbonImmutable::parse('2026-11-25 18:00:00', 'UTC'));
    $this->week = ['period' => 'week', 'date' => '2026-11-18'];

    $this->sales = Department::factory()->create();
    $this->support = Department::factory()->create();

    $analystRole = Role::factory()->scope(DataScope::Assigned)->withPermissions([Permission::ViewOwnControlDesk, Permission::ExportReports])->create();
    $this->analyst = User::factory()->withRole($analystRole)->inDepartments($this->sales)->create(['name' => 'Ana Analista']);
    $this->colleague = User::factory()->withRole($analystRole)->inDepartments($this->support)->create(['name' => 'Carla Colega']);

    $managerRole = Role::factory()->scope(DataScope::Departments)->withPermissions([Permission::ViewTeamControlDesk, Permission::ExportReports])->create();
    $this->manager = User::factory()->withRole($managerRole)->inDepartments($this->sales)->create();

    // Two days of the closed week: approved, rejected and cancelled.
    ControlDeskFixtures::completed($this->analyst, ['approved' => 2, 'rejected' => 1, 'cancelled' => 1], ['2026-11-17 17:00:00', '2026-11-18 17:00:00'], ['department_id' => $this->sales->id]);
    ControlDeskFixtures::completed($this->colleague, ['approved' => 3], ['2026-11-17 17:00:00'], ['department_id' => $this->support->id]);
});

/**
 * Open the workbook of a synchronous download and remove the file.
 *
 * @return Spreadsheet
 */
function controlDeskWorkbook(BinaryFileResponse $response)
{
    $path = $response->getFile()->getPathname();
    $workbook = IOFactory::createReader('Xlsx')->load($path);
    @unlink($path);

    return $workbook;
}

test('both exports are registered and gated by the board permission plus reports.export', function () {
    $registry = app(ReportRegistry::class);
    $exporter = app(ReportExporter::class);

    expect($registry->find('control-desk-analyst'))->toBeInstanceOf(ControlDeskAnalystReport::class)
        ->and($registry->find('control-desk-team'))->toBeInstanceOf(ControlDeskTeamReport::class)
        ->and($exporter->allowsReport('control-desk-analyst', $this->analyst))->toBeTrue()
        ->and($exporter->allowsReport('control-desk-team', $this->analyst))->toBeFalse()
        ->and($exporter->allowsReport('control-desk-team', $this->manager))->toBeTrue()
        ->and($exporter->allowsReport('control-desk-analyst', $this->manager))->toBeTrue();

    // Without reports.export the board hides the menu and the export refuses.
    $viewer = User::factory()->withRole(Role::factory()->scope(DataScope::Global)->withPermissions([Permission::ViewTeamControlDesk])->create())->create();

    $this->actingAs($viewer)->get(route('control-desk.team', $this->week))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('board.can.export', false));
    $this->actingAs($viewer)->post(route('exports.generate', ['control-desk-team', 'xlsx']), $this->week)->assertForbidden();

    $this->actingAs($this->manager)->get(route('control-desk.team', $this->week))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('board.can.export', true));
    $this->actingAs($this->analyst)->get(route('control-desk.mine', $this->week))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('board.can.export', true));
});

test('an analyst exports only their own board; the management only analysts within reach', function () {
    $this->actingAs($this->analyst)->post(route('exports.generate', ['control-desk-team', 'xlsx']), $this->week)->assertForbidden();
    $this->actingAs($this->analyst)->post(route('exports.generate', ['control-desk-analyst', 'xlsx']), [...$this->week, 'analyst' => $this->colleague->id])->assertNotFound();
    $this->actingAs($this->manager)->post(route('exports.generate', ['control-desk-analyst', 'xlsx']), [...$this->week, 'analyst' => $this->colleague->id])->assertNotFound();
    $this->actingAs($this->manager)->post(route('exports.generate', ['control-desk-team', 'xlsx']), [...$this->week, 'analyst' => $this->colleague->id])->assertNotFound();

    $this->actingAs($this->manager)->post(route('exports.generate', ['control-desk-analyst', 'xlsx']), [...$this->week, 'analyst' => $this->analyst->id])->assertOk();
});

test('the analyst workbook holds the detail rows of the board and a summary of filters, period and universe', function () {
    $response = $this->actingAs($this->analyst)->post(route('exports.generate', ['control-desk-analyst', 'xlsx']), $this->week)->assertOk();

    $workbook = controlDeskWorkbook($response->baseResponse);
    $sheet = $workbook->getSheetByName('Mesa de Control · Tablero indiv') ?? $workbook->getSheet(1);
    $rows = $sheet->toArray();
    $header = collect($rows)->search(fn (array $row): bool => $row[0] === 'Folio');
    $data = array_values(array_filter(array_slice($rows, $header + 1), fn (array $row): bool => is_numeric(str_replace(',', '', (string) $row[0]))));

    expect($workbook->getSheetNames()[0])->toBe('Resumen')
        ->and($rows[$header])->toBe(['Folio', 'Cliente', 'Sucursal', 'Producto', 'Tipo', 'Analista', 'Estado', 'Resultado', 'Monto autorizado', 'Recepción', 'Toma', 'Resolución', 'Lead Time (min)', 'Tiempo en cola (min)', 'Atención activa (min)', 'Reprocesos'])
        ->and($data)->toHaveCount(4)
        ->and(collect($data)->pluck(5)->unique()->values()->all())->toBe(['Ana Analista'])
        ->and(collect($data)->pluck(7)->sort()->values()->all())->toBe(['Cancelada', 'Crédito aprobado', 'Crédito aprobado', 'Rechazada']);

    $summary = collect($workbook->getSheetByName('Resumen')->toArray())->flatten()->filter()->implode(' | ');

    expect($summary)->toContain('Periodo y universo')
        ->toContain('Universo')
        ->toContain('Solicitudes procesadas')
        ->toMatch('/MC-20261125-[2-9A-HJ-NP-Z]{4}/');

    $log = AuditLog::query()->where('action', AuditAction::ExportGenerated)->sole();

    expect($log->properties['report'])->toBe('control-desk-analyst')
        ->and(collect($log->properties['filters'])->first(fn (string $filter): bool => str_starts_with($filter, 'Folio ')))->toMatch('/^Folio MC-20261125-/');
});

test('the team workbook only holds the requests within the reach of the management', function () {
    $response = $this->actingAs($this->manager)->post(route('exports.generate', ['control-desk-team', 'xlsx']), $this->week)->assertOk();

    $rows = controlDeskWorkbook($response->baseResponse)->getSheet(1)->toArray();
    $data = array_values(array_filter($rows, fn (array $row): bool => is_numeric(str_replace(',', '', (string) $row[0]))));

    expect($data)->toHaveCount(4)
        ->and(collect($data)->pluck(5)->unique()->values()->all())->toBe(['Ana Analista']);
});

test('the PDF is one letter landscape document with folio, figures, findings and signatures', function () {
    ControlDeskFinding::query()->forceCreate([
        'scope' => ControlDeskFinding::SCOPE_ANALYST, 'user_id' => $this->analyst->id, 'author_id' => $this->manager->id,
        'period_type' => 'week', 'period_start' => '2026-11-16', 'period_end' => '2026-11-22',
        'finding' => 'Retraso en <b>sucursal</b> Centro', 'action' => 'Llamar a la gerente', 'responsible' => 'Ana', 'due_date' => '2026-11-27',
    ]);

    $definition = app(ReportRegistry::class)->find('control-desk-analyst');
    $exporter = app(ReportExporter::class);
    $context = $exporter->prepare($definition, $this->manager, [...$this->week, 'analyst' => $this->analyst->id]);
    $html = app(PdfRenderer::class)->html($definition, $context);
    $folio = $context->filters['folio'];

    expect($definition->countFor($context, ExportFormat::Pdf))->toBe(1)
        ->and($definition->countFor($context, ExportFormat::Xlsx))->toBe(4)
        ->and($definition->pdfPaperFormat())->toBe('Letter')
        ->and($folio)->toMatch('/^MC-20261125-[2-9A-HJ-NP-Z]{4}$/')
        ->and($html)->toContain('size: letter landscape')
        ->toContain($folio)
        ->toContain('Fecha de emisión')
        ->toContain('Ana Analista')
        ->toContain('Resultados generales')
        ->toContain('Detalle diario')
        ->toContain('Tiempos y estadística')
        ->toContain('Calidad y flujo de solicitudes')
        ->toContain('Retraso en &lt;b&gt;sucursal&lt;/b&gt; Centro')
        ->toContain('Llamar a la gerente')
        ->toContain('Gerente de Mesa de Control')
        ->toContain('>Analista<')
        ->not->toContain('<b>sucursal</b>');

    $browsershot = app(PdfRenderer::class)->browsershot($html, $definition, $context);

    expect($browsershot)->toBeInstanceOf(Browsershot::class);
});

test('the team PDF draws the Pareto with its summary boxes and reading, and the management signatures', function () {
    $definition = app(ReportRegistry::class)->find('control-desk-team');
    $context = app(ReportExporter::class)->prepare($definition, User::factory()->administrator()->create(), $this->week);
    $html = app(PdfRenderer::class)->html($definition, $context);

    expect($html)->toContain('Comparativa entre analistas')
        ->toContain('Capacidad y control de la operación')
        ->toContain('Concentración del trabajo')
        ->toContain('class="pareto-svg"')
        ->toContain('stroke-dasharray="6 4"')
        ->toContain('Grupo hasta el corte')
        ->toContain('pareto-reading')
        ->toContain('Dirección Comercial / General')
        ->toContain('Gerente de Mesa de Control');
});

test('the folio has the documented pattern and the range limit of the boards applies', function () {
    expect(ControlDeskReport::folio(CarbonImmutable::parse('2026-11-30')))->toMatch('/^MC-20261130-[2-9A-HJ-NP-Z]{4}$/');

    $this->actingAs($this->manager)
        ->post(route('exports.generate', ['control-desk-team', 'xlsx']), ['period' => 'range', 'from' => '2025-01-01', 'to' => '2026-11-20'])
        ->assertSessionHasErrors('to');
});
