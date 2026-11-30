<?php

use App\Http\Controllers\ControlDesk\ControlDeskController;
use App\Http\Controllers\ControlDesk\ControlDeskFindingController;
use App\Http\Controllers\ControlDesk\ControlDeskSettingsController;
use Illuminate\Support\Facades\Route;

/*
| «Mesa de Control»: the individual board of each analyst, the management
| panel of the team, their findings and their configuration (schedules,
| goals, incidences and settings). Every action authorizes on the server.
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('mesa-de-control', [ControlDeskController::class, 'index'])->name('control-desk.index');
    Route::get('mesa-de-control/equipo', [ControlDeskController::class, 'team'])->name('control-desk.team');
    Route::get('mesa-de-control/mi-tablero', [ControlDeskController::class, 'mine'])->name('control-desk.mine');
    Route::get('mesa-de-control/analistas/{user}', [ControlDeskController::class, 'analyst'])->name('control-desk.analyst');
    // One-page «Tableros» (the same HTML on screen, in PNG and in PDF) and the Pareto alone.
    Route::get('mesa-de-control/equipo/tablero', [ControlDeskController::class, 'teamSheet'])->name('control-desk.sheet.team');
    Route::get('mesa-de-control/equipo/tablero/descargar', [ControlDeskController::class, 'downloadTeamSheet'])
        ->middleware('throttle:20,1')
        ->name('control-desk.sheet.team.download');
    Route::get('mesa-de-control/equipo/pareto', [ControlDeskController::class, 'paretoSheet'])->name('control-desk.sheet.pareto');
    Route::get('mesa-de-control/equipo/pareto/descargar', [ControlDeskController::class, 'downloadParetoSheet'])
        ->middleware('throttle:20,1')
        ->name('control-desk.sheet.pareto.download');
    Route::get('mesa-de-control/analistas/{user}/tablero', [ControlDeskController::class, 'analystSheet'])->name('control-desk.sheet.analyst');
    Route::get('mesa-de-control/analistas/{user}/tablero/descargar', [ControlDeskController::class, 'downloadAnalystSheet'])
        ->middleware('throttle:20,1')
        ->name('control-desk.sheet.analyst.download');
    Route::get('mesa-de-control/detalle', [ControlDeskController::class, 'detail'])
        ->middleware('throttle:120,1')
        ->name('control-desk.detail');

    Route::post('mesa-de-control/hallazgos', [ControlDeskFindingController::class, 'store'])
        ->middleware('throttle:60,1')
        ->name('control-desk.findings.store');
    Route::put('mesa-de-control/hallazgos/{finding}', [ControlDeskFindingController::class, 'update'])
        ->middleware('throttle:60,1')
        ->name('control-desk.findings.update');
    Route::delete('mesa-de-control/hallazgos/{finding}', [ControlDeskFindingController::class, 'destroy'])
        ->middleware('throttle:60,1')
        ->name('control-desk.findings.destroy');

    Route::get('mesa-de-control/configuracion', [ControlDeskSettingsController::class, 'show'])->name('control-desk.settings.show');
    Route::put('mesa-de-control/configuracion', [ControlDeskSettingsController::class, 'update'])
        ->middleware('throttle:30,1')
        ->name('control-desk.settings.update');
    // Weekly schedule and goals of one analyst (7 weekdays at once).
    Route::put('mesa-de-control/configuracion/jornadas/{user}', [ControlDeskSettingsController::class, 'updateSchedule'])
        ->middleware('throttle:60,1')
        ->name('control-desk.settings.schedules.update');
    // Incidences of one day (vacations, permits, half days…): created or replaced per analyst and date.
    Route::post('mesa-de-control/configuracion/incidencias', [ControlDeskSettingsController::class, 'storeOverride'])
        ->middleware('throttle:60,1')
        ->name('control-desk.settings.overrides.store');
    Route::delete('mesa-de-control/configuracion/incidencias/{override}', [ControlDeskSettingsController::class, 'destroyOverride'])
        ->middleware('throttle:60,1')
        ->name('control-desk.settings.overrides.destroy');
});
