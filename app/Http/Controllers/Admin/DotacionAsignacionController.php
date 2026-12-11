<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DotacionCursoCombinado;
use App\Models\DotacionDocenteAsignacion;
use App\Models\DotacionEstablecimientoConfiguracion;
use App\Models\DotacionFuncionEstablecimiento;
use App\Models\DotacionFuncionRegla;
use App\Models\DotacionNoRenovacion;
use App\Models\Establecimiento;
use App\Models\EstablecimientoCurso;
use App\Services\Dotacion\ContratacionHabilitacionService;
use App\Services\Dotacion\NoRenovacionService;
use App\Support\DocenteHorasNoLectivasCalculator;
use App\Support\DotacionAcompanamientoParvularia;
use App\Support\DotacionAsignacionCalculator;
use App\Support\DotacionAsignacionElegibilidad2027;
use App\Support\DotacionContratoPlanCalculator;
use App\Support\DotacionContratoParvulariaCalculator;
use App\Support\DotacionCierreParvularia;
use App\Support\DotacionAsignacionPorCursoBloque;
use App\Support\DotacionCursoCombinadoCalculator;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionFuncionesNormativas2027;
use App\Support\DotacionProfesionDocenteResolver;
use App\Support\DotacionDocentesSubsector;
use App\Support\DotacionProceso2027Calculator;
use App\Support\DotacionPlanTitularPrimero;
use App\Support\DotacionReservaNoNormativa;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DotacionAsignacionController extends Controller
{
    private const PARVULARIA_CPEIP_LABEL = 'NT JEC · CPEIP 65/35';

    private array $allowedRoles = ['admin', 'funcionario_directivo_estab', 'coordinador_uatp', 'coordinador_gdp', 'supervisor_plani'];

    public function store(Request $request, Establecimiento $establecimiento): RedirectResponse
    {
        $this->authorizeScope($request, $establecimiento);

        $data = $request->validate([
            'anio' => ['required', 'integer', 'min:2020', 'max:2100'],
            'docente_rut' => ['required', 'string', 'max:32'],
            'estamento_cobertura' => ['required', 'in:docente,asistente'],
            'tipo_asignacion' => ['required', 'string', 'max:64'],
            'subtipo_asignacion' => ['nullable', 'string', 'max:64'],
            'subvencion' => ['nullable', 'string', 'max:80'],
            'necesidad_key' => ['nullable', 'string', 'max:180'],
            'establecimiento_curso_id' => ['nullable', 'integer'],
            'dotacion_curso_combinado_id' => ['nullable', 'integer'],
            'dotacion_curso_combinado_asignatura_id' => ['nullable', 'integer'],
            'plan_estudio_id' => ['nullable', 'integer'],
            'plan_bloque_id' => ['nullable', 'integer'],
            'asignatura_id' => ['nullable', 'integer'],
            'asignatura_nombre' => ['nullable', 'string', 'max:255'],
            'dotacion_funcion_id' => ['nullable', 'integer', 'min:1'],
            'dotacion_funcion_regla_id' => ['nullable', 'integer', 'min:1'],
            'horas_plan_pedagogicas' => ['nullable', 'numeric', 'min:0'],
            'horas_contrato' => ['nullable', 'numeric', 'min:0'],
            'observacion' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($data['tipo_asignacion'] === 'reserva_no_normativa') {
            throw ValidationException::withMessages(['tipo_asignacion' => 'Use el bloque de traspaso para reservar horas no normativas.']);
        }

        $this->validateDirectorAdpAssignment($establecimiento, (int) $data['anio'], $data);

        $persona = $this->findPersonal(
            $establecimiento,
            (int) $data['anio'],
            $data['docente_rut'],
            (string) $data['estamento_cobertura']
        );
        if (! $persona) {
            $label = $data['estamento_cobertura'] === 'asistente' ? 'asistente de la educación' : 'docente';
            return back()->withInput()->withErrors(['docente_rut' => 'La persona seleccionada no corresponde a un '.$label.' vigente del establecimiento.']);
        }

        if ($this->bloqueaTrabajoColaborativo($persona, $data)) {
            return back()->withInput()->withErrors(['docente_rut' => 'Las horas de trabajo colaborativo PIE no pueden asignarse a Educadora Diferencial ni a Coordinador/a PIE.']);
        }

        $this->validatePlanHoursAvailable($establecimiento, $data);
        DB::transaction(function () use ($request, $establecimiento, $persona, $data): void {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            // Calcular el contrato incremental con las horas vigentes bajo el bloqueo.
            $payload = $this->buildPayload($request, $establecimiento, $persona, $data);
            $this->validatePlanHoursAvailable($establecimiento, $payload);
            $payload = $this->ajustarCierreParvularia($establecimiento, $persona, $payload);
            $this->validateAcompanamientoParvularia($establecimiento, $payload);
            $this->validateLimiteAulaParvularia($establecimiento, $payload);
            $this->validateVirtualAssignment($establecimiento, $persona, $payload);
            $this->validateProceso2027Assignment($establecimiento, $persona, $payload);
            DotacionDocenteAsignacion::create($payload);
            $this->recalcularContratoAulaParvularia($establecimiento, (int) $payload['anio'], (string) $payload['docente_rut_normalizado']);
            $this->recalcularContratoAulaDocente($establecimiento, (int) $payload['anio'], (string) $payload['docente_rut_normalizado']);
        });

        return back()->with('success', 'Asignación de horas guardada correctamente.');
    }

    public function update(Request $request, Establecimiento $establecimiento, DotacionDocenteAsignacion $asignacion): RedirectResponse
    {
        $this->authorizeScope($request, $establecimiento);
        abort_unless((int) $asignacion->establecimiento_id === (int) $establecimiento->id, 404);
        if ($asignacion->tipo_asignacion === 'reserva_no_normativa') {
            throw ValidationException::withMessages(['horas_contrato' => 'Para modificar una reserva, libérela y registre un nuevo traspaso.']);
        }

        $data = $request->validate([
            'docente_rut' => ['required', 'string', 'max:32'],
            'estamento_cobertura' => ['nullable', 'in:docente,asistente'],
            'horas_plan_pedagogicas' => ['nullable', 'numeric', 'min:0'],
            'horas_contrato' => ['nullable', 'numeric', 'min:0'],
            'subvencion' => ['nullable', 'string', 'max:80'],
            'observacion' => ['nullable', 'string', 'max:2000'],
        ]);

        $estamentoCobertura = (string) ($data['estamento_cobertura'] ?? $asignacion->estamento_cobertura ?? 'docente');
        $data['estamento_cobertura'] = $estamentoCobertura;
        $persona = $this->findPersonal($establecimiento, (int) $asignacion->anio, $data['docente_rut'], $estamentoCobertura);
        if (! $persona) {
            $label = $estamentoCobertura === 'asistente' ? 'asistente de la educación' : 'docente';
            return back()->withInput()->withErrors(['docente_rut' => 'La persona seleccionada no corresponde a un '.$label.' vigente del establecimiento.']);
        }
        if ($this->bloqueaTrabajoColaborativo($persona, ['tipo_asignacion' => $asignacion->tipo_asignacion])) {
            return back()->withInput()->withErrors(['docente_rut' => 'Las horas de trabajo colaborativo PIE no pueden asignarse a Educadora Diferencial ni a Coordinador/a PIE.']);
        }

        $context = array_merge($asignacion->toArray(), $data, [
            'anio' => $asignacion->anio,
            'tipo_asignacion' => $asignacion->tipo_asignacion,
            'necesidad_key' => $asignacion->necesidad_key,
        ]);
        $this->validateDirectorAdpAssignment($establecimiento, (int) $asignacion->anio, $context);
        $this->validatePlanHoursAvailable($establecimiento, $context, $asignacion);

        $request->merge([
            'anio' => $asignacion->anio,
            'tipo_asignacion' => $asignacion->tipo_asignacion,
            'subtipo_asignacion' => $asignacion->subtipo_asignacion,
            'necesidad_key' => $asignacion->necesidad_key,
            'establecimiento_curso_id' => $asignacion->establecimiento_curso_id,
            'dotacion_curso_combinado_id' => $asignacion->dotacion_curso_combinado_id,
            'dotacion_curso_combinado_asignatura_id' => $asignacion->dotacion_curso_combinado_asignatura_id,
            'plan_estudio_id' => $asignacion->plan_estudio_id,
            'plan_bloque_id' => $asignacion->plan_bloque_id,
            'asignatura_id' => $asignacion->asignatura_id,
            'asignatura_nombre' => $asignacion->asignatura_nombre,
            'dotacion_funcion_id' => $asignacion->dotacion_funcion_id,
            'dotacion_funcion_regla_id' => $asignacion->dotacion_funcion_regla_id,
            'estamento_cobertura' => $estamentoCobertura,
        ]);
        DB::transaction(function () use ($request, $establecimiento, $persona, $data, $asignacion): void {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            $rutAnterior = (string) $asignacion->docente_rut_normalizado;
            $asignacion->refresh();
            if ((string) $asignacion->docente_rut_normalizado !== $rutAnterior || $asignacion->estado !== 'activa') {
                throw ValidationException::withMessages(['docente_rut' => 'La asignación cambió de docente o dejó de estar activa. Actualice la página antes de editarla.']);
            }
            $payload = $this->buildPayload($request, $establecimiento, $persona, array_merge($asignacion->toArray(), $data), $asignacion);
            if (DotacionReservaNoNormativa::esVinculacionTitularParvularia($asignacion)
                && DotacionEstablecimientoCalculator::normalizeRut($rutAnterior) === $payload['docente_rut_normalizado']) {
                $payload['fuente_calculo'] = DotacionReservaNoNormativa::FUENTE_VINCULACION_TITULAR_PARVULARIA;
            }
            $payload['updated_by'] = $request->user()?->id;
            $this->validatePlanHoursAvailable($establecimiento, $payload, $asignacion);
            $payload = $this->ajustarCierreParvularia($establecimiento, $persona, $payload, $asignacion);
            $this->validateAcompanamientoParvularia($establecimiento, $payload, $asignacion);
            $this->validateLimiteAulaParvularia($establecimiento, $payload, $asignacion);
            $this->validateVirtualAssignment($establecimiento, $persona, $payload, $asignacion);
            $this->validateProceso2027Assignment($establecimiento, $persona, $payload, $asignacion);
            $asignacion->update($payload);
            $this->recalcularContratoAulaParvularia($establecimiento, (int) $asignacion->anio, $rutAnterior);
            $this->recalcularContratoAulaParvularia($establecimiento, (int) $payload['anio'], (string) $payload['docente_rut_normalizado']);
            $this->recalcularContratoAulaDocente($establecimiento, (int) $asignacion->anio, $rutAnterior);
            $this->recalcularContratoAulaDocente($establecimiento, (int) $payload['anio'], (string) $payload['docente_rut_normalizado']);
        });

        return back()->with('success', 'Asignación de horas actualizada correctamente.');
    }

    public function storeReserva(Request $request, Establecimiento $establecimiento): RedirectResponse
    {
        $this->authorizeScope($request, $establecimiento);
        $data = $request->validate([
            'anio' => ['required', 'integer', 'in:2027'],
            'docente_rut' => ['required', 'string', 'max:32'],
            'horas_contrato' => ['required', 'numeric', 'min:1', 'max:999'],
        ]);

        DB::transaction(function () use ($request, $establecimiento, $data): void {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            $proceso = DotacionProceso2027Calculator::resumen($establecimiento, 2027);
            if (! ($proceso['asignacion_habilitada'] ?? false)) {
                throw ValidationException::withMessages([
                    'anio' => 'Complete las etapas previas y configure máximos suficientes antes de traspasar horas.',
                ]);
            }

            $docentes = DotacionReservaNoNormativa::elegibles($proceso);
            $rut = DotacionEstablecimientoCalculator::normalizeRut($data['docente_rut']);
            $seleccionado = DotacionReservaNoNormativa::opciones($docentes)->first(fn (array $docente) =>
                DotacionEstablecimientoCalculator::normalizeRut((string) ($docente['rut_normalizado'] ?? $docente['rut'])) === $rut
            );
            if (! $seleccionado) {
                throw ValidationException::withMessages([
                    'docente_rut' => 'Seleccione un docente con al menos 1 h reservable. La contrata sólo se permite con fuero maternal u horas gremiales y después de su saldo titular.',
                ]);
            }

            $fase = DotacionReservaNoNormativa::faseParaDocente($seleccionado);
            $maximo = DotacionReservaNoNormativa::maximoParaDocente($proceso, $seleccionado, $fase);
            $horas = round((float) $data['horas_contrato'], 2);
            if ($horas > $maximo + 0.001) {
                throw ValidationException::withMessages([
                    'horas_contrato' => 'Puede traspasar como máximo '.DotacionEstablecimientoCalculator::formatHoras($maximo).' h: se respeta el saldo individual, el bloque contractual y el saldo no normativo del establecimiento.',
                ]);
            }

            DotacionDocenteAsignacion::create([
                'anio' => 2027,
                'establecimiento_id' => $establecimiento->id,
                'docente_rut' => $seleccionado['rut'],
                'docente_rut_normalizado' => $rut,
                'docente_nombre' => $seleccionado['nombre'],
                'declaracion_sostenedor_id' => $seleccionado['declaracion']->id ?? null,
                'estamento_cobertura' => 'docente',
                'tipo_asignacion' => 'reserva_no_normativa',
                'subtipo_asignacion' => $fase,
                'subvencion' => 'General',
                'necesidad_key' => 'reserva_no_normativa:'.Str::uuid(),
                'asignatura_nombre' => 'Horas para otras funciones',
                'horas_contrato' => $horas,
                'fuente_calculo' => 'Traspaso de saldo '.$fase.' a otras funciones por definir',
                'estado' => 'activa',
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]);
        });

        return back()->with('success', 'Horas traspasadas para otras funciones. Quedarán reservadas hasta vincularlas o liberarlas.');
    }

    public function vincularReserva(Request $request, Establecimiento $establecimiento, DotacionDocenteAsignacion $asignacion): RedirectResponse
    {
        $this->authorizeScope($request, $establecimiento);
        abort_unless((int) $asignacion->establecimiento_id === (int) $establecimiento->id
            && (int) $asignacion->anio === 2027 && $asignacion->tipo_asignacion === 'reserva_no_normativa'
            && $asignacion->estado === 'activa', 404);
        $data = $request->validate([
            'necesidad_key' => ['required', 'string', 'max:180'],
            'horas_contrato' => ['required', 'numeric', 'min:0.01', 'max:999'],
        ]);

        DB::transaction(function () use ($request, $establecimiento, $asignacion, $data): void {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            $reserva = DotacionDocenteAsignacion::query()->whereKey($asignacion->id)->lockForUpdate()->firstOrFail();
            abort_unless($reserva->tipo_asignacion === 'reserva_no_normativa' && $reserva->estado === 'activa', 404);
            $proceso = DotacionProceso2027Calculator::resumen($establecimiento, 2027);
            if (! ($proceso['funciones_no_normativas_habilitadas'] ?? false)) {
                throw ValidationException::withMessages(['necesidad_key' => 'Complete primero la cobertura obligatoria antes de vincular la reserva a una función.']);
            }
            $necesidades = data_get(DotacionEstablecimientoCalculator::build($establecimiento, 2027), 'asignacion.necesidades.funciones', []);
            $necesidad = collect($necesidades)->first(fn (array $item) =>
                ($item['key'] ?? '') === $data['necesidad_key']
                && (int) ($item['dotacion_funcion_id'] ?? 0) > 0
            );
            $horas = round((float) $data['horas_contrato'], 2);
            if (! $necesidad || $horas > (float) ($necesidad['horas_contrato_pendientes'] ?? 0) + 0.001
                || $horas > (float) $reserva->horas_contrato + 0.001) {
                throw ValidationException::withMessages(['horas_contrato' => 'La función ya no existe o sus horas pendientes son menores que las horas solicitadas. Actualice la página.']);
            }

            $campos = [
                'anio' => 2027,
                'docente_rut' => $reserva->docente_rut,
                'estamento_cobertura' => 'docente',
                'tipo_asignacion' => $necesidad['tipo_asignacion'],
                'subtipo_asignacion' => $necesidad['subtipo_asignacion'] ?? null,
                'subvencion' => $necesidad['subvencion'] ?? 'General',
                'necesidad_key' => $necesidad['key'],
                'dotacion_funcion_id' => $necesidad['dotacion_funcion_id'],
                'dotacion_funcion_regla_id' => $necesidad['dotacion_funcion_regla_id'] ?? null,
                'asignatura_nombre' => $necesidad['asignatura_nombre'] ?? $necesidad['titulo'],
                'horas_contrato' => $horas,
            ];
            $this->validateDirectorAdpAssignment($establecimiento, 2027, $campos);
            $request->merge($campos);
            $esTraspasoCompleto = abs((float) $reserva->horas_contrato - $horas) <= 0.001;
            if (! $esTraspasoCompleto) {
                $reserva->update(['horas_contrato' => round((float) $reserva->horas_contrato - $horas, 2)]);
            }
            $persona = $this->findPersonal($establecimiento, 2027, (string) $reserva->docente_rut, 'docente');
            if (! $persona) {
                throw ValidationException::withMessages(['docente_rut' => 'El docente de la reserva ya no tiene contrato vigente.']);
            }
            $payload = $this->buildPayload($request, $establecimiento, $persona, $campos, $esTraspasoCompleto ? $reserva : null);
            $payload['fuente_calculo'] = $reserva->subtipo_asignacion === 'titular'
                && DotacionProfesionDocenteResolver::perfilTitulo($persona)['es_educacion_parvulos']
                ? DotacionReservaNoNormativa::FUENTE_VINCULACION_TITULAR_PARVULARIA
                : 'Vinculada desde reserva de horas para otras funciones';
            $payload['_desde_reserva'] = true;
            $this->validateProceso2027Assignment($establecimiento, $persona, $payload, $esTraspasoCompleto ? $reserva : null);
            unset($payload['_desde_reserva']);
            if ($esTraspasoCompleto) {
                $payload['updated_by'] = $request->user()?->id;
                $payload['created_by'] = $reserva->created_by;
                $reserva->update($payload);
            } else {
                DotacionDocenteAsignacion::create($payload);
            }
        });

        return back()->with('success', 'Horas de la reserva vinculadas a la función seleccionada.');
    }

    public function destroy(Request $request, Establecimiento $establecimiento, DotacionDocenteAsignacion $asignacion): RedirectResponse
    {
        $this->authorizeScope($request, $establecimiento);
        abort_unless((int) $asignacion->establecimiento_id === (int) $establecimiento->id, 404);
        DB::transaction(function () use ($establecimiento, $asignacion): void {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            $this->deleteAssignmentAndRecalculate($establecimiento, $asignacion);
        });

        return back()->with('success', 'Asignación de horas eliminada correctamente.');
    }

    public function destroyDocenteAssignments(Request $request, Establecimiento $establecimiento): RedirectResponse
    {
        $this->authorizeScope($request, $establecimiento);
        $data = $request->validate([
            'anio' => ['required', 'integer', 'between:2020,2100'],
            'docente_rut' => ['required', 'string', 'max:40'],
            'asignaciones' => ['required', 'array', 'min:1', 'max:1000'],
            'asignaciones.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $anio = (int) $data['anio'];
        $rut = DotacionEstablecimientoCalculator::normalizeRut($data['docente_rut']);
        if ($rut === '') {
            throw ValidationException::withMessages(['docente_rut' => 'No fue posible identificar al docente. Actualice el detalle.']);
        }
        $ids = collect($data['asignaciones'])->map(fn ($id) => (int) $id);
        $cantidad = DB::transaction(function () use ($establecimiento, $anio, $rut, $ids): int {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            $rows = DotacionDocenteAsignacion::query()
                ->where('establecimiento_id', $establecimiento->id)->where('anio', $anio)
                ->where('estado', 'activa')
                ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($rows->count() !== $ids->count()
                || $rows->contains(fn ($row) => DotacionAsignacionCalculator::coverageEstamento($row) !== 'docente'
                    || DotacionEstablecimientoCalculator::normalizeRut($row->docente_rut_normalizado ?: $row->docente_rut) !== $rut)) {
                throw ValidationException::withMessages([
                    'asignaciones' => 'Las asignaciones cambiaron o alguna no corresponde a este docente, establecimiento y año. Actualice el detalle y seleccione nuevamente.',
                ]);
            }
            // El acompañamiento se retira antes del plan del que depende. Cada baja
            // reutiliza las restricciones y el recálculo de la eliminación individual.
            foreach ($rows->sortBy(fn ($row) => $row->tipo_asignacion === 'acompanamiento_parvularia' ? 0 : 1) as $row) {
                $this->deleteAssignmentAndRecalculate($establecimiento, $row);
            }

            return $rows->count();
        });

        return back()->with('success', 'Se eliminaron '.$cantidad.' asignación(es) del docente y se recalcularon sus horas y saldo.');
    }

    private function deleteAssignmentAndRecalculate(Establecimiento $establecimiento, DotacionDocenteAsignacion $asignacion): void
    {
        $asignacion->refresh();
        if ($asignacion->estado === 'no_renovada') {
            throw ValidationException::withMessages(['asignacion' => 'Esta asignación pertenece al historial de no renovación y no se puede eliminar desde Asignación de horas.']);
        }
        $this->validateAcompanamientoParvularia($establecimiento, null, $asignacion);
        $asignacion->delete();
        $this->recalcularContratoAulaParvularia($establecimiento, (int) $asignacion->anio, (string) $asignacion->docente_rut_normalizado);
        $this->recalcularContratoAulaDocente($establecimiento, (int) $asignacion->anio, (string) $asignacion->docente_rut_normalizado);
    }

    public function destroyGhostAssignments(Request $request, Establecimiento $establecimiento): RedirectResponse
    {
        $this->authorizeScope($request, $establecimiento);
        $data = $request->validate([
            'anio' => ['required', 'integer', 'between:2020,2100'],
            'asignaciones' => ['required', 'array', 'min:1', 'max:10000'],
            'asignaciones.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $anio = (int) $data['anio'];
        $ids = collect($data['asignaciones'])->map(fn ($id) => (int) $id);
        $cantidad = DB::transaction(function () use ($establecimiento, $anio, $ids): int {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            $rows = DotacionDocenteAsignacion::query()
                ->where('establecimiento_id', $establecimiento->id)->where('anio', $anio)
                ->where('estado', 'activa')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $fantasmas = $this->ghostAssignments($establecimiento, $anio)->pluck('id');
            if ($rows->count() !== $ids->count() || $ids->diff($fantasmas)->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'asignaciones' => 'Las horas fantasmas cambiaron o alguna asignación ya está vigente. Actualice la página y revise el detalle antes de eliminar.',
                ]);
            }

            return $this->deleteCourseBlockAssignments($establecimiento, $anio, $rows);
        });

        return redirect()->route('admin.dotacion-establecimiento.show', [$establecimiento, 'anio' => $anio, 'tab' => 'asignacion'])
            ->with('success', 'Se eliminaron '.$cantidad.' asignación(es) de horas fantasmas y se recalculó la carga de los docentes afectados.');
    }

    /** Utiliza la misma detección vigente que el bloque visible del establecimiento. */
    protected function ghostAssignments(Establecimiento $establecimiento, int $anio): Collection
    {
        $data = DotacionEstablecimientoCalculator::build($establecimiento, $anio, false);

        return collect(data_get($data, 'asignacion.asignaciones_huerfanas', []))
            ->filter(fn ($row) => $row instanceof DotacionDocenteAsignacion && (int) $row->id > 0
                && ! (bool) data_get($row, 'asignacion_automatica', false));
    }

    public function destroyCourseBlock(Request $request, Establecimiento $establecimiento): RedirectResponse
    {
        $this->authorizeScope($request, $establecimiento);
        $data = $request->validate([
            'anio' => ['required', 'integer', 'min:2020', 'max:2100'],
            'grupo' => ['required', 'in:plan_estudio,pie_colaborativo'],
            'curso_label' => ['required', 'string', 'max:255'],
            'bloque' => ['nullable', 'string', 'max:255'],
        ]);
        $anio = (int) $data['anio'];
        $grupo = (string) $data['grupo'];
        $bloque = $data['bloque'] ?? null;

        $resumen = DotacionEstablecimientoCalculator::build($establecimiento, $anio, false);
        $necesidades = DotacionAsignacionPorCursoBloque::necesidades(
            data_get($resumen, 'asignacion.necesidades', []),
            $grupo,
            (string) $data['curso_label'],
            $bloque
        );
        if ($necesidades->isEmpty()) {
            throw ValidationException::withMessages(['curso_label' => 'El curso o bloque ya no está vigente. Actualice la página.']);
        }
        $asignaciones = DotacionAsignacionPorCursoBloque::asignaciones($necesidades);
        if ($asignaciones->isEmpty()) {
            return back()->with('info', 'Este curso y bloque ya no tienen asignaciones para eliminar.');
        }

        $cantidad = $this->deleteCourseBlockAssignments($establecimiento, $anio, $asignaciones);

        $alcance = $bloque === null ? 'curso seleccionado' : 'curso y bloque seleccionados';

        return back()->with('success', "Se eliminaron {$cantidad} asignaciones del {$alcance}.");
    }

    /** @param Collection<int, DotacionDocenteAsignacion> $asignaciones */
    private function deleteCourseBlockAssignments(Establecimiento $establecimiento, int $anio, Collection $asignaciones): int
    {
        return DB::transaction(function () use ($establecimiento, $anio, $asignaciones): int {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            $rows = DotacionDocenteAsignacion::query()
                ->where('establecimiento_id', $establecimiento->id)
                ->where('anio', $anio)
                ->where('estado', 'activa')
                ->whereIn('id', $asignaciones->pluck('id'))
                ->lockForUpdate()
                ->get();
            if ($rows->count() !== $asignaciones->count()) {
                throw ValidationException::withMessages(['curso_label' => 'Las asignaciones cambiaron. Actualice la página e intente nuevamente.']);
            }
            $ruts = $rows->pluck('docente_rut_normalizado')->filter()->unique();
            $rows->each->delete();
            foreach ($ruts as $rut) {
                $this->recalcularContratoAulaParvularia($establecimiento, $anio, (string) $rut);
                $this->recalcularContratoAulaDocente($establecimiento, $anio, (string) $rut);
            }

            return $rows->count();
        });
    }

    private function buildPayload(Request $request, Establecimiento $establecimiento, array $docente, array $data, ?DotacionDocenteAsignacion $current = null): array
    {
        $tipo = (string) ($data['tipo_asignacion'] ?? '');
        $estamentoCobertura = (string) ($data['estamento_cobertura'] ?? 'docente');
        $subtipo = $data['subtipo_asignacion'] ?? null;
        $horasPlan = isset($data['horas_plan_pedagogicas']) && $data['horas_plan_pedagogicas'] !== null
            ? (float) $data['horas_plan_pedagogicas']
            : null;
        $horasContrato = isset($data['horas_contrato']) && $data['horas_contrato'] !== null
            ? (float) $data['horas_contrato']
            : 0.0;
        $horasCronologicas = null;
        $proporcion = null;
        $fuente = 'Asignación manual de horas contrato';
        $establecimientoCursoId = $data['establecimiento_curso_id'] ?? null;
        $cursoCombinadoIdValidado = null;
        $cursoCombinadoAsignaturaIdValidado = null;
        $planEstudioId = $data['plan_estudio_id'] ?? null;
        $planBloqueId = $data['plan_bloque_id'] ?? null;
        $asignaturaId = $data['asignatura_id'] ?? null;
        $asignaturaNombre = $data['asignatura_nombre'] ?? null;
        [$dotacionFuncionId, $dotacionFuncionReglaId] = $this->resolveFunctionLinks(
            $establecimiento,
            (int) ($data['anio'] ?? now()->year),
            $data
        );

        if ($tipo === 'pie_colaborativo' && (int) $establecimientoCursoId > 0) {
            $cursoPie = EstablecimientoCurso::with(['curso', 'planEstudio'])
                ->where('establecimiento_id', $establecimiento->id)->find($establecimientoCursoId);
            if ($cursoPie && DotacionProfesionDocenteResolver::esCursoNt($cursoPie)
                && ! \App\Support\DotacionParvulariaCalculator::conJec($cursoPie)
                && ($estamentoCobertura !== 'docente' || ! DotacionProfesionDocenteResolver::perfilTitulo($docente)['es_educacion_parvulos'])) {
                throw ValidationException::withMessages(['docente_rut' => 'NT1/NT2 sin JEC solo admite cobertura por Educadoras de Párvulos, incluido el trabajo colaborativo PIE.']);
            }
        }

        if (in_array($tipo, ['plan_estudio', 'acompanamiento_parvularia'], true)) {
            if ($tipo === 'acompanamiento_parvularia') {
                $necesidad = DotacionAsignacionCalculator::planNeedForKey(
                    $establecimiento, (int) ($data['anio'] ?? 0), (string) ($data['necesidad_key'] ?? '')
                );
                if (! $necesidad) {
                    throw ValidationException::withMessages(['necesidad_key' => 'La libre disposición seleccionada ya no se encuentra vigente.']);
                }
                $data = array_merge($data, [
                    'establecimiento_curso_id' => $necesidad['establecimiento_curso_id'],
                    'dotacion_curso_combinado_id' => $necesidad['dotacion_curso_combinado_id'] ?? null,
                    'plan_estudio_id' => $necesidad['plan_estudio_id'] ?? null,
                    'plan_bloque_id' => $necesidad['plan_bloque_id'] ?? null,
                    'asignatura_id' => $necesidad['asignatura_id'] ?? null,
                    'asignatura_nombre' => $necesidad['asignatura_nombre'] ?? $necesidad['titulo'],
                    'subtipo_asignacion' => 'libre_disposicion',
                ]);
                $subtipo = 'libre_disposicion';
                $establecimientoCursoId = $data['establecimiento_curso_id'];
                $planEstudioId = $data['plan_estudio_id'];
                $planBloqueId = $data['plan_bloque_id'];
                $asignaturaId = $data['asignatura_id'];
                $asignaturaNombre = $data['asignatura_nombre'];
                $dotacionFuncionId = null;
                $dotacionFuncionReglaId = null;
            }
            $cursoId = (int) ($data['establecimiento_curso_id'] ?? 0);
            if ($cursoId <= 0) {
                throw ValidationException::withMessages([
                    'establecimiento_curso_id' => 'No fue posible identificar el curso asociado a esta asignatura. Actualice la página e intente nuevamente.',
                ]);
            }

            $curso = EstablecimientoCurso::query()
                ->with(['curso', 'planEstudio'])
                ->where('establecimiento_id', $establecimiento->id)
                ->where('id', $cursoId)
                ->first();

            if (! $curso) {
                throw ValidationException::withMessages([
                    'establecimiento_curso_id' => 'El curso asociado a esta asignatura no existe o no pertenece al establecimiento seleccionado.',
                ]);
            }

            $cursoCombinadoId = (int) ($data['dotacion_curso_combinado_id'] ?? 0);
            $cursoCombinado = null;
            $necesidadCombinada = null;
            if ($cursoCombinadoId > 0) {
                $cursoCombinado = DotacionCursoCombinado::query()
                    ->with('miembros')
                    ->whereKey($cursoCombinadoId)
                    ->where('establecimiento_id', $establecimiento->id)
                    ->where('anio', (int) $data['anio'])
                    ->where('activo', true)
                    ->first();

                if (! $cursoCombinado) {
                    throw ValidationException::withMessages([
                        'dotacion_curso_combinado_id' => 'El grupo de cursos combinados ya no se encuentra activo. Actualice la página e intente nuevamente.',
                    ]);
                }

                $necesidadCombinada = DotacionAsignacionCalculator::planNeedForKey(
                    $establecimiento,
                    (int) $data['anio'],
                    (string) ($data['necesidad_key'] ?? '')
                );
                if (! $necesidadCombinada
                    || (int) ($necesidadCombinada['dotacion_curso_combinado_id'] ?? 0) !== $cursoCombinadoId) {
                    throw ValidationException::withMessages([
                        'necesidad_key' => 'La asignatura no pertenece al curso combinado seleccionado o dejó de estar vigente. Actualice la página e intente nuevamente.',
                    ]);
                }

                $cursoIdNecesidad = (int) ($necesidadCombinada['establecimiento_curso_id'] ?? 0);
                if ($cursoIdNecesidad <= 0
                    || ! $cursoCombinado->miembros->contains('establecimiento_curso_id', $cursoIdNecesidad)) {
                    throw ValidationException::withMessages([
                        'establecimiento_curso_id' => 'No fue posible identificar un curso integrante válido para registrar la asignación combinada.',
                    ]);
                }

                if ($cursoIdNecesidad !== $cursoId) {
                    $curso = EstablecimientoCurso::query()
                        ->with(['curso', 'planEstudio'])
                        ->where('establecimiento_id', $establecimiento->id)
                        ->where('id', $cursoIdNecesidad)
                        ->first();
                    if (! $curso) {
                        throw ValidationException::withMessages([
                            'establecimiento_curso_id' => 'El curso representativo del grupo combinado ya no existe.',
                        ]);
                    }
                    $cursoId = $cursoIdNecesidad;
                }

                $establecimientoCursoId = $cursoIdNecesidad;
                $cursoCombinadoIdValidado = $cursoCombinadoId;
                $cursoCombinadoAsignaturaIdValidado = ! empty($necesidadCombinada['dotacion_curso_combinado_asignatura_id'])
                    ? (int) $necesidadCombinada['dotacion_curso_combinado_asignatura_id']
                    : null;
                $subtipo = $tipo === 'acompanamiento_parvularia' || ! empty($necesidadCombinada['curso_combinado_libre_disposicion'])
                    ? 'libre_disposicion' : 'curso_combinado';
                $planEstudioId = $necesidadCombinada['plan_estudio_id'] ?? null;
                $planBloqueId = null;
                $asignaturaId = $necesidadCombinada['asignatura_id'] ?? null;
                $asignaturaNombre = $necesidadCombinada['asignatura_nombre'] ?? $necesidadCombinada['titulo'] ?? $asignaturaNombre;
            }

            if ($subtipo === 'libre_disposicion' && DotacionProfesionDocenteResolver::esCursoNt($curso)
                && ! \App\Support\DotacionParvulariaCalculator::conJec($curso, $necesidadCombinada['proporcion_key'] ?? null)) {
                throw ValidationException::withMessages(['subtipo_asignacion' => 'NT1/NT2 sin JEC no contempla libre disposición. Revise el plan asociado.']);
            }

            $horasPlan = max(0.0, (float) ($horasPlan ?? 0));
            if ($tipo === 'acompanamiento_parvularia'
                && ($estamentoCobertura !== 'docente'
                    || ! DotacionProfesionDocenteResolver::perfilTitulo($docente)['es_educacion_parvulos'])) {
                throw ValidationException::withMessages(['docente_rut' => 'El acompañamiento en aula solo puede asignarse a una Educadora de Párvulos.']);
            }
            if ($horasPlan <= 0) {
                throw ValidationException::withMessages([
                    'horas_plan_pedagogicas' => 'Debe ingresar horas plan mayores a 0 para asignar esta asignatura.',
                ]);
            }

            if ($estamentoCobertura === 'asistente') {
                if (DotacionProfesionDocenteResolver::esCursoNt($curso)
                    && ! \App\Support\DotacionParvulariaCalculator::conJec($curso, $necesidadCombinada['proporcion_key'] ?? null)) {
                    throw ValidationException::withMessages(['docente_rut' => 'NT1/NT2 sin JEC solo admite cobertura por Educadoras de Párvulos.']);
                }
                $horasContrato = max(0.0, (float) ($data['horas_contrato'] ?? 0));
                if ($horasContrato <= 0) {
                    throw ValidationException::withMessages([
                        'horas_contrato' => 'Debe indicar las horas de contrato del Asistente de la Educación que cubrirá la asignatura.',
                    ]);
                }
                $horasCronologicas = null;
                $proporcion = 'AAEE';
                $fuente = 'Cobertura por Asistente de la Educación · horas aula y horas contrato informadas manualmente';
            } else {
                $proporcionConfigurada = $cursoCombinado
                    ? (string) ($necesidadCombinada['proporcion_key'] ?? '')
                    : null;
                if (DotacionProfesionDocenteResolver::esCursoNt($curso)
                    && ! \App\Support\DotacionParvulariaCalculator::conJec($curso, $proporcionConfigurada)
                    && ! DotacionProfesionDocenteResolver::perfilTitulo($docente)['es_educacion_parvulos']) {
                    throw ValidationException::withMessages(['docente_rut' => 'NT1/NT2 sin JEC solo admite cobertura por Educadoras de Párvulos. Revise el título declarado.']);
                }
                $calculoNt = DotacionProfesionDocenteResolver::conversionNt(
                    $curso,
                    $horasPlan,
                    $docente,
                    $proporcionConfigurada,
                    $necesidadCombinada
                );

                if ($calculoNt !== null) {
                    if (DotacionProfesionDocenteResolver::perfilTitulo($docente)['es_educacion_parvulos']
                        && (float) ($calculoNt['parvularia_horas_plan_total'] ?? 0) <= 0) {
                        throw ValidationException::withMessages(['horas_plan_pedagogicas' => 'Configure el total del plan de Parvularia antes de asignar horas.']);
                    }
                    $horasContrato = (float) ($calculoNt['horas_contrato_equivalente_redondeado'] ?? 0);
                    $horasCronologicas = (float) ($calculoNt['horas_aula_cronologicas'] ?? 0);
                    $proporcion = (string) ($calculoNt['proporcion_label'] ?? '65/35');
                    $fuente = 'Conversión NT1/NT2 según profesión declarada · '
                        .($calculoNt['origen_proporcion_label'] ?? 'Regla profesional')
                        .' · '.($calculoNt['motivo'] ?? '');
                    if ($tipo === 'acompanamiento_parvularia') {
                        $fuente = 'Acompañamiento NT1/NT2 en libre disposición';
                    }
                    if ($estamentoCobertura === 'docente'
                        && (int) $data['anio'] < 2027
                        && DotacionProfesionDocenteResolver::perfilTitulo($docente)['es_educacion_parvulos']
                        && \App\Support\DotacionParvulariaCalculator::conJec($curso, $proporcionConfigurada)
                        && Schema::hasTable('docente_horas_proporciones')) {
                        $horasContrato = $this->contratoMarginalAulaParvularia(
                            $establecimiento, (int) $data['anio'], (string) $docente['rut_normalizado'], $horasPlan, $current
                        );
                        $proporcion = self::PARVULARIA_CPEIP_LABEL;
                        $fuente = 'Tabla CPEIP 65/35 · aula NT1/NT2 JEC';
                    }
                    if ((int) $data['anio'] >= 2027
                        && ($calculoNt['origen_proporcion'] ?? '') === 'regla_especial_parvularia') {
                        // La tabla general no reemplaza la base contractual NT.
                        $horasContrato = $this->contratoMarginalAulaEspecial($establecimiento, (int) $data['anio'],
                            (string) $docente['rut_normalizado'], [
                                'tipo_asignacion' => $tipo, 'estamento_cobertura' => 'docente',
                                'establecimiento_curso_id' => $curso->id,
                                'dotacion_curso_combinado_id' => $cursoCombinadoIdValidado,
                                'horas_plan_pedagogicas' => $horasPlan, 'horas_contrato' => $horasContrato,
                                'proporcion_aplicada' => $proporcion,
                                'fuente_calculo' => 'Regla especial Parvularia · '.$calculoNt['motivo'],
                            ], $current);
                        $fuente = 'Regla especial Parvularia · '.$calculoNt['motivo'].' '
                            .\App\Support\DotacionContratoParvulariaCalculator::MOTIVO_REDONDEO;
                    }
                } elseif ($cursoCombinado) {
                    $proporcionKey = (string) ($necesidadCombinada['proporcion_key'] ?? '65_35');
                    $calc = DocenteHorasNoLectivasCalculator::contratoRequeridoDesdeHorasAula($proporcionKey, $horasPlan);
                    $horasContrato = (float) ($calc['horas_contrato'] ?? 0);
                    $horasCronologicas = null;
                    $proporcion = (string) ($calc['proporcion_label'] ?? DocenteHorasNoLectivasCalculator::proporcionLabel($proporcionKey));
                    $fuente = 'Conversión automática desde horas aula de curso combinado · '.($necesidadCombinada['origen_proporcion_label'] ?? 'Configuración del grupo').' · consolidado contractual en pestaña Docentes';
                } else {
                    $porcentaje = DotacionEstablecimientoCalculator::porcentajePrioritariosPara($establecimiento, (int) $data['anio']);
                    $calc = DotacionEstablecimientoCalculator::contratoEquivalenteAsignacion($curso, $horasPlan, $porcentaje, $subtipo);
                    $horasContrato = (float) ($calc['horas_contrato_equivalente_redondeado'] ?? 0);
                    $horasCronologicas = (float) ($calc['horas_aula_cronologicas'] ?? 0);
                    $proporcion = $calc['proporcion_label'] ?? null;
                    $fuente = 'Conversión automática desde horas aula · '.($calc['origen_proporcion_label'] ?? 'Regla general').' · consolidado contractual en pestaña Docentes';
                }
                $grupoProporcion = DotacionAsignacionCalculator::proportionGroup($proporcion);
                if ($grupoProporcion !== 'especial') {
                    if ($current === null && $grupoProporcion === '65_35' && (float) ($docente['horas_contrato'] ?? 0) === 18.0) {
                        $necesidadVigente = DotacionAsignacionCalculator::planNeedForKey(
                            $establecimiento, (int) $data['anio'], (string) ($data['necesidad_key'] ?? '')
                        );
                        if ($necesidadVigente) {
                            // El formulario no puede convertir otra asignatura en Religión.
                            $asignaturaNombre = $necesidadVigente['asignatura_nombre'] ?? $necesidadVigente['titulo'];
                        }
                    }
                    $horasContrato = $this->contratoMarginalAulaDocente(
                        $establecimiento, (int) $data['anio'], (string) $docente['rut_normalizado'],
                        $grupoProporcion, $horasPlan, $current, $docente,
                        ['tipo_asignacion' => $tipo, 'asignatura_nombre' => $asignaturaNombre]
                    );
                    $fuente = 'Conversión CPEIP del aula consolidada por docente · '.$proporcion;
                }
            }
        }

        if ($tipo === 'pie_colaborativo' && (int) ($data['dotacion_curso_combinado_id'] ?? 0) > 0) {
            $cursoCombinadoId = (int) $data['dotacion_curso_combinado_id'];
            $cursoId = (int) ($data['establecimiento_curso_id'] ?? 0);
            $cursoCombinado = DotacionCursoCombinado::query()
                ->with('miembros')
                ->whereKey($cursoCombinadoId)
                ->where('establecimiento_id', $establecimiento->id)
                ->where('anio', (int) ($data['anio'] ?? 0))
                ->where('activo', true)
                ->first();

            if (! $cursoCombinado
                || $cursoId <= 0
                || ! $cursoCombinado->miembros->contains('establecimiento_curso_id', $cursoId)
                || (string) ($data['necesidad_key'] ?? '') !== DotacionCursoCombinadoCalculator::collaborativePieNeedKey($cursoCombinadoId)) {
                throw ValidationException::withMessages([
                    'necesidad_key' => 'La necesidad de trabajo colaborativo PIE del grupo combinado ya no se encuentra vigente. Actualice la página e intente nuevamente.',
                ]);
            }

            $cursoCombinadoIdValidado = $cursoCombinadoId;
            $fuente = 'Asignación manual de trabajo colaborativo PIE consolidado por grupo combinado';
        }

        return [
            'anio' => (int) ($data['anio'] ?? now()->year),
            'establecimiento_id' => $establecimiento->id,
            'docente_rut' => $docente['rut'],
            'docente_rut_normalizado' => $docente['rut_normalizado'],
            'docente_nombre' => $docente['nombre'],
            'reemplazos_personal_id' => null,
            'declaracion_sostenedor_id' => $docente['declaracion']->id ?? null,
            'estamento_cobertura' => $estamentoCobertura,
            'tipo_asignacion' => $tipo,
            'subtipo_asignacion' => $subtipo,
            'subvencion' => in_array($tipo, ['plan_estudio', 'acompanamiento_parvularia'], true)
                ? 'General'
                : (($data['subvencion'] ?? null) ?: $this->defaultSubvencion($tipo, $subtipo)),
            'necesidad_key' => $data['necesidad_key'] ?? null,
            'establecimiento_curso_id' => $establecimientoCursoId,
            'dotacion_curso_combinado_id' => $cursoCombinadoIdValidado,
            'dotacion_curso_combinado_asignatura_id' => $cursoCombinadoAsignaturaIdValidado,
            'plan_estudio_id' => $planEstudioId,
            'plan_bloque_id' => $planBloqueId,
            'asignatura_id' => $asignaturaId,
            'asignatura_nombre' => $asignaturaNombre,
            'dotacion_funcion_id' => $dotacionFuncionId,
            'dotacion_funcion_regla_id' => $dotacionFuncionReglaId,
            'horas_plan_pedagogicas' => $horasPlan,
            'horas_contrato' => $horasContrato,
            'horas_cronologicas_aula' => $horasCronologicas,
            'proporcion_aplicada' => $proporcion,
            'fuente_calculo' => $fuente,
            'observacion' => $data['observacion'] ?? null,
            'excepcion_prelacion' => trim((string) ($data['excepcion_prelacion'] ?? '')) ?: null,
            'estado' => 'activa',
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ];
    }

    private function resolveFunctionLinks(Establecimiento $establecimiento, int $anio, array $data): array
    {
        $funcionId = (int) ($data['dotacion_funcion_id'] ?? 0);
        $reglaId = (int) ($data['dotacion_funcion_regla_id'] ?? 0);

        if ($funcionId > 0) {
            $funcion = DotacionFuncionEstablecimiento::query()
                ->whereKey($funcionId)
                ->where('establecimiento_id', $establecimiento->id)
                ->where('anio', $anio)
                ->first();

            if (! $funcion) {
                $funcionId = 0;
            } elseif ($reglaId <= 0 && $funcion->regla_id) {
                $reglaId = (int) $funcion->regla_id;
            }
        }

        if ($reglaId > 0 && ! DotacionFuncionRegla::query()->whereKey($reglaId)->exists()) {
            $reglaId = 0;
        }

        return [
            $funcionId > 0 ? $funcionId : null,
            $reglaId > 0 ? $reglaId : null,
        ];
    }

    private function validatePlanHoursAvailable(
        Establecimiento $establecimiento,
        array $data,
        ?DotacionDocenteAsignacion $current = null
    ): void {
        if (($data['tipo_asignacion'] ?? null) !== 'plan_estudio') {
            return;
        }

        $anio = (int) ($data['anio'] ?? 0);
        $key = trim((string) ($data['necesidad_key'] ?? ''));
        $requested = max(0.0, (float) ($data['horas_plan_pedagogicas'] ?? 0));
        $need = DotacionAsignacionCalculator::planNeedForKey($establecimiento, $anio, $key);

        if (! $need) {
            throw ValidationException::withMessages([
                'necesidad_key' => 'La asignatura seleccionada ya no se encuentra disponible. Actualice la página e intente nuevamente.',
            ]);
        }

        $required = (float) ($need['horas_plan_requeridas'] ?? 0);
        $assigned = (float) ($need['horas_plan_asignadas'] ?? 0);
        $currentHours = $current && (int) $current->id > 0
            && collect($need['asignaciones'] ?? [])->contains(fn ($row) => (int) data_get($row, 'id') === (int) $current->id)
            ? (float) ($current->horas_plan_pedagogicas ?? 0)
            : 0.0;
        $available = max(0.0, round($required - $assigned + $currentHours, 2));

        if ($requested > $available + 0.01) {
            throw ValidationException::withMessages([
                'horas_plan_pedagogicas' => sprintf(
                    'La asignatura dispone de %s hora(s) aula por asignar. No puede registrar %s hora(s).',
                    DotacionEstablecimientoCalculator::formatHoras($available),
                    DotacionEstablecimientoCalculator::formatHoras($requested)
                ),
            ]);
        }
    }

    /** La educadora acompaña las horas de otro docente sin cubrir de nuevo el plan. */
    private function validateAcompanamientoParvularia(
        Establecimiento $establecimiento,
        ?array $payload,
        ?DotacionDocenteAsignacion $current = null
    ): void {
        $tipo = (string) ($payload['tipo_asignacion'] ?? $current?->tipo_asignacion ?? '');
        if (! in_array($tipo, ['plan_estudio', 'acompanamiento_parvularia'], true)) {
            return;
        }
        $key = (string) ($payload['necesidad_key'] ?? $current?->necesidad_key ?? '');
        $need = DotacionAsignacionCalculator::planNeedForKey(
            $establecimiento, (int) ($payload['anio'] ?? $current?->anio ?? 0), $key
        );
        if (! $need) {
            if ($tipo === 'acompanamiento_parvularia' && $payload !== null) {
                throw ValidationException::withMessages(['necesidad_key' => 'La libre disposición asociada ya no está vigente.']);
            }
            return;
        }

        $currentConsiderado = $current && (int) $current->id > 0
            && collect($need['asignaciones'] ?? [])->concat($need['acompanamientos'] ?? [])
                ->contains(fn ($row) => (int) data_get($row, 'id') === (int) $current->id);
        if ($payload === null && $current && ! $currentConsiderado) {
            // Una asignación fantasma no sostiene la cobertura ni el acompañamiento vigentes.
            return;
        }
        $curso = $need['curso'] ?? null;
        $limiteLibreDisposicion = DotacionAcompanamientoParvularia::horasLibreDisposicion($need);
        $esLibreDisposicion = $limiteLibreDisposicion > 0;
        $esNtJec = $curso instanceof EstablecimientoCurso
            && DotacionProfesionDocenteResolver::esCursoNt($curso)
            && \App\Support\DotacionParvulariaCalculator::conJec($curso, $need['proporcion_key'] ?? null);
        if ($tipo === 'acompanamiento_parvularia' && (! $esLibreDisposicion || ! $esNtJec)) {
            throw ValidationException::withMessages(['necesidad_key' => 'El acompañamiento solo corresponde a libre disposición de NT1/NT2 con JEC.']);
        }
        if (! $esLibreDisposicion || ! $esNtJec) {
            return;
        }

        $externas = (float) ($need['horas_externas_libre_disposicion'] ?? 0);
        $acompanadas = (float) ($need['horas_acompanamiento_asignadas'] ?? 0);
        if ($currentConsiderado && $current->tipo_asignacion === 'acompanamiento_parvularia') {
            $acompanadas -= (float) ($current->horas_plan_pedagogicas ?? 0);
        }
        if ($tipo === 'acompanamiento_parvularia' && $payload !== null) {
            $horas = (float) ($payload['horas_plan_pedagogicas'] ?? 0);
            if ($horas <= 0 || $acompanadas + $horas > min($externas, $limiteLibreDisposicion) + 0.01) {
                throw ValidationException::withMessages(['horas_plan_pedagogicas' => 'Las horas de acompañamiento no pueden superar las horas de libre disposición impartidas por otro docente en esta asignatura.']);
            }
            return;
        }
        if ($currentConsiderado && $current->tipo_asignacion === 'plan_estudio') {
            $current->loadMissing('declaracionSostenedor');
            $eraExterna = ($current->estamento_cobertura ?? 'docente') === 'docente'
                && ! DotacionProfesionDocenteResolver::esAsignacionParvularia($current);
            if ($eraExterna) {
                $externas -= (float) ($current->horas_plan_pedagogicas ?? 0);
            }
        }
        if ($payload !== null && $tipo === 'plan_estudio' && ($payload['estamento_cobertura'] ?? '') === 'docente') {
            $declaracion = $payload['declaracion_sostenedor_id']
                ? \App\Models\DeclaracionSostenedor::find($payload['declaracion_sostenedor_id'])
                : null;
            $nuevaAsignacion = (new DotacionDocenteAsignacion)->forceFill($payload);
            $nuevaAsignacion->setRelation('declaracionSostenedor', $declaracion);
            if (! DotacionProfesionDocenteResolver::esAsignacionParvularia($nuevaAsignacion)) {
                $externas += (float) ($payload['horas_plan_pedagogicas'] ?? 0);
            }
        }
        if ($acompanadas > min(max(0.0, $externas), $limiteLibreDisposicion) + 0.01) {
            throw ValidationException::withMessages(['horas_plan_pedagogicas' => 'Reduzca primero el acompañamiento de la Educadora de Párvulos antes de disminuir o eliminar las horas del otro docente.']);
        }
    }

    private function ajustarCierreParvularia(
        Establecimiento $establecimiento, array &$persona, array $payload,
        ?DotacionDocenteAsignacion $current = null
    ): array {
        $aula = (float) ($payload['horas_plan_pedagogicas'] ?? 0);
        if ((int) $payload['anio'] < 2027 || ($payload['tipo_asignacion'] ?? '') !== 'plan_estudio'
            || ($payload['estamento_cobertura'] ?? '') !== 'docente'
            || $aula <= 0 || $aula > DotacionCierreParvularia::MAXIMO_AULA
            || (! str_starts_with((string) ($payload['proporcion_aplicada'] ?? ''), 'NT Con JEC · base contractual')
                && ! str_starts_with((string) ($payload['proporcion_aplicada'] ?? ''), 'NT Sin JEC · base contractual'))
            || ! DotacionProfesionDocenteResolver::perfilTitulo($persona)['es_educacion_parvulos']) {
            return $payload;
        }
        $datos = DotacionEstablecimientoCalculator::build($establecimiento, (int) $payload['anio'], false, false);
        $necesidades = collect(data_get($datos, 'asignacion.necesidades.plan_estudio', []))
            ->filter(fn ($need) => ($need['curso'] ?? null) instanceof EstablecimientoCurso
                && DotacionProfesionDocenteResolver::esCursoNt($need['curso']));
        $need = $necesidades->firstWhere('key', $payload['necesidad_key']);
        if (! $need) {
            return $payload;
        }
        // El saldo mostrado al pie de la tabla pertenece al curso o grupo
        // combinado seleccionado, no a los demás cursos del establecimiento.
        $grupo = (int) ($need['dotacion_curso_combinado_id'] ?? 0);
        $necesidades = $necesidades->filter(fn ($item) => $grupo > 0
            ? (int) ($item['dotacion_curso_combinado_id'] ?? 0) === $grupo
            : (int) ($item['dotacion_curso_combinado_id'] ?? 0) === 0
                && (int) $item['establecimiento_curso_id'] === (int) $need['establecimiento_curso_id']);
        $rut = (string) $payload['docente_rut_normalizado'];
        $docentes = collect(data_get($datos, 'asignacion.docentes', []));
        $vigente = $docentes->first(fn ($row) => ($row['rut_normalizado'] ?? '') === $rut);
        if (! $vigente) {
            return $payload;
        }
        $persona = $vigente;
        $filas = collect(data_get($datos, 'asignacion.asignaciones', []))
            ->filter(fn ($row) => DotacionAsignacionCalculator::esAsignacionDocenteReal($row)
                && (int) data_get($row, 'id', 0) !== (int) ($current?->id ?? 0));
        $previas = $filas->filter(fn ($row) => data_get($row, 'docente_rut_normalizado') === $rut);
        $contratoAnterior = (float) DotacionContratoPlanCalculator::consolidar($previas, $persona)->sum('horas_contrato');
        $disponibles = round(max(0.0, (float) $persona['horas_contrato'] - $contratoAnterior), 2);
        // Recalcular dentro del bloqueo del establecimiento, sin usar el saldo
        // ni el contrato marginal capturados antes de iniciar la transacción.
        $payload['horas_contrato'] = $this->contratoMarginalAulaEspecial(
            $establecimiento, (int) $payload['anio'], $rut, $payload, $current
        );
        if ($disponibles + 0.01 < $aula) {
            return $payload;
        }
        if ($current && DotacionCierreParvularia::es($current)
            && $current->docente_rut_normalizado === $rut
            && abs((float) $current->horas_plan_pedagogicas - $aula) < 0.001) {
            // Conservar un cierre ya aprobado al editar su observación.
            return DotacionCierreParvularia::marcar($payload);
        }
        if ((float) $payload['horas_contrato'] <= $disponibles + 0.01) {
            return $payload;
        }
        $restituidas = $current && collect($need['asignaciones'] ?? [])->contains(fn ($row) => (int) data_get($row, 'id') === $current->id)
            ? (float) $current->horas_plan_pedagogicas : 0.0;
        $pendientes = round((float) $necesidades->sum('horas_plan_pendientes') + $restituidas, 2);
        if ($pendientes <= 0 || $pendientes > DotacionCierreParvularia::MAXIMO_AULA) {
            return $payload;
        }
        $permitidos = DotacionDocentesSubsector::rutsParaNecesidad($establecimiento, (int) $payload['anio'], $need);
        foreach ($docentes as $otra) {
            $otroRut = (string) ($otra['rut_normalizado'] ?? '');
            if ($otroRut === $rut || ! empty($otra['cupo_contrata_id'])
                || ! in_array($otroRut, $permitidos, true)
                || ! DotacionProfesionDocenteResolver::perfilTitulo($otra)['es_educacion_parvulos']) {
                continue;
            }
            $anteriores = $filas->filter(fn ($row) => data_get($row, 'docente_rut_normalizado') === $otroRut);
            $usadas = (float) DotacionContratoPlanCalculator::consolidar($anteriores, $otra)->sum('horas_contrato');
            $saldo = max(0.0, (float) ($otra['horas_contrato'] ?? 0) - $usadas);
            $candidata = array_replace($payload, ['id' => $current?->id ?? ((int) $filas->max('id') + 1),
                'docente_rut' => $otra['rut'], 'docente_rut_normalizado' => $otroRut]);
            $habituales = round((float) DotacionContratoPlanCalculator::consolidar($anteriores->concat([$candidata]), $otra)->sum('horas_contrato') - $usadas, 2);
            $aulaJec = $anteriores->filter(fn ($row) => str_starts_with((string) data_get($row, 'proporcion_aplicada'), 'NT Con JEC')
                || data_get($row, 'proporcion_aplicada') === self::PARVULARIA_CPEIP_LABEL);
            $limiteJec = ! DotacionProceso2027Calculator::aplica((int) $payload['anio'])
                && \App\Support\DotacionParvulariaCalculator::conJec($need['curso'], $need['proporcion_key'] ?? null)
                && ((float) $aulaJec->sum('horas_plan_pedagogicas') + $aula > 35.01
                    || (float) $aulaJec->sum('horas_contrato') + $habituales > 41.01);
            if ($saldo >= 1 && $habituales <= $saldo + 0.01 && ! $limiteJec) {
                return $payload;
            }
        }

        return DotacionCierreParvularia::marcar($payload);
    }

    private function contratoCpeip65(float $horasAula): float
    {
        if ($horasAula <= 0) {
            return 0.0;
        }

        return (float) (DocenteHorasNoLectivasCalculator::contratoRequeridoDesdeHorasAula(
            DocenteHorasNoLectivasCalculator::PROPORCION_GENERAL, $horasAula
        )['horas_contrato'] ?? 0);
    }

    private function contratoMarginalAulaParvularia(
        Establecimiento $establecimiento,
        int $anio,
        string $rut,
        float $horasAula,
        ?DotacionDocenteAsignacion $current = null
    ): float {
        $aulaExistente = Schema::hasTable('dotacion_docente_asignaciones')
            ? (float) DotacionDocenteAsignacion::query()
                ->where('establecimiento_id', $establecimiento->id)
                ->where('anio', $anio)
                ->where('estado', 'activa')
                ->where('docente_rut_normalizado', $rut)
                ->where('proporcion_aplicada', self::PARVULARIA_CPEIP_LABEL)
                ->when($current, fn ($query) => $query->whereKeyNot($current->id))
                ->sum('horas_plan_pedagogicas')
            : 0.0;

        return round($this->contratoCpeip65($aulaExistente + $horasAula) - $this->contratoCpeip65($aulaExistente), 2);
    }

    private function contratoMarginalAulaDocente(
        Establecimiento $establecimiento,
        int $anio,
        string $rut,
        string $grupoProporcion,
        float $horasAula,
        ?DotacionDocenteAsignacion $current = null,
        ?array $docente = null,
        array $fila = []
    ): float {
        $previas = Schema::hasTable('dotacion_docente_asignaciones')
            ? DotacionDocenteAsignacion::query()
                ->where('establecimiento_id', $establecimiento->id)
                ->where('anio', $anio)
                ->where('estado', 'activa')
                ->where('docente_rut_normalizado', $rut)
                ->whereIn('tipo_asignacion', ['plan_estudio', 'acompanamiento_parvularia'])
                ->when($current, fn ($query) => $query->whereKeyNot($current->id))
                ->get()
                ->filter(fn (DotacionDocenteAsignacion $row) =>
                    DotacionAsignacionCalculator::coverageEstamento($row) === 'docente'
                    && DotacionAsignacionCalculator::proportionGroup($row->proporcion_aplicada) === $grupoProporcion
                )
            : collect();
        $fila += [
            'id' => $current?->id ?? ((int) $previas->max('id') + 1),
            'establecimiento_id' => $establecimiento->id, 'anio' => $anio,
            'docente_rut_normalizado' => $rut, 'estado' => 'activa',
            'estamento_cobertura' => 'docente', 'tipo_asignacion' => 'plan_estudio',
            'proporcion_aplicada' => $grupoProporcion, 'horas_plan_pedagogicas' => $horasAula,
        ];

        return round((float) DotacionContratoPlanCalculator::consolidar($previas->concat([$fila]), $docente)->sum('horas_contrato')
            - (float) DotacionContratoPlanCalculator::consolidar($previas, $docente)->sum('horas_contrato'), 2);
    }

    private function contratoMarginalAulaEspecial(
        Establecimiento $establecimiento, int $anio, string $rut, array $fila,
        ?DotacionDocenteAsignacion $current = null
    ): float {
        $previas = Schema::hasTable('dotacion_docente_asignaciones')
            ? DotacionDocenteAsignacion::query()->where('establecimiento_id', $establecimiento->id)
                ->where('anio', $anio)->where('docente_rut_normalizado', $rut)->where('estado', 'activa')
                ->when($current, fn ($query) => $query->whereKeyNot($current->id))->get()
            : collect();
        $fila += ['id' => $current?->id ?? ((int) $previas->max('id') + 1),
            'establecimiento_id' => $establecimiento->id, 'anio' => $anio,
            'docente_rut_normalizado' => $rut, 'estado' => 'activa'];
        return round((float) DotacionContratoPlanCalculator::consolidar($previas->concat([$fila]))->sum('horas_contrato')
            - (float) DotacionContratoPlanCalculator::consolidar($previas)->sum('horas_contrato'), 2);
    }

    private function recalcularContratoAulaParvularia(Establecimiento $establecimiento, int $anio, string $rut): void
    {
        if ($anio >= 2027 && $rut !== '' && Schema::hasTable('dotacion_docente_asignaciones')) {
            $filas = DotacionDocenteAsignacion::query()->where('establecimiento_id', $establecimiento->id)
                ->where('anio', $anio)->where('estado', 'activa')->where('docente_rut_normalizado', $rut)->get();
            foreach (\App\Support\DotacionContratoParvulariaCalculator::consolidar($filas) as $fila) {
                $cambios = array_intersect_key($fila->getDirty(), array_flip(['horas_contrato', 'proporcion_aplicada', 'fuente_calculo']));
                if ($cambios !== []) {
                    DB::table('dotacion_docente_asignaciones')->where('id', $fila->id)->update($cambios);
                }
            }
            return;
        }
        if ($rut === '' || ! Schema::hasTable('docente_horas_proporciones')) {
            return;
        }
        $asignaciones = DotacionDocenteAsignacion::query()
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', $anio)
            ->where('estado', 'activa')
            ->where('docente_rut_normalizado', $rut)
            ->where('proporcion_aplicada', self::PARVULARIA_CPEIP_LABEL)
            ->orderBy('id')
            ->get();
        $aula = 0.0;
        $contrato = 0.0;
        foreach ($asignaciones as $asignacion) {
            $aula += (float) ($asignacion->horas_plan_pedagogicas ?? 0);
            $nuevoContrato = $this->contratoCpeip65($aula);
            $marginal = round($nuevoContrato - $contrato, 2);
            if (abs((float) $asignacion->horas_contrato - $marginal) > 0.001) {
                DB::table('dotacion_docente_asignaciones')->where('id', $asignacion->id)
                    ->update(['horas_contrato' => $marginal]);
            }
            $contrato = $nuevoContrato;
        }
    }

    private function recalcularContratoAulaDocente(Establecimiento $establecimiento, int $anio, string $rut): void
    {
        if ($rut === '' || ! Schema::hasTable('docente_horas_proporciones')
            || ! Schema::hasTable('dotacion_docente_asignaciones')
            || ! Schema::hasColumn('dotacion_docente_asignaciones', 'horas_contrato')) {
            return;
        }
        $asignaciones = DotacionDocenteAsignacion::query()
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', $anio)
            ->where('estado', 'activa')
            ->where('docente_rut_normalizado', $rut)
            ->whereIn('tipo_asignacion', ['plan_estudio', 'acompanamiento_parvularia'])
            ->orderBy('id')
            ->get()
            ->filter(fn (DotacionDocenteAsignacion $row) =>
                DotacionAsignacionCalculator::coverageEstamento($row) === 'docente'
                && DotacionAsignacionCalculator::proportionGroup($row->proporcion_aplicada) !== 'especial'
            );
        foreach (DotacionContratoPlanCalculator::consolidar($asignaciones) as $asignacion) {
            if ($asignacion->isDirty('horas_contrato')) {
                DB::table('dotacion_docente_asignaciones')->where('id', $asignacion->id)
                    ->update(['horas_contrato' => $asignacion->horas_contrato]);
            }
        }
    }

    private function validateLimiteAulaParvularia(
        Establecimiento $establecimiento,
        array $payload,
        ?DotacionDocenteAsignacion $current = null
    ): void {
        // En 2027 el contrato completo, PIE ya asignado y máximo institucional se
        // validan en validateProceso2027Assignment; no se reservan 3 h PIE por persona.
        if (DotacionProceso2027Calculator::aplica((int) ($payload['anio'] ?? 0))) {
            return;
        }
        if ((($payload['proporcion_aplicada'] ?? '') !== self::PARVULARIA_CPEIP_LABEL
                && ! str_starts_with((string) ($payload['proporcion_aplicada'] ?? ''), 'NT Con JEC'))
            || ! Schema::hasTable('dotacion_docente_asignaciones')) {
            return;
        }
        $asignaciones = DotacionDocenteAsignacion::query()
            ->with('establecimientoCurso.curso')
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', (int) $payload['anio'])
            ->where('estado', 'activa')
            ->where('docente_rut_normalizado', $payload['docente_rut_normalizado'])
            ->when($current, fn ($query) => $query->whereKeyNot($current->id))
            ->whereIn('tipo_asignacion', ['plan_estudio', 'acompanamiento_parvularia'])
            ->get()
            ->filter(fn ($row) => $row->establecimientoCurso
                && DotacionProfesionDocenteResolver::esCursoNt($row->establecimientoCurso)
                && \App\Support\DotacionParvulariaCalculator::conJec($row->establecimientoCurso));
        $aula = (float) $asignaciones->sum(fn ($row) => (float) ($row->horas_plan_pedagogicas ?? 0))
            + (float) ($payload['horas_plan_pedagogicas'] ?? 0);
        $contrato = (float) DotacionContratoPlanCalculator::consolidar($asignaciones)->sum('horas_contrato')
            + (float) ($payload['horas_contrato'] ?? 0);
        if ($aula > 35.01 || $contrato > 41.01) {
            throw ValidationException::withMessages([
                'horas_plan_pedagogicas' => (int) ($payload['anio'] ?? 0) >= 2027
                    ? 'La Educadora de Párvulos no puede superar 35 horas pedagógicas ni 41 horas de contrato para aula. La conversión usa la base especial del curso; el saldo de su jornada y las horas PIE se validan por separado.'
                    : 'La Educadora de Párvulos no puede superar 35 horas pedagógicas de aula (26 h 15 min cronológicas), equivalentes a 41 horas de contrato de aula según CPEIP 65/35. Reserve las otras 3 horas de una jornada de 44 para PIE.',
            ]);
        }
    }

    private function validateProceso2027Assignment(
        Establecimiento $establecimiento,
        array $persona,
        array $payload,
        ?DotacionDocenteAsignacion $current = null
    ): void {
        $anio = (int) ($payload['anio'] ?? 0);
        if (DotacionNoRenovacion::estaRetirado((int) $establecimiento->id, $anio, (string) ($payload['docente_rut'] ?? ''))) {
            throw ValidationException::withMessages(['docente_rut' => 'El docente fue retirado de esta dotación por no renovación. Seleccione el Docente por contratar.']);
        }
        if (! DotacionProceso2027Calculator::aplica($anio)) {
            $this->validateEpjaAssociation($establecimiento, $persona, $payload, $current);
            if (($payload['tipo_asignacion'] ?? '') === 'funcion_tecnico_pedagogica'
                && \App\Support\DotacionConvivenciaAnual::horas($establecimiento->id, $anio) !== null) {
                $necesidad = DotacionAsignacionCalculator::funcionNormativaParaAsignacion($establecimiento, $anio, $payload);
                if (($necesidad['codigo'] ?? '') === \App\Support\DotacionConvivenciaAnual::CODIGO) {
                    DotacionFuncionesNormativas2027::validarAsignacion($necesidad, (float) ($payload['horas_contrato'] ?? 0), $current?->id);
                }
            }
            return;
        }

        if (($payload['tipo_asignacion'] ?? '') === 'pie_educadora_diferencial'
            && ($payload['estamento_cobertura'] ?? 'docente') === 'docente'
            && ! DotacionAsignacionElegibilidad2027::puedeRecibirBolsaDiferencial($persona)) {
            throw ValidationException::withMessages([
                'docente_rut' => 'La Bolsa Educadoras Diferenciales sólo admite docentes de Educación Diferencial o sin título declarado.',
            ]);
        }

        if ((int) ($payload['dotacion_funcion_id'] ?? 0) <= 0
            && in_array($payload['tipo_asignacion'] ?? '', ['funcion_directiva', 'funcion_tecnico_pedagogica', 'plan_normativo'], true)
            && ($payload['subtipo_asignacion'] ?? '') !== 'pie') {
            $necesidadFuncion = DotacionAsignacionCalculator::funcionNormativaParaAsignacion($establecimiento, $anio, $payload);
            if (! $necesidadFuncion) {
                throw ValidationException::withMessages(['necesidad_key' => 'La función normativa ya no está disponible. Actualice la página.']);
            }
            DotacionFuncionesNormativas2027::validarAsignacion($necesidadFuncion, (float) ($payload['horas_contrato'] ?? 0), $current?->id);
        }

        $proceso = DotacionProceso2027Calculator::resumen($establecimiento, $anio);
        $rutSeleccionado = DotacionEstablecimientoCalculator::normalizeRut((string) ($persona['rut_normalizado'] ?? $persona['rut'] ?? ''));
        $docenteProceso = collect($proceso['docentes'] ?? [])->first(fn (array $docente) =>
            DotacionEstablecimientoCalculator::normalizeRut((string) ($docente['rut_normalizado'] ?? $docente['rut'] ?? '')) === $rutSeleccionado
        );
        if (($payload['estamento_cobertura'] ?? 'docente') === 'docente'
            && DotacionAsignacionElegibilidad2027::excluidoDeAsignacion($docenteProceso ?? [], $payload)) {
            throw ValidationException::withMessages([
                'docente_rut' => 'El docente tiene una justificación de horas de contrato sin asignación en Sobredotación para este año y establecimiento. No puede recibir nuevas asignaciones de horas mientras mantenga esa justificación.',
            ]);
        }
        if (! ($proceso['asignacion_habilitada'] ?? false)) {
            throw ValidationException::withMessages([
                'anio' => 'Para asignar horas en 2027 debe completar planes de estudio, asociar docentes a las asignaturas, declarar la combinación de cursos y configurar máximos suficientes para los tres bloques.',
            ]);
        }

        $docentesPermitidosSubsector = null;
        $necesidadPlan = null;
        $seleccionLibreParvularia = false;
        $seleccionLibreReligion = false;
        $docentesPlan = null;
        if (in_array((string) ($payload['tipo_asignacion'] ?? ''), ['plan_estudio', 'acompanamiento_parvularia'], true)) {
            $necesidadPlan = DotacionAsignacionCalculator::planNeedForKey(
                $establecimiento, $anio, (string) ($payload['necesidad_key'] ?? '')
            );
            if (! $necesidadPlan) {
                throw ValidationException::withMessages(['necesidad_key' => 'La asignatura del plan ya no está vigente. Actualice la página.']);
            }
            $seleccionLibreParvularia = ($payload['tipo_asignacion'] ?? '') === 'plan_estudio'
                && DotacionPlanTitularPrimero::permiteSeleccionLibre($necesidadPlan);
            $seleccionLibreReligion = ($payload['tipo_asignacion'] ?? '') === 'plan_estudio'
                && DotacionAsignacionElegibilidad2027::esReligion($necesidadPlan);
            $subsectorKey = DotacionDocentesSubsector::keyParaNecesidad($necesidadPlan);
            $docentesPermitidosSubsector = collect($proceso['docentes_subsector']['asignaturas'] ?? [])
                ->firstWhere('key', $subsectorKey)['docentes'] ?? [];
            $rutSeleccionado = DotacionEstablecimientoCalculator::normalizeRut(
                (string) ($persona['rut_normalizado'] ?? $persona['rut'] ?? '')
            );
            if (($payload['estamento_cobertura'] ?? 'docente') === 'docente'
                && ! in_array($rutSeleccionado, $docentesPermitidosSubsector, true)) {
                throw ValidationException::withMessages([
                    'docente_rut' => 'El docente no está asociado a esta asignatura. Asócielo primero en la etapa Docentes por asignatura.',
                ]);
            }
            $this->validateEpjaAssociation($establecimiento, $persona, $payload, $current, $necesidadPlan, $docentesPermitidosSubsector);
        }

        $esAsistenteEpja = ($payload['estamento_cobertura'] ?? 'docente') === 'asistente'
            && $necesidadPlan !== null && DotacionDocentesSubsector::admiteAsistentes($anio, $necesidadPlan);
        if (($payload['tipo_asignacion'] ?? '') === 'plan_estudio' && $necesidadPlan !== null && ! $seleccionLibreParvularia && ! $seleccionLibreReligion && ! $esAsistenteEpja) {
            $docentesPlan = DotacionPlanTitularPrimero::elegibles(
                collect($proceso['docentes'] ?? []), $docentesPermitidosSubsector ?? [], $necesidadPlan, $current
            );
            $rutSeleccionado = DotacionEstablecimientoCalculator::normalizeRut(
                (string) ($persona['rut_normalizado'] ?? $persona['rut'] ?? '')
            );
            $seleccionadoPlan = $docentesPlan->first(fn (array $docente) =>
                DotacionEstablecimientoCalculator::normalizeRut((string) ($docente['rut_normalizado'] ?? $docente['rut'] ?? '')) === $rutSeleccionado
            );
            DotacionPlanTitularPrimero::validar(
                $docentesPlan,
                $seleccionadoPlan,
                (float) ($payload['horas_contrato'] ?? 0),
                ($payload['estamento_cobertura'] ?? 'docente') === 'asistente'
            );
        }
        if (($payload['estamento_cobertura'] ?? 'docente') !== 'docente') {
            return;
        }

        $bloqueNecesidad = data_get($proceso, 'need_blocks.'.($payload['necesidad_key'] ?? ''));
        $bloque = DotacionProceso2027Calculator::bloqueFuncionPorDocente($payload, $persona)
            ?: DotacionProceso2027Calculator::bloqueLibreDisposicionNtOtroDocente($payload, $bloqueNecesidad, $persona)
            ?: $bloqueNecesidad
            ?: DotacionProceso2027Calculator::bloqueParaAsignacion($payload);
        if (! $bloque) {
            return;
        }

        $horas = max(0.0, (float) ($payload['horas_contrato'] ?? 0));
        $bloqueProceso = data_get($proceso, 'bloques.'.$bloque, []);
        $asignadas = (float) ($bloqueProceso['asignadas'] ?? 0);
        $asignadasMaximo = max(0.0, (float) ($bloqueProceso['asignadas_para_maximo']
            ?? ($asignadas - (float) ($bloqueProceso['asignadas_acompanamiento'] ?? 0))));
        // Sustituir la plaza automática no agrega una segunda cobertura al
        // bloque. Se libera únicamente la plaza de la misma regla normativa.
        if (($payload['tipo_asignacion'] ?? '') === 'funcion_directiva'
            && (int) ($payload['dotacion_funcion_regla_id'] ?? 0) > 0) {
            $horasPorAsumir = (float) collect($proceso['plazas_por_asumir'] ?? [])
                ->filter(fn ($plaza) => (int) data_get($plaza, 'dotacion_funcion_regla_id') === (int) $payload['dotacion_funcion_regla_id']
                    && DotacionProceso2027Calculator::bloqueParaAsignacion($plaza) === $bloque)
                ->sum('horas_contrato');
            $asignadasMaximo = max(0.0, $asignadasMaximo - $horasPorAsumir);
        }
        $noNormativas = (float) ($bloqueProceso['asignadas_no_normativas'] ?? 0);
        $esNoNormativa = (int) ($payload['dotacion_funcion_id'] ?? 0) > 0
            || (string) ($payload['tipo_asignacion'] ?? '') === 'otra_funcion';
        $titularesGlobales = (float) ($bloqueProceso['titulares_otras_funciones_global'] ?? 0);
        $titularesGlobalesLiberadas = 0.0;
        $asignadasPersona = max(0.0, (float) ($persona['horas_asignadas_total'] ?? 0));
        if ($current && DotacionEstablecimientoCalculator::normalizeRut((string) $current->docente_rut_normalizado)
            === DotacionEstablecimientoCalculator::normalizeRut((string) ($persona['rut_normalizado'] ?? ''))) {
            $asignadasPersona = max(0.0, $asignadasPersona - DotacionContratoPlanCalculator::horasLiberadas(
                collect($persona['asignaciones'] ?? []), $current
            ));
        }
        if ($current) {
            $rutActual = DotacionEstablecimientoCalculator::normalizeRut((string) ($current->docente_rut_normalizado ?: $current->docente_rut));
            $personaActual = collect($proceso['docentes'] ?? [])->first(fn (array $docente) =>
                DotacionEstablecimientoCalculator::normalizeRut((string) ($docente['rut_normalizado'] ?? $docente['rut'] ?? '')) === $rutActual
            );
            $bloqueNecesidadActual = data_get($proceso, 'need_blocks.'.($current->necesidad_key ?? ''));
            $bloqueActual = ($personaActual ? DotacionProceso2027Calculator::bloqueFuncionPorDocente($current, $personaActual) : null)
                ?: DotacionProceso2027Calculator::bloqueLibreDisposicionNtOtroDocente($current, $bloqueNecesidadActual)
                ?: $bloqueNecesidadActual
                ?: DotacionProceso2027Calculator::bloqueParaAsignacion($current);
            if ($bloqueActual === $bloque) {
                $titularesGlobalesLiberadas = (float) data_get($bloqueProceso, 'titulares_otras_funciones_por_asignacion.'.$current->id, 0);
                $titularesGlobales = max(0.0, $titularesGlobales - $titularesGlobalesLiberadas);
                $asignadasMaximo = max(0.0, $asignadasMaximo - DotacionProceso2027Calculator::horasImputablesAlMaximo(
                    (string) $current->tipo_asignacion,
                    DotacionContratoParvulariaCalculator::horasParaMaximo($current,
                        DotacionContratoPlanCalculator::horasLiberadas(collect($personaActual['asignaciones'] ?? []), $current))
                ));
                if ((int) ($current->dotacion_funcion_id ?? 0) > 0
                    || in_array((string) $current->tipo_asignacion, ['otra_funcion', 'reserva_no_normativa'], true)) {
                    $noNormativas = max(0.0, $noNormativas - (float) $current->horas_contrato);
                }
            }
        }
        $titularesRestituidas = $current
            && DotacionEstablecimientoCalculator::normalizeRut((string) $current->docente_rut_normalizado)
                === DotacionEstablecimientoCalculator::normalizeRut((string) ($persona['rut_normalizado'] ?? ''))
            ? $titularesGlobalesLiberadas : 0.0;
        $titularesGlobalesNuevas = $bloque === 'bloque_2' && $esNoNormativa
            ? min($horas, $titularesRestituidas + (float) ($docenteProceso['horas_titulares_disponibles'] ?? 0))
            : 0.0;
        $noNormativasLiberadas = $current && ($current->estamento_cobertura ?? 'docente') === 'docente'
            && ((int) ($current->dotacion_funcion_id ?? 0) > 0
                || in_array((string) $current->tipo_asignacion, ['otra_funcion', 'reserva_no_normativa'], true))
            ? (float) $current->horas_contrato : 0.0;
        if ($esNoNormativa && $horas > (float) ($proceso['capacidad_no_normativas'] ?? 0) + $noNormativasLiberadas + 0.01) {
            throw ValidationException::withMessages([
                'horas_contrato' => 'Las horas para otras funciones superan el saldo no normativo disponible del establecimiento.',
            ]);
        }
        $asignadasMaximo = max(0.0, $asignadasMaximo - $titularesGlobales);
        $noNormativas = max(0.0, $noNormativas - $titularesGlobales);
        $maximo = $bloqueProceso['maximo'] ?? null;
        // Las horas aula completas acreditan el plan consolidado, aunque las
        // asignaciones históricas conserven un contrato menor por asignatura.
        // Ese contrato necesario ocupa cupo antes de agregar funciones optativas.
        $contratoComprometido = $esNoNormativa
            ? DotacionProceso2027Calculator::contratoComprometidoParaMaximo(
                (float) ($bloqueProceso['requeridas'] ?? 0), $asignadasMaximo, $noNormativas
            )
            : $asignadasMaximo;
        $horasMaximo = DotacionProceso2027Calculator::horasImputablesAlMaximo(
            (string) ($payload['tipo_asignacion'] ?? ''), DotacionContratoParvulariaCalculator::horasParaMaximo($payload)
        ) - $titularesGlobalesNuevas;
        if ($maximo !== null && $horasMaximo > 0.01
            && $contratoComprometido + $horasMaximo > (float) $maximo + 0.01) {
            throw ValidationException::withMessages([
                'horas_contrato' => 'La asignación supera el máximo autorizado del bloque '.$bloqueProceso['label'].' (saldo del bloque: '.max(0, round((float) $maximo - $contratoComprometido, 2)).' h). El saldo del contrato individual se valida por separado.',
            ]);
        }

        $disponibles = max(0.0, (float) ($persona['horas_contrato'] ?? 0) - $asignadasPersona);
        if (($seleccionLibreParvularia || $seleccionLibreReligion) && $disponibles < 1.0
            && ! DotacionAsignacionElegibilidad2027::cupoGeneralAdmiteSaldoFraccionario(
                $persona, $necesidadPlan, round((float) ($persona['horas_contrato'] ?? 0) - $asignadasPersona, 2)
            )) {
            throw ValidationException::withMessages([
                'docente_rut' => 'Seleccione un docente con al menos 1 h de contrato disponible.',
            ]);
        }
        if ($horas > $disponibles + 0.01) {
            throw ValidationException::withMessages([
                'horas_contrato' => 'La persona seleccionada dispone de '.$disponibles.' hora(s) de contrato para asignar.',
            ]);
        }

        $rut = DotacionEstablecimientoCalculator::normalizeRut((string) ($persona['rut_normalizado'] ?? $persona['rut'] ?? ''));
        $docentesElegibles = collect($proceso['docentes'] ?? []);
        if ($docentesPlan !== null) {
            $docentesElegibles = DotacionPlanTitularPrimero::candidatosParaPrelacion($docentesPlan);
        }
        if ($docentesPermitidosSubsector !== null) {
            $docentesElegibles = $docentesElegibles->filter(fn (array $docente) => in_array(
                DotacionEstablecimientoCalculator::normalizeRut((string) ($docente['rut_normalizado'] ?? $docente['rut'] ?? '')),
                $docentesPermitidosSubsector, true
            ));
        }
        $docentesPrelacion = DotacionProceso2027Calculator::docentesPrelacionParaAsignacion(
            DotacionAsignacionElegibilidad2027::candidatosParaPrelacion($docentesElegibles, $payload),
            $persona, $payload, $bloque
        );
        $seleccionado = $docentesPrelacion->first(
            fn (array $docente) => ($docente['rut_normalizado'] ?? '') === $rut
        );
        $hayPrelacionAnterior = DotacionProceso2027Calculator::hayPrelacionAnteriorDisponible(
            $docentesPrelacion,
            $seleccionado ?? [],
            $horas
        );
        if ($hayPrelacionAnterior && ! $seleccionLibreParvularia && ! $seleccionLibreReligion
            && ! DotacionAsignacionElegibilidad2027::esTrabajoColaborativoSinPrelacion($payload)
            && ! DotacionAsignacionElegibilidad2027::esFuncionSinPrelacion($payload)
            && ! ($payload['_desde_reserva'] ?? false)) {
            throw ValidationException::withMessages([
                'docente_rut' => 'Existen docentes de prioridad superior o de mayor antigüedad en el mismo grupo con horas suficientes para cubrir esta asignación. Seleccione uno de ellos.',
            ]);
        }

        if ((int) ($payload['dotacion_funcion_id'] ?? 0) > 0
            && ! ($proceso['funciones_no_normativas_habilitadas'] ?? false)) {
            throw ValidationException::withMessages([
                'dotacion_funcion_id' => 'Las funciones no normativas se habilitan sólo cuando todas las necesidades obligatorias estén cubiertas.',
            ]);
        }
    }

    private function validateEpjaAssociation(
        Establecimiento $establecimiento,
        array $persona,
        array $payload,
        ?DotacionDocenteAsignacion $current,
        ?array $necesidad = null,
        ?array $rutsPermitidos = null
    ): void
    {
        $anio = (int) ($payload['anio'] ?? 0);
        if (! in_array($anio, [2026, 2027], true) || ($payload['tipo_asignacion'] ?? '') !== 'plan_estudio') {
            return;
        }
        $necesidad ??= DotacionAsignacionCalculator::planNeedForKey($establecimiento, $anio, (string) ($payload['necesidad_key'] ?? ''));
        if (! $necesidad || ! DotacionDocentesSubsector::admiteAsistentes($anio, $necesidad)) {
            return;
        }
        $rut = DotacionEstablecimientoCalculator::normalizeRut((string) ($persona['rut_normalizado'] ?? $persona['rut'] ?? ''));
        $rutsPermitidos ??= DotacionDocentesSubsector::rutsParaNecesidad($establecimiento, $anio, $necesidad);
        if (! in_array($rut, $rutsPermitidos, true)) {
            throw ValidationException::withMessages([
                'docente_rut' => 'El funcionario no está asociado a esta asignatura EPJA. Asócielo primero en Docentes y asistentes por asignatura.',
            ]);
        }
        if (($payload['estamento_cobertura'] ?? 'docente') !== 'asistente') {
            return;
        }
        $liberadas = $current && ($current->estamento_cobertura ?? 'docente') === 'asistente'
            && DotacionEstablecimientoCalculator::normalizeRut((string) $current->docente_rut_normalizado) === $rut
                ? (float) $current->horas_contrato : 0.0;
        // Se consulta dentro del bloqueo del establecimiento, no desde el saldo
        // capturado antes de entrar a la transacción de guardado.
        $asignadas = DotacionAsignacionCalculator::assistantAssignmentsByRut($establecimiento, $anio)[$rut]['total'] ?? 0;
        $disponibles = max(0.0, round((float) ($persona['horas_contrato'] ?? 0) - (float) $asignadas + $liberadas, 2));
        if ((float) ($payload['horas_contrato'] ?? 0) > $disponibles + 0.01) {
            throw ValidationException::withMessages([
                'horas_contrato' => 'El asistente dispone de '.DotacionEstablecimientoCalculator::formatHoras($disponibles).' h de contrato para asignar.',
            ]);
        }
    }

    private function validateDirectorAdpAssignment(Establecimiento $establecimiento, int $anio, array $data): void
    {
        $reglaId = (int) ($data['dotacion_funcion_regla_id'] ?? 0);
        $esDirectorAdp = $reglaId > 0 && DotacionFuncionRegla::query()
            ->whereKey($reglaId)
            ->where('codigo', 'director_adp')
            ->exists();

        if (! $esDirectorAdp) {
            return;
        }

        if (($data['tipo_asignacion'] ?? null) !== 'funcion_directiva'
            || ($data['estamento_cobertura'] ?? null) !== 'docente') {
            throw ValidationException::withMessages([
                'estamento_cobertura' => 'Director(a) ADP debe ser cubierto por un docente directivo.',
            ]);
        }

        $horasDefinidas = DotacionFuncionesNormativas2027::horasDefinidas('director_adp', 44,
            DotacionFuncionesNormativas2027::horasConfiguradas($establecimiento, $anio));
        if (abs((float) ($data['horas_contrato'] ?? 0) - $horasDefinidas) > 0.01) {
            throw ValidationException::withMessages([
                'horas_contrato' => 'La asignación de Director(a) ADP debe registrar exactamente '
                    .DotacionEstablecimientoCalculator::formatHoras($horasDefinidas).' horas de contrato.',
            ]);
        }

        $habilitado = DotacionEstablecimientoConfiguracion::query()
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', $anio)
            ->where('director_adp', true)
            ->exists();

        if (! $habilitado) {
            throw ValidationException::withMessages([
                'dotacion_funcion_regla_id' => 'Director(a) ADP no está habilitado para este establecimiento y año.',
            ]);
        }
    }

    private function defaultSubvencion(string $tipo, ?string $subtipo): string
    {
        if (in_array($tipo, ['pie_colaborativo', 'pie_educadora_diferencial'], true)) {
            return 'PIE';
        }
        if ($tipo !== 'plan_estudio' && $subtipo === 'libre_disposicion') {
            return 'Libre disposición';
        }
        return 'General';
    }

    private function findPersonal(Establecimiento $establecimiento, int $anio, string $rut, string $estamentoCobertura): ?array
    {
        if ($estamentoCobertura === 'docente' && ContratacionHabilitacionService::esRutVirtual($rut)) {
            return app(ContratacionHabilitacionService::class)->docenteVirtual($establecimiento, $anio, $rut);
        }

        $rutNorm = DotacionEstablecimientoCalculator::normalizeRut($rut);
        $personal = $estamentoCobertura === 'asistente'
            ? DotacionEstablecimientoCalculator::asistentes($establecimiento, $anio)
            : DotacionEstablecimientoCalculator::docentes($establecimiento, $anio);

        return $personal->first(
            fn ($persona) => DotacionEstablecimientoCalculator::normalizeRut($persona['rut_normalizado'] ?? $persona['rut'] ?? '') === $rutNorm
        );
    }

    private function validateVirtualAssignment(
        Establecimiento $establecimiento,
        array $persona,
        array $payload,
        ?DotacionDocenteAsignacion $current = null
    ): void {
        $cupoId = (int) ($persona['cupo_contrata_id'] ?? 0);
        if ($cupoId <= 0) {
            return;
        }

        $cupo = DB::table('dotacion_contrata_habilitaciones')
            ->where('id', $cupoId)
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', (int) $payload['anio'])
            ->lockForUpdate()
            ->first();
        if (! $cupo) {
            throw ValidationException::withMessages(['docente_rut' => 'El docente por contratar ya no está habilitado.']);
        }
        $horasContrato = (float) ($payload['horas_contrato'] ?? 0);
        $curso = (int) ($payload['establecimiento_curso_id'] ?? 0) > 0
            ? EstablecimientoCurso::query()->with('curso')->find((int) $payload['establecimiento_curso_id'])
            : null;
        $bloqueAsignacion = NoRenovacionService::bloqueAsignacion([...$payload, 'establecimientoCurso' => $curso], $persona);
        // Las excepciones usan la necesidad y el curso vigentes; los datos del
        // formulario no pueden habilitar otra asignatura ni otro establecimiento.
        $necesidad = null;
        if (($payload['tipo_asignacion'] ?? '') === 'plan_estudio'
            && ($bloqueAsignacion !== $cupo->bloque || ($cupo->bloque === 'plan_estudio' && $horasContrato === 0.0))) {
            $necesidad = DotacionAsignacionCalculator::planNeedForKey(
                $establecimiento, (int) $payload['anio'], (string) ($payload['necesidad_key'] ?? '')
            );
            if ($necesidad !== null
                && (int) $necesidad['establecimiento_curso_id'] !== (int) ($payload['establecimiento_curso_id'] ?? 0)) {
                $necesidad = null;
            }
        }
        // Una fracción de aula puede quedar cubierta por el contrato ya asignado.
        if ($horasContrato < 0 || ($horasContrato === 0.0 && (
            $necesidad === null
            || (float) ($payload['horas_plan_pedagogicas'] ?? 0) <= 0
            || ! DotacionAsignacionElegibilidad2027::cupoGeneralPuedeImpartirLibreDisposicion($persona, $necesidad)
        ))) {
            throw ValidationException::withMessages(['horas_contrato' => 'Asigne horas mayores que cero al docente por contratar.']);
        }
        $excepcionPlan = $necesidad !== null
            && (DotacionAsignacionElegibilidad2027::cupoDiferencialPuedeImpartirOrientacion($persona, $necesidad)
                || DotacionAsignacionElegibilidad2027::cupoGeneralPuedeImpartirParvularia($persona, $necesidad, (int) $payload['anio']));
        if ($bloqueAsignacion !== $cupo->bloque && ! $excepcionPlan
            && ! DotacionAsignacionElegibilidad2027::cupoDiferencialPuedeCubrirTrabajoColaborativo($persona, $payload)) {
            throw ValidationException::withMessages([
                'docente_rut' => 'El docente por contratar solo puede cubrir necesidades de su bloque '.(NoRenovacionService::BLOQUES[$cupo->bloque] ?? $cupo->bloque).'.',
            ]);
        }

        $rutNormalizado = DotacionEstablecimientoCalculator::normalizeRut((string) $persona['rut']);
        $asignadas = (float) DotacionContratoPlanCalculator::consolidar(DotacionDocenteAsignacion::query()
            ->where('establecimiento_id', $establecimiento->id)
            ->where('anio', (int) $payload['anio'])
            ->where('docente_rut_normalizado', $rutNormalizado)
            ->where('estado', 'activa')
            ->when($current, fn ($query) => $query->whereKeyNot($current->id))
            ->get())->sum('horas_contrato');
        if ($asignadas + $horasContrato > (float) $cupo->horas + 0.01) {
            throw ValidationException::withMessages([
                'horas_contrato' => 'Las horas asignadas al docente por contratar superan el cupo de '.$cupo->horas.' horas.',
            ]);
        }
    }

    private function bloqueaTrabajoColaborativo(array $docente, array $asignacion): bool
    {
        if (! DotacionAsignacionElegibilidad2027::esTrabajoColaborativoSinPrelacion($asignacion)
            || DotacionAsignacionElegibilidad2027::cupoDiferencialPuedeCubrirTrabajoColaborativo($docente, $asignacion)) {
            return false;
        }

        $texto = Str::of(($docente['funcion'] ?? '').' '.($docente['titulo'] ?? '').' '.($docente['estamento'] ?? ''))
            ->ascii()
            ->upper()
            ->toString();

        return str_contains($texto, 'EDUCADOR DIFERENCIAL')
            || str_contains($texto, 'EDUCADORA DIFERENCIAL')
            || (str_contains($texto, 'COORDINADOR') && str_contains($texto, 'PIE'));
    }

    private function authorizeScope(Request $request, Establecimiento $establecimiento): void
    {
        $role = $this->activeRole($request);
        abort_unless(in_array($role, $this->allowedRoles, true), 403);
        abort_if((bool) ($establecimiento->sala_cuna ?? false), 404, 'El establecimiento no participa en el proceso de dotación establecimiento.');
        if ($role === 'funcionario_directivo_estab') {
            abort_unless((int) $establecimiento->id === (int) ($request->user()->establecimiento_id ?? 0), 403);
        }
        abort_unless(Schema::hasTable('dotacion_docente_asignaciones'), 500, 'Debe ejecutar las migraciones antes de asignar horas.');
    }

    private function activeRole(Request $request): ?string
    {
        $user = $request->user();
        return $user && method_exists($user, 'activeRoleName') ? $user->activeRoleName() : null;
    }
}
