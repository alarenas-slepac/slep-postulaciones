<?php

namespace App\Support;

use App\Models\DotacionNoRenovacion;
use App\Models\DotacionDocenteExclusion;
use App\Models\DotacionSobredotacionJustificacion;
use App\Models\Establecimiento;
use App\Services\Dotacion\ContratacionHabilitacionService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Lectura anual: comparte las reglas de la nómina y nunca modifica el padrón. */
class DotacionDisposicionDatos
{
    public const BLOQUES = ['plan_estudio' => 'Planes de Estudio', 'parvularia' => 'Educación Parvularia', 'pie' => 'PIE'];

    public function datos(Establecimiento $establecimiento, int $anio): array
    {
        return DotacionLecturaCache::ejecutar(function () use ($establecimiento, $anio): array {
            $data = DotacionEstablecimientoCalculator::build($establecimiento, $anio, true, false);
            $proceso = DotacionProceso2027Calculator::resumen($establecimiento, $anio, $data);
            $registros = DotacionSobredotacionJustificacion::registrosPara((int) $establecimiento->id, $anio);
            $informe = app(DotacionSobredotacionInforme::class)->preparar($data, $proceso, $registros);

            return ['filas' => $this->filas($establecimiento, $anio, $informe, $registros)];
        });
    }

    public function referenciasDestino(Establecimiento $establecimiento, int $anio): array
    {
        return DotacionLecturaCache::ejecutar(function () use ($establecimiento, $anio): array {
            $docentes = DotacionEstablecimientoCalculator::docentes($establecimiento, $anio)
                ->concat(app(ContratacionHabilitacionService::class)->docentesVirtuales($establecimiento, $anio));
            return self::cuposDestino($docentes, (int) $establecimiento->id, $anio,
                DotacionDocenteExclusion::situacionesPorRut((int) $establecimiento->id, $anio));
        });
    }

    public static function horasContrataMantenida(array $docente): array
    {
        $jornada = DotacionHorasPorCalidad::jornada($docente);
        $contrata = $jornada['consideradas']['contrata'];
        $saldo = DotacionHorasPorCalidad::saldos($jornada, (float) ($docente['horas_asignadas_total'] ?? 0));

        return ['contrata_considerada' => $contrata, 'contrata_mantenida' => round($contrata - $saldo['contrata'], 2)];
    }

    public static function referenciasContratas(Establecimiento $establecimiento, Collection $docentes, int $anio): array
    {
        return self::cuposDestino($docentes, (int) $establecimiento->id, $anio,
            DotacionDocenteExclusion::situacionesPorRut((int) $establecimiento->id, $anio), soloContratasMantenidas: true);
    }

    public static function cuposDestino(iterable $docentes, int $establecimientoId, int $anio, array $situaciones = [], bool $soloContratasMantenidas = false): array
    {
        $resultado = array_fill_keys(array_keys(self::BLOQUES), ['detalles' => []]);
        foreach (collect($docentes)->unique(fn ($d) => DotacionEstablecimientoCalculator::normalizeRut($d['rut'] ?? '')) as $docente) {
            $virtual = isset($docente['cupo_contrata_id']);
            $contrato = $docente['horas_contrato'] ?? null;
            $situacion = $situaciones[DotacionEstablecimientoCalculator::normalizeRut($docente['rut'] ?? '')] ?? ($docente['exclusion_docente'] ?? []);
            if ($situacion instanceof \Illuminate\Database\Eloquent\Model) { $situacion = $situacion->toArray(); }
            if (($docente['estamento_cobertura'] ?? 'docente') !== 'docente'
                || ! empty($docente['es_plaza_por_asumir']) || self::funcionExcluida($docente['funcion'] ?? '')
                || DotacionDocenteExclusion::tieneFueroMaternal($situacion)
                || in_array($situacion['motivo'] ?? '', ['horas_gremiales', 'fuero_gremial'], true)
                || ($soloContratasMantenidas && ($virtual || ! empty($docente['no_renovacion_activa'])))
                || (! $soloContratasMantenidas && ! $virtual && ($contrato === null || $contrato <= 0 || (float) ($docente['horas_planta'] ?? 0) > 0
                    || abs($contrato - (float) ($docente['horas_contrata'] ?? 0)) >= 0.005))) {
                continue;
            }
            $porBloque = self::asignacionesDestinoPorBloque($docente, $establecimientoId, $anio);
            if ($soloContratasMantenidas) {
                $porBloque = self::asignacionesContrataMantenida($docente, $porBloque);
            }
            foreach ($porBloque as $bloque => $asignadas) {
                if (! isset($resultado[$bloque])) { continue; }
                foreach ($asignadas as $asignacion) {
                    $horas = round((float) data_get($asignacion, 'horas_contrato', 0), 2);
                    if ($horas <= 0) { continue; }
                    $area = trim((string) data_get($asignacion, 'asignatura_nombre', ''));
                    $resultado[$bloque]['detalles'][] = [
                        'persona' => DotacionEstablecimientoCalculator::normalizeRut($docente['rut'] ?? ''),
                        'nombre' => $docente['nombre'] ?? ($virtual ? 'Cupo #'.$docente['cupo_contrata_id'] : 'Contrata'),
                        'tipo' => $virtual ? 'cupos' : 'contrata', 'horas' => $horas,
                        'titulo' => $docente['titulo'] ?? 'Sin título declarado',
                        'niveles' => self::nivelesDestino($asignacion, $docente, $bloque),
                        'area' => $area,
                    ];
                }
            }
        }
        return self::filtrarReferenciasDestino($resultado);
    }

