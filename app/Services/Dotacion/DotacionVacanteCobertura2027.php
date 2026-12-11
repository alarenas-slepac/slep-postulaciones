<?php

namespace App\Services\Dotacion;

use App\Models\DotacionDocenteDistribucion;
use App\Models\DotacionSobredotacionJustificacion;
use App\Models\Establecimiento;
use App\Support\ComunaSlep;
use App\Support\DotacionContratoPlanCalculator;
use App\Support\DotacionDisposicionCupos;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionLecturaCache;
use App\Support\DotacionProceso2027Calculator;
use App\Support\DotacionProfesionDocenteResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DotacionVacanteCobertura2027
{
    public const CONFIANZA_ADP = 'confianza_adp';
    public const DESTINACION_CONTRATA = 'destinacion_contrata';

    public const GRUPOS = [
        'extension' => 'Extensión horaria en el establecimiento de destino',
        'destinacion' => 'Docentes a disposición de establecimientos que mantienen o aumentan matrícula',
        'baja' => 'Docentes a disposición de establecimientos con matrícula a la baja',
        self::DESTINACION_CONTRATA => 'Destinación de docente a contrata de otro establecimiento',
        self::CONFIANZA_ADP => 'Cargo de confianza del director ADP',
        'nueva' => 'Nueva contratación 2027',
    ];

    public function __construct(
        private DocentesDisposicionService $disposicion,
        private DotacionMatriculaRevision2027 $matricula,
        private DotacionVacanteEnsenanza2027 $ensenanza,
    ) {}

    public static function disponible(): bool
    {
        return Schema::hasColumn(DotacionVacanteEnsenanza2027::TABLA, 'cobertura_2027')
            && Schema::hasTable('dotacion_docente_distribuciones');
    }

    public static function consulta()
    {
        return DB::table(DotacionVacanteEnsenanza2027::TABLA)->where('anio', 2027)
            ->whereIn('bloque', array_keys(DotacionDisposicionDatos::BLOQUES))
            ->whereIn('establecimiento_id', DocentesDisposicionService::establecimientos()->where('rbd', '>', 0)->select('id'));
    }

    private static function planes(object $cupo): array
    {
        $planes = json_decode($cupo->cobertura_2027 ?? 'null', true) ?? [];

        return isset($planes['id']) ? [$planes] : $planes;
    }

    private static function extensionesRegistradas(): LazyCollection
    {
        return self::consulta()->whereNotNull('cobertura_2027')->select(['id', 'cobertura_2027'])->lazyById(500)
            ->flatMap(self::planes(...))->where('tipo', 'extension');
    }

    public static function rutsConExtension(): Collection
    {
        return Schema::hasColumn(DotacionVacanteEnsenanza2027::TABLA, 'cobertura_2027')
            ? self::extensionesRegistradas()->where('horas', '>', 0)->pluck('rut')->filter()->unique()->collect()
            : collect();
    }

    public static function horasPlanificadas(int $anio, Collection $destinos): Collection
    {
        return $anio === 2027 && $destinos->isNotEmpty() && self::disponible()
            ? self::consulta()->whereIn('establecimiento_id', $destinos)->whereNotNull('cobertura_2027')->get()
                ->groupBy('establecimiento_id')->map(fn ($cupos) => $cupos->mapWithKeys(fn ($cupo) => [
                    DotacionDisposicionCupos::claveVacante($cupo) => self::centavos(array_sum(array_column(self::planes($cupo), 'horas'))),
                ])->all())
            : collect();
    }

    /** Horas por cubrir por ID de cupo, en centésimas de hora. */
    public static function horasRequeridas(Collection $cupos, ?Collection $asignaciones = null): Collection
    {
        $asignaciones ??= DotacionVacanteEnsenanza2027::asignacionesPorCupo($cupos);

        return $cupos->mapWithKeys(function ($cupo) use ($asignaciones): array {
            $habilitadas = self::centavos($cupo->horas);
            $asignadas = self::centavos(DotacionContratoPlanCalculator::consolidar($asignaciones->get($cupo->id, collect()))
                ->sum('horas_contrato'));

            return [$cupo->id => $asignadas > 0 ? min($asignadas, $habilitadas) : $habilitadas];
        });
    }

    public static function resumen(Collection $cupos, ?Collection $asignaciones = null): Collection
    {
        if ($cupos->isEmpty() || ! Schema::hasTable('dotacion_docente_distribuciones')) {
            return collect();
        }

        $destinaciones = DotacionDocenteDistribucion::query()->whereIn('anio', $cupos->pluck('anio')->unique())
            ->whereIn('destino_id', $cupos->pluck('establecimiento_id')->unique())->whereNull('anulada_at')->get()
            ->groupBy(fn ($registro) => $registro->anio.'|'.$registro->destino_id.'|'.data_get($registro->antecedente, 'destino_cupo.clave'));

        $horasRequeridas = self::horasRequeridas($cupos, $asignaciones);

        return $cupos->mapWithKeys(function ($cupo) use ($destinaciones, $horasRequeridas) {
            $planes = self::planes($cupo);
            $clave = $cupo->anio.'|'.$cupo->establecimiento_id.'|'.DotacionDisposicionCupos::claveVacante($cupo);
            $registros = $destinaciones->get($clave, collect());
            $cubiertas = self::centavos($registros->sum('horas') + array_sum(array_column($planes, 'horas')));
            $requeridas = $horasRequeridas[$cupo->id];

            return [$cupo->id => [
                'planes' => $planes, 'destinaciones' => $registros,
                'horas_requeridas' => $requeridas, 'horas_cubiertas' => min($requeridas, $cubiertas),
                'saldo' => max(0, $requeridas - $cubiertas), 'exceso' => max(0, $cubiertas - $requeridas),
            ]];
        });
    }

    public static function verificarCupoLibre(object $vacante): void
    {
        if ((int) $vacante->anio !== 2027 || ! self::disponible()) {
            return;
        }
        $resumen = self::resumen(collect([$vacante]))->get($vacante->id);
        if ($resumen && ($resumen['planes'] || $resumen['destinaciones']->isNotEmpty())) {
            throw ValidationException::withMessages(['habilitacion' => 'Libere la cobertura de la vacante antes de retirarla.']);
        }
    }

    public static function cargarVacante(int $cupo): object
    {
        abort_unless(self::disponible(), 503);
        $vacante = self::consulta()->where('id', $cupo)->first();
        abort_if($vacante === null, 404);

        return $vacante;
    }

    public function opciones(object $vacante, int $saldo, string $grupo, bool $usarCache = true, array $filtros = []): Collection
    {
        if (in_array($grupo, ['nueva', self::CONFIANZA_ADP], true)) {
            return collect([['grupo' => $grupo, 'opcion' => $grupo, 'nombre' => self::GRUPOS[$grupo],
                'detalle' => '', 'horas_maximas' => $saldo]]);
        }

        return DotacionLecturaCache::ejecutar(function () use ($vacante, $saldo, $grupo, $usarCache, $filtros): Collection {
            if ($grupo === 'extension') {
                $destino = DocentesDisposicionService::establecimientos()->findOrFail($vacante->establecimiento_id);

                return $this->extensiones($destino, $vacante, $saldo, $usarCache, $filtros);
            }

            return $this->destinaciones($vacante, $grupo, $usarCache, $filtros,
                saldoMinimo: $grupo === self::DESTINACION_CONTRATA ? $saldo : 1);
        });
    }

    public function destinaciones(object $vacante, string $grupo, bool $usarCache, array $filtros, bool $soloTitulares = false, int $saldoMinimo = 1): Collection
    {
        if (! DotacionRevisionService::finalizado((int) $vacante->establecimiento_id, 2027)) {
            return collect();
        }

        $esContrata = $grupo === self::DESTINACION_CONTRATA;
        $matriculas = $this->matricula->porRbd();
        if (! $esContrata) {
            $matriculas = $matriculas->whereIn('matricula', $grupo === 'baja' ? ['baja'] : ['sube', 'mantiene']);
        }
        $origenes = DocentesDisposicionService::establecimientos(2027)->where('rbd', '>', 0)
            ->when(! $esContrata, fn ($consulta) => $consulta->whereIn('rbd', $matriculas->keys()))
            ->whereKeyNot($vacante->establecimiento_id)->get(['id', 'rbd', 'comuna']);
        if (! empty($filtros['comunas'])) {
            // Los grupos de matrícula usan la comuna de la planilla de revisión.
            $comunas = array_map(ComunaSlep::clave(...), $filtros['comunas']);
            $origenes = $origenes->filter(function ($ee) use ($esContrata, $matriculas, $comunas): bool {
                $comuna = $esContrata ? $ee->comuna : $matriculas->get($ee->rbd)?->comuna;

                return in_array(ComunaSlep::clave($comuna), $comunas, true);
            });
        }
        $origenes = $origenes->pluck('id')->all();
        if ($origenes === []) {
            return collect();
        }

        $especial = $vacante->bloque === 'plan_estudio'
            && (bool) Establecimiento::whereKey($vacante->establecimiento_id)->value('especial');
        // La nómina ya viene ordenada por prelación, antigüedad y nombre.
        return $this->disposicion->listado(2027, $usarCache, $origenes)
            ->where('estado_justificacion', 'Vigente')
            ->when(! $esContrata, fn (Collection $filas) => $filas->whereIn('rbd', $matriculas->keys()))
            ->filter(fn ($fila) => self::bloqueCompatibleParaDestinacion($vacante, $fila, $especial)
                && ($esContrata ? $fila['tipo_horas'] === 'contrata' : (! $soloTitulares || $fila['tipo_horas'] === 'titular'))
                && self::centavos($fila['saldo']) >= max(1, $saldoMinimo)
                && (! isset($filtros['nivel']) || ($fila['nivel_ensenanza'] ?? null) === $filtros['nivel'])
                && (! isset($filtros['area']) || collect($fila['areas_ensenanza'] ?? [])->pluck('id')->contains($filtros['area'])))
            ->map(function ($fila) use ($vacante, $grupo, $matriculas, $esContrata) {
                $tendencia = $matriculas->get($fila['rbd'])?->matricula;
                $matricula = DotacionMatriculaRevision2027::ETIQUETAS[$tendencia] ?? 'Sin información de matrícula';
                $bloqueOrigen = $fila['bloque'] !== $vacante->bloque ? ' · Horas de origen: '.DotacionDisposicionDatos::BLOQUES[$fila['bloque']] : '';

                return $fila + ['grupo' => $grupo, 'opcion' => hash('sha256', ($esContrata ? $grupo : 'destino').'|'.$fila['clave']),
                    'horas_maximas' => self::centavos($fila['saldo']),
                    'detalle' => $fila['rut'].' · '.$fila['establecimiento'].' · '.$matricula
                        .' · '.$fila['prelacion'].' · Antigüedad: '.($fila['fecha_antiguedad'] ?: 'sin informar')
                        .' · '.DotacionEstablecimientoCalculator::formatHoras($fila['saldo']).' h disponibles ('.$fila['tipo_horas'].')'.$bloqueOrigen];
            })->values();
    }

    public static function bloqueCompatibleParaDestinacion(object $vacante, array $fuente, bool $especial): bool
    {
        return $fuente['bloque'] === $vacante->bloque
            || ($especial && $vacante->bloque === 'plan_estudio' && $fuente['bloque'] === 'pie'
                && ($fuente['tipo'] === 'Supresión total'
                    || (($fuente['saldo_total_contrato'] ?? false) && (($fuente['tipo_horas'] ?? null) === 'titular'
                        || $fuente['tipo'] === DotacionSobredotacionJustificacion::ETIQUETA_DESTINACION)))
                && DotacionProfesionDocenteResolver::perfilTitulo($fuente)['es_educacion_diferencial']);
    }

    private function extensiones(Establecimiento $destino, object $vacante, int $saldo, bool $usarCache, array $filtros): Collection
    {
        $bloque = $vacante->bloque;
        $comunas = array_map(ComunaSlep::clave(...), $filtros['comunas'] ?? []);
        $coincideComuna = fn (Establecimiento $ee) => $comunas === [] || in_array(ComunaSlep::clave($ee->comuna), $comunas, true);
        $elegible = fn (array $docente) => ! $docente['no_renovacion_activa'] && $docente['horas_contrato'] > 0
            && self::centavos($docente['horas_contrato_base']) < 4400
            && $this->compatible($docente, $bloque)
            && $this->coincideEnsenanza($docente, $bloque, $filtros);
        $incluyeLocales = $coincideComuna($destino);
        $docentesDestino = DotacionEstablecimientoCalculator::docentes($destino, 2027)
            ->keyBy('rut_normalizado');
        $locales = $incluyeLocales ? $docentesDestino
            ->filter(fn ($docente) => ($docente['horas_planta'] > 0 || $docente['horas_contrata'] > 0) && $elegible($docente)) : collect();
        $candidatos = $incluyeLocales ? $this->titularesDestinados($vacante, $filtros)->union($locales) : collect();

        // Las horas destinadas ya forman parte del contrato de origen.
        $totales = $docentesDestino->map(fn ($docente) => self::centavos($docente['horas_contrato_base']));
        $cache = app(DisposicionLecturaCache::class);
        foreach (Establecimiento::whereKeyNot($destino->id)->orderBy('id')->get() as $otro) {
            $incluyeExternos = ! $otro->sala_cuna && $otro->rbd > 0 && $coincideComuna($otro);
            $calcular = fn () => DotacionEstablecimientoCalculator::docentes($otro, 2027, $incluyeExternos)->keyBy('rut_normalizado');
            $clave = 'vacante:docentes-extension:2027:'.$otro->id.':'.(int) $incluyeExternos;
            $docentesOtro = $usarCache ? $cache->recordar($clave, $calcular) : $calcular();
            foreach ($docentesOtro as $rut => $docente) {
                $totales[$rut] = $totales->get($rut, 0) + self::centavos($docente['horas_contrato_base']);
            }
            if ($incluyeExternos) {
                $externos = $docentesOtro->where('horas_contrata', '>', 0)->filter($elegible)
                    ->map(fn ($docente) => $docente + ['establecimiento_contrata' => $otro->nombre_establecimiento]);
                $candidatos = $candidatos->union($externos);
            }
        }
        $totales = $totales->only($candidatos->keys()->all())->filter(fn ($total) => $total > 0 && $total < 4400);
        if ($totales->isEmpty()) {
            return collect();
        }
        foreach (self::extensionesRegistradas() as $plan) {
            if ($totales->has($plan['rut'])) {
                $totales[$plan['rut']] += self::centavos($plan['horas']);
            }
        }

        return $candidatos->filter(fn ($docente, $rut) => $totales->get($rut, 4400) < 4400)
            ->map(function ($docente, $rut) use ($totales, $saldo) {
                $maximo = min($saldo, 4400 - $totales[$rut]);
                $contrato = $docente['tipo_contrato'].(isset($docente['establecimiento_contrata']) ? ' · '.$docente['establecimiento_contrata'] : '');

                return ['grupo' => 'extension', 'opcion' => hash('sha256', 'extension|'.$rut),
                    'nombre' => $docente['nombre'], 'rut' => $rut, 'horas_maximas' => $maximo,
                    'detalle' => $docente['rut'].' · '.$contrato.' · '.DotacionEstablecimientoCalculator::formatHoras($maximo / 100)
                        .' h disponibles · '.DotacionEstablecimientoCalculator::formatHoras(($totales[$rut] + $maximo) / 100).' h con extensión'];
            })->values();
    }

    private function titularesDestinados(object $vacante, array $filtros): Collection
    {
        return self::distribucionesDelCupo($vacante)->where('tipo_horas', 'titular')->whereNull('anulada_at')
            ->orderBy('id')->get()
            ->filter(fn ($registro) => (! isset($filtros['nivel']) || ($registro->antecedente['nivel_ensenanza'] ?? null) === $filtros['nivel'])
                && (! isset($filtros['area']) || collect($registro->antecedente['areas_ensenanza'] ?? [])->pluck('id')->contains($filtros['area'])))
            ->keyBy('docente_rut_normalizado')
            ->map(fn ($registro) => [
                'nombre' => $registro->antecedente['nombre'] ?? $registro->docente_rut_normalizado,
                'rut' => $registro->docente_rut_normalizado,
                'tipo_contrato' => 'Titular destinado a este cupo',
            ]);
    }

    private function coincideEnsenanza(array $docente, string $bloque, array $filtros): bool
    {
        if (! isset($filtros['nivel']) && ! isset($filtros['nombre_area'])) {
            return true;
        }

        $referencias = $this->ensenanza->referencias($docente['asignaciones']);
        $niveles = array_merge($referencias['niveles_asignados'], DotacionDisposicionDatos::nivelesDestino([], $docente, $bloque));
        $normalizar = fn ($texto) => Str::lower(Str::ascii(trim($texto)));

        return (! isset($filtros['nivel']) || in_array($filtros['nivel'], $niveles, true))
            && (! isset($filtros['nombre_area']) || collect($referencias['asignaturas'])->map($normalizar)->contains($normalizar($filtros['nombre_area'])));
    }

    private function compatible(array $docente, string $bloque): bool
    {
        $titulo = DotacionProfesionDocenteResolver::perfilTitulo($docente);

        return match ($bloque) {
            'parvularia' => $titulo['es_educacion_parvulos'],
            'pie' => $titulo['es_educacion_diferencial'] || $docente['asignaciones']->contains(fn ($a) =>
                DotacionProceso2027Calculator::bloqueParaAsignacion($a) === 'bloque_3'),
            'plan_estudio' => (! $titulo['es_educacion_parvulos'] && ! $titulo['es_educacion_diferencial'])
                || $docente['asignaciones']->contains(fn ($a) => $a->tipo_asignacion === 'plan_estudio'
                    && DotacionProceso2027Calculator::bloqueParaAsignacion($a) === 'bloque_1'),
        };
    }

    public function guardar(int $cupo, string $opcion, int $horasPendientes, int $usuario, ?string $grupo = null, ?int $horas = null): void
    {
        abort_unless(self::disponible(), 503);
        DB::transaction(function () use ($cupo, $opcion, $horasPendientes, $usuario, $grupo, $horas): void {
            // Una extensión cuenta en la jornada del RUN aunque figure en más de un establecimiento.
            // Usa el mismo orden de bloqueos que Docentes a disposición antes de leer el saldo.
            Establecimiento::query()->orderBy('id')->lockForUpdate()->pluck('id');
            $vacante = self::consulta()->where('id', $cupo)->lockForUpdate()->first();
            abort_if($vacante === null, 404);
            $saldo = self::resumen(collect([$vacante]))[$cupo]['saldo'];
            if ($saldo <= 0 || $saldo !== $horasPendientes) {
                throw ValidationException::withMessages(['opcion' => 'Las horas pendientes cambiaron. Revise la cobertura actual de la vacante.']);
            }

            // Los formularios previos enviaban únicamente el identificador de la opción.
            $grupos = $grupo !== null ? [$grupo] : match ($opcion) {
                'nueva', self::CONFIANZA_ADP => [$opcion],
                default => ['extension', 'destinacion', 'baja', self::DESTINACION_CONTRATA],
            };
            $seleccion = null;
            foreach ($grupos as $alternativa) {
                $seleccion = $this->opciones($vacante, $saldo, $alternativa, false)->firstWhere('opcion', $opcion);
                if ($seleccion) {
                    break;
                }
            }
            if (! $seleccion) {
                throw ValidationException::withMessages(['opcion' => 'La opción ya no está disponible. Revise el saldo, el bloque y la jornada del docente.']);
            }

            $tipo = $seleccion['grupo'];
            $cantidad = $horas ?? $saldo;
            if ($cantidad <= 0 || $cantidad > $seleccion['horas_maximas'] || ($tipo === 'nueva' && $cantidad !== $saldo)) {
                $maximo = DotacionEstablecimientoCalculator::formatHoras($seleccion['horas_maximas'] / 100);
                throw ValidationException::withMessages([
                    $horas === null ? 'opcion' : 'horas' => match ($tipo) {
                        'nueva' => 'La nueva contratación debe cubrir las '.$maximo.' h pendientes.',
                        self::CONFIANZA_ADP => 'El cargo de confianza puede cubrir hasta '.$maximo.' h pendientes del cupo.',
                        default => 'Puedes asignar hasta '.$maximo.' h a este cupo con la opción seleccionada.',
                    },
                ]);
            }

            if (in_array($tipo, ['destinacion', 'baja', self::DESTINACION_CONTRATA], true)) {
                $this->disposicion->guardar(array_replace($seleccion, [
                    'destino_id' => $vacante->establecimiento_id, 'horas' => $cantidad / 100,
                    'destino_cupo' => DotacionDisposicionCupos::claveVacante($vacante),
                    'solicitud_uuid' => (string) Str::uuid(),
                ]), $usuario, vacanteCobertura: $cupo);
                return;
            }

            $planes = self::planes($vacante);
            $planes[] = [
                'id' => (string) Str::uuid(), 'tipo' => $tipo, 'horas' => $cantidad / 100,
                'rut' => $seleccion['rut'] ?? null, 'nombre' => $seleccion['nombre'],
                'usuario_id' => $usuario, 'registrada_at' => now()->toDateTimeString(),
            ];
            self::guardarPlanes($cupo, $planes);
        }, 3);
    }

    public function ajustarHoras(int $cupo, int $distribucion, array $datos, int $usuario): void
    {
        $vacante = self::cargarVacante($cupo);
        $registro = self::distribucionesDelCupo($vacante)->findOrFail($distribucion);
        $this->disposicion->guardar(array_replace($datos, [
            'anio' => $registro->anio, 'origen_id' => $registro->origen_id, 'destino_id' => $registro->destino_id,
            'rut' => $registro->docente_rut_normalizado, 'bloque' => $registro->bloque, 'tipo_horas' => $registro->tipo_horas,
            'destino_cupo' => DotacionDisposicionCupos::claveVacante($vacante), 'observacion' => $registro->observacion,
        ]), $usuario, corregirId: $registro->id, vacanteCobertura: $cupo);
    }

    public function liberar(int $cupo, string $id, int $usuario): void
    {
        $vacante = self::cargarVacante($cupo);
        $distribucion = self::distribucionesDelCupo($vacante)->where('solicitud_uuid', $id)->first();
        if ($distribucion) {
            $this->disposicion->anular($distribucion->id, 2027, 'Liberación desde la cobertura de la vacante #'.$cupo.'.', $usuario);
            return;
        }

        DB::transaction(function () use ($cupo, $id): void {
            $vacante = self::consulta()->where('id', $cupo)->first();
            abort_if($vacante === null, 404);
            Establecimiento::whereKey($vacante->establecimiento_id)->lockForUpdate()->firstOrFail();
            $vacante = self::consulta()->where('id', $cupo)->lockForUpdate()->first();
            abort_unless($vacante, 404);
            $planes = self::planes($vacante);
            $vigentes = array_values(array_filter($planes, fn ($plan) => $plan['id'] !== $id));
            abort_if(count($vigentes) === count($planes), 409, 'La cobertura ya cambió. Actualice el listado.');
            self::guardarPlanes($cupo, $vigentes);
        }, 3);
    }

    private static function distribucionesDelCupo(object $vacante)
    {
        return DotacionDocenteDistribucion::query()->where('anio', $vacante->anio)
            ->where('destino_id', $vacante->establecimiento_id)
            ->where('antecedente->destino_cupo->clave', DotacionDisposicionCupos::claveVacante($vacante));
    }

    private static function guardarPlanes(int $cupo, array $planes): void
    {
        $contenido = count($planes) === 1 ? $planes[0] : $planes;
        self::consulta()->where('id', $cupo)->update([
            'cobertura_2027' => $planes === [] ? null : json_encode($contenido, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    private static function centavos(mixed $horas): int
    {
        return (int) round((float) $horas * 100);
    }
}
