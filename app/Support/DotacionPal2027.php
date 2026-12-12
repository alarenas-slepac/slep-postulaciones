<?php

namespace App\Support;

use App\Models\Establecimiento;
use Illuminate\Support\Collection;

/** Adaptación de sólo lectura. Las limitaciones del formato PAL nunca alteran el SGA. */
class DotacionPal2027
{
    public const ROLES = ['admin', 'coordinador_uatp', 'coordinador_gdp', 'supervisor_plani'];
    private const FUNCION_OTROS = 'Otros (Talleristas / Apoyo / etc.)';

    public static function canView(?string $role): bool
    {
        return in_array($role, self::ROLES, true);
    }

    /** Mantiene el espacio sintético separado de los RUT reales y los cupos. */
    public static function identidad(?string $rut): string
    {
        if (preg_match('/^VACANTE-ADP-(\d+)-(\d+)$/i', trim((string) $rut), $m)) {
            return 'VACANTE_ADP_'.$m[1].'_'.$m[2];
        }
        return DotacionEstablecimientoCalculator::normalizeRut($rut);
    }

    public function datos(Establecimiento $ee): array
    {
        return DotacionLecturaCache::ejecutar(fn () => DotacionEstablecimientoCalculator::build($ee, 2027, false, false));
    }

    public function construir(Establecimiento $ee, array $data, array $tablas, ?callable $clasificarAsignacion = null): array
    {
        $cursosPal = (new DotacionPalCursos2027)->construir($ee, $data);
        $advertencias = $cursosPal['advertencias'];
        $filasCursos = $cursosPal['filas'];
        $filasDocentes = [];
        // La fuente ya consulta las situaciones exclusivamente del año 2027.
        $docentes = collect($data['docentes'] ?? [])->reject(fn ($d) => isset($d['cupo_contrata_id'])
            || ! empty($d['es_plaza_por_asumir']) || ! empty($d['no_renovacion_activa']));
        $coberturas = new DotacionPalCoberturaCupos2027;
        $cupos = $coberturas->proyectar($ee, $this->cuposPorContratar($data), $docentes);
        $salidas = $coberturas->salidas($ee, $docentes);
        $plazas = $this->plazasPorAsumir($ee, $data);
        $catalogo = new DotacionPalExclusiones2027;
        $justificaciones = $catalogo->justificaciones($ee);
        $excluidos = $catalogo->proyeccion($ee, $justificaciones);
        foreach ($docentes->where('exclusion_docente.motivo', 'proceso_bir') as $docente) {
            $horas = (float) ($docente['horas_contrato_base'] ?? $docente['horas_contrato'] ?? 0);
            $excluidos[] = $catalogo->fila($ee, $docente, 'Proceso BIR 2027', $horas,
                'Persona excluida del PAL por su situación Proceso BIR 2027. Contrato de referencia: '.$horas.' h.');
        }
        $cantidadBir = $docentes->where('exclusion_docente.motivo', 'proceso_bir')->count();
        $docentes = $docentes->reject(fn ($d) => data_get($d, 'exclusion_docente.motivo') === 'proceso_bir')->values();
        if ($cantidadBir > 0) { $advertencias[] = 'Se excluyen del PAL '.$cantidadBir.' docente(s) con situación Proceso BIR 2027.'; }
        $nomina = $docentes->concat($cupos)->concat($plazas);
        foreach ($nomina as $docente) {
            $sintetico = isset($docente['cupo_contrata_id']) || ! empty($docente['es_plaza_por_asumir']);
            $tramo = trim((string) ($docente['tramo'] ?? ''));
            $docente['pal_tramo'] = $sintetico || $tramo === '' ? null : $tramo;
            $rut = self::identidad($docente['rut'] ?? null);
            $registros = $sintetico || isset($docente['pal_cobertura']) || $rut === '' ? collect() : ($justificaciones[$rut]['titular'] ?? collect());
            $docente['pal_titulares_justificadas'] = round((float) $registros->sum('horas_detectadas'), 2);
            if (! $sintetico && ! isset($docente['pal_cobertura']) && $salidas->has($rut)) {
                $movimientos = $salidas->get($rut);
                $docente['pal_salidas']['Plazo Fijo'] = (float) $movimientos->where('tipo_horas', 'contrata')->sum('horas');
                // Una destinación titular ya justificada se descuenta en Sobredotación.
                $docente['pal_salidas']['Titular'] = $movimientos->where('tipo_horas', 'titular')->groupBy('bloque')
                    ->map(fn ($grupo, $bloque) => max(0, round($grupo->sum('horas') - $registros->where('bloque', $bloque)->sum('horas_detectadas'), 2)))->sum();
            }
            $filas = $this->docente($ee, $docente, $tablas, $clasificarAsignacion, $registros);
            $this->registrarExclusiones($ee, $filas, [$docente], $excluidos, $catalogo);
            array_push($filasDocentes, ...$filas);
        }
        $filasDocentes = (new DotacionPalFilas2027)->consolidar($filasDocentes, $tablas);
        $this->registrarExclusiones($ee, $filasDocentes, $nomina->all(), $excluidos, $catalogo);
        $incompatibles = count(array_filter($filasDocentes, fn ($row) => str_contains($row['S'], 'INCOMPATIBLE:')));
        if ($incompatibles) { $advertencias[] = $incompatibles.' fila(s) docentes incompatibles: sus horas se describen en Observaciones y no se fuerzan a otra regla.'; }
        $personas = $docentes->concat($cupos->whereNull('cupo_contrata_id'))->map(fn ($d) => self::identidad($d['rut'] ?? null))->unique()->count();
        if ($personas === 0) { $advertencias[] = 'No hay docentes del padrón incluidos en el PAL 2027.'; }
        $porContratar = $cupos->whereNotNull('cupo_contrata_id');
        $cantidadCupos = $porContratar->pluck('cupo_contrata_id')->unique()->count();
        if ($cantidadCupos > 0) {
            $advertencias[] = 'Se incluyen '.$cantidadCupos.' docente(s) por contratar con RUT sintético VACANTE-<id>. Resumen cuenta estos cupos además de las personas del padrón.';
        }
        if ($plazas->isNotEmpty()) {
            $advertencias[] = 'Se incluyen '.$plazas->count().' directivo(s) por asumir con RUT sintético VACANTE-ADP-<establecimiento>-<regla>. Resumen suma estas identidades a las personas del padrón.';
        }
        return ['rbd' => (string) $ee->rbd, 'establecimiento' => (string) $ee->nombre_establecimiento,
            'oferta_educativa' => isset($data['cursos']['resumen_cursos_planes']['totales_independientes'])
                ? app(DotacionInformePlanes::class)->ofertaDesdeCursos($ee, $data['cursos']) : null,
            'cursos' => $filasCursos, 'docentes' => $filasDocentes, 'advertencias' => array_values(array_unique($advertencias)),
            'excluidos' => $excluidos,
            'personas' => $personas, 'incompatibles' => $incompatibles,
            'cupos_por_contratar' => $cantidadCupos, 'horas_cupos_por_contratar' => (float) $porContratar->sum('horas_contrato'),
            'plazas_por_asumir' => $plazas->count(), 'horas_plazas_por_asumir' => (float) $plazas->sum('horas_contrato'),
            'anio_padron' => data_get($data, 'resumen.anio_padron'),
            'horas_plan_sga' => (float) data_get($data, 'cursos.resumen_cursos_planes.totales.horas', 0),
            'contrato_plan_sga' => (float) data_get($data, 'cursos.resumen_cursos_planes.totales.horas_contrato_equivalente', 0)];
    }