    public static function asignacionesContrataMantenida(array $docente, Collection $porBloque): Collection
    {
        $jornada = DotacionHorasPorCalidad::jornada($docente);
        $libres = DotacionHorasPorCalidad::restar($jornada['consideradas'], $jornada['imputaciones_fijas']);
        $saldo = DotacionHorasPorCalidad::saldos($jornada, (float) ($docente['horas_asignadas_total'] ?? 0));
        $planta = (int) round($libres['titular'] * 100);
        $contrata = (int) round(($libres['contrata'] - $saldo['contrata']) * 100);
        $ordenadas = collect(array_keys(self::BLOQUES))->mapWithKeys(fn ($bloque) => [
            $bloque => $porBloque->get($bloque, collect())->sortBy('id'),
        ]);

        // La jornada de planta se imputa antes de ofrecer las asignaciones a contrata.
        return $ordenadas->map(function (Collection $asignaciones) use (&$planta, &$contrata): Collection {
            return $asignaciones->map(function ($asignacion) use (&$planta, &$contrata) {
                if (DotacionHorasPorCalidad::origen($asignacion) !== null) {
                    return null;
                }
                $horas = max(0, (int) round((float) data_get($asignacion, 'horas_contrato', 0) * 100));
                $horasPlanta = min($planta, $horas);
                $planta -= $horasPlanta;
                $horasContrata = min($contrata, $horas - $horasPlanta);
                $contrata -= $horasContrata;
                $fila = is_array($asignacion) ? $asignacion : clone $asignacion;
                data_set($fila, 'horas_contrato', $horasContrata / 100);

                return $fila;
            })->filter(fn ($a) => data_get($a, 'horas_contrato', 0) > 0);
        });
    }

    public static function asignacionesDestinoPorBloque(array $docente, int $establecimientoId, int $anio): Collection
    {
        $asignaciones = self::asignacionesActivas($docente, $establecimientoId, $anio)->filter(self::asignacionReemplazable(...));

        return self::agruparAsignacionesPorBloque($docente, $asignaciones);
    }

    public static function contrataMantenidaPorBloque(array $docente, int $establecimientoId, int $anio): array
    {
        return self::detalleContrataMantenidaPorBloque($docente, $establecimientoId, $anio)['horas'];
    }

    public static function detalleContrataMantenidaPorBloque(array $docente, int $establecimientoId, int $anio): array
    {
        [$reemplazables, $otras] = self::asignacionesActivas($docente, $establecimientoId, $anio)->partition(self::asignacionReemplazable(...));
        $asignaciones = self::asignacionesContrataMantenida($docente, self::agruparAsignacionesPorBloque($docente, $reemplazables));
        $mantenidas = $asignaciones->map(fn (Collection $filas) => round((float) $filas->sum('horas_contrato'), 2))->all();
        $restante = round(self::horasContrataMantenida($docente)['contrata_mantenida'] - array_sum($mantenidas), 2);
        if ($restante <= 0 || $otras->isEmpty()) {
            return ['horas' => $mantenidas, 'asignaciones' => $asignaciones];
        }

        // Conserva la contrata comprometida por una reserva en su propio bloque.
        [$reservasContrata, $funciones] = $otras->reject(fn ($a) => DotacionHorasPorCalidad::origen($a) === 'titular')
            ->partition(fn ($a) => DotacionHorasPorCalidad::origen($a) === 'contrata');
        foreach ([$reservasContrata, $funciones] as $grupo) {
            $otrasPorBloque = self::agruparAsignacionesPorBloque($docente, $grupo);
            foreach (array_keys(self::BLOQUES) as $bloque) {
                $horas = min($restante, max(0, round((float) $otrasPorBloque->get($bloque, collect())->sum('horas_contrato'), 2)));
                $mantenidas[$bloque] = round($mantenidas[$bloque] + $horas, 2);
                $restante = round($restante - $horas, 2);
            }
        }

        return ['horas' => $mantenidas, 'asignaciones' => $asignaciones];
    }

