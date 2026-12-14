<?php

namespace App\Http\Controllers\Votaciones;

use App\Http\Controllers\Controller;
use App\Models\JornadaVotacion;
use App\Support\Votaciones\PapeletasVotacion;
use App\Support\Votaciones\RutConsulta;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ConsultaLocalVotacionController extends Controller
{
    public function index(Request $request): Response
    {
        return $this->pantalla($request);
    }

    public function consultar(Request $request): Response
    {
        // No usar redirect()->withInput(): el RUT y el resultado no se guardan en sesión.
        $validator = Validator::make($request->only(['rut', 'jornada']), [
            'rut' => ['required', 'string', 'max:20'], 'jornada' => ['required', 'string', 'max:255'],
        ]);
        $rut = RutConsulta::normalizar($request->input('rut'));
        if ($validator->fails() || $rut === null) {
            return $this->pantalla($request, error: 'Ingresa un RUT válido con su dígito verificador y selecciona una jornada.', status: 422);
        }

        return DB::transaction(function () use ($request, $rut): Response {
            // La importación/publicación usa el mismo bloqueo: resultado consistente.
            $jornada = $this->publicadas()->where('slug', $request->input('jornada'))->sharedLock()->first();
            if (! $jornada) {
                return $this->pantalla($request, error: 'La consulta de esta jornada no está disponible.', status: 404);
            }
            $resultados = $jornada->padronConsulta()->where('rut', $rut)->with([
                'local.establecimientoDestino:id,rbd,comuna,latitud,longitud',
                'local.establecimientoDestino.admisionPerfil:id,establecimiento_id,direccion_publica,logo_path',
                'establecimientoOrigen:id,rbd',
                'establecimientoOrigen.admisionPerfil:id,establecimiento_id,logo_path',
            ])->orderBy('rbd')->get();

            return $this->pantalla($request, resultados: $resultados, consultada: $jornada);
        });
    }

    private function publicadas()
    {
        return JornadaVotacion::query()->where('consulta_publica', true)->where('estado', '!=', JornadaVotacion::SUSPENDIDA)
            ->whereHas('procesos', fn ($q) => $q->where('activo', true));
    }

    private function pantalla(Request $request, $resultados = null, ?JornadaVotacion $consultada = null, ?string $error = null, int $status = 200): Response
    {
        $jornadas = $this->publicadas()->with(['procesos' => fn ($q) => $q->where('activo', true)])
            ->orderByDesc('fecha')->orderByDesc('id')->get(['id', 'nombre', 'slug', 'fecha']);
        $seleccionada = $consultada?->slug ?? (is_string($request->input('jornada')) ? $request->input('jornada') : '');
        $actual = $jornadas->firstWhere('slug', $seleccionada) ?? $jornadas->first();
        $esSegundaVuelta = $actual && isset(PapeletasVotacion::para($actual)['segunda_vuelta_ccaf_2026']);

        return response()->view('public.votaciones.consulta-local', [
            'jornadas' => $jornadas, 'seleccionada' => $seleccionada,
            'esSegundaVuelta' => $esSegundaVuelta,
            'enlaceVuelta' => $esSegundaVuelta ? $this->enlaceVuelta($actual) : null,
            'resultados' => $resultados, 'consultada' => $consultada, 'errorConsulta' => $error,
        ], $status);
    }

    private function enlaceVuelta(JornadaVotacion $segunda): ?array
    {
        if (JornadaVotacion::query()->whereKey($segunda)->conResultadosPublicos('segunda_vuelta_ccaf_2026')->exists()) {
            return ['slug' => $segunda->slug, 'texto' => 'Resultados de votación segunda vuelta'];
        }

        // La primera vuelta puede conservar sus resultados aunque su padrón ya no se consulte.
        $primera = JornadaVotacion::query()->conResultadosPublicos('afiliacion')
            ->whereKeyNot($segunda)->where('fecha', '<=', $segunda->fecha->toDateString())
            ->orderByDesc('fecha')->orderByDesc('id')->value('slug');

        return $primera ? ['slug' => $primera, 'texto' => 'Resultados de votación primera vuelta'] : null;
    }
}
