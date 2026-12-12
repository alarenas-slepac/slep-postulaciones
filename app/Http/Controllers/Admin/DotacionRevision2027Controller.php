<?php

namespace App\Http\Controllers\Admin;

use App\Exports\DotacionHojasPal2027Export;
use App\Exports\DotacionInformeAula2027Export;
use App\Exports\DotacionInformeContratasVacantes2027Export;
use App\Exports\DotacionLaminaContratasVacantes2027Export;
use App\Exports\DotacionTablas2027Export;
use App\Http\Controllers\Controller;
use App\Models\DotacionDocenteAsignacion;
use App\Models\DotacionSobredotacionJustificacion;
use App\Models\Establecimiento;
use App\Services\Dotacion\DocentesDisposicionService;
use App\Services\Dotacion\DotacionContrataCobertura2027;
use App\Services\Dotacion\DotacionDestinacionesProyectadas2027;
use App\Services\Dotacion\DotacionDocentesJustificados2027;
use App\Services\Dotacion\DotacionInformeAula2027;
use App\Services\Dotacion\DotacionInformeContratasVacantes2027;
use App\Services\Dotacion\DotacionMatriculaRevision2027;
use App\Services\Dotacion\DotacionVacanteCobertura2027;
use App\Services\Dotacion\DotacionVacanteEnsenanza2027;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionLecturaCache;
use App\Support\DotacionNominaDocentes;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DotacionRevision2027Controller extends Controller
{
    public function index(Request $request, DotacionVacanteEnsenanza2027 $ensenanza, DocentesDisposicionService $disposicion,
        DotacionContrataCobertura2027 $coberturaContrata, DotacionDocentesJustificados2027 $justificaciones,
        DotacionMatriculaRevision2027 $matricula, DotacionInformeAula2027 $informeAula,
        DotacionInformeContratasVacantes2027 $informeContratasVacantes)
    {
        $tiposSupresion = DotacionDocentesJustificados2027::TIPOS_SUPRESION;
        $filtros = $request->validate([
            'vista' => ['nullable', Rule::in(['contratas', 'vacantes', 'justificados', 'variacion-aula', 'informe-dotacion'])],
            'bloque' => ['nullable', Rule::in(array_keys(DotacionDisposicionDatos::BLOQUES))],
            'comuna' => ['nullable', 'string', 'max:100'],
            'establecimiento_id' => ['nullable', 'integer', 'min:1'],
            'asignatura' => ['nullable', 'string', 'max:255'],
            'matricula' => ['nullable', Rule::in(array_keys(DotacionMatriculaRevision2027::ETIQUETAS))],
            'area' => ['nullable', 'integer', 'min:1'],
            'supresion' => ['nullable', Rule::in(array_keys($tiposSupresion))],
        ]);
        $vista = $filtros['vista'] ?? 'contratas';
        $bloque = $filtros['bloque'] ?? 'plan_estudio';
        $asignatura = $vista === 'contratas' ? self::normalizarAsignatura($filtros['asignatura'] ?? '') : '';
        if ($asignatura === '') {
            unset($filtros['asignatura']);
        }
        if ($vista !== 'justificados') {
            unset($filtros['matricula'], $filtros['area'], $filtros['supresion']);
        }
        $tendencia = $filtros['matricula'] ?? null;
        $area = isset($filtros['area']) ? (int) $filtros['area'] : null;
        $supresion = $filtros['supresion'] ?? null;
        $filtrarJustificados = $area !== null || $supresion !== null;
        $filtros['bloque'] = $bloque;
        $base = ($vista === 'variacion-aula' ? Establecimiento::query() : DocentesDisposicionService::establecimientos())->where('rbd', '>', 0);
        $establecimientos = (clone $base)->orderBy('comuna')->orderBy('nombre_establecimiento')->orderBy('id')
            ->get(['id', 'nombre_establecimiento', 'rbd', 'comuna']);
        $porRbd = $matricula->porRbd();
        $establecimientosPorMatricula = $establecimientos->sortBy('nombre_establecimiento', SORT_NATURAL | SORT_FLAG_CASE)
            ->groupBy(fn ($ee) => $porRbd->get($ee->rbd)?->matricula ?? 'sin_informar');
        $seleccion = $establecimientos->filter(fn ($ee) => (empty($filtros['comuna']) || $ee->comuna === $filtros['comuna'])
            && (empty($filtros['establecimiento_id']) || (int) $ee->id === (int) $filtros['establecimiento_id'])
            && ($tendencia === null || $porRbd->get($ee->rbd)?->matricula === $tendencia));
        $ids = $seleccion->pluck('id');
        if ($vista === 'justificados' && $request->has('tabla')) {
            $tabla = $request->validate(['tabla' => ['required', 'string', Rule::in(['3', '6', 'funcionario', 'establecimiento'])]])['tabla'];
            @set_time_limit(240);
            if (in_array($tabla, ['funcionario', 'establecimiento'], true)) {
                $hojas = app(DotacionHojasPal2027Export::class);
                $escuelasPal = $base->whereKey($ids->all())->get();

                return $tabla === 'establecimiento' ? $hojas->establecimientos($escuelasPal) : $hojas->docentes($escuelasPal);
            }
            $excel = app(DotacionTablas2027Export::class);
            if ($tabla === '3') {
                return $excel->supresiones($justificaciones->supresionesTitulares($ids->all(), $porRbd, $area, $supresion));
            }
            $filas = $supresion === null || $supresion === DotacionSobredotacionJustificacion::DESTINACION
                ? app(DotacionDestinacionesProyectadas2027::class)->filas($ids->all(), $establecimientos->keyBy('id'), $porRbd, $area)
                : collect();

            return $excel->destinaciones($filas);
        }
        $escuelas = $asignatura === '' && ! $filtrarJustificados && in_array($vista, ['contratas', 'justificados'], true) ? $base->whereKey($ids->all())->orderBy('comuna')
            ->orderBy('nombre_establecimiento')->orderBy('id')->paginate(8)->appends($filtros) : null;
        $informeDotacion = $detalleDotacion = [];
        if ($vista === 'informe-dotacion') {
            $informeDotacion = $informeContratasVacantes->calcular($seleccion);
            if ($request->boolean('descargar_lamina')) {
                return app(DotacionLaminaContratasVacantes2027Export::class)
                    ->download($informeDotacion, $establecimientos->keyBy('id'), $filtros);
            }
            if ($request->boolean('descargar')) {
                return app(DotacionInformeContratasVacantes2027Export::class)
                    ->download($informeDotacion, $establecimientos->keyBy('id'), $filtros);
            }

            foreach (['vacantes', 'docentes'] as $grupo) {
                $detalleDotacion[$grupo] = $this->paginarDetalleInforme($informeDotacion[$bloque][$grupo]['filas'],
                    $request, $filtros, 'pagina_'.$grupo, 'informe-'.$grupo.'-detalle');
            }
        }
        $variacionesAula = [];
        if ($vista === 'variacion-aula') {
            $gruposAula = $informeAula->listado($ids);
            if ($request->boolean('descargar')) {
                return app(DotacionInformeAula2027Export::class)->download($gruposAula, $establecimientos->keyBy('id'));
            }

            foreach ($gruposAula as $grupo => $docentes) {
                $variacionesAula[$grupo] = $this->paginarDetalleInforme($docentes, $request, $filtros, 'pagina_'.$grupo, 'variacion-'.$grupo);
            }
        }
        $contratas = collect();
        if ($vista === 'contratas') {
            $escuelasContratas = $asignatura === '' ? $escuelas->getCollection() : $this->escuelasConAsignatura($seleccion, $asignatura);
            $contratas = DotacionLecturaCache::ejecutar(fn () => $escuelasContratas->map(fn ($ee) => [
                'establecimiento' => $ee,
                'docentes' => $this->contratasEnBloque($ee, $bloque, $ensenanza, $asignatura),
            ]));

            if ($asignatura !== '') {
                $contratas = $contratas->filter(fn ($grupo) => $grupo['docentes']->isNotEmpty())->values();
                $escuelas = $this->paginarEstablecimientos($contratas->pluck('establecimiento'), $request, $filtros);
                $contratas = $contratas->forPage($escuelas->currentPage(), $escuelas->perPage())->values();
            }
        }
        $justificados = $areasJustificados = collect();
        if ($vista === 'justificados') {
            $filasFiltradas = null;
            if ($filtrarJustificados) {
                $filasFiltradas = DotacionLecturaCache::ejecutar(fn () => $justificaciones->filasEnBloque($ids->all(), $bloque, $area, $supresion));
                $escuelas = $this->paginarEstablecimientos($seleccion->whereIn('id', $filasFiltradas->pluck('origen_id')), $request, $filtros);
            }
            $justificados = $justificaciones->listado($escuelas->getCollection(), $bloque, $filasFiltradas);
            $areasJustificados = DotacionSobredotacionJustificacion::areasDocentesActivas();
        }
        $contrataDisponible = $vista === 'contratas' && DotacionContrataCobertura2027::disponible();
        if ($contrataDisponible) {
            $contratas = DotacionLecturaCache::ejecutar(fn () => $coberturaContrata->paraEstablecimientos($contratas, $bloque));
        }
        $cuposContrata = $contratas->flatMap(fn ($grupo) => $grupo['docentes']->flatMap(fn ($docente) => $docente['reemplazos'] ?? []));
        $contrataAsignar = $cuposContrata->firstWhere('id_modal', $request->query('asignar'));

        $vacantes = $vista === 'vacantes' && Schema::hasTable(DotacionVacanteEnsenanza2027::TABLA)
            ? DB::table(DotacionVacanteEnsenanza2027::TABLA.' as cupo')->join('establecimientos as ee', 'ee.id', '=', 'cupo.establecimiento_id')
                ->where('cupo.anio', 2027)->where('cupo.bloque', $bloque)->whereIn('cupo.establecimiento_id', $ids)
                ->orderBy('ee.comuna')->orderBy('ee.nombre_establecimiento')->orderBy('cupo.id')->paginate(30, ['cupo.*'])->appends($filtros)
            : null;
        $cuposVacantes = $vacantes?->getCollection() ?? collect();
        $asignacionesVacantes = DotacionVacanteEnsenanza2027::asignacionesPorCupo($cuposVacantes, incluirCursos: true);
        $perfiles = $ensenanza->paraCupos($cuposVacantes, $asignacionesVacantes);
        $ensenanzaDisponible = $vacantes !== null && DotacionVacanteEnsenanza2027::disponible();
        $cupoEditar = $ensenanzaDisponible ? $vacantes->getCollection()->firstWhere('id', $request->integer('editar')) : null;
        $nivelesEnsenanza = DotacionSobredotacionJustificacion::NIVELES_ENSENANZA;
        $opcionesAreas = $cupoEditar ? DotacionVacanteEnsenanza2027::opcionesAreas($perfiles[$cupoEditar->id]['areas']) : collect();
        $coberturaDisponible = $vacantes !== null && DotacionVacanteCobertura2027::disponible();
        $coberturas = $coberturaDisponible ? DotacionVacanteCobertura2027::resumen($cuposVacantes, $asignacionesVacantes) : collect();
        $vacanteAsignar = $coberturaDisponible ? $vacantes->getCollection()->firstWhere('id', $request->integer('asignar')) : null;
        $ajuste = null;
        if ($coberturaDisponible && ($idAjuste = $request->integer('ajustar')) > 0) {
            foreach ($coberturas as $idCupo => $resumen) {
                $registro = $resumen['destinaciones']->firstWhere('id', $idAjuste);
                if (! $registro) {
                    continue;
                }
                $ajuste = ['cupo' => $idCupo, 'registro' => $registro, 'maximo' => $disposicion->maximoAjuste2027($registro), 'uuid' => (string) Str::uuid()];
                break;
            }
        }
        if ($contrataDisponible && ($idAjuste = $request->integer('ajustar')) > 0) {
            foreach ($cuposContrata as $cupo) {
                $registro = $cupo['destinaciones']->where('tipo_horas', 'titular')->firstWhere('id', $idAjuste);
                if ($registro) {
                    $ajuste = ['contrata' => $cupo, 'registro' => $registro,
                        'maximo' => $disposicion->maximoAjuste2027($registro), 'uuid' => (string) Str::uuid()];
                    break;
                }
            }
        }

        return view('admin.dotacion-establecimiento.revision-2027', compact(
            'vista', 'bloque', 'filtros', 'establecimientos', 'escuelas', 'contratas', 'vacantes', 'perfiles',
            'ensenanzaDisponible', 'cupoEditar', 'nivelesEnsenanza', 'opcionesAreas',
            'coberturaDisponible', 'coberturas', 'vacanteAsignar', 'ajuste', 'justificados', 'variacionesAula',
            'informeDotacion', 'detalleDotacion',
            'contrataDisponible', 'contrataAsignar', 'cuposContrata', 'establecimientosPorMatricula', 'areasJustificados', 'tiposSupresion'
        ) + ['bloques' => DotacionDisposicionDatos::BLOQUES, 'matriculaDisponible' => DotacionMatriculaRevision2027::disponible()]);
    }

    public function opcionesCobertura(Request $request, int $cupo, DotacionVacanteCobertura2027 $cobertura)
    {
        $datos = $this->validarOpciones($request, DotacionVacanteCobertura2027::GRUPOS);
        $vacante = DotacionVacanteCobertura2027::cargarVacante($cupo);
        $saldo = DotacionVacanteCobertura2027::resumen(collect([$vacante]))[$cupo]['saldo'];
        $opciones = $saldo > 0 ? $cobertura->opciones($vacante, $saldo, $datos['grupo'], filtros: $datos) : collect();

        return $this->respuestaOpciones($saldo, $opciones);
    }

    public function opcionesReemplazo(Request $request, int $establecimiento, string $clave, DotacionContrataCobertura2027 $cobertura)
    {
        $datos = $this->validarOpciones($request, DotacionContrataCobertura2027::grupos());
        $cupo = $cobertura->cargar($establecimiento, $clave);

        return $this->respuestaOpciones($cupo['saldo'], $cobertura->opciones($cupo, $datos['grupo'], $datos));
    }

    private function validarOpciones(Request $request, array $grupos): array
    {
        $datos = $request->validate([
            'grupo' => ['required', 'string', Rule::in(array_keys($grupos))],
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
        return $datos;
    }

    private function respuestaOpciones(int $saldo, Collection $opciones)
    {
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
                'opcion' => ['required', 'string', 'regex:/^(?:nueva|'.DotacionVacanteCobertura2027::CONFIANZA_ADP.'|[a-f0-9]{64})$/D'],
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

    public function asignarReemplazo(Request $request, int $establecimiento, string $clave, DotacionContrataCobertura2027 $cobertura)
    {
        try {
            $datos = $request->validate([
                'opcion' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
                'horas_pendientes' => ['required', 'integer', 'between:1,4400'],
                'horas' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
                'grupo' => ['required', 'string', Rule::in(array_keys(DotacionContrataCobertura2027::grupos()))],
            ]);
            $bloque = $cobertura->guardar($establecimiento, $clave, $datos, (int) $request->user()->id);
        } catch (ValidationException $error) {
            if (! $request->expectsJson()) {
                $error->redirectTo($this->volverContrata($request, $establecimiento, $clave, ['asignar' => $establecimiento.'-'.$clave])->getTargetUrl());
            }
            throw $error;
        }

        return $this->volverContrata($request, $establecimiento, $clave, ['bloque' => $bloque])->with('cobertura_guardada', 'Se registraron las horas del reemplazo de contrata.');
    }

    public function ajustarCobertura(Request $request, int $cupo, int $distribucion, DotacionVacanteCobertura2027 $cobertura)
    {
        try {
            $datos = $this->validarAjuste($request);
            $cobertura->ajustarHoras($cupo, $distribucion, $datos, (int) $request->user()->id);
        } catch (ValidationException $error) {
            if (! $request->expectsJson()) {
                $error->redirectTo($this->volverVacante($request, $cupo, ['ajustar' => $distribucion])->getTargetUrl());
            }
            throw $error;
        }

        return $this->volverVacante($request, $cupo)->with('cobertura_guardada', 'Se actualizaron las horas de la destinación.');
    }

    public function ajustarReemplazo(Request $request, int $establecimiento, string $clave, int $distribucion, DotacionContrataCobertura2027 $cobertura)
    {
        try {
            $datos = $this->validarAjuste($request);
            $bloque = $cobertura->ajustar($establecimiento, $clave, $distribucion, $datos, (int) $request->user()->id);
        } catch (ValidationException $error) {
            if (! $request->expectsJson()) {
                $error->redirectTo($this->volverContrata($request, $establecimiento, $clave, ['ajustar' => $distribucion])->getTargetUrl());
            }
            throw $error;
        }

        return $this->volverContrata($request, $establecimiento, $clave, ['bloque' => $bloque])->with('cobertura_guardada', 'Se actualizaron las horas del reemplazo.');
    }

    private function validarAjuste(Request $request): array
    {
        return $request->validate([
            'horas' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
            'solicitud_uuid' => ['required', 'uuid'],
            'motivo_correccion' => ['required', 'string', 'min:10', 'max:1000'],
        ], [], ['motivo_correccion' => 'motivo del ajuste']);
    }

    public function liberarCobertura(Request $request, int $cupo, DotacionVacanteCobertura2027 $cobertura)
    {
        $id = $request->validate(['cobertura' => ['required', 'uuid']])['cobertura'];
        $cobertura->liberar($cupo, $id, (int) $request->user()->id);

        return $this->volverVacante($request, $cupo)->with('cobertura_guardada', 'Se liberaron las horas de esta cobertura.');
    }

    public function liberarReemplazo(Request $request, int $establecimiento, string $clave, DotacionContrataCobertura2027 $cobertura)
    {
        $uuid = $request->validate(['cobertura' => ['required', 'uuid']])['cobertura'];
        $bloque = $cobertura->liberar($establecimiento, $clave, $uuid, (int) $request->user()->id);

        return $this->volverContrata($request, $establecimiento, $clave, ['bloque' => $bloque])->with('cobertura_guardada', 'Se liberaron las horas de este reemplazo.');
    }

    private function volverContrata(Request $request, int $establecimiento, string $clave, array $accion = [])
    {
        $filtros = array_filter($request->only(['comuna', 'establecimiento_id', 'page', 'asignatura']), fn ($valor) => is_scalar($valor));
        $bloque = $accion['bloque'] ?? $request->query('bloque');
        if (is_string($bloque) && isset(DotacionDisposicionDatos::BLOQUES[$bloque])) {
            $filtros['bloque'] = $bloque;
        }

        return redirect()->route('admin.dotacion-establecimiento.disposicion.revision-2027', ['vista' => 'contratas'] + $filtros + $accion)
            ->withFragment(isset($accion['ajustar']) ? 'ajuste-vacante' : 'contrata-'.$establecimiento.'-'.$clave);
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
            ->map(fn (array $docente) => array_replace($docente, DotacionDisposicionDatos::horasContrataMantenida($docente)))
            ->filter(fn ($docente) => $docente['contrata_considerada'] > 0)->sortBy('nombre')->values();
    }

    private function contratasEnBloque(Establecimiento $ee, string $bloque, DotacionVacanteEnsenanza2027 $ensenanza, string $asignatura): Collection
    {
        $nomina = new DotacionNominaDocentes;

        $docentes = self::contratasMantenidas(DotacionEstablecimientoCalculator::docentes($ee, 2027))
            ->map(function (array $docente) use ($ee, $bloque, $nomina) {
                $detalle = DotacionDisposicionDatos::detalleContrataMantenidaPorBloque($docente, (int) $ee->id, 2027);
                $horas = $detalle['horas'];
                $bloques = array_keys(array_filter($horas));
                if ($bloques === []) {
                    $bloques = $nomina->distribucionPorBloque($docente, (bool) $ee->especial)['bloques'];
                }
                if (! in_array($bloque, $bloques, true)) {
                    return null;
                }
                $docente['contrata_mantenida_bloque'] = $horas[$bloque] ?? 0;
                $docente['asignaciones_mantenidas'] = $detalle['asignaciones']->get($bloque, collect());

                return $docente;
            })->filter()->values();

        $asignacionesCombinadas = $docentes->flatMap(fn ($docente) => $docente['asignaciones_mantenidas'])
            ->filter(fn ($fila) => $fila->dotacion_curso_combinado_id);
        if ($asignacionesCombinadas->isNotEmpty() && Schema::hasTable('dotacion_curso_combinado_miembros')) {
            (new EloquentCollection($asignacionesCombinadas->all()))->load('cursoCombinado.miembros.curso.curso');
        }

        return $docentes->map(function (array $docente) use ($ensenanza): array {
            $referencias = $ensenanza->referencias($docente['asignaciones_mantenidas']);
            unset($docente['asignaciones_mantenidas']);

            return $docente + ['asignaturas_bloque' => $referencias['asignaturas'], 'cursos_bloque' => $referencias['cursos']];
        })->filter(fn ($docente) => $asignatura === '' || collect($docente['asignaturas_bloque'])
            ->contains(fn ($nombre) => str_contains(self::normalizarAsignatura($nombre), $asignatura)))->values();
    }

    private function escuelasConAsignatura(Collection $escuelas, string $asignatura): Collection
    {
        if ($escuelas->isEmpty() || ! Schema::hasTable('dotacion_docente_asignaciones')) {
            return collect();
        }

        $ids = DotacionDocenteAsignacion::query()->where('anio', 2027)->where('estado', 'activa')
            ->whereIn('establecimiento_id', $escuelas->pluck('id'))->whereNotNull('asignatura_nombre')
            ->distinct()->get(['establecimiento_id', 'asignatura_nombre'])
            ->filter(fn ($fila) => str_contains(self::normalizarAsignatura($fila->asignatura_nombre), $asignatura))
            ->pluck('establecimiento_id')->unique();

        return $escuelas->whereIn('id', $ids);
    }

    private function paginarEstablecimientos(Collection $escuelas, Request $request, array $filtros): LengthAwarePaginator
    {
        $porPagina = 8;
        $total = $escuelas->count();
        $pagina = min(max(1, $request->integer('page', 1)), max(1, (int) ceil($total / $porPagina)));

        return (new LengthAwarePaginator($escuelas->forPage($pagina, $porPagina)->values(), $total, $porPagina, $pagina, [
            'path' => $request->url(),
        ]))->appends($filtros);
    }

    private function paginarDetalleInforme(Collection $filas, Request $request, array $filtros, string $nombrePagina,
        string $fragmento): LengthAwarePaginator
    {
        $porPagina = 25;
        $total = $filas->count();
        $pagina = min(max(1, $request->integer($nombrePagina, 1)), max(1, (int) ceil($total / $porPagina)));

        return (new LengthAwarePaginator($filas->forPage($pagina, $porPagina)->values(), $total, $porPagina, $pagina, [
            'path' => $request->url(), 'pageName' => $nombrePagina,
        ]))->appends($filtros)->fragment($fragmento);
    }

    private static function normalizarAsignatura(string $nombre): string
    {
        return Str::lower(Str::ascii(Str::squish($nombre)));
    }
}
