<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\TouchLastSeen;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // Las rutas específicas preceden al /tramites/{tramite} histórico.
        web: [__DIR__ . '/../routes/maternidad.php', __DIR__ . '/../routes/web.php', __DIR__ . '/../routes/padron_individual.php', __DIR__ . '/../routes/reemplazo_documentos.php', __DIR__ . '/../routes/padron_datos.php', __DIR__ . '/../routes/whatsapp.php', __DIR__ . '/../routes/consulta_votacion.php', __DIR__ . '/../routes/votaciones_convocados.php', __DIR__ . '/../routes/dotacion_pal.php', __DIR__ . '/../routes/dotacion_bir.php', __DIR__ . '/../routes/dotacion_bloqueos.php', __DIR__ . '/../routes/dotacion_docentes.php'],
        then: function (): void {
            \Illuminate\Support\Facades\Route::middleware('web')->group(__DIR__.'/../routes/dotacion_disposicion.php');
            \Illuminate\Support\Facades\Route::middleware('web')->group(__DIR__.'/../routes/dotacion_financiamiento.php');
            \Illuminate\Support\Facades\Route::middleware('web')->group(__DIR__.'/../routes/carpetas_funcionarias.php');
            \Illuminate\Support\Facades\Route::middleware('web')->group(__DIR__.'/../routes/labores_esenciales.php');
        },
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \App\Http\Middleware\FuncionarioConsultaPrivacy::class,
        );
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \App\Http\Middleware\AuthorizeFuncionarioIntegration::class,
        );
        // Alias de middleware (colócalos aquí, SOLO alias – nada que resuelva URL/Route)
        $middleware->alias([
            'verified'    => \App\Http\Middleware\EnsureAccountIsVerified::class,
            'ensure.role' => \App\Http\Middleware\EnsureRole::class,
            'ensure.active-role' => \App\Http\Middleware\EnsureActiveRole::class,
            // si usas spatie/permission, puedes aliasarlos también:
            'role'               => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission'         => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            'touch.last.seen' => TouchLastSeen::class,
            'ensure.module' => \App\Http\Middleware\EnsureModuleAccess::class,
        ]);
        $middleware->web(append: [
            TouchLastSeen::class,
            \App\Http\Middleware\CoordinarEscrituraPadron::class,
            \App\Http\Middleware\SuspenderAsignacionesDotacion::class,
            \App\Http\Middleware\BloquearEdicionDotacion::class,
        ]);
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\CoordinarEscrituraPadron::class,
        );
        $middleware->appendToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\SuspenderAsignacionesDotacion::class,
        );
        $middleware->appendToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\BloquearEdicionDotacion::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->dontFlash(['whatsapp_code']);
    })
    ->create();
