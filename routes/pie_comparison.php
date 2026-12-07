<?php

use App\Http\Controllers\Admin\PieComparisonController;
use Illuminate\Support\Facades\Route;

$roles = implode('|', PieComparisonController::ROLES);

Route::middleware(['web', 'auth', 'verified', 'ensure.role:'.$roles, 'ensure.active-role:'.$roles, 'ensure.module'])
    ->prefix('admin/establecimiento-curso-pie-comparacion')->name('admin.establecimiento-curso-pie.')->group(function () {
        Route::get('/', [PieComparisonController::class, 'index'])->name('comparison');
        Route::put('/', [PieComparisonController::class, 'update'])->name('comparison.update');
    });
