<?php

use App\Http\Controllers\Funcionarios\LaboresEsencialesController;
use App\Services\Funcionarios\LaboresEsencialesService;
use Illuminate\Support\Facades\Route;

Route::prefix('labores-esenciales')->name('labores-esenciales.')
    ->middleware(['auth', 'verified'])->controller(LaboresEsencialesController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('index')
            ->middleware('ensure.active-role:'.implode('|', LaboresEsencialesService::ROLES));
        Route::put('/', 'guardar')->name('guardar')
            ->middleware('ensure.active-role:'.implode('|', LaboresEsencialesService::ROLES_ESTABLECIMIENTO));
        Route::put('/cupo', 'actualizarCupo')->name('cupo')
            ->middleware(['ensure.role:admin', 'ensure.active-role:admin']);
        Route::get('/excel', 'excel')->name('excel')
            ->middleware('ensure.active-role:'.implode('|', LaboresEsencialesService::ROLES_CENTRALES));
    });
