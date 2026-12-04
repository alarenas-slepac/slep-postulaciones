<?php

namespace App\Http\Controllers\Funcionarios;

use App\Http\Controllers\Controller;
use App\Services\Funcionarios\CarpetaFuncionariaService;
use App\Services\Funcionarios\VinculosPadronService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CarpetaFuncionariaApiController extends Controller
{
    public function consultar(Request $request, VinculosPadronService $service): JsonResponse
    {
        $validator = Validator::make($request->json()->all(), [
            ...$this->periodoRules(),
            'ruts' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'incluir_fuentes' => ['sometimes', 'boolean'],
        ]);
        if ($validator->fails()) {
            return $this->invalid();
        }

        $ruts = array_map(VinculosPadronService::normalizeRun(...), $validator->validated()['ruts']);
        if (in_array(null, $ruts, true)) {
            return $this->invalid(array_keys($ruts, null, true));
        }

        try {
            $unicos = array_values(array_unique($ruts));
            $resultados = $request->boolean('incluir_fuentes')
                ? $service->consultarConFuentes($unicos)
                : $service->consultar($unicos);
            return response()->json($this->periodo() + ['resultados' => $resultados]);
        } catch (\Throwable) {
            return $this->unavailable();
        }
    }

    public function store(Request $request, CarpetaFuncionariaService $service): JsonResponse
    {
        $validator = Validator::make($request->json()->all(), $this->periodoRules());
        $rut = VinculosPadronService::normalizeRun($request->json('rut'));
        if ($validator->fails() || $rut === null) {
            return $this->invalid();
        }

        try {
            $resultado = $service->crear($rut);
            $status = match ($resultado['estado']) {
                'creada' => 201,
                'reutilizada' => 200,
                default => 422,
            };

            return response()->json($this->periodo() + $resultado, $status);
        } catch (\Throwable) {
            return $this->unavailable();
        }
    }

    private function periodoRules(): array
    {
        return [
            'anio' => ['required', 'integer', 'in:'.VinculosPadronService::ANIO],
            'mes' => ['required', 'integer', 'in:'.VinculosPadronService::MES],
        ];
    }

    private function periodo(): array
    {
        return ['anio' => VinculosPadronService::ANIO, 'mes' => VinculosPadronService::MES];
    }

    private function invalid(array $indices = []): JsonResponse
    {
        return response()->json([
            'error' => 'solicitud_invalida',
            'message' => 'El piloto admite agosto de 2026 y requiere RUN con dígito verificador válido.',
            'indices_invalidos' => $indices,
        ], 422);
    }

    private function unavailable(): JsonResponse
    {
        // No reportar excepciones con bindings del padrón ni datos de la solicitud.
        return response()->json(['error' => 'servicio_no_disponible', 'message' => 'No fue posible completar la operación.'], 503);
    }
}
