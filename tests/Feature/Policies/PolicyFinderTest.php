<?php

use App\Models\User;
use App\Support\Policies\PolicyImporter;

/*
| Floating policy finder: read-only library for any signed-in account. The
| document is imported by its migration, so the tables already hold it here.
*/

test('guests cannot read the policies', function () {
    $this->getJson(route('politicas.index'))->assertUnauthorized();
    $this->getJson(route('politicas.buscar', ['q' => 'aval']))->assertUnauthorized();
    $this->getJson(route('politicas.unidad', 'd03-introduccion'))->assertUnauthorized();
    $this->get(route('politicas.recurso', 'p007-diagrama-pilares.webp'))->assertRedirect(route('login'));
});

test('any agent gets the index of the imported document', function () {
    $this->actingAs(User::factory()->agent()->create())
        ->getJson(route('politicas.index'))
        ->assertOk()
        ->assertJsonPath('documento.edicion', '2026')
        ->assertJsonPath('indice.0.nivel', 1);
});

test('searching a policy number finds it first and opens its chapter at that block', function () {
    $agent = User::factory()->agent()->create();

    $r = $this->actingAs($agent)->getJson(route('politicas.buscar', ['q' => '2.5']))
        ->assertOk()
        ->assertJsonPath('terminos', ['2.5']);
    expect($r->json('total'))->toBeGreaterThan(0)
        ->and($r->json('resultados.0.numero'))->toBe('2.5');

    $unidad = $this->actingAs($agent)->getJson(route('politicas.unidad', $r->json('resultados.0.unidad')))->assertOk();
    expect(array_column($unidad->json('bloques'), 'clave'))->toContain($r->json('resultados.0.clave'));
});

test('search ignores accents and case', function () {
    $agent = User::factory()->agent()->create();
    $con = $this->actingAs($agent)->getJson(route('politicas.buscar', ['q' => 'CRÉDITO']))->json('total');
    $sin = $this->actingAs($agent)->getJson(route('politicas.buscar', ['q' => 'credito']))->json('total');

    expect($con)->toBeGreaterThan(0)->toBe($sin);
});

test('unknown chapters and unsafe image names answer 404', function () {
    $agent = User::factory()->agent()->create();

    $this->actingAs($agent)->getJson(route('politicas.unidad', 'no-existe-esta-unidad'))->assertNotFound();
    $this->actingAs($agent)->get('/politicas/recursos/..%2F..%2F.env')->assertNotFound();
    $this->actingAs($agent)->get('/politicas/recursos/politicas.json')->assertNotFound();
    $this->actingAs($agent)->get(route('politicas.recurso', 'p007-diagrama-pilares.webp'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp');
});

test('the import command is idempotent', function () {
    $this->artisan('politicas:importar')->expectsOutputToContain('Al día')->assertSuccessful();
    expect(app(PolicyImporter::class)->importar()['accion'])->toBe(PolicyImporter::SIN_CAMBIOS);
});
