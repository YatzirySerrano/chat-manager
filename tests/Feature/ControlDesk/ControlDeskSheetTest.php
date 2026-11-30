<?php

use App\Enums\Permission;
use App\Models\Department;
use App\Models\User;
use App\Reports\ControlDesk\BoardSheet;
use App\Reports\ControlDesk\SheetRenderer;
use App\Reports\Rendering\PdfRenderingFailed;
use App\Services\ControlDesk\ControlDeskMetrics;
use Carbon\CarbonImmutable;
use Tests\Support\ControlDeskFixtures;

/*
| The one-page «Tableros» of Mesa de Control (individual, gerencial and the
| Pareto alone): who may open and download them (the same reach as the
| boards), the key figures in the HTML, and the PNG/PDF downloads with
| Chrome replaced by a fake (the real printing is checked with
| `php artisan exports:pdf-check`). "Now" is 2026-11-25; the week of
| Monday 2026-11-16 (ISO week 47) is closed.
*/

beforeEach(function () {
    ControlDeskFixtures::reset();
    $this->travelTo(CarbonImmutable::parse('2026-11-25 18:00:00', 'UTC'));
    $this->week = ['period' => 'week', 'date' => '2026-11-18'];

    $this->sales = Department::factory()->create();
    $this->support = Department::factory()->create();
    $this->analyst = User::factory()->agent()->inDepartments($this->sales)->create(['name' => 'Ana López']);
    $this->colleague = User::factory()->agent()->inDepartments($this->sales)->create();
    $this->stranger = User::factory()->agent()->inDepartments($this->support)->create();
    $this->supervisor = User::factory()->supervisor()->inDepartments($this->sales)->create();

    // The acceptance week: goals 20, 20, 20, 20, 19 and 8 net hours a day.
    ControlDeskFixtures::schedule($this->analyst, [1 => [20, 480], 2 => [20, 480], 3 => [20, 480], 4 => [20, 480], 5 => [19, 480]]);
    $moments = array_map(fn (int $day): string => sprintf('2026-11-%02d 17:00:00', 16 + $day), range(0, 4));
    ControlDeskFixtures::completed($this->analyst, ['approved' => 61, 'rejected' => 27, 'cancelled' => 10], $moments, ['department_id' => $this->sales->id]);
});

test('an analyst opens and downloads their own sheet without the export permission, never a colleague\'s or the team\'s', function () {
    expect($this->analyst->holdsPermission(Permission::ExportReports))->toBeFalse();

    $this->actingAs($this->analyst)->get(route('control-desk.sheet.analyst', [$this->analyst, ...$this->week]))->assertOk();
    $this->actingAs($this->analyst)->get(route('control-desk.sheet.analyst', [$this->colleague, ...$this->week]))->assertForbidden();
    $this->actingAs($this->analyst)->get(route('control-desk.sheet.team', $this->week))->assertForbidden();
    $this->actingAs($this->analyst)->get(route('control-desk.sheet.pareto', $this->week))->assertForbidden();
    $this->actingAs($this->analyst)->get(route('control-desk.sheet.team.download', [...$this->week, 'format' => 'pdf']))->assertForbidden();

    $this->mock(SheetRenderer::class)->shouldReceive('png')->once()->andReturn("\x89PNG fake");

    $this->actingAs($this->analyst)->get(route('control-desk.sheet.analyst.download', [$this->analyst, ...$this->week, 'format' => 'png']))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Content-Disposition', 'attachment; filename="tablero-individual-ana-lopez-semana-47-2026.png"');
});

test('the management opens the gerencial, Pareto and individual sheets within reach; outside it is a 404', function () {
    $this->actingAs($this->supervisor)->get(route('control-desk.sheet.team', $this->week))->assertOk();
    $this->actingAs($this->supervisor)->get(route('control-desk.sheet.pareto', $this->week))->assertOk();
    $this->actingAs($this->supervisor)->get(route('control-desk.sheet.analyst', [$this->analyst, ...$this->week]))->assertOk();
    $this->actingAs($this->supervisor)->get(route('control-desk.sheet.analyst', [$this->stranger, ...$this->week]))->assertNotFound();
    $this->actingAs($this->supervisor)->get(route('control-desk.sheet.analyst.download', [$this->stranger, ...$this->week, 'format' => 'pdf']))->assertNotFound();
    $this->actingAs(User::factory()->create())->get(route('control-desk.sheet.team', $this->week))->assertForbidden();
});

