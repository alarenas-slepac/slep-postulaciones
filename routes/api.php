<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Funcionarios\CarpetaFuncionariaApiController;
use App\Http\Controllers\Funcionarios\CarpetaFuncionariaDocumentoApiController;
use App\Http\Middleware\AuthorizeFuncionarioIntegration;
use App\Http\Middleware\FuncionarioConsultaPrivacy;
use App\Models\FuncionarioApiIntegration;

Route::get('/ping', fn () => ['ok' => true, 'time' => now()])->name('api.ping');

Route::post('/v1/funcionarios/consultar', [\App\Http\Controllers\Funcionarios\ConsultaFuncionarioController::class, 'consultar'])
    ->middleware([
        \App\Http\Middleware\FuncionarioConsultaPrivacy::class,
        'auth:sanctum',
        \App\Http\Middleware\AuthorizeFuncionarioIntegration::class,
        'throttle:funcionario-consulta',
    ])->name('api.v1.funcionarios.consultar');

Route::post('/v1/padron/vinculos/consultar', [CarpetaFuncionariaApiController::class, 'consultar'])
    ->middleware([
        FuncionarioConsultaPrivacy::class.':padron_vinculos',
        'auth:sanctum',
        AuthorizeFuncionarioIntegration::class.':'.FuncionarioApiIntegration::CONSULTAR_VINCULOS,
        'throttle:carpetas-funcionarias',
    ])->name('api.v1.padron.vinculos.consultar');

Route::post('/v1/carpetas-funcionarias', [CarpetaFuncionariaApiController::class, 'store'])
    ->middleware([
        FuncionarioConsultaPrivacy::class.':carpeta_crear',
        'auth:sanctum',
        AuthorizeFuncionarioIntegration::class.':'.FuncionarioApiIntegration::CREAR_CARPETAS,
        'throttle:carpetas-funcionarias',
    ])->name('api.v1.carpetas-funcionarias.store');

Route::post('/v1/carpetas-funcionarias/{carpeta}/documentos', [CarpetaFuncionariaDocumentoApiController::class, 'store'])
    ->whereUuid('carpeta')
    ->middleware([
        FuncionarioConsultaPrivacy::class.':carpeta_documento_importar',
        'auth:sanctum',
        AuthorizeFuncionarioIntegration::class.':'.FuncionarioApiIntegration::IMPORTAR_DOCUMENTOS,
        'throttle:carpetas-funcionarias',
    ])->name('api.v1.carpetas-funcionarias.documentos.store');