    private static function asignacionesActivas(array $docente, int $establecimientoId, int $anio): Collection
    {
        return collect($docente['asignaciones'] ?? [])->filter(fn ($a) =>
            (int) data_get($a, 'establecimiento_id') === $establecimientoId && (int) data_get($a, 'anio') === $anio
            && data_get($a, 'estado', 'activa') === 'activa'
            && DotacionAsignacionCalculator::coverageEstamento($a) === 'docente');
    }

    private static function asignacionReemplazable(object|array $asignacion): bool
    {
        return ! in_array(data_get($asignacion, 'tipo_asignacion'), ['funcion_directiva', 'reserva_no_normativa'], true)
            && ! DotacionAsignacionCalculator::esAsignacionCoordinacionPie($asignacion)
            && ! self::funcionExcluida(implode(' ', [data_get($asignacion, 'subtipo_asignacion', ''), data_get($asignacion, 'asignatura_nombre', '')]));
    }

    private static function agruparAsignacionesPorBloque(array $docente, Collection $asignaciones): Collection
    {
        return DotacionContratoPlanCalculator::consolidar($asignaciones)->groupBy(function ($a) use ($docente): string {
            $bloque = DotacionProceso2027Calculator::bloqueFuncionPorDocente($a, $docente)
                ?? DotacionProceso2027Calculator::bloqueLibreDisposicionNtOtroDocente($a, null, $docente)
                ?? DotacionProceso2027Calculator::bloqueParaAsignacion($a);
            return ['bloque_1' => 'plan_estudio', 'bloque_2' => 'parvularia', 'bloque_3' => 'pie'][$bloque] ?? '';
        });
    }

    public static function filtrarReferenciasDestino(array $referencias, array $filtros = []): array
    {
        $normalizar = fn ($texto) => Str::lower(Str::ascii(trim((string) $texto)));
        foreach ($referencias as &$bloque) {
            $detalles = collect($bloque['detalles'] ?? [])->filter(function ($fila) use ($filtros, $normalizar): bool {
                return (empty($filtros['destino_titulo']) || $normalizar($fila['titulo']) === $normalizar($filtros['destino_titulo']))
                    && (empty($filtros['destino_nivel']) || ($filtros['destino_nivel'] === 'sin_informar'
                        ? empty($fila['niveles']) : in_array($filtros['destino_nivel'], $fila['niveles'], true)))
                    && (empty($filtros['destino_area']) || ($filtros['destino_area'] === 'sin_informar'
                        ? $fila['area'] === '' : $normalizar($fila['area']) === $normalizar($filtros['destino_area'])));
            });
            $bloque['detalles'] = $detalles->values()->all();
            $bloque['cupos'] = round((float) $detalles->where('tipo', 'cupos')->sum('horas'), 2);
            $bloque['contrata'] = round((float) $detalles->where('tipo', 'contrata')->sum('horas'), 2);
            $bloque['personas_cupos'] = $detalles->where('tipo', 'cupos')->unique('persona')->count();
            $bloque['personas_contrata'] = $detalles->where('tipo', 'contrata')->unique('persona')->count();
            $bloque['personas'] = $detalles->unique('persona')->count();
            $bloque['horas'] = round($bloque['cupos'] + $bloque['contrata'], 2);
        }
        unset($bloque);
        return $referencias;
    }

    public static function nivelesDestino(object|array $asignacion, array $docente, string $bloque): array
    {
        $nivelCurso = (string) data_get($asignacion, 'establecimientoCurso.curso.nivel_educativo', data_get($asignacion, 'nivel_educativo', ''));
        $texto = Str::lower(Str::ascii($nivelCurso ?: ($docente['niveles_declarados'] ?? '')));
        $niveles = [];
        foreach (['basica' => 'basic', 'media' => 'media', 'parvularia' => 'parvul', 'epja' => 'adult', 'especial' => 'especial'] as $key => $fragmento) {
            if (str_contains($texto, $fragmento)) { $niveles[] = $key; }
        }
        if (str_contains($texto, 'epja')) { $niveles[] = 'epja'; }
        if ($bloque === 'parvularia') { $niveles[] = 'parvularia'; }
        if ($bloque === 'pie') { $niveles[] = 'pie'; }
        return array_values(array_unique($niveles));
    }