    /** Copias del cargo automático para el PAL; nunca modifica su cobertura en el SGA. */
    private function plazasPorAsumir(Establecimiento $ee, array $data): \Illuminate\Support\Collection
    {
        return collect(data_get($data, 'asignacion.plazas_por_asumir', []))
            ->filter(fn ($d) => (int) ($d['anio'] ?? 2027) === 2027 && ($d['estamento_cobertura'] ?? 'docente') === 'docente')
            ->map(function ($plaza) use ($ee): array {
                $asignaciones = collect($plaza['asignaciones'] ?? []);
                $regla = (int) data_get($asignaciones->first(), 'dotacion_funcion_regla_id', 0);
                $rut = 'VACANTE-ADP-'.$ee->id.'-'.$regla;
                $horas = max(0.0, (float) ($plaza['horas_contrato'] ?? 0));
                if ($asignaciones->isEmpty()) {
                    $asignaciones->push(['id' => 0, 'tipo_asignacion' => 'funcion_directiva', 'subvencion' => 'General',
                        'horas_contrato' => $horas, 'estado' => 'activa', 'asignatura_nombre' => 'Docente Directivo por asumir']);
                }
                $copias = $asignaciones->map(function ($asignacion) use ($rut) {
                    $cambios = ['docente_rut' => $rut, 'docente_rut_normalizado' => self::identidad($rut), 'asignacion_automatica' => false];
                    if ($asignacion instanceof \Illuminate\Database\Eloquent\Model) { return (clone $asignacion)->forceFill($cambios); }
                    return array_replace((array) $asignacion, $cambios);
                });
                return array_replace($plaza, ['rut' => $rut, 'rut_normalizado' => self::identidad($rut), 'anio' => 2027,
                    'es_plaza_por_asumir' => true, 'nombre' => $plaza['nombre'] ?? 'Docente Directivo por asumir',
                    'funcion' => 'Docente Directivo por asumir', 'horas_contrato_base' => $horas, 'horas_contrato' => $horas,
                    'horas_planta' => 0.0, 'horas_contrata' => $horas, 'horas_excluidas' => 0.0, 'exclusion_docente' => null,
                    'asignaciones' => $copias]);
            })->unique('rut')->sortBy('rut')->values();
    }

