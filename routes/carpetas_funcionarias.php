<?php

use App\Http\Controllers\Funcionarios\CarpetaFuncionariaController;
use App\Services\Funcionarios\CarpetaFuncionariaService;
use Illuminate\Support\Facades\Route;

$centrales = implode('|', CarpetaFuncionariaService::ROLES_CENTRALES);
$roles = implode('|', [...CarpetaFuncionariaService::ROLES_CENTRALES, ...CarpetaFuncionariaService::ROLES_ESTABLECIMIENTO]);

Route::prefix('carpetas-funcionarias')->name('carpetas-funcionarias.')
    ->middleware(['auth', 'verified', 'ensure.active-role:'.$roles])
    ->group(function () use ($centrales): void {
        Route::get('/', [CarpetaFuncionariaController::class, 'index'])->name('index');
        Route::get('/{carpeta}', [CarpetaFuncionariaController::class, 'show'])->whereUuid('carpeta')->name('show');
        Route::get('/{carpeta}/documentos/{documento}', [CarpetaFuncionariaController::class, 'descargar'])
            ->whereUuid(['carpeta', 'documento'])->name('documentos.descargar');
        Route::post('/', [CarpetaFuncionariaController::class, 'store'])
            ->middleware(['ensure.active-role:'.$centrales, 'throttle:30,1,carpetas-central:'])
            ->name('store');
    });
