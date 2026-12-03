<?php

use App\Http\Controllers\VolanteCredits\VolanteCreditsController;
use Illuminate\Support\Facades\Route;

/*
| «Créditos autorizados de asesores volante»: the weekly report of Mesa de
| Control. The branded sheet is shown on screen, in PNG and in PDF. Every
| action authorizes on the server (control-desk.view-team).
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('mesa-de-control/creditos-volantes', [VolanteCreditsController::class, 'index'])
        ->name('volante-credits.index');
    Route::get('mesa-de-control/creditos-volantes/hoja', [VolanteCreditsController::class, 'sheet'])
        ->name('volante-credits.sheet');
    Route::get('mesa-de-control/creditos-volantes/descargar', [VolanteCreditsController::class, 'download'])
        ->middleware('throttle:20,1')
        ->name('volante-credits.download');
});