    /** Reutiliza la identidad virtual del SGA sólo dentro del informe. */
    private function cuposPorContratar(array $data): \Illuminate\Support\Collection
    {
        return collect(data_get($data, 'asignacion.docentes', []))->concat($data['docentes'] ?? [])
            ->filter(fn ($d) => is_array($d) && (int) ($d['cupo_contrata_id'] ?? 0) > 0
                && (int) ($d['anio'] ?? 2027) === 2027 && ($d['estamento_cobertura'] ?? 'docente') === 'docente')
            ->unique('cupo_contrata_id')->sortBy('cupo_contrata_id')->values()->map(function ($cupo): array {
                $id = (int) $cupo['cupo_contrata_id'];
                $rut = \App\Services\Dotacion\ContratacionHabilitacionService::rutVirtual($id);
                $horas = max(0.0, (float) ($cupo['horas_contrato'] ?? 0));
                return array_replace($cupo, ['rut' => $rut, 'rut_normalizado' => DotacionEstablecimientoCalculator::normalizeRut($rut),
                    'nombre' => $cupo['nombre'] ?? 'Docente por contratar #'.$id,
                    'funcion' => $cupo['funcion'] ?? 'Docente por contratar',
                    'horas_contrato_base' => $horas, 'horas_contrato' => $horas, 'horas_planta' => 0.0, 'horas_contrata' => $horas,
                    'horas_excluidas' => 0.0, 'exclusion_docente' => null, 'anio' => 2027,
                    'niveles_declarados' => $cupo['niveles_declarados'] ?? (($cupo['cupo_bloque'] ?? '') === 'parvularia' ? ['Parvularia'] : [])]);
            });
    }

    private function registrarExclusiones(Establecimiento $ee, array &$filas, array $docentes, array &$excluidos, DotacionPalExclusiones2027 $catalogo): void
    {
        $nomina = collect($docentes)->keyBy(fn ($d) => self::identidad($d['rut'] ?? null));
        foreach ($filas as &$fila) {
            foreach ($fila['_pal_exclusiones'] ?? [] as $exclusion) {
                $docente = $nomina->get(self::identidad($fila['A'] ?? null), []);
                $base = $exclusion['base'] ?? 'Contrato docente';
                if ($base === 'Contrato docente') {
                    $base = isset($docente['cupo_contrata_id']) ? 'Cupo por contratar'
                        : (! empty($docente['es_plaza_por_asumir']) ? 'Plaza por asumir' : $base);
                }
                $excluidos[] = $catalogo->fila($ee, $docente, $exclusion['motivo'], $exclusion['horas'], $exclusion['detalle'],
                    $exclusion['calidad'] ?? $fila['H'], $base, justificaciones: $exclusion['justificaciones'] ?? null);
            }
            unset($fila['_pal_exclusiones']);
        }
        unset($fila);
    }

