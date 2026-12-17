<?php

namespace App\Http\Controllers\Funcionarios;

use App\Exports\LaboresEsencialesExport;
use App\Http\Controllers\Controller;
use App\Models\Establecimiento;
use App\Models\LaborEsencial;
use App\Services\Funcionarios\LaboresEsencialesService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LaboresEsencialesController extends Controller
{
    public function __construct(private LaboresEsencialesService $servicio) {}

    public function index(Request $request): View
    {
        $usuario = $request->user();
        $verano = $this->servicio->veranoActual();
        $labores = LaborEsencial::LABORES;
        if (in_array($usuario->activeRoleName(), LaboresEsencialesService::ROLES_CENTRALES, true)) {
            $veranos = $this->veranos($verano);
            $filtros = $this->filtros($request, $veranos, $verano);
            $nomina = $this->servicio->consultaCentral($filtros)->paginate(25)->appends($filtros);
            $establecimientos = Establecimiento::query()->orderBy('nombre_establecimiento')
                ->get(['id', 'nombre_establecimiento', 'rbd', 'comuna']);
            $comunas = $establecimientos->pluck('comuna')->filter()->unique()->sort();

            return view('labores-esenciales.consulta', compact('nomina', 'filtros', 'establecimientos', 'comunas', 'veranos', 'labores'));
        }

        $establecimiento = $this->servicio->establecimiento($usuario);
        $elegibles = $this->servicio->elegibles($establecimiento);
        $nomina = $this->servicio->nomina($establecimiento, $verano)->orderBy('id')->get();
        $revision = (int) $nomina->max('revision');
        $maximo = LaboresEsencialesService::MAXIMO;

        return view('labores-esenciales.registro', compact('establecimiento', 'verano', 'labores', 'elegibles', 'nomina', 'revision', 'maximo'));
    }

    public function guardar(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'establecimiento_id' => ['prohibited'],
            'verano' => ['required', 'integer', Rule::in([$this->servicio->veranoActual()])],
            'revision' => ['required', 'integer', 'min:0'],
            'asignaciones' => ['required', 'array', 'list', 'max:'.LaboresEsencialesService::MAXIMO],
            'asignaciones.*' => ['array:rut,labor'],
            'asignaciones.*.labor' => ['bail', 'nullable', 'required_with:asignaciones.*.rut', 'string', Rule::in(array_keys(LaborEsencial::LABORES))],
            'asignaciones.*.rut' => ['bail', 'nullable', 'required_with:asignaciones.*.labor', 'string', 'max:20', 'distinct:strict'],
        ], [
            'verano.*' => 'La temporada cambió. Vuelve a abrir la nómina del verano actual.',
            'asignaciones.required' => 'Informa al menos un asistente y su labor.',
            'asignaciones.max' => 'Puedes informar hasta cuatro asistentes por establecimiento.',
            'asignaciones.*.labor.*' => 'Elige una labor para el asistente.',
            'asignaciones.*.rut.required_with' => 'Elige un asistente para esta labor.',
            'asignaciones.*.rut.distinct' => 'Cada asistente puede aparecer una sola vez.',
        ]);

        $this->servicio->guardar($request->user(), (int) $datos['verano'], (int) $datos['revision'], $datos['asignaciones']);

        return to_route('labores-esenciales.index')->with('success', 'Se guardó la nómina de labores esenciales.');
    }

    public function excel(Request $request, LaboresEsencialesExport $excel): StreamedResponse
    {
        $verano = $this->servicio->veranoActual();
        $filtros = $this->filtros($request, $this->veranos($verano), $verano);

        return $excel->descargar($this->servicio->consultaCentral($filtros)->get(), $filtros['verano']);
    }

    private function veranos(int $actual): Collection
    {
        return LaborEsencial::query()->distinct()->pluck('verano')->push($actual)->unique()->sortDesc();
    }

    private function filtros(Request $request, Collection $veranos, int $actual): array
    {
        $filtros = $request->validate([
            'verano' => ['sometimes', 'integer', Rule::in($veranos)],
            'comuna' => ['nullable', 'string', 'max:120'],
            'establecimiento_id' => ['nullable', 'integer', 'min:1', 'exists:establecimientos,id'],
            'labor' => ['nullable', 'string', Rule::in(array_keys(LaborEsencial::LABORES))],
        ], ['verano.*' => 'Selecciona un verano disponible.']);

        return $filtros + ['verano' => $actual];
    }
}
