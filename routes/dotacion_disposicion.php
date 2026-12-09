<?php

use App\Http\Controllers\Admin\DotacionDisposicionController;
use App\Http\Controllers\Admin\DotacionRevision2027Controller;
use App\Http\Controllers\Admin\DotacionRevisionController;
use App\Services\Dotacion\DocentesDisposicionService;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/dotacion-establecimiento/disposicion')->name('admin.dotacion-establecimiento.disposicion.')
    ->middleware(['auth', 'verified', 'ensure.role:'.implode('|', DocentesDisposicionService::ROLES),
        'ensure.active-role:'.implode('|', DocentesDisposicionService::ROLES), 'ensure.module'])
    ->controller(DotacionDisposicionController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/revision-2027', [DotacionRevision2027Controller::class, 'index'])->name('revision-2027');
        Route::post('/revision-2027/matricula', [DotacionRevision2027Controller::class, 'importarMatricula'])->name('matricula.importar');
        Route::patch('/revision-2027/vacantes/{cupo}/ensenanza', [DotacionRevision2027Controller::class, 'actualizarEnsenanza'])
            ->whereNumber('cupo')->name('vacantes.ensenanza.update');
        Route::get('/revision-2027/vacantes/{cupo}/cobertura/opciones', [DotacionRevision2027Controller::class, 'opcionesCobertura'])
            ->whereNumber('cupo')->name('vacantes.cobertura.opciones');
        Route::post('/revision-2027/vacantes/{cupo}/cobertura', [DotacionRevision2027Controller::class, 'asignarDocente'])
            ->whereNumber('cupo')->name('vacantes.cobertura.store');
        Route::patch('/revision-2027/vacantes/{cupo}/cobertura/{distribucion}', [DotacionRevision2027Controller::class, 'ajustarCobertura'])
            ->whereNumber(['cupo', 'distribucion'])->name('vacantes.cobertura.update');
        Route::delete('/revision-2027/vacantes/{cupo}/cobertura', [DotacionRevision2027Controller::class, 'liberarCobertura'])
            ->whereNumber('cupo')->name('vacantes.cobertura.destroy');
        Route::prefix('/revision-2027/contratas/{establecimiento}/{clave}')->name('contratas.cobertura.')
            ->where(['establecimiento' => '[0-9]+', 'clave' => '[a-f0-9]{64}'])->group(function (): void {
                Route::get('/opciones', [DotacionRevision2027Controller::class, 'opcionesReemplazo'])->name('opciones');
                Route::post('/', [DotacionRevision2027Controller::class, 'asignarReemplazo'])->name('store');
                Route::patch('/{distribucion}', [DotacionRevision2027Controller::class, 'ajustarReemplazo'])
                    ->whereNumber('distribucion')->name('update');
                Route::delete('/', [DotacionRevision2027Controller::class, 'liberarReemplazo'])->name('destroy');
            });
        Route::get('/gestionar', 'gestionar')->name('gestionar');
        Route::post('/', 'store')->name('store');
        Route::put('/{distribucion}', 'update')->whereNumber('distribucion')->name('update');
        Route::post('/{distribucion}/anular', 'anular')->whereNumber('distribucion')->name('anular');
    });

Route::prefix('admin/dotacion-establecimiento/{establecimiento}/revision')->name('admin.dotacion-establecimiento.revision.')
    ->whereNumber('establecimiento')
    ->middleware(['auth', 'verified', 'ensure.role:'.implode('|', DocentesDisposicionService::ROLES),
        'ensure.active-role:'.implode('|', DocentesDisposicionService::ROLES), 'ensure.module'])->group(function (): void {
        Route::post('/finalizar', [DotacionRevisionController::class, 'finalizar'])->name('finalizar');
        Route::post('/reabrir', [DotacionRevisionController::class, 'reabrir'])->name('reabrir');
    });