    private function docente(Establecimiento $ee, array $docente, array $tablas, ?callable $clasificarAsignacion, Collection $justificaciones): array
    {
        $docente['pal_nivel'] = $this->nivelDocente($ee, $docente);
        $base = max(0.0, (float) ($docente['horas_contrato'] ?? 0));
        $jornada = DotacionHorasPorCalidad::jornada($docente);
        $capacidades = $this->capacidadesContrato($jornada['consideradas']);
        $grupos = $this->grupos($docente, $clasificarAsignacion);
        // Una reserva con origen explícito conserva su calidad aun si fue
        // creada antes o después de las asignaciones de aula.
        foreach ($capacidades as &$capacidad) {
            $capacidad['reservadas'] = min($capacidad['horas'], (float) collect($grupos)
                ->where('reserva_origen', $capacidad['calidad'])->sum('contrato'));
        }
        unset($capacidad);
        $asignadas = round((float) collect($grupos)->sum('contrato'), 2);
        $pendientes = max(0, round($base - $asignadas, 2));
        $filas = [];
        foreach ($grupos as $grupo) {
            $indices = array_keys(array_filter($capacidades, fn ($c) =>
                $grupo['reserva_origen'] === null || $c['calidad'] === $grupo['reserva_origen']));
            $indice = 0;
            $restante = $grupo['contrato'];
            while ($restante > 0.001) {
                while ($indice < count($indices) && $this->disponible($capacidades[$indices[$indice]], $grupo) < 0.001) { $indice++; }
                $exceso = $indice >= count($indices);
                $capacidad = $exceso ? ['calidad' => 'Otros', 'horas' => 0] : $capacidades[$indices[$indice]];
                $parte = $exceso ? $restante : min($restante, $this->disponible($capacidad, $grupo));
                $convertidas = ! $exceso && ($grupo['convertir_parvularia'] ?? false)
                    ? $this->filasParvularia($ee, $docente, $grupo, round($parte, 2), $capacidad, $pendientes, $tablas)
                    : null;
                if ($convertidas !== null) { array_push($filas, ...$convertidas); }
                else { $filas[] = $this->fila($ee, $docente, $grupo, round($parte, 2), $capacidad, $pendientes, $tablas, $exceso); }
                if (! $exceso) {
                    $capacidades[$indices[$indice]]['usadas'] += $parte;
                    if ($grupo['reserva_origen'] !== null) {
                        $capacidades[$indices[$indice]]['reservadas'] = max(0.0, $capacidad['reservadas'] - $parte);
                    }
                }
                $restante = round($restante - $parte, 4);
            }
        }
        $titular = collect($capacidades)->firstWhere('calidad', 'Titular');
        $docente['pal_sobredotacion_excluida'] = min((float) $docente['pal_titulares_justificadas'],
            max(0.0, round(($titular['horas'] ?? 0) - ($titular['usadas'] ?? 0), 2)));
        [$filas, $reservasExcluidas] = $this->incorporarReservas($filas,
            (float) $docente['pal_titulares_justificadas'] - $docente['pal_sobredotacion_excluida']);
        $salidasAplicadas = [];
        foreach ($capacidades as &$capacidad) {
            $salida = $docente['pal_salidas'][$capacidad['calidad']] ?? 0;
            $justificadas = $capacidad['calidad'] === 'Titular' ? $docente['pal_sobredotacion_excluida'] : 0;
            $descuento = min($salida, max(0, round($capacidad['horas'] - $capacidad['usadas'] - $justificadas, 2)));
            if ($descuento > 0) {
                $capacidad['usadas'] += $descuento;
                $salidasAplicadas[] = ['motivo' => 'Destinación a un cupo de otro establecimiento', 'calidad' => $capacidad['calidad'],
                    'horas' => $descuento, 'detalle' => $descuento.' h del saldo de origen se informan con el docente en el establecimiento de destino.'];
            }
        }
        unset($capacidad);
        array_push($filas, ...$this->filasOtrasHoras($ee, $docente, $jornada, $capacidades, $pendientes, $tablas, $clasificarAsignacion !== null));
        if ($filas === []) { $filas[] = $this->fila($ee, $docente, null, 0, $capacidades[0], $pendientes, $tablas); }
        foreach ($salidasAplicadas as $salida) {
            $filas[0]['_pal_exclusiones'][] = $salida;
            $filas[0]['S'] .= ' '.$salida['detalle'];
        }
        foreach ($capacidades as $capacidad) {
            $saldo = max(0.0, round($capacidad['horas'] - $capacidad['usadas'], 2));
            if ($capacidad['calidad'] === 'Otros' && $saldo > 0) {
                $filas[0]['_pal_exclusiones'][] = ['motivo' => 'Saldo con calidad contractual sin correspondencia',
                    'calidad' => 'Otros', 'horas' => $saldo,
                    'detalle' => 'Saldo sin asignar que no corresponde a horas titulares o a plazo fijo del padrón.'];
            }
        }
        $justificadasExcluidas = round($docente['pal_sobredotacion_excluida'] + $reservasExcluidas, 2);
        if ($justificadasExcluidas > 0) {
            $detalle = $justificaciones->map(fn ($registro) => $registro->bloque.': '.$registro->horas_detectadas.' h. '
                .trim((string) $registro->justificacion))->implode(' | ');
            $filas[0]['_pal_exclusiones'][] = ['motivo' => 'Horas titulares justificadas en Sobredotación 2027',
                'horas' => $justificadasExcluidas, 'calidad' => 'Titular',
                'detalle' => 'Descuento aplicado una sola vez entre saldo y reservas titulares: '.$justificadasExcluidas.' h. '.$detalle,
                'justificaciones' => $justificaciones];
            foreach ($filas as &$fila) {
                $fila['S'] .= ' Sobredotación 2027: '.$justificadasExcluidas.' h titulares justificadas excluidas de la incorporación del saldo y las reservas en FUNCIÓN '.self::FUNCION_OTROS.'.';
            }
            unset($fila);
        }
        return $filas;
    }

    private function disponible(array $capacidad, array $grupo): float
    {
        return max(0.0, round($capacidad['horas'] - $capacidad['usadas']
            - ($grupo['reserva_origen'] === null ? $capacidad['reservadas'] : 0), 4));
    }

    /** La misma justificación se descuenta una vez entre saldo y reservas. */
    private function incorporarReservas(array $filas, float $justificadas): array
    {
        $excluidas = 0.0;
        foreach ($filas as &$fila) {
            if (! array_key_exists('_pal_reserva_titular', $fila)) { continue; }
            $reserva = (float) $fila['_pal_reserva_titular'];
            $descuento = min($reserva, max(0.0, round($justificadas - $excluidas, 2)));
            $incorporadas = round($reserva - $descuento, 2);
            if ($incorporadas > 0) { $fila['R'] = $incorporadas; }
            if (isset($fila['_pal_dotacion']['R'])) {
                $fila['_pal_dotacion']['R'] = array_map(fn ($horas) => $horas * $incorporadas / $reserva, $fila['_pal_dotacion']['R']);
            }
            $fila['S'] .= ' Clasificación para el informe PAL: '.$incorporadas.' h de reserva titular en FUNCIÓN '.self::FUNCION_OTROS.' y columna R.';
            if ($descuento > 0) { $fila['S'] .= ' De esta reserva se excluyen '.$descuento.' h titulares justificadas en Sobredotación 2027.'; }
            $excluidas = round($excluidas + $descuento, 2);
            unset($fila['_pal_reserva_titular']);
        }
        unset($fila);
        return [$filas, $excluidas];
    }

    private function capacidadesContrato(array $horasPorCalidad): array
    {
        $capacidades = [];
        foreach (['titular' => 'Titular', 'contrata' => 'Plazo Fijo', 'otras' => 'Otros'] as $clave => $calidad) {
            if ($horasPorCalidad[$clave] > 0) {
                $capacidades[] = ['calidad' => $calidad, 'horas' => $horasPorCalidad[$clave], 'usadas' => 0.0];
            }
        }
        return $capacidades ?: [['calidad' => 'Otros', 'horas' => 0.0, 'usadas' => 0.0]];
    }