test('the individual sheet carries the acceptance figures, the period heading and its own safe headers', function () {
    $response = $this->actingAs($this->analyst)->get(route('control-desk.sheet.analyst', [$this->analyst, ...$this->week]));

    $response->assertOk()
        ->assertHeader('Content-Security-Policy', "default-src 'none'; img-src data:; style-src 'unsafe-inline'; frame-ancestors 'self'");

    $html = (string) $response->getContent();

    expect($html)->toContain('TABLERO INDIVIDUAL')
        ->toContain('ANA LÓPEZ')
        ->toContain('SEMANA 47 · 16-20 NOV 2026')
        ->toContain('61 + 27 + 10')
        ->toContain('62.2% del total')
        ->toContain('27.6% del total')
        ->toContain('$61,000')
        ->toContain('2.45 sol/h')
        ->toContain('24.49 min/sol.')
        ->toContain('98.99%')
        ->toContain('BRECHA −1 SOLICITUD')
        ->toContain('de 99 solicitudes')
        ->toContain('DETALLE DIARIO · SEMANA 47')
        ->toContain('P90 Lead Time')
        ->toContain('Analista de Mesa de Control')
        ->toContain('Folio asignado al descargar')
        ->toContain('data:image/png;base64,')
        ->not->toContain('<script');
});

test('the gerencial and Pareto sheets carry the consolidated figures and the Pareto summary', function () {
    $team = (string) $this->actingAs($this->supervisor)->get(route('control-desk.sheet.team', $this->week))->getContent();
    $pareto = (string) $this->actingAs($this->supervisor)->get(route('control-desk.sheet.pareto', $this->week))->getContent();

    expect($team)->toContain('TABLERO GERENCIAL')
        ->toContain('DIAGRAMA DE PARETO · SOLICITUDES PROCESADAS')
        ->toContain('CUMPLIMIENTO POR ANALISTA')
        ->toContain('COMPARATIVA ENTRE ANALISTAS')
        ->toContain('Ana López')
        ->toContain('Dirección Comercial / General')
        ->toContain('stroke-dasharray="6 4"')
        ->and($pareto)->toContain('DIAGRAMA DE PARETO')
        ->toContain('DETALLE POR ANALISTA')
        ->toContain('concentra');
});

test('a download is a one-page PDF with a folio, and a Chrome failure is a clear message, not a 500', function () {
    $this->mock(SheetRenderer::class, function ($mock) {
        $mock->shouldReceive('pdf')->once()->withArgs(fn (string $html): bool => preg_match('/Folio <b>MC-20261125-[2-9A-HJ-NP-Z]{4}<\/b>/', $html) === 1)->andReturn('%PDF-1.7 fake');
        $mock->shouldReceive('png')->once()->andThrow(PdfRenderingFailed::from(new RuntimeException('Error Output: Could not find Chrome')));
    });

    $this->actingAs($this->supervisor)->get(route('control-desk.sheet.team.download', [...$this->week, 'format' => 'pdf']))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="tablero-gerencial-semana-47-2026.pdf"');

    $this->actingAs($this->supervisor)->getJson(route('control-desk.sheet.pareto.download', [...$this->week, 'format' => 'png']))
        ->assertStatus(503)
        ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'No se pudo generar el PNG'));

    $this->actingAs($this->supervisor)->getJson(route('control-desk.sheet.team.download', [...$this->week, 'format' => 'docx']))->assertUnprocessable();
});

test('period headings and file names follow the official layout', function () {
    $sheet = app(BoardSheet::class);

    expect($sheet->heading(['type' => 'week', 'from' => '2026-11-02', 'to' => '2026-11-08']))->toBe('SEMANA 45 · 02-06 NOV 2026')
        ->and($sheet->heading(['type' => 'week', 'from' => '2026-11-30', 'to' => '2026-12-06']))->toBe('SEMANA 49 · 30 NOV – 04 DIC 2026')
        ->and($sheet->heading(['type' => 'month', 'from' => '2026-11-01', 'to' => '2026-11-30']))->toBe('NOVIEMBRE 2026')
        ->and($sheet->heading(['type' => 'day', 'from' => '2026-11-30', 'to' => '2026-11-30']))->toBe('LUNES 30 NOV 2026')
        ->and($sheet->heading(['type' => 'range', 'from' => '2026-11-02', 'to' => '2026-11-18']))->toBe('02 NOV – 18 NOV 2026')
        ->and(BoardSheet::filename('pareto', ['type' => 'month', 'from' => '2026-11-01', 'to' => '2026-11-30'], null, 'pdf'))->toBe('pareto-solicitudes-noviembre-2026.pdf');
});

test('P90 Lead Time is the nearest-rank percentile of the valid lead times', function () {
    expect(ControlDeskMetrics::percentile([10.0, 1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 8.0, 9.0], 90, 10))->toBe(['value' => 9.0, 'reason' => null])
        ->and(ControlDeskMetrics::percentile([12.0, 30.0, 45.0], 90, 3))->toBe(['value' => 45.0, 'reason' => null])
        ->and(ControlDeskMetrics::percentile([7.5], 90, 1))->toBe(['value' => 7.5, 'reason' => null])
        ->and(ControlDeskMetrics::percentile([], 90, 4))->toBe(['value' => null, 'reason' => 'not_available'])
        ->and(ControlDeskMetrics::percentile([], 90, 0))->toBe(['value' => null, 'reason' => 'not_applicable']);

    // Every fixture request is resolved one hour after it is received.
    $board = $this->actingAs($this->analyst)->get(route('control-desk.mine', $this->week))->viewData('page')['props']['board'];

    expect($board['times']['lead_time_p90'])->toEqual(['value' => 60, 'reason' => null]);
});
