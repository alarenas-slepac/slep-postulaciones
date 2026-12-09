<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DotacionSobredotacionJustificacion;
use App\Services\Dotacion\DocentesDisposicionService;
use App\Services\Dotacion\DotacionMatriculaRevision2027;
use App\Services\Dotacion\DotacionRevisionService;
use App\Services\Dotacion\DotacionVacanteCobertura2027;
use App\Services\Dotacion\DotacionVacanteEnsenanza2027;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionLecturaCache;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DotacionRevision2027Controller extends Controller
{
    public function index(Request $request, DotacionVacanteEnsenanza2027 $ensenanza, DocentesDisposicionService $disposicion)
    {
        $filtros = $request->validate([
            'vista' => ['nullable', Rule::in(['contratas', 'vacantes'])],
            'bloque' => ['nullable', Rule::in(array_keys(DotacionDisposicionDatos::BLOQUES))],
            'comuna' => ['nullable', 'string', 'max:100'],
            'establecimiento_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $vista = $filtros['vista'] ?? 'contratas';
        $bloque = $filtros['bloque'] ?? 'plan_estudio';
        $base = DocentesDisposicionService::establecimientos()->where('rbd', '>', 0);
        $establecimientos = (clone $base)->orderBy('comuna')->orderBy('nombre_establecimiento')
            ->get(['id', 'nombre_establecimiento', 'rbd', 'comuna']);
        $seleccion = $establecimientos->filter(fn ($ee) => (empty($filtros['comuna']) || $ee->comuna === $filtros['comuna'])
            && (empty($filtros['establecimiento_id']) || (int) $ee->id === (int) $filtros['establecimiento_id']));
        $ids = $seleccion->pluck('id');
        $escuelas = $vista === 'contratas' ? $base->whereKey($ids->all())->orderBy('comuna')
            ->orderBy('nombre_establecimiento')->orderBy('id')->paginate(8)->withQueryString() : null;
        $contratas = $escuelas === null ? collect() : DotacionLecturaCache::ejecutar(fn () => $escuelas->getCollection()
            ->map(fn ($ee) => ['establecimiento' => $ee, 'docentes' => self::contratasMantenidas(
                DotacionEstablecimientoCalculator::docentes($ee, 2027)
            )]));

        $vacantes = $vista === 'vacantes' && Schema::hasTable(DotacionVacanteEnsenanza2027::TABLA)
            ? DB::table(DotacionVacanteEnsenanza2027::TABLA.' as cupo')->join('establecimientos as ee', 'ee.id', '=', 'cupo.establecimiento_id')
                ->where('cupo.anio', 2027)->where('cupo.bloque', $bloque)->whereIn('cupo.establecimiento_id', $ids)
                ->orderBy('ee.comuna')->orderBy('ee.nombre_establecimiento')->orderBy('cupo.id')->paginate(30, ['cupo.*'])->appends($filtros)
            : null;
        $perfiles = $ensenanza->paraCupos($vacantes?->getCollection() ?? collect());
        $ensenanzaDisponible = $vacantes !== null && DotacionVacanteEnsenanza2027::disponible();
        $cupoEditar = $ensenanzaDisponible ? $vacantes->getCollection()->firstWhere('id', $request->integer('editar')) : null;
        $nivelesEnsenanza = DotacionSobredotacionJustificacion::NIVELES_ENSENANZA;
        $opcionesAreas = $cupoEditar ? DotacionVacanteEnsenanza2027::opcionesAreas($perfiles[$cupoEditar->id]['areas']) : collect();
        $coberturaDisponible = $vacantes !== null && DotacionVacanteCobertura2027::disponible();
        $coberturas = $coberturaDisponible ? DotacionVacanteCobertura2027::resumen($vacantes->getCollection()) : collect();
        $vacanteAsignar = $coberturaDisponible ? $vacantes->getCollection()->firstWhere('id', $request->integer('asignar')) : null;
        $ajuste = null;
        if ($coberturaDisponible && ($idAjuste = $request->integer('ajustar')) > 0) {
            foreach ($coberturas as $idCupo => $resumen) {
                $registro = $resumen['destinaciones']->where('tipo_horas', 'titular')->firstWhere('id', $idAjuste);
                if (! $registro) {
                    continue;
                }
                $origen = $disposicion->detalle($registro->antecedente);
                $maximo = $origen && $origen['finalizado'] && ($origen['estado_justificacion'] ?? null) === 'Vigente'
                    && DotacionRevisionService::finalizado((int) $registro->destino_id, 2027)
                    ? max(0, round($origen['horas'] - $origen['distribuidas'] + (float) $registro->horas, 2))
                    : 0;
                $ajuste = ['cupo' => $idCupo, 'registro' => $registro, 'maximo' => $maximo, 'uuid' => (string) Str::uuid()];
                break;
            }
        }

        return view('admin.dotacion-establecimiento.revision-2027', compact(
            'vista', 'bloque', 'filtros', 'establecimientos', 'escuelas', 'contratas', 'vacantes', 'perfiles',
            'ensenanzaDisponible', 'cupoEditar', 'nivelesEnsenanza', 'opcionesAreas',
            'coberturaDisponible', 'coberturas', 'vacanteAsignar', 'ajuste'
        ) + ['bloques' => DotacionDisposicionDatos::BLOQUES, 'matriculaDisponible' => DotacionMatriculaRevision2027::disponible()]);
    }

    public function opcionesCobertura(Request $request, int $cupo, DotacionVacanteCobertura2027 $cobertura)
    {
        $datos = $request->validate([
            'grupo' => ['required', 'string', Rule::in(array_keys(DotacionVacanteCobertura2027::GRUPOS))],
            'comunas' => ['sometimes', 'array', 'list', 'max:50'],
            'comunas.*' => ['required', 'string', 'max:100', 'distinct'],
            'nivel' => ['nullable', 'string', Rule::in(array_keys(DotacionSobredotacionJustificacion::NIVELES_ENSENANZA))],
            'area' => ['nullable', 'integer', 'min:1'],
        ]);
        if (isset($datos['area'])) {
            $datos['nombre_area'] = DotacionSobredotacionJustificacion::areasDocentesActivas()->firstWhere('id', $datos['area'])?->nombre;
            if ($datos['nombre_area'] === null) {
                throw ValidationException::withMessages(['area' => 'Selecciona un área de enseñanza docente disponible.']);
            }
        }
        $vacante = DotacionVacanteCobertura2027::cargarVacante($cupo);
        $saldo = DotacionVacanteCobertura2027::resumen(collect([$vacante]))[$cupo]['saldo'];
        $opciones = $saldo > 0 ? $cobertura->opciones($vacante, $saldo, $datos['grupo'], filtros: $datos) : collect();

        return response()->json([
            'horas_pendientes' => $saldo,
            'saldo_formateado' => DotacionEstablecimientoCalculator::formatHoras($saldo / 100),
            'opciones' => $opciones->map(fn ($opcion) => array_intersect_key($opcion, array_flip(['opcion', 'nombre', 'detalle', 'horas_maximas']))),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function asignarDocente(Request $request, int $cupo, DotacionVacanteCobertura2027 $cobertura)
    {
        try {
            $datos = $request->validate([
                'opcion' => ['required', 'string', 'regex:/^(?:nueva|[a-f0-9]{64})$/D'],
                'horas_pendientes' => ['required', 'integer', 'between:1,4400'],
                'horas' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
                'grupo' => ['nullable', 'string', Rule::in(array_keys(DotacionVacanteCobertura2027::GRUPOS))],
            ], [], ['opcion' => 'forma de cobertura', 'grupo' => 'tipo de cobertura']);
            $cobertura->guardar($cupo, $datos['opcion'], (int) $datos['horas_pendientes'], (int) $request->user()->id,
                $datos['grupo'] ?? null, isset($datos['horas']) ? (int) round((float) $datos['horas'] * 100) : null);
        } catch (ValidationException $error) {
            if (! $request->expectsJson()) {
                $error->redirectTo($this->volverVacante($request, $cupo, ['asignar' => $cupo])->getTargetUrl());
            }

            throw $error;
        }

        return $this->volverVacante($request, $cupo)->with('cobertura_guardada', 'Se registró la cobertura de la vacante.');
    }

    public function ajustarCobertura(Request $request, int $cupo, int $distribucion, DotacionVacanteCobertura2027 $cobertura)
    {
        try {
            $datos = $request->validate([
                'horas' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
                'solicitud_uuid' => ['required', 'uuid'],
                'motivo_correccion' => ['required', 'string', 'min:10', 'max:1000'],
            ], [], ['motivo_correccion' => 'motivo del ajuste']);
            $cobertura->ajustarHoras($cupo, $distribucion, $datos, (int) $request->user()->id);
        } catch (ValidationException $error) {
            if (! $request->expectsJson()) {
                $error->redirectTo($this->volverVacante($request, $cupo, ['ajustar' => $distribucion])->getTargetUrl());
            }
            throw $error;
        }

        return $this->volverVacante($request, $cupo)->with('cobertura_guardada', 'Se actualizaron las horas de la destinación.');
    }

    public function liberarCobertura(Request $request, int $cupo, DotacionVacanteCobertura2027 $cobertura)
    {
        $id = $request->validate(['cobertura' => ['required', 'uuid']])['cobertura'];
        $cobertura->liberar($cupo, $id, (int) $request->user()->id);

        return $this->volverVacante($request, $cupo)->with('cobertura_guardada', 'Se liberaron las horas de esta cobertura.');
    }

    private function volverVacante(Request $request, int $cupo, array $accion = [])
    {
        $vacante = DotacionVacanteCobertura2027::consulta()->where('id', $cupo)->first();
        // Los filtros proceden de la vista de origen y no alteran el cupo seleccionado.
        $filtros = array_filter($request->only(['comuna', 'establecimiento_id', 'page']), fn ($valor) => is_scalar($valor));

        $parametros = [
            'vista' => 'vacantes', 'bloque' => $vacante?->bloque,
        ] + $filtros + $accion;

        return redirect()->route('admin.dotacion-establecimiento.disposicion.revision-2027', $parametros)
            ->withFragment(isset($accion['ajustar']) ? 'ajuste-vacante' : 'vacante-'.$cupo);
    }

    public function actualizarEnsenanza(Request $request, int $cupo)
    {
        abort_unless(DotacionVacanteEnsenanza2027::disponible(), 503);

        $consulta = DB::table(DotacionVacanteEnsenanza2027::TABLA)->where('id', $cupo)->where('anio', 2027)
            ->whereIn('bloque', array_keys(DotacionDisposicionDatos::BLOQUES))
            ->whereIn('establecimiento_id', DocentesDisposicionService::establecimientos()->where('rbd', '>', 0)->select('id'));
        $vacante = $consulta->first();
        abort_if($vacante === null, 404);

        $perfil = DotacionVacanteEnsenanza2027::perfilGuardado($vacante);
        $areas = DotacionVacanteEnsenanza2027::opcionesAreas($perfil['areas'] ?? []);
        $niveles = DotacionSobredotacionJustificacion::NIVELES_ENSENANZA;
        $datos = $request->validate([
            'niveles' => ['sometimes', 'array', 'list', 'max:'.count($niveles)],
            'niveles.*' => ['string', 'distinct', Rule::in(array_keys($niveles))],
            'areas' => ['sometimes', 'array', 'list', 'max:'.$areas->count()],
            'areas.*' => ['integer', 'distinct', Rule::in($areas->keys()->all())],
            'comuna' => ['nullable', 'string', 'max:100'],
            'establecimiento_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], [], ['niveles' => 'nivel de enseñanza', 'niveles.*' => 'nivel de enseñanza', 'areas' => 'área de enseñanza', 'areas.*' => 'área de enseñanza']);

        $consulta->update([
            'ensenanza_revision' => json_encode([
                'niveles' => $datos['niveles'] ?? [],
                'areas' => array_map(fn ($id) => ['id' => (int) $id, 'nombre' => $areas[$id]], $datos['areas'] ?? []),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);

        return redirect()->route('admin.dotacion-establecimiento.disposicion.revision-2027', [
            'vista' => 'vacantes', 'bloque' => $vacante->bloque,
        ] + array_intersect_key($datos, array_flip(['comuna', 'establecimiento_id', 'page'])))
            ->withFragment('vacante-'.$cupo)->with('ensenanza_guardada', 'Se guardaron el nivel y el área de enseñanza del cupo.');
    }

    public function importarMatricula(Request $request, DotacionMatriculaRevision2027 $matricula)
    {
        abort_unless(DotacionMatriculaRevision2027::disponible(), 503);
        $archivo = $request->validate(['archivo' => ['required', 'file', 'mimes:xlsx', 'max:5120']])['archivo'];
        $cantidad = $matricula->importar($archivo->getPathname());

        return redirect()->route('admin.dotacion-establecimiento.disposicion.index', ['anio' => 2027])
            ->with('matricula_importada', $cantidad);
    }

    public static function contratasMantenidas(Collection $docentes): Collection
    {
        return $docentes->reject(fn ($docente) => $docente['no_renovacion_activa'] ?? false)
            ->map(function (array $docente): array {
                $planta = max(0.0, (float) ($docente['horas_planta'] ?? 0));
                $contrata = min((float) ($docente['horas_contrata'] ?? 0), max(0.0, (float) ($docente['horas_contrato'] ?? 0) - $planta));
                $comprometidas = max(0.0, (float) ($docente['horas_asignadas_total'] ?? 0) - $planta);
                $docente['contrata_considerada'] = round($contrata, 2);
                $docente['contrata_mantenida'] = round(min($contrata, $comprometidas), 2);

                return $docente;
            })->filter(fn ($docente) => $docente['contrata_considerada'] > 0)->sortBy('nombre')->values();
    }
}