    /** Completa sólo el informe: conserva por separado situación y saldo sin asignar. */
    private function filasOtrasHoras(Establecimiento $ee, array $docente, array $jornada, array $capacidades, float $pendientes, array $tablas, bool $detalleDotacion): array
    {
        $base = max(0.0, (float) ($docente['horas_contrato'] ?? 0));
        $situacion = $docente['exclusion_docente'] ?? null;
        $excluidas = ! empty($situacion['motivo'])
            ? max(0.0, (float) ($docente['horas_excluidas'] ?? $situacion['horas'] ?? 0)) : 0.0;
        $completo = max(0.0, (float) ($docente['horas_contrato_base'] ?? ($base + $excluidas)));
        if (abs(round($completo - $base - $excluidas, 2)) > 0.0001) {
            throw \Illuminate\Validation\ValidationException::withMessages(['pal' => 'Las horas consideradas y excluidas de un docente no coinciden con su contrato completo. Revise la situación 2027 antes de descargar el PAL.']);
        }
        $motivo = $situacion['motivo_label'] ?? (\App\Models\DotacionDocenteExclusion::MOTIVOS[$situacion['motivo'] ?? ''] ?? 'Situación 2027');
        $consideradas = array_column($capacidades, null, 'calidad');
        $porSituacion = array_column($this->capacidadesContrato($jornada['situacion']), 'horas', 'calidad');
        $filas = [];
        foreach ($this->capacidadesContrato($jornada['original']) as $capacidad) {
            $actual = $consideradas[$capacidad['calidad']] ?? ['horas' => 0.0, 'usadas' => 0.0];
            $horasSituacion = $porSituacion[$capacidad['calidad']] ?? 0.0;
            $sinAsignar = in_array($capacidad['calidad'], ['Titular', 'Plazo Fijo'], true)
                ? max(0.0, round($actual['horas'] - $actual['usadas']
                    - ($capacidad['calidad'] === 'Titular' ? $docente['pal_sobredotacion_excluida'] : 0), 2)) : 0.0;
            $total = round($horasSituacion + $sinAsignar, 2);
            if ($total <= 0) { continue; }
            $fila = $this->fila($ee, $docente, null, 0, $capacidad, $pendientes, $tablas);
            $fila['G'] = self::FUNCION_OTROS;
            $fila['R'] = $total;
            if ($detalleDotacion) {
                $fila['_pal_dotacion']['R'] = ['tecnico_pedagogica' => $horasSituacion, 'pendiente' => $sinAsignar];
            }
            $detalle = [];
            if ($horasSituacion > 0) { $detalle[] = $horasSituacion.' h por situación 2027: '.$motivo; }
            if ($sinAsignar > 0) { $detalle[] = $sinAsignar.($capacidad['calidad'] === 'Titular'
                ? ' h titulares sin asignación, sin justificación en Sobredotación' : ' h a plazo fijo sin asignación'); }
            $fila['S'] .= ' Clasificación para el informe PAL: '.$total.' h cronológicas no lectivas en FUNCIÓN '.self::FUNCION_OTROS
                .' ('.implode('; ', $detalle).'). Calidad contractual: '.$capacidad['calidad'].'.';
            $filas[] = $fila;
        }
        return $filas;
    }

