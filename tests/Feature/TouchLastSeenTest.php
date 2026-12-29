<?php

namespace Tests\Feature;

use App\Http\Middleware\TouchLastSeen;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedSecurityTestCase;

class TouchLastSeenTest extends IsolatedSecurityTestCase
{
    public function test_solo_escribe_la_actividad_una_vez_por_minuto(): void
    {
        $user = $this->testUser();
        $user->nombres = 'Pendiente de guardar';
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $touch = new TouchLastSeen;
        $touch->handle($request, fn () => response('ok'));
        $first = $user->fresh();
        $this->assertNotNull($first->last_seen_at);
        $this->assertNotSame($user->nombres, $first->nombres);
        $this->travel(30)->seconds();
        $touch->handle($request, fn () => response('ok'));
        $this->assertEquals($first->last_seen_at, $user->fresh()->last_seen_at);
        $this->travel(31)->seconds();
        $touch->handle($request, fn () => response('ok'));
        $this->assertNotEquals($first->last_seen_at, $user->fresh()->last_seen_at);
    }

    public function test_un_interbloqueo_de_actividad_conserva_la_respuesta_y_no_oculta_otros_errores(): void
    {
        $user = $this->testUser();
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);
        $response = response('Trámite registrado', 201);
        $code = 1213;
        DB::connection()->beforeExecuting(function ($sql) use (&$code) {
            if (str_contains($sql, 'last_seen_at')) {
                $error = new \PDOException;
                $error->errorInfo = ['HY000', $code];
                throw new QueryException('mysql', $sql, [], $error);
            }
        });
        $touch = new TouchLastSeen;
        $this->assertSame($response, $touch->handle($request, fn () => $response));
        $this->travel(61)->seconds();
        $code = 1205;
        $this->assertSame($response, $touch->handle($request, fn () => $response));
        $this->travel(61)->seconds();
        $code = 1054;
        $this->expectException(QueryException::class);
        $touch->handle($request, fn () => $response);
    }
}
