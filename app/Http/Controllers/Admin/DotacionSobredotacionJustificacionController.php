<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DotacionSobredotacionJustificacion;
use App\Models\Establecimiento;
use App\Services\Dotacion\DocentesDisposicionService;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionProceso2027Calculator;
use App\Support\DotacionSobredotacionCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DotacionSobredotacionJustificacionController extends Controller
{
    public function store(Request $request, Establecimiento $establecimiento): RedirectResponse
    {
        $this->authorizeRequest($request, $establecimiento);
        $usuario = $request->user();
        $variosDestinosDisponibles = DotacionSobredotacionJustificacion::variosDestinosDisponibles();
        $destinosIngresados = $request->input('destinos');
        if (is_array($destinosIngresados)) {
            foreach ($destinosIngresados as &$destino) {
                if (is_string($destino['horas'] ?? null)) {
                    $destino['horas'] = str_replace(',', '.', trim($destino['horas']));
                }
            }
            unset($destino);
            $request->merge(['destinos' => $destinosIngresados]);
        }
        $reglasDestinos = $variosDestinosDisponibles ? [
            'destinos' => ['exclude_unless:decision,'.DotacionSobredotacionJustificacion::DESTINACION, 'required', 'array', 'min:1'],
            'destinos.*' => ['required', 'array:id,horas'],
            'destinos.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'destinos.*.horas' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999.99'],
        ] : [
            'destino_id' => ['exclude_unless:decision,'.DotacionSobredotacionJustificacion::DESTINACION, 'required', 'integer', 'min:1'],
        ];

        $datos = $request->validate([
            'anio' => ['required', 'integer', 'min:2020', 'max:2100'],
            'bloque' => ['required', Rule::in(['plan_estudio', 'parvularia', 'pie'])],
            'tipo_horas' => ['required', Rule::in(['titular', 'contrata'])],
            'docente_rut' => ['required', 'string', 'max:32'],
            'decision' => ['sometimes', 'required', Rule::in([DotacionSobredotacionJustificacion::AJUSTE, DotacionSobredotacionJustificacion::DESTINACION])],
            ...$reglasDestinos,
            'justificacion' => ['required', 'string', 'min:10', 'max:3000'],
            'nivel_ensenanza' => ['required', Rule::in(array_keys(DotacionSobredotacionJustificacion::NIVELES_ENSENANZA))],
            'areas_desempeno_ids' => ['required', 'array', 'min:1'],
            'areas_desempeno_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ], [
            'decision.required' => 'Seleccione una decisión para estas horas.',
            'decision.in' => 'Seleccione una decisión disponible para estas horas.',
            'destino_id.required' => 'Seleccione el establecimiento de destino.',
            'destinos.required' => 'Agregue al menos un establecimiento de destino.',
            'destinos.*.id.required' => 'Seleccione un establecimiento de destino.',
            'destinos.*.id.distinct' => 'Seleccione cada establecimiento una sola vez.',
            'destinos.*.horas.required' => 'Ingrese las horas para este establecimiento.',
            'destinos.*.horas.min' => 'Ingrese una cantidad de horas mayor que cero.',
            'destinos.*.horas.decimal' => 'Ingrese las horas con hasta dos decimales.',
            'nivel_ensenanza.required' => 'Seleccione el nivel de enseñanza.',
            'nivel_ensenanza.in' => 'Seleccione uno de los niveles de enseñanza disponibles.',
            'areas_desempeno_ids.required' => 'Seleccione una o más áreas de enseñanza docente.',
            'areas_desempeno_ids.*.distinct' => 'No repita las áreas de enseñanza.',
        ]);

        abort_unless(DotacionSobredotacionJustificacion::ensenanzaDisponible(), 503,
            'Ejecute la migración de nivel y áreas de enseñanza antes de guardar justificaciones.');
        if (isset($datos['decision'])) {
            abort_unless(DotacionSobredotacionJustificacion::decisionDisponible(), 503,
                'Ejecute la migración de decisiones de Sobredotación antes de guardar la decisión.');
        }
        $destinoId = null;
        $propuestas = [];
        $destinoDisponible = isset($datos['decision']) && DotacionSobredotacionJustificacion::destinoDisponible();
        if (($datos['decision'] ?? null) === DotacionSobredotacionJustificacion::DESTINACION) {
            abort_unless($destinoDisponible, 503, 'Ejecute la migración de destinos de Sobredotación antes de guardar una destinación.');
            $destinos = $datos['destinos'] ?? [['id' => $datos['destino_id'], 'horas' => null]];
            $propuestas = $this->validarDestinos($establecimiento, $destinos, $variosDestinosDisponibles);
            $destinoId = count($propuestas) === 1 ? $propuestas[0]['id'] : null;
        }
        $ids = array_map('intval', $datos['areas_desempeno_ids']);
        $areas = DotacionSobredotacionJustificacion::areasDocentesActivas()->whereIn('id', $ids)->values();
        if ($areas->count() !== count($ids)) {
            throw ValidationException::withMessages(['areas_desempeno_ids' => 'Seleccione únicamente áreas de desempeño docente activas del catálogo.']);
        }

        $anio = (int) $datos['anio'];
        $data = DotacionEstablecimientoCalculator::build($establecimiento, $anio);
        $proceso2027 = DotacionProceso2027Calculator::resumen($establecimiento, $anio, $data);
        if ($proceso2027['aplica'] ?? false) {
            $data['docentes'] = collect($proceso2027['docentes'])
                ->reject(fn (array $docente) => isset($docente['cupo_contrata_id']))
                ->values();
        }
        $sobredotacion = DotacionSobredotacionCalculator::build(
            $data['docentes'], $data['resumen'], data_get($data, 'asignacion.necesidades.funciones', [])
        );
        $rut = DotacionEstablecimientoCalculator::normalizeRut($datos['docente_rut']);
        $horas = DotacionSobredotacionJustificacion::horasVacantes(
            $sobredotacion, $datos['bloque'], $rut, $datos['tipo_horas']
        );

        if ($rut === '' || $horas <= 0.01) {
            throw ValidationException::withMessages([
                'docente_rut' => 'Este docente ya no tiene horas sin asignación de ese tipo y bloque. Actualiza el detalle.',
            ]);
        }

        if (round(array_sum(array_column($propuestas, 'horas')), 2) > $horas) {
            throw ValidationException::withMessages([
                'destinos' => 'Las horas propuestas superan las '.DotacionEstablecimientoCalculator::formatHoras($horas).' h disponibles para este bloque y tipo de contrato.',
            ]);
        }

        $justificacion = DotacionSobredotacionJustificacion::query()->firstOrNew([
            'establecimiento_id' => $establecimiento->id,
            'anio' => $anio,
            'docente_rut_normalizado' => $rut,
            'bloque' => $datos['bloque'],
            'tipo_horas' => $datos['tipo_horas'],
        ]);
        if (! $justificacion->exists) {
            $justificacion->created_by = $usuario->id;
        }
        $justificacion->fill([
            'horas_detectadas' => $horas,
            'justificacion' => trim($datos['justificacion']),
            'nivel_ensenanza' => $datos['nivel_ensenanza'],
            'areas_ensenanza' => $areas->map(fn ($area) => ['id' => (int) $area->id, 'nombre' => $area->nombre])->all(),
            'updated_by' => $usuario->id,
        ]);
        if (isset($datos['decision'])) {
            $justificacion->decision = $datos['decision'];
            if ($destinoDisponible) {
                $justificacion->destino_id = $destinoId;
            }
            if ($variosDestinosDisponibles) {
                $justificacion->destinos_propuestos = $propuestas ?: null;
            }
        }
        $justificacion->save();

        return redirect()->to(route('admin.dotacion-establecimiento.show', [
            $establecimiento, 'anio' => $anio, 'tab' => 'sobredotacion',
        ]).'#vacantes-'.$datos['bloque'])->with('success', 'Justificación guardada para el docente y bloque seleccionados.');
    }

    private function validarDestinos(Establecimiento $origen, array $propuestas, bool $variosDestinos): array
    {
        $catalogo = DocentesDisposicionService::establecimientos()->whereKeyNot($origen->id)
            ->whereKey(array_column($propuestas, 'id'))->get(['id', 'rbd', 'nombre_establecimiento'])->keyBy('id');
        $destinos = [];
        foreach ($propuestas as $indice => $propuesta) {
            $establecimiento = $catalogo->get($propuesta['id']);
            if (! $establecimiento) {
                throw ValidationException::withMessages([
                    ($variosDestinos ? "destinos.$indice.id" : 'destino_id') => 'Seleccione otro establecimiento del catálogo de Dotación.',
                ]);
            }
            $destinos[] = [
                'id' => (int) $establecimiento->id,
                'nombre' => $establecimiento->rbd.' · '.$establecimiento->nombre_establecimiento,
                'horas' => $propuesta['horas'] === null ? null : (float) $propuesta['horas'],
            ];
        }

        return $destinos;
    }

    public function destroy(Request $request, Establecimiento $establecimiento, int $justificacion): RedirectResponse
    {
        $this->authorizeRequest($request, $establecimiento);
        $datos = $request->validate(['anio' => ['required', 'integer', 'min:2020', 'max:2100']]);
        $anio = (int) $datos['anio'];
        $registro = DotacionSobredotacionJustificacion::query()
            ->whereKey($justificacion)
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', $anio)
            ->firstOrFail();
        $bloque = $registro->bloque;
        $rut = DotacionEstablecimientoCalculator::normalizeRut($registro->docente_rut_normalizado);
        $registro->delete();

        $quedanJustificaciones = in_array($rut,
            DotacionSobredotacionJustificacion::rutsJustificados((int) $establecimiento->id, $anio), true);
        $mensaje = $quedanJustificaciones
            ? 'Justificación eliminada. El docente conserva otras justificaciones en este establecimiento y año; sigue excluido de otras funciones.'
            : 'Justificación eliminada. Se retiró la exclusión por justificación; el docente podrá seleccionarse según su saldo y los requisitos de la función.';

        return redirect()->to(route('admin.dotacion-establecimiento.show', [
            $establecimiento, 'anio' => $anio, 'tab' => 'sobredotacion',
        ]).'#vacantes-'.$bloque)->with('success', $mensaje);
    }

    private function authorizeRequest(Request $request, Establecimiento $establecimiento): void
    {
        $usuario = $request->user();
        $rol = $usuario?->activeRoleName();
        abort_unless(in_array($rol, ['admin', 'supervisor_plani'], true)
            || ($rol === 'funcionario_directivo_estab'
                && (int) $usuario->establecimiento_id === (int) $establecimiento->id), 403);
        abort_if((bool) $establecimiento->sala_cuna, 404);
        abort_unless(Schema::hasTable('dotacion_sobredotacion_justificaciones'), 503,
            'Debe ejecutar las migraciones antes de gestionar justificaciones.');
    }
}