    private function grupos(array $docente, ?callable $clasificarAsignacion): array
    {
        $grupos = [];
        $esParvulos = DotacionProfesionDocenteResolver::perfilTitulo($docente)['es_educacion_parvulos'];
        foreach (collect($docente['asignaciones'] ?? [])->sortBy(fn ($a) => (int) data_get($a, 'id', 0)) as $a) {
            if ((data_get($a, 'estado') ?? 'activa') !== 'activa' || ! DotacionAsignacionCalculator::esAsignacionDocenteReal($a)) { continue; }
            $tipo = (string) data_get($a, 'tipo_asignacion');
            $fondos = trim((string) data_get($a, 'subvencion', ''));
            $plan = in_array($tipo, ['plan_estudio', 'acompanamiento_parvularia'], true);
            $reserva = $tipo === 'reserva_no_normativa';
            $reservaOrigen = match (DotacionHorasPorCalidad::origen($a)) {
                'titular' => 'Titular', 'contrata' => 'Plazo Fijo', default => null,
            };
            $proporcion = (string) data_get($a, 'proporcion_aplicada', '');
            $columna = match (true) {
                $reserva && strcasecmp($fondos, 'General') === 0 => 'reserva',
                $reserva => 'incompatible',
                strcasecmp($fondos, 'PIE') === 0 => 'P', strcasecmp($fondos, 'SEP') === 0 => 'Q',
                strcasecmp($fondos, 'General') === 0 && ! $plan => 'R',
                strcasecmp($fondos, 'General') === 0 && $plan => 'aula', default => 'incompatible',
            };
            $nivel = $this->nivel($a, $docente);
            $funcion = match ($tipo) {
                'funcion_directiva' => 'Función Directiva', 'funcion_tecnico_pedagogica' => 'Función Técnico Pedagógica',
                'plan_estudio', 'acompanamiento_parvularia', 'pie_colaborativo', 'pie_educadora_diferencial' => 'Docente aula',
                default => self::FUNCION_OTROS,
            };
            $convertir = $esParvulos && $columna === 'aula' && $nivel === 'Educación Parvularia'
                && DotacionProfesionDocenteResolver::esAsignacionParvularia(['proporcion_aplicada' => $proporcion]);
            $key = implode('|', [$columna, $funcion, $columna === 'aula' ? ($convertir ? 'PAL_PARVULARIA_65_35' : $proporcion) : '', $nivel,
                $reserva ? 'reserva:'.($reservaOrigen ?? 'sin_origen') : '']);
            $grupos[$key] ??= ['columna' => $columna, 'funcion' => $funcion, 'nivel' => $nivel,
                'proporcion' => $proporcion, 'contrato' => 0.0, 'pedagogicas' => 0.0, 'detalle' => [],
                'convertir_parvularia' => $convertir, 'reglas_originales' => [], 'reserva_origen' => $reservaOrigen];
            $grupos[$key]['reglas_originales'][] = $proporcion;
            $contrato = max(0, (float) data_get($a, 'horas_contrato', 0));
            $grupos[$key]['contrato'] += $contrato;
            if ($clasificarAsignacion !== null && $contrato > 0) {
                $grupoDotacion = $clasificarAsignacion($a);
                $grupos[$key]['dotacion'][$grupoDotacion] = ($grupos[$key]['dotacion'][$grupoDotacion] ?? 0.0) + $contrato;
            }
            if ($columna === 'incompatible' && ! $reserva
                && in_array(DotacionInformeFinanciamiento::fuenteSubvencion($fondos), ['sep', 'pro_retencion'], true)) {
                $grupos[$key]['sep_equivalente'] = ($grupos[$key]['sep_equivalente'] ?? 0.0) + $contrato;
            }
            $grupos[$key]['pedagogicas'] += max(0, (float) data_get($a, 'horas_plan_pedagogicas', 0));
            $grupos[$key]['detalle'][] = (string) (data_get($a, 'asignatura_nombre') ?: data_get($a, 'observacion') ?: (\App\Models\DotacionDocenteAsignacion::TIPOS[$tipo] ?? $tipo));
        }
        return array_values($grupos);
    }

    private function filasParvularia(Establecimiento $ee, array $docente, array $grupo, float $parte, array $capacidad, float $pendientes, array $tablas): ?array
    {
        $bloques = DotacionPalParvularia65::convertir($parte, $tablas['65/35'] ?? []);
        if ($bloques === null) { return null; }
        $aulaOriginal = round($grupo['pedagogicas'] * $parte / $grupo['contrato'], 4);
        $filas = [];
        foreach ($bloques as $indice => $bloque) {
            $representacion = array_replace($grupo, ['proporcion' => '65/35', 'contrato' => $bloque['contrato'], 'pedagogicas' => $bloque['aula']]);
            $fila = $this->fila($ee, $docente, $representacion, $bloque['contrato'], $capacidad, $pendientes, $tablas);
            $fila['S'] .= ' Conversión PAL de Parvularia a 65/35: '.$bloque['aula'].' h aula equivalentes = '.$bloque['contrato'].' h contrato.'
                .' Referencia SGA: '.$aulaOriginal.' h aula real y '.$parte.' h contrato de regla especial.'
                .' Parte '.($indice + 1).' de '.count($bloques).' para esta calidad contractual. Regla original: '
                .implode(' / ', array_unique($grupo['reglas_originales'])).'.';
            $filas[] = $fila;
        }
        return $filas;
    }

    /** Una opción de la plantilla por docente, conservando el nivel de cálculo de cada grupo. */
    private function nivelDocente(Establecimiento $ee, array $docente): ?string
    {
        if ($ee->especial) { return 'Educación Básica'; }
        $clases = collect($docente['asignaciones'] ?? [])->filter(fn ($a) =>
            (data_get($a, 'estado') ?? 'activa') === 'activa'
            && DotacionAsignacionCalculator::esAsignacionDocenteReal($a)
            && in_array(data_get($a, 'tipo_asignacion'), ['plan_estudio', 'acompanamiento_parvularia', 'pie_colaborativo', 'pie_educadora_diferencial'], true)
            && (in_array(data_get($a, 'tipo_asignacion'), ['plan_estudio', 'acompanamiento_parvularia'], true)
                || data_get($a, 'establecimientoCurso.curso') !== null)
            && ((float) data_get($a, 'horas_contrato', 0) > 0 || (float) data_get($a, 'horas_plan_pedagogicas', 0) > 0));
        if ($clases->isEmpty()) { return $this->nivel([], $docente); }
        $niveles = $clases->map(fn ($a) => $this->nivel($a, []))->unique()->values();
        if ($niveles->contains('')) { return null; }
        if ($niveles->count() === 1) { return $niveles->first(); }
        if ($niveles->count() === 2 && $niveles->contains('Educación Básica') && $niveles->contains('Educación Media')) {
            return 'Ed. Básica/Media';
        }
        // La plantilla no ofrece una opción mixta que incluya Parvularia.
        // Se conserva entonces el nivel de cada fila, sin inventar categorías.
        return null;
    }

