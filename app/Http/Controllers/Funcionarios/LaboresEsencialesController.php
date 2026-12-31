<?php

namespace App\Http\Controllers\Funcionarios;

use App\Exports\LaboresEsencialesExport;
use App\Http\Controllers\Controller;
use App\Models\Establecimiento;
use App\Models\LaborEsencial;
use App\Models\ReporteLaborEsencial;
use App\Services\Funcionarios\LaboresEsencialesService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LaboresEsencialesController extends Controller
{
    public function __construct(private LaboresEsencialesService $servicio) {}

    public function index(Request $request): View
    {
        $usuario = $request->user();
        $dias = ReporteLaborEsencial::dias();
        $labores = LaborEsencial::LABORES;
        if (in_array($usuario->activeRoleName(), LaboresEsencialesService::ROLES_CENTRALES, true)) {
            $veranos = $this->veranosAnteriores();
            $filtros = $this->filtros($request, $veranos);
            $consulta = $this->servicio->consultaCentral($filtros);
            $nomina = $consulta->paginate(25)->appends($filtros);
            $gestionaCupos = $usuario->activeRoleName() === 'admin' && ! isset($filtros['verano'])
                && Schema::hasColumn('establecimientos', 'labores_seis_cupos_2027');
            $establecimientos = Establecimiento::query()->orderBy('nombre_establecimiento')
                ->select('id', 'nombre_establecimiento', 'rbd', 'comuna')
                ->when($gestionaCupos, fn ($q) => $q->addSelect('labores_seis_cupos_2027'))->get();
            $comunas = $establecimientos->pluck('comuna')->filter()->unique()->sort();

            return view('labores-esenciales.consulta', compact('nomina', 'filtros', 'establecimientos', 'comunas', 'veranos', 'labores', 'dias', 'gestionaCupos'));
        }

        $establecimiento = $this->servicio->establecimiento($usuario);
        $datos = $request->validate(['fecha' => ['sometimes', 'string', Rule::in(array_keys($dias))]], [
            'fecha.*' => 'Selecciona una fecha del 1 al 15 de enero de 2027.',
        ]);
        $hoy = today()->toDateString();
        $fecha = $datos['fecha'] ?? (isset($dias[$hoy]) ? $hoy : ReporteLaborEsencial::INICIO);
        $reportes = $this->servicio->reportes($establecimiento)->with('asignaciones')->get()->keyBy('fecha');
        $reporte = $reportes->get($fecha);
        $nomina = $reporte?->asignaciones ?? collect();
        $revision = $reporte?->revision ?? 0;
        $registroHabilitado = $this->servicio->registroHabilitado();
        $elegibles = $registroHabilitado ? $this->servicio->elegibles($establecimiento) : collect();
        $maximo = $this->servicio->cupoDiario($establecimiento);
        $anterior = LaborEsencial::query()->where('establecimiento_id', $establecimiento->id)
            ->where('verano', 2027)->orderBy('id')->get();

        return view('labores-esenciales.registro', compact(
            'establecimiento', 'dias', 'fecha', 'reportes', 'reporte', 'labores', 'elegibles', 'nomina', 'revision', 'maximo', 'anterior',
            'registroHabilitado'
        ));
    }

    public function actualizarCupo(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'establecimiento_cupo' => ['required', 'integer', 'min:1'],
            'cupo' => ['required', 'integer', Rule::in([LaboresEsencialesService::MAXIMO, LaboresEsencialesService::MAXIMO_AMPLIADO])],
        ], [
            'establecimiento_cupo.*' => 'Selecciona un establecimiento.',
            'cupo.*' => 'El cupo diario debe ser de 4 o 6 personas.',
        ]);

        $ee = Establecimiento::findOrFail($datos['establecimiento_cupo']);
        $cupo = (int) $datos['cupo'];
        $ee->labores_seis_cupos_2027 = $cupo === LaboresEsencialesService::MAXIMO_AMPLIADO;
        $ee->save();

        return back()->with('success', "{$ee->nombre_establecimiento} tiene un cupo de $cupo personas por día.")
            ->with('cupo_actualizado', true);
    }

    public function guardar(Request $request): RedirectResponse
    {
        $this->servicio->exigirRegistroHabilitado();

        $datos = $request->validate([
            'establecimiento_id' => ['prohibited'],
            'fecha' => ['bail', 'required', 'string', Rule::in(array_keys(ReporteLaborEsencial::dias()))],
            'revision' => ['required', 'integer', 'min:0'],
            'sin_personal' => ['sometimes', 'boolean'],
            'asignaciones' => ['sometimes', 'array', 'list', 'max:'.LaboresEsencialesService::MAXIMO_AMPLIADO],
            'asignaciones.*' => ['array:rut,labor'],
            'asignaciones.*.labor' => ['bail', 'nullable', 'required_with:asignaciones.*.rut', 'string', Rule::in(array_keys(LaborEsencial::LABORES))],
            'asignaciones.*.rut' => ['bail', 'nullable', 'required_with:asignaciones.*.labor', 'string', 'max:20', 'distinct:strict'],
        ], [
            'fecha.*' => 'Selecciona una fecha del 1 al 15 de enero de 2027.',
            'asignaciones.max' => 'La nómina admite hasta :max filas.',
            'asignaciones.*.labor.*' => 'Elige una labor para el asistente.',
            'asignaciones.*.rut.required_with' => 'Elige un asistente para esta labor.',
            'asignaciones.*.rut.distinct' => 'Cada asistente puede aparecer una sola vez por día.',
        ]);

        $fecha = $datos['fecha'];
        $cantidad = $this->servicio->guardar($request->user(), $fecha, (int) $datos['revision'],
            $datos['asignaciones'] ?? [], (bool) ($datos['sin_personal'] ?? false));
        $dia = ReporteLaborEsencial::dias()[$fecha]->format('d/m/Y');
        $personas = $cantidad === 1 ? '1 persona' : "$cantidad personas";

        return to_route('labores-esenciales.index', ['fecha' => $fecha])
            ->with('success', "Reporte del $dia enviado con $personas.");
    }

    public function excel(Request $request, LaboresEsencialesExport $excel): StreamedResponse
    {
        $filtros = $this->filtros($request, $this->veranosAnteriores());
        $nomina = $this->servicio->consultaCentral($filtros)->get();

        $establecimientos = isset($filtros['verano']) ? collect() : Establecimiento::query()
            ->when($filtros['establecimiento_id'] ?? null, fn ($q, $id) => $q->whereKey($id))
            ->when($filtros['comuna'] ?? null, fn ($q, $comuna) => $q->where('comuna', $comuna))
            ->orderBy('comuna')->orderBy('nombre_establecimiento')->orderBy('id')
            ->get(['id', 'comuna', 'rbd', 'nombre_establecimiento']);

        return $excel->descargar($nomina, $filtros, $establecimientos);
    }

    private function veranosAnteriores(): Collection
    {
        return LaborEsencial::query()->distinct()->pluck('verano')->sortDesc();
    }

    private function filtros(Request $request, Collection $veranos): array
    {
        $filtros = $request->validate([
            'verano' => ['nullable', 'integer', Rule::in($veranos)],
            'fecha' => ['nullable', 'string', Rule::in(array_keys(ReporteLaborEsencial::dias()))],
            'comuna' => ['nullable', 'string', 'max:120'],
            'establecimiento_id' => ['nullable', 'integer', 'min:1', 'exists:establecimientos,id'],
            'labor' => ['nullable', 'string', Rule::in(array_keys(LaborEsencial::LABORES))],
        ], [
            'verano.*' => 'Selecciona un proceso disponible.',
            'fecha.*' => 'Selecciona una fecha del 1 al 15 de enero de 2027.',
        ]);

        if (isset($filtros['verano'])) {
            unset($filtros['fecha']);
        }

        return array_filter($filtros, fn ($valor) => $valor !== null);
    }
}
