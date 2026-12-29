<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class TouchLastSeen
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();
        if (! $user || ! $user->exists || $user->getConnection()->transactionLevel() > 0) {
            return $response;
        }

        try {
            // Reservar el minuto antes de escribir evita competir entre peticiones simultáneas.
            if (Cache::add("last_seen_touch:{$user->getKey()}", true, 60)) {
                $user->newQuery()->whereKey($user->getKey())->toBase()
                    ->update(['last_seen_at' => now()]);
            }
        } catch (QueryException $exception) {
            // Un bloqueo de esta escritura auxiliar puede esperar al siguiente minuto.
            if (! in_array((int) ($exception->errorInfo[1] ?? 0), [1205, 1213], true)) {
                throw $exception;
            }
        }

        return $response;
    }
}