    private function nivel(object|array $a, array $docente): string
    {
        $curso = data_get($a, 'establecimientoCurso.curso');
        $texto = mb_strtoupper(\Illuminate\Support\Str::ascii(implode(' ', [(string) data_get($curso, 'codigo'),
            (string) data_get($curso, 'nivel_educativo'), (string) data_get($curso, 'nombre'), (string) data_get($curso, 'modalidad')])));
        if (str_contains($texto, 'EPJA') || str_contains($texto, 'ADULTO')) {
            if (str_contains($texto, 'BASIC')) { return 'Educación Básica'; }
            if (str_contains($texto, 'MEDIA') || str_contains($texto, 'MEDIO')) { return 'Educación Media'; }
            return '';
        }
        if (str_contains($texto, 'ESPECIAL') || str_contains($texto, 'LABORAL') || str_contains($texto, 'DIFERENCIAL')) { return 'Educación Básica'; }
        if (str_contains($texto, 'NT1') || str_contains($texto, 'NT2') || str_contains($texto, 'PARVUL')) { return 'Educación Parvularia'; }
        if (preg_match('/^[1-8]B\b/', $texto) || str_contains($texto, 'BASIC')) { return 'Educación Básica'; }
        if (preg_match('/^[1-4]M\b/', $texto) || str_contains($texto, 'MEDIA')) { return 'Educación Media'; }
        $niveles = collect($docente['niveles_declarados'] ?? []);
        $basica = $niveles->contains(fn ($n) => str_contains(mb_strtoupper(\Illuminate\Support\Str::ascii((string) $n)), 'BASIC'));
        $media = $niveles->contains(fn ($n) => str_contains(mb_strtoupper(\Illuminate\Support\Str::ascii((string) $n)), 'MEDIA'));
        if ($basica && $media) { return 'Ed. Básica/Media'; }
        if ($basica) { return 'Educación Básica'; }
        if ($media) { return 'Educación Media'; }
        return $niveles->contains(fn ($n) => str_contains(mb_strtoupper(\Illuminate\Support\Str::ascii((string) $n)), 'PARVUL')) ? 'Educación Parvularia' : '';
    }