    private static function funcionExcluida(string $funcion): bool
    {
        $texto = Str::of($funcion)->ascii()->upper()->replaceMatches('/[^A-Z0-9]+/', ' ')->toString();
        return (bool) preg_match('/\b(DIRECTOR[A]?|INSPECTOR[A]?|UTP)\b|\bU T P\b|UNIDAD TECNIC[AO] PEDAGOGIC|CONVIVENCIA|COORD.*\bPIE\b|\bPIE\b.*COORD/', $texto);
    }

    public function filas(Establecimiento $ee, int $anio, array $informe, ?Collection $registros = null): Collection
    {
        $retirados = Schema::hasTable('dotacion_no_renovaciones')
            ? DotacionNoRenovacion::query()->where('establecimiento_id', $ee->id)->where('anio', $anio)->whereNull('anulada_at')->get()
            : collect();
        $rutsRetirados = $retirados->keyBy(fn ($r) => DotacionEstablecimientoCalculator::normalizeRut($r->docente_rut_normalizado));
        $antecedentesRetirados = $retirados->isNotEmpty() && Schema::hasTable('reemplazos_personal')
            ? DotacionEstablecimientoCalculator::docentes($ee, $anio, false, true)->keyBy('rut_normalizado') : collect();
        $registros = ($registros ?? DotacionSobredotacionJustificacion::registrosPara((int) $ee->id, $anio))
            ->keyBy(fn ($r) => DotacionSobredotacionJustificacion::clave($r->bloque, $r->docente_rut_normalizado, $r->tipo_horas));
        $totalPorRut = collect($informe['bloques'] ?? [])->flatMap(fn ($b) => $b['filas'] ?? [])
            ->groupBy(fn ($f) => DotacionEstablecimientoCalculator::normalizeRut($f['rut']))
            ->map(fn ($filas) => round($filas->sum('horas_titular') + $filas->sum('horas_contrata'), 2));
        $filas = collect();
        foreach (self::BLOQUES as $bloque => $label) {
            foreach (data_get($informe, 'bloques.'.$bloque.'.filas', []) as $fila) {
                $rut = DotacionEstablecimientoCalculator::normalizeRut($fila['rut']);
                if ($rutsRetirados->has($rut)) { continue; }
                foreach (['titular', 'contrata'] as $tipo) {
                    $horas = round((float) ($fila['horas_'.$tipo] ?? 0), 2);
                    if ($horas <= 0) { continue; }
                    $registro = $registros->get(DotacionSobredotacionJustificacion::clave($bloque, $rut, $tipo));
                    $contrato = $fila['contrato_considerado'] ?? null;
                    $total = $contrato !== null && $contrato > 0 && $totalPorRut->get($rut, 0) >= $contrato - 0.005;
                    $filas->push($this->base($ee, $anio, $rut, $bloque, $tipo) + [
                        'nombre' => $fila['nombre'], 'titulo' => $fila['titulo'] ?? 'Sin título declarado', 'funcion' => $fila['funcion'] ?? 'Sin información',
                        'prelacion' => $fila['prelacion'] ?? '', 'tramo' => $fila['tramo'] ?? '', 'fecha_antiguedad' => $fila['fecha_antiguedad'] ?? null,
                        'prioridad' => preg_match('/^([1-5])\./', $fila['prelacion'] ?? '', $grupo) ? (int) $grupo[1] : 6,
                        'contrato' => $contrato, 'contrato_total' => $fila['contrato_original'] ?? $contrato, 'horas' => $horas,
                        'contrato_por_tipo' => $fila['contrato_por_tipo'] ?? [],
                        'contrato_considerado_por_tipo' => $fila['contrato_considerado_por_tipo'] ?? [],
                        'decision' => $registro?->getAttribute('decision'),
                        'destino_propuesto_id' => $registro?->esDestinacion() ? $registro->getAttribute('destino_id') : null,
                        'destino_propuesto' => $registro?->destinoEtiqueta(),
                        'destinos_propuestos' => $registro?->destinosPropuestos() ?? [],
                        'saldo_total_contrato' => $total,
                        'tipo' => match (true) {
                            $registro?->esDestinacion() => DotacionSobredotacionJustificacion::ETIQUETA_DESTINACION,
                            $tipo === 'contrata' => 'No renovación',
                            $contrato === null => 'Supresión sin clasificar',
                            $total => 'Supresión total',
                            default => 'Supresión parcial',
                        },
                        'situacion' => 'Propuesta en revisión', 'fuente' => 'sobredotacion', 'fuente_id' => $registro?->id,
                        'justificacion' => $registro?->fundamentoCompleto() ?: 'Sin justificación',
                        'estado_justificacion' => $fila['estado_'.$tipo] ?? 'Sin justificación',
                        'nivel_ensenanza' => $registro?->getAttribute('nivel_ensenanza'),
                        'areas_ensenanza' => $registro?->getAttribute('areas_ensenanza') ?? [],
                    ]);
                }
            }
        }
        $ajustesPorRut = $filas->where('tipo', '!=', DotacionSobredotacionJustificacion::ETIQUETA_DESTINACION)
            ->groupBy('rut')->map->sum('horas');
        $filas = $filas->map(function (array $fila) use ($ajustesPorRut): array {
            if ($fila['tipo'] === 'Supresión total' && $ajustesPorRut->get($fila['rut'], 0) < $fila['contrato'] - 0.005) {
                $fila['tipo'] = 'Supresión parcial';
            }

            return $fila;
        });
        foreach ($retirados as $r) {
            $persona = $antecedentesRetirados->get(DotacionEstablecimientoCalculator::normalizeRut($r->docente_rut_normalizado), []);
            $prelacion = DotacionProceso2027Calculator::docentesPriorizados(collect([array_replace($persona,
                ['horas_planta' => 0, 'horas_contrata' => (float) $r->horas_contrata, 'horas_contrato' => (float) $r->horas_contrata])]))->first();
            if ($prelacion['prioridad_2027'] === 1) { continue; }
            $cupos = Schema::hasTable('dotacion_contrata_habilitaciones')
                ? DB::table('dotacion_contrata_habilitaciones')->where('no_renovacion_id', $r->id)
                    ->where('establecimiento_id', $ee->id)->where('anio', $anio)->get()->groupBy('bloque')->map->sum('horas') : collect();
            // Cupos y retiro representan las mismas horas. Nunca se suman ambos como fuentes.
            if ($cupos->isEmpty()) { $cupos = collect([$r->bloque => (float) $r->horas_contrata]); }
            $restante = (int) round((float) $r->horas_contrata * 100);
            foreach ($cupos as $bloque => $cantidad) {
                if (! isset(self::BLOQUES[$bloque])) { continue; }
                $centavos = min($restante, max(0, (int) round($cantidad * 100)));
                if ($centavos <= 0) { continue; }
                $restante -= $centavos;
                $registro = $registros->get(DotacionSobredotacionJustificacion::clave($bloque, $r->docente_rut_normalizado, 'contrata'));
                $filas->push($this->base($ee, $anio, $r->docente_rut_normalizado, $bloque, 'contrata') + [
                    'nombre' => $r->docente_nombre, 'titulo' => $r->titulo, 'funcion' => $persona['funcion'] ?? 'Sin información',
                    'prelacion' => $prelacion['prioridad_2027_label'], 'prioridad' => $prelacion['prioridad_2027'],
                    'tramo' => $persona['tramo'] ?? '', 'fecha_antiguedad' => $persona['fecha_antiguedad'] ?? null, 'contrato' => (float) $r->horas_contrata,
                    'contrato_total' => $persona['horas_contrato_base'] ?? (float) $r->horas_contrata,
                    'contrato_por_tipo' => [
                        'titular' => $persona['horas_planta'] ?? null,
                        'contrata' => $persona['horas_contrata'] ?? (float) $r->horas_contrata,
                    ],
                    'horas' => $centavos / 100, 'tipo' => 'No renovación', 'situacion' => 'No renovación registrada',
                    'fuente' => 'no_renovacion', 'fuente_id' => $r->id, 'justificacion' => $r->justificacion, 'estado_justificacion' => 'Vigente',
                    'nivel_ensenanza' => $registro?->getAttribute('nivel_ensenanza'),
                    'areas_ensenanza' => $registro?->getAttribute('areas_ensenanza') ?? [],
                ]);
            }
        }
        return $filas;
    }

    private function base(Establecimiento $ee, int $anio, string $rut, string $bloque, string $tipo): array
    {
        return ['origen_id' => (int) $ee->id, 'anio' => $anio, 'rut' => DotacionEstablecimientoCalculator::normalizeRut($rut),
            'bloque' => $bloque, 'tipo_horas' => $tipo, 'rbd' => $ee->rbd, 'establecimiento' => $ee->nombre_establecimiento];
    }
}
