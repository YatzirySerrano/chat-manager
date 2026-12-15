<?php

use App\Http\Controllers\PolicyController;
use Illuminate\Support\Facades\Route;

/*
| Floating policy finder («Consultar políticas MR LANA»): read-only library for
| any signed-in account. Index, chapters, searches and the original images are
| loaded on demand (JSON / authenticated image), never with a page.
*/

Route::middleware(['auth', 'verified'])->prefix('politicas')->name('politicas.')->controller(PolicyController::class)->group(function () {
    Route::get('indice', 'index')->middleware('throttle:60,1')->name('index');
    Route::get('buscar', 'buscar')->middleware('throttle:240,1')->name('buscar');
    Route::get('unidades/{clave}', 'unidad')->where('clave', '[a-z0-9-]+')->middleware('throttle:240,1')->name('unidad');
    Route::get('recursos/{archivo}', 'recurso')->where('archivo', '[a-z0-9.-]+')->middleware('throttle:600,1')->name('recurso');
});