    private function fila(Establecimiento $ee, array $docente, ?array $grupo, float $parte, array $capacidad, float $pendientes, array $tablas, bool $exceso = false): array
    {
        $fila = array_fill_keys(['A','B','C','D','E','F','G','H','I','K','L','M','P','Q','R','S'], null);
        $perfil = DotacionProfesionDocenteResolver::perfilTitulo($docente);
        $fila = array_replace($fila, ['A' => (string) ($docente['rut'] ?? ''), 'B' => (string) $ee->nombre_establecimiento,
            'C' => (string) $ee->rbd, 'D' => $docente['pal_nivel'] ?? ($grupo['nivel'] ?? $this->nivel([], $docente)),
            'E' => $perfil['es_educacion_parvulos'] ? 'Educadora de Parvulos' : 'Docente',
            'F' => (string) ($docente['funcion'] ?? ''), 'G' => $grupo['funcion'] ?? '', 'H' => $capacidad['calidad'],
            'I' => data_get($docente, 'exclusion_docente.motivo') === 'horas_catedra_art_69' ? 'si' : null,
            'T' => $docente['pal_tramo']]);
        $notas = ['Borrador PAL 2027. Contrato '.$capacidad['calidad'].': '.$capacidad['horas'].' h.'];
        if (isset($docente['pal_cobertura'])) {
            $fila['_pal_cobertura'] = $docente['pal_cobertura'];
            $notas[] = $docente['pal_cobertura'];
        }
        if (isset($docente['cupo_contrata_id'])) {
            $notas[] = 'Docente por contratar: '.$docente['nombre'].'. RUT sintético '.$docente['rut'].'; cupo #'.$docente['cupo_contrata_id']
                .'. Bloque SGA: '.($docente['cupo_bloque'] ?? 'sin identificar').'. Pendiente de contratación; no corresponde a una persona del padrón.';
        }
        if (! empty($docente['es_plaza_por_asumir'])) {
            $notas[] = 'Docente Directivo por asumir. RUT sintético '.$docente['rut'].'. Cargo pendiente de asumir; no corresponde a una persona del padrón.';
        }
        $situacion = $docente['exclusion_docente'] ?? null;
        if (! empty($situacion['motivo'])) {
            $consideradas = max(0.0, (float) ($docente['horas_contrato'] ?? 0));
            $noNecesarias = max(0.0, (float) ($docente['horas_excluidas'] ?? $situacion['horas'] ?? 0));
            $completo = max(0.0, (float) ($docente['horas_contrato_base'] ?? ($consideradas + $noNecesarias)));
            $motivo = $situacion['motivo_label'] ?? (\App\Models\DotacionDocenteExclusion::MOTIVOS[$situacion['motivo']] ?? $situacion['motivo']);
            $notas[] = 'Situación 2027: '.$motivo.'. Contrato completo del docente: '.$completo.' h.'
                .' Horas consideradas para la situación contractual: '.$consideradas.' h.'
                .' Horas no necesarias por la situación: '.$noNecesarias.' h.'
                .' Las horas excluidas se incorporan en el PAL con FUNCIÓN '.self::FUNCION_OTROS.'.';
        }
        if ($pendientes > 0) { $notas[] = 'Pendientes de distribución del docente: '.$pendientes.' h. Los saldos titulares y a plazo fijo se incorporan en el PAL con FUNCIÓN '.self::FUNCION_OTROS.'; del saldo titular se descuentan las horas justificadas en Sobredotación.'; }
        $problemas = [];
        if ($grupo) {
            $factor = $grupo['contrato'] > 0 ? $parte / $grupo['contrato'] : 0;
            $pedagogicas = round($grupo['pedagogicas'] * $factor, 4);
            if ($exceso) { $problemas[] = $grupo['reserva_origen'] !== null
                ? 'la reserva excede las horas de su calidad contractual en el padrón' : 'asignaciones exceden el contrato del padrón'; }
            if ($grupo['columna'] === 'aula') {
                $proporcion = in_array($grupo['proporcion'], ['65/35','60/40'], true) ? $grupo['proporcion'] : null;
                if ($proporcion === null || ! isset($tablas[$proporcion])) { $problemas[] = 'la fórmula original no representa '.$pedagogicas.' h pedagógicas / '.$parte.' h de contrato SGA ('.$grupo['proporcion'].')'; }
                if ($grupo['nivel'] === '' || $grupo['nivel'] === 'Ed. Básica/Media') { $problemas[] = 'falta desglose del nivel de las horas lectivas'; }
                if ($problemas === []) {
                    $fila[$grupo['nivel'] === 'Educación Media' ? 'L' : 'K'] = $pedagogicas;
                    $fila['M'] = $proporcion;
                    // Validar la equivalencia después de intentar consolidar;
                    // cada tramo del SGA puede contener sólo un incremento del contrato.
                    $fila['_pal_contrato_aula'] = $parte;
                }
            } elseif ($grupo['columna'] === 'reserva') {
                if (! $exceso && $capacidad['calidad'] === 'Titular') { $fila['_pal_reserva_titular'] = $parte; }
                elseif (! $exceso && $capacidad['calidad'] === 'Plazo Fijo') {
                    $fila['R'] = $parte;
                    $notas[] = 'Reserva a plazo fijo incorporada en FUNCIÓN '.self::FUNCION_OTROS.' y columna R.';
                } elseif (! $exceso) {
                    $notas[] = 'Reserva '.$capacidad['calidad'].' excluida: calidad contractual sin correspondencia en la incorporación de reservas del PAL.';
                    $fila['_pal_exclusiones'][] = ['motivo' => 'Reserva con calidad contractual sin correspondencia', 'horas' => $parte,
                        'detalle' => 'La reserva no corresponde a una capacidad titular o a plazo fijo del padrón.'];
                }
                if ($grupo['reserva_origen'] === null) { $notas[] = 'Reserva histórica sin origen contractual: calidad inferida del contrato disponible, primero titular.'; }
            } elseif ($grupo['columna'] === 'incompatible') {
                $problemas[] = 'financiamiento sin equivalencia en el formato';
                if (! $exceso && isset($grupo['sep_equivalente'])) {
                    // Sólo el resumen por subvención puede contabilizar este tramo como SEP.
                    $fila['_pal_sep_equivalente'] = round($grupo['sep_equivalente'] * $factor, 4);
                }
            } elseif (! $exceso) { $fila[$grupo['columna']] = $parte; }
            if (isset($grupo['dotacion']) && ! $exceso && $problemas === []) {
                $columna = $grupo['columna'] === 'reserva' ? 'R' : $grupo['columna'];
                $totalGrupo = array_sum($grupo['dotacion']);
                $fila['_pal_dotacion'][$columna] = array_map(fn ($horas) => $horas * $parte / $totalGrupo, $grupo['dotacion']);
            }
            $notas[] = 'Asignación SGA: '.$parte.' h cronológicas. '.implode('; ', array_unique($grupo['detalle'])).'.';
        }
        if ($fila['D'] === '') { $notas[] = 'Nivel pendiente de identificar en las categorías del formato PAL.'; }
        if ($problemas !== [] && isset($docente['pal_cobertura']) && ! $exceso) {
            $fila['R'] = $parte;
            $fila['_pal_dotacion']['R'] = ['pendiente' => $parte];
            $notas[] = 'Cobertura registrada: '.$parte.' h en R pendientes de desglose en el formato PAL. '.implode('; ', $problemas).'.';
        } elseif ($problemas !== []) {
            $detalleProblema = implode('; ', $problemas);
            $notas[] = 'INCOMPATIBLE: '.$detalleProblema.'. Estas horas no se cargan en las entradas numéricas; J/N/O no representan este tramo.';
            $fila['_pal_exclusiones'][] = ['motivo' => $exceso ? 'Asignación excede capacidad contractual' : 'Asignación sin representación PAL',
                'horas' => $parte, 'base' => $exceso ? 'Asignación excedente' : 'Contrato docente',
                'detalle' => $detalleProblema.'. '.implode('; ', array_unique($grupo['detalle'])).'.'];
        }
        $fila['S'] = implode(' ', $notas);
        return $fila;
    }
}
