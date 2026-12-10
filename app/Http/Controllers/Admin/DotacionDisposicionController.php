<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DotacionDocenteDistribucion;
use App\Models\DotacionSobredotacionJustificacion;
use App\Services\Dotacion\DocentesDisposicionService;
use App\Services\Dotacion\DotacionMatriculaRevision2027;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionDisposicionCupos;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DotacionDisposicionController extends Controller
{
    private const ESTADOS = ['pendiente' => 'Pendiente', 'parcial' => 'Parcialmente distribuido', 'asignado' => 'Distribuido', 'regularizar' => 'Requiere regularizar'];
    private const TIPOS = ['supresion_parcial' => 'Supresión parcial', 'supresion_total' => 'Supresión total',
        'contrata' => 'No renovación', 'supresion_sin_clasificar' => 'Supresión sin clasificar',
        'destinacion' => DotacionSobredotacionJustificacion::ETIQUETA_DESTINACION];

    public function __construct(private DocentesDisposicionService $servicio) {}

    private function autorizar(Request $request): void
    {
        abort_unless(in_array($request->user()?->activeRoleName(), DocentesDisposicionService::ROLES, true), 403);
        abort_unless(Schema::hasTable('dotacion_docente_distribuciones'), 503, 'Ejecute la migración de Docentes a disposición para habilitar esta sección.');
        abort_unless(\App\Services\Dotacion\DotacionRevisionService::disponible(), 503, 'Ejecute la migración de revisiones anuales de dotación.');
    }

    public function index(Request $request)
    {
        $this->autorizar($request);
        $filtros = $request->validate([
            'anio' => ['sometimes', 'integer', 'between:2020,2100'],
            'bloque' => ['sometimes', Rule::in(array_keys(DotacionDisposicionDatos::BLOQUES))],
            'q' => ['nullable', 'string', 'max:150'], 'origen_id' => ['nullable', 'integer'],
            'tipo' => ['nullable', Rule::in([...array_keys(self::TIPOS), 'titular'])], 'estado' => ['nullable', Rule::in(array_keys(self::ESTADOS))],
            'titulo' => ['nullable', 'string', 'max:255'],
            'nivel' => ['nullable', Rule::in([...array_keys(DotacionSobredotacionJustificacion::NIVELES_ENSENANZA), 'sin_informar'])],
            'area' => ['nullable', 'string', 'max:30', 'regex:/^(?:[1-9][0-9]*|sin_informar)$/'],
            'comuna' => ['nullable', 'string', 'max:100'],
            'matricula' => ['nullable', Rule::in([...array_keys(DotacionMatriculaRevision2027::ETIQUETAS), 'destinacion', 'sin_informar'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $anio = (int) ($filtros['anio'] ?? now()->year);
        $bloque = $filtros['bloque'] ?? 'plan_estudio';
        $fuentes = $this->servicio->listado($anio, true);
        $establecimientos = DocentesDisposicionService::establecimientos($anio)->orderBy('nombre_establecimiento')
            ->get(['id', 'rbd', 'nombre_establecimiento', 'comuna'])->keyBy('id');
        if ($anio === 2027) {
            $matriculas = app(DotacionMatriculaRevision2027::class)->porRbd();
            $fuentes = $fuentes->map(function (array $fila) use ($matriculas, $establecimientos): array {
                $matricula = $matriculas->get((int) $fila['rbd']);

                return $fila + [
                    'comuna' => $matricula?->comuna ?? $establecimientos->get($fila['origen_id'])?->comuna,
                    'equipo' => $matricula?->equipo,
                    'matricula' => $matricula?->matricula ?? 'sin_informar',
                ];
            });
        } else {
            unset($filtros['comuna'], $filtros['matricula']);
        }
        $titulos = $fuentes->pluck('titulo')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();
        $areas = $fuentes->flatMap(fn ($f) => $f['areas_ensenanza'] ?? [])->filter(fn ($a) => ! empty($a['id']) && ! empty($a['nombre']))
            ->unique('id')->sortBy('nombre')->values();
        $filas = $fuentes->filter(function ($f) use ($filtros): bool {
            $q = mb_strtolower(trim($filtros['q'] ?? ''));
            $rutBuscado = preg_match('/^[0-9.k\s-]+$/i', $q) ? \App\Support\DotacionEstablecimientoCalculator::normalizeRut($q) : '';
            return (! $q || str_contains(mb_strtolower(implode(' ', [$f['nombre'], $f['rut'], $f['titulo'], $f['rbd'], $f['establecimiento']])), $q)
                || ($rutBuscado !== '' && str_contains($f['rut'], $rutBuscado)))
                && (empty($filtros['origen_id']) || $f['origen_id'] === (int) $filtros['origen_id'])
                && (empty($filtros['comuna']) || ($f['comuna'] ?? null) === $filtros['comuna'])
                && match ($filtros['matricula'] ?? null) {
                    null, '' => true,
                    'destinacion' => in_array($f['matricula'] ?? null, ['sube', 'mantiene'], true),
                    default => ($f['matricula'] ?? null) === $filtros['matricula'],
                }
                && (empty($filtros['tipo']) || ($filtros['tipo'] === 'titular'
                    ? $f['tipo_horas'] === 'titular' && $f['tipo'] !== DotacionSobredotacionJustificacion::ETIQUETA_DESTINACION
                    : $f['tipo'] === self::TIPOS[$filtros['tipo']]))
                && (empty($filtros['titulo']) || Str::lower(Str::ascii(trim((string) ($f['titulo'] ?? '')))) === Str::lower(Str::ascii(trim($filtros['titulo']))))
                && (empty($filtros['nivel']) || ($filtros['nivel'] === 'sin_informar'
                    ? empty($f['nivel_ensenanza']) : ($f['nivel_ensenanza'] ?? null) === $filtros['nivel']))
                && (empty($filtros['area']) || ($filtros['area'] === 'sin_informar'
                    ? empty($f['areas_ensenanza']) : collect($f['areas_ensenanza'] ?? [])->contains(fn ($a) => (string) ($a['id'] ?? '') === $filtros['area'])))
                && (empty($filtros['estado']) || $f['estado'] === $filtros['estado']);
        });
        $conteos = $filas->countBy('bloque');
        $filas = $filas->where('bloque', $bloque)->values();
        $items = new LengthAwarePaginator($filas->forPage((int) $request->query('page', 1), 20)->values(), $filas->count(), 20,
            (int) $request->query('page', 1), ['path' => $request->url(), 'query' => $request->query()]);
        return view('admin.dotacion-establecimiento.disposicion.index', [
            'anio' => $anio, 'bloque' => $bloque, 'filtros' => $filtros, 'items' => $items, 'conteos' => $conteos,
            'bloques' => DotacionDisposicionDatos::BLOQUES, 'estados' => self::ESTADOS,
            'tipos' => self::TIPOS, 'titulos' => $titulos, 'areas' => $areas,
            'niveles' => DotacionSobredotacionJustificacion::NIVELES_ENSENANZA,
            'establecimientos' => $establecimientos,
            'comunas2027' => $fuentes->pluck('comuna')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'estadosMatricula2027' => DotacionMatriculaRevision2027::ETIQUETAS + ['sin_informar' => 'Sin clasificación'],
            'resumen' => ['horas' => $filas->sum('horas'), 'distribuidas' => $filas->sum('distribuidas'), 'saldo' => $filas->sum('saldo')],
        ]);
    }

    public function gestionar(Request $request)
    {
        $this->autorizar($request);
        $datos = $request->validate($this->reglasOrigen() + [
            'corregir' => ['nullable', 'integer', 'min:1'], 'desde_supresiones' => ['sometimes', 'boolean'],
        ]
            + $this->reglasFiltrosDestino());
        $fila = $this->servicio->detalle($datos, true);
        abort_unless($fila, 404);
        $corregir = empty($datos['corregir']) ? null : $fila['historial']->firstWhere('id', (int) $datos['corregir']);
        abort_if(! empty($datos['corregir']) && (! $corregir || $corregir->anulada_at), 404);
        $desdeSupresiones = ! empty($datos['desde_supresiones']) || ! empty($corregir?->antecedente['desde_supresiones']);
        abort_if($desdeSupresiones && (int) $datos['anio'] !== 2027, 404);
        $fila['historial'] = new \Illuminate\Database\Eloquent\Collection($fila['historial']->all());
        $fila['historial']->load(['destino', 'creador', 'anulador']);
        $maximo = $fila['finalizado'] ? max(0, round($fila['horas'] - $fila['distribuidas'] + (float) ($corregir?->horas ?? 0), 2)) : 0;
        $justificacionVigente = ($fila['estado_justificacion'] ?? null) === 'Vigente' && empty($fila['sin_origen']);
        $destinos = $maximo > 0 && (! $fila['exceso'] || $corregir) && (! $desdeSupresiones || $justificacionVigente)
            ? $this->servicio->destinos((int) $datos['anio'], $fila['bloque'], $fila['origen_id'], true, $corregir?->id) : collect();
        $detalles = $destinos->flatMap(fn ($d) => collect($d['bloques'])->flatMap(fn ($b) => $b['detalles'] ?? []));
        $filtrosDestino = array_intersect_key($datos, $this->reglasFiltrosDestino());
        if (array_filter($filtrosDestino, fn ($v) => $v !== null && $v !== '')) {
            $destinos = $destinos->map(function ($destino) use ($filtrosDestino): array {
                $destino['bloques'] = DotacionDisposicionDatos::filtrarReferenciasDestino($destino['bloques'], $filtrosDestino);
                $claves = DotacionDisposicionCupos::opciones($destino['bloques'], collect())->pluck('clave');
                $destino['cupos_destino'] = collect($destino['cupos_destino'])->whereIn('clave', $claves)->values()->all();
                return $destino;
            })->filter(fn ($d) => collect($d['bloques'])->sum('horas') > 0 || (int) $corregir?->destino_id === (int) $d['id'])->values();
        }
        if ($corregir && ($previo = $corregir->antecedente['destino_cupo'] ?? null)) {
            $destinos = $destinos->map(function ($destino) use ($corregir, $previo): array {
                if ((int) $destino['id'] === (int) $corregir->destino_id
                    && ! collect($destino['cupos_destino'])->contains('clave', $previo['clave'])) {
                    $destino['cupos_destino'][] = $previo + ['label' => 'Cupo de la distribución actual · '.$previo['nombre'],
                        'estado' => 'Vinculación actual', 'destinaciones' => []];
                }
                return $destino;
            });
        }
        return view('admin.dotacion-establecimiento.disposicion.gestionar', [
            'fila' => $fila, 'anio' => (int) $datos['anio'], 'bloques' => DotacionDisposicionDatos::BLOQUES,
            'corregir' => $corregir, 'maximo' => $maximo,
            'desdeSupresiones' => $desdeSupresiones, 'justificacionVigente' => $justificacionVigente,
            'volverSupresiones' => $desdeSupresiones ? route('admin.dotacion-establecimiento.disposicion.revision-2027', $this->filtrosSupresiones($datos)) : null,
            'destinos' => $destinos, 'filtrosDestino' => $filtrosDestino,
            'titulosDestino' => $detalles->pluck('titulo')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'areasDestino' => $detalles->pluck('area')->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'niveles' => DotacionSobredotacionJustificacion::NIVELES_ENSENANZA,
        ]);
    }

    public function store(Request $request)
    {
        return $this->guardar($request);
    }

    public function update(Request $request, int $distribucion)
    {
        return $this->guardar($request, $distribucion);
    }

    private function guardar(Request $request, ?int $id = null)
    {
        $this->autorizar($request);
        $datos = $request->validate($this->reglasOrigen() + $this->reglasFiltrosDestino() + [
            'destino_id' => ['required', 'integer'], 'horas' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999.99'],
            'destino_cupo' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'solicitud_uuid' => ['required', 'uuid'], 'observacion' => ['nullable', 'string', 'max:3000'],
            'desde_supresiones' => ['sometimes', 'boolean'],
            'motivo_correccion' => [$id ? 'required' : 'nullable', 'string', 'min:10', 'max:1000'],
        ]);
        $this->servicio->guardar($datos, (int) $request->user()->id, $id);
        if (! empty($datos['desde_supresiones'])) {
            return redirect()->route('admin.dotacion-establecimiento.disposicion.revision-2027', $this->filtrosSupresiones($datos))
                ->with('cobertura_guardada', 'Destinación registrada.');
        }
        return redirect()->route('admin.dotacion-establecimiento.disposicion.gestionar', $this->origen($datos) + array_intersect_key($datos, $this->reglasFiltrosDestino()))
            ->with('success', 'Distribución registrada. El contrato y el establecimiento de origen se conservan.');
    }

    public function anular(Request $request, int $distribucion)
    {
        $this->autorizar($request);
        $datos = $request->validate(['anio' => ['required', 'integer', 'between:2020,2100'], 'motivo' => ['required', 'string', 'min:10', 'max:1000']]);
        $registro = DotacionDocenteDistribucion::where('anio', $datos['anio'])->findOrFail($distribucion);
        $this->servicio->anular($distribucion, (int) $datos['anio'], $datos['motivo'], (int) $request->user()->id);
        return redirect()->route('admin.dotacion-establecimiento.disposicion.gestionar', $this->origen($registro->antecedente))
            ->with('success', 'Distribución anulada. Las horas se liberaron en el saldo y se conservó el historial.');
    }

    private function reglasOrigen(): array
    {
        return ['anio' => ['required', 'integer', 'between:2020,2100'], 'origen_id' => ['required', 'integer'],
            'rut' => ['required', 'string', 'max:32'], 'bloque' => ['required', Rule::in(array_keys(DotacionDisposicionDatos::BLOQUES))],
            'tipo_horas' => ['required', Rule::in(['titular', 'contrata'])]];
    }

    private function reglasFiltrosDestino(): array
    {
        return ['destino_titulo' => ['nullable', 'string', 'max:255'],
            'destino_nivel' => ['nullable', Rule::in([...array_keys(DotacionSobredotacionJustificacion::NIVELES_ENSENANZA), 'sin_informar'])],
            'destino_area' => ['nullable', 'string', 'max:255']];
    }

    private function origen(array $datos): array
    {
        return array_intersect_key($datos, $this->reglasOrigen());
    }

    private function filtrosSupresiones(array $datos): array
    {
        return ['vista' => 'justificados', 'bloque' => $datos['bloque'], 'establecimiento_id' => $datos['origen_id']];
    }
}
