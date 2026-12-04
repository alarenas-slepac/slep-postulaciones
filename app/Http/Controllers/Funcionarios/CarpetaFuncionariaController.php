<?php

namespace App\Http\Controllers\Funcionarios;

use App\Http\Controllers\Controller;
use App\Services\Funcionarios\CarpetaFuncionariaService;
use App\Services\Funcionarios\VinculosPadronService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CarpetaFuncionariaController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer'];

    public function index(Request $request, CarpetaFuncionariaService $service)
    {
        return response()->view('carpetas-funcionarias.index', [
            'central' => $service->esCentral($request->user()),
            'carpetas' => $service->visibles($request->user())->latest()->orderBy('id')->paginate(25),
        ], 200, self::HEADERS);
    }

    public function show(Request $request, string $carpeta, CarpetaFuncionariaService $service)
    {
        $registro = $service->visibles($request->user())->findOrFail($carpeta);
        $central = $service->esCentral($request->user());
        if ($central) {
            $registro->load('vinculos.establecimiento:id,nombre_establecimiento');
        }

        return response()->view('carpetas-funcionarias.show', ['carpeta' => $registro, 'central' => $central], 200, self::HEADERS);
    }

    public function store(Request $request, CarpetaFuncionariaService $service)
    {
        abort_unless($service->esCentral($request->user()), 403);
        $rut = VinculosPadronService::normalizeRun($request->request->all()['rut'] ?? null);
        if ($rut === null) {
            return $this->volverConError('Ingresa un RUN con dígito verificador válido.');
        }

        try {
            $resultado = $service->crear($rut);
            $status = match ($resultado['estado']) {
                'creada' => 201,
                'reutilizada' => 200,
                default => 422,
            };
            DB::table('funcionario_consulta_audits')->insert([
                'request_id' => (string) Str::uuid(),
                'user_id' => $request->user()->id,
                'http_status' => $status,
                'outcome' => 'carpeta_crear:'.$resultado['estado'],
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            return $this->volverConError('No se pudo completar la operación. Intenta nuevamente.');
        }

        if ($status === 422) {
            return $this->volverConError(match ($resultado['motivo']) {
                'sin_coincidencia' => 'No se encuentra registro para el RUN ingresado.',
                'dependencia_ac_en_revision' => 'Revisión requerida. Comprueba la autorización de Administración Central y los vínculos de agosto de 2026.',
                default => 'Revisión requerida. Comprueba los establecimientos y RBD del padrón de agosto de 2026.',
            });
        }

        return redirect()->route('carpetas-funcionarias.show', $resultado['id'])
            ->withHeaders(self::HEADERS)
            ->with('success', $resultado['estado'] === 'creada' ? 'Carpeta creada.' : 'Se abrió la carpeta existente.');
    }

    private function volverConError(string $message)
    {
        return redirect()->route('carpetas-funcionarias.index')->withHeaders(self::HEADERS)->withErrors(['rut' => $message]);
    }
}
