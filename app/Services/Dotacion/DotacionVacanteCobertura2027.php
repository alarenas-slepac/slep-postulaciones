<?php

namespace App\Services\Dotacion;

use App\Models\DotacionDocenteDistribucion;
use App\Models\Establecimiento;
use App\Support\DotacionDisposicionCupos;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionLecturaCache;
use App\Support\DotacionProceso2027Calculator;
use App\Support\DotacionProfesionDocenteResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DotacionVacanteCobertura2027
{
    public const GRUPOS = [
        'extension' => 'Extensión horaria en el mismo establecimiento',
        'destinacion' => 'Docentes a disposición de establecimientos que mantienen o aumentan matrícula',
        'baja' => 'Docentes a disposición de establecimientos con matrícula a la baja',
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

    private static function plan(object $cupo): ?array
    {
        return json_decode($cupo->cobertura_2027 ?? 'null', true);
    }

    public static function clavesCerradas(int $anio, Collection $destinos): Collection
    {
        return $anio === 2027 && $destinos->isNotEmpty() && self::disponible()
            ? self::consulta()->whereIn('establecimiento_id', $destinos)->whereNotNull('cobertura_2027')->get()
                ->groupBy('establecimiento_id')->map(fn ($cupos) => array_fill_keys($cupos->map(DotacionDisposicionCupos::claveVacante(...))->all(), true))
            : collect();
    }

    public static function resumen(Collection $cupos): Collection
    {
        if ($cupos->isEmpty() || ! Schema::hasTable('dotacion_docente_distribuciones')) {
            return collect();
        }

        $destinaciones = DotacionDocenteDistribucion::query()->whereIn('anio', $cupos->pluck('anio')->unique())
            ->whereIn('destino_id', $cupos->pluck('establecimiento_id')->unique())->whereNull('anulada_at')->get()
            ->groupBy(fn ($registro) => $registro->anio.'|'.$registro->destino_id.'|'.data_get($registro->antecedente, 'destino_cupo.clave'));

        return $cupos->mapWithKeys(function ($cupo) use ($destinaciones) {
            $plan = self::plan($cupo);
            $clave = $cupo->anio.'|'.$cupo->establecimiento_id.'|'.DotacionDisposicionCupos::claveVacante($cupo);
            $registros = $destinaciones->get($clave, collect());
            $horas = $registros->sum('horas') + ($plan['horas'] ?? 0);

            return [$cupo->id => [
                'plan' => $plan, 'destinaciones' => $registros,
                'saldo' => $plan ? 0 : max(0, self::centavos($cupo->horas) - self::centavos($horas)),
            ]];
        });
    }

    public static function verificarCupoLibre(object $vacante): void
    {
        if ((int) $vacante->anio !== 2027 || ! self::disponible()) {
            return;
        }
        $resumen = self::resumen(collect([$vacante]))->get($vacante->id);
        if ($resumen && ($resumen['plan'] || $resumen['destinaciones']->isNotEmpty())) {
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
        return DotacionLecturaCache::ejecutar(function () use ($vacante, $saldo, $grupo, $usarCache, $filtros): Collection {
            if ($grupo === 'extension') {
                $destino = DocentesDisposicionService::establecimientos()->findOrFail($vacante->establecimiento_id);
                if (! empty($filtros['comunas']) && ! in_array($destino->comuna, $filtros['comunas'], true)) {
                    return collect();
                }

                return $this->extensiones($destino, $vacante->bloque, $saldo, $usarCache, $filtros);
            }

            if ($grupo !== 'nueva') {
                return $this->destinaciones($vacante, $saldo, $grupo, $usarCache, $filtros);
            }

            foreach (['extension', 'destinacion', 'baja'] as $alternativa) {
                if ($this->opciones($vacante, $saldo, $alternativa, $usarCache)->isNotEmpty()) {
                    return collect();
                }
            }

            return collect([['grupo' => 'nueva', 'opcion' => 'nueva', 'nombre' => self::GRUPOS['nueva'], 'detalle' => '']]);
        });
    }

    private function destinaciones(object $vacante, int $saldo, string $grupo, bool $usarCache, array $filtros): Collection
    {
        if (! DotacionRevisionService::finalizado((int) $vacante->establecimiento_id, 2027)) {
            return collect();
        }

        $matriculas = $this->matricula->porRbd()->whereIn('matricula', $grupo === 'baja' ? ['baja'] : ['sube', 'mantiene']);
        if (! empty($filtros['comunas'])) {
            // La nómina de Docentes a disposición muestra la comuna de la planilla de matrícula.
            $normalizarComuna = fn (string $comuna) => Str::upper(Str::ascii(Str::squish($comuna)));
            $comunas = array_map($normalizarComuna, $filtros['comunas']);
            $matriculas = $matriculas->filter(fn ($registro) => in_array($normalizarComuna($registro->comuna), $comunas, true));
        }
        $origenes = DocentesDisposicionService::establecimientos()->whereIn('rbd', $matriculas->keys())
            ->whereKeyNot($vacante->establecimiento_id)->pluck('id')->all();
        if ($origenes === []) {
            return collect();
        }

        $especial = $vacante->bloque === 'plan_estudio'
            && (bool) Establecimiento::whereKey($vacante->establecimiento_id)->value('especial');
        // La nómina ya viene ordenada por prelación, antigüedad y nombre.
        return $this->disposicion->listado(2027, $usarCache, $origenes)
            ->where('estado_justificacion', 'Vigente')
            ->whereIn('rbd', $matriculas->keys())
            ->filter(fn ($fila) => self::bloqueCompatibleParaDestinacion($vacante, $fila, $especial)
                && self::centavos($fila['saldo']) >= $saldo
                && (! isset($filtros['nivel']) || ($fila['nivel_ensenanza'] ?? null) === $filtros['nivel'])
                && (! isset($filtros['area']) || collect($fila['areas_ensenanza'] ?? [])->pluck('id')->contains($filtros['area'])))
            ->map(function ($fila) use ($vacante, $grupo, $matriculas) {
                $tendencia = $matriculas[$fila['rbd']]->matricula;
                $bloqueOrigen = $fila['bloque'] !== $vacante->bloque ? ' · Horas de origen: '.DotacionDisposicionDatos::BLOQUES[$fila['bloque']] : '';

                return $fila + ['grupo' => $grupo, 'opcion' => hash('sha256', 'destino|'.$fila['clave']),
                    'detalle' => $fila['rut'].' · '.$fila['establecimiento'].' · '.DotacionMatriculaRevision2027::ETIQUETAS[$tendencia]
                        .' · '.$fila['prelacion'].' · Antigüedad: '.($fila['fecha_antiguedad'] ?: 'sin informar')
                        .' · '.DotacionEstablecimientoCalculator::formatHoras($fila['saldo']).' h disponibles ('.$fila['tipo_horas'].')'.$bloqueOrigen];
            })->values();
    }

    public static function bloqueCompatibleParaDestinacion(object $vacante, array $fuente, bool $especial): bool
    {
        return $fuente['bloque'] === $vacante->bloque
            || ($especial && $vacante->bloque === 'plan_estudio' && $fuente['bloque'] === 'pie'
                && $fuente['tipo'] === 'Supresión total'
                && DotacionProfesionDocenteResolver::perfilTitulo($fuente)['es_educacion_diferencial']);
    }

    private function extensiones(Establecimiento $destino, string $bloque, int $saldo, bool $usarCache, array $filtros): Collection
    {
        $locales = DotacionEstablecimientoCalculator::docentes($destino, 2027)
            ->filter(fn ($docente) => ! $docente['no_renovacion_activa'] && $docente['horas_contrato'] > 0
                && ($docente['horas_planta'] > 0 || $docente['horas_contrata'] > 0)
                && $this->compatible($docente, $bloque)
                && self::centavos($docente['horas_contrato_base']) + $saldo <= 4400
                && $this->coincideEnsenanza($docente, $bloque, $filtros))
            ->keyBy('rut_normalizado');
        if ($locales->isEmpty()) {
            return collect();
        }

        $totales = $locales->map(fn ($docente) => self::centavos($docente['horas_contrato_base']));
        foreach (Establecimiento::whereKeyNot($destino->id)->get() as $otro) {
            $calcular = fn () => DotacionEstablecimientoCalculator::docentes($otro, 2027, false)
                ->mapWithKeys(fn ($docente) => [$docente['rut_normalizado'] => self::centavos($docente['horas_contrato_base'])])->all();
            $jornadas = $usarCache ? app(DisposicionLecturaCache::class)->recordar('vacante:jornadas:2027:'.$otro->id, $calcular) : $calcular();
            foreach ($totales as $rut => $total) {
                $totales[$rut] = $total + ($jornadas[$rut] ?? 0);
            }
        }
        foreach (self::consulta()->whereNotNull('cobertura_2027')->get(['cobertura_2027']) as $cupo) {
            $plan = self::plan($cupo);
            if ($plan['tipo'] === 'extension' && $totales->has($plan['rut'])) {
                $totales[$plan['rut']] += self::centavos($plan['horas']);
            }
        }

        return $locales->filter(fn ($docente, $rut) => $totales[$rut] + $saldo <= 4400)
            ->map(fn ($docente, $rut) => ['grupo' => 'extension', 'opcion' => hash('sha256', 'extension|'.$rut),
                'nombre' => $docente['nombre'], 'rut' => $rut,
                'detalle' => $docente['rut'].' · '.$docente['tipo_contrato'].' · '.DotacionEstablecimientoCalculator::formatHoras($totales[$rut] / 100)
                    .' h actuales o comprometidas · '.DotacionEstablecimientoCalculator::formatHoras(($totales[$rut] + $saldo) / 100).' h con extensión'])
            ->values();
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

    public function guardar(int $cupo, string $opcion, int $horas, int $usuario, ?string $grupo = null): void
    {
        abort_unless(self::disponible(), 503);
        DB::transaction(function () use ($cupo, $opcion, $horas, $usuario, $grupo): void {
            // Una extensión cuenta en la jornada del RUN aunque figure en más de un establecimiento.
            // Usa el mismo orden de bloqueos que Docentes a disposición antes de leer el saldo.
            Establecimiento::query()->orderBy('id')->lockForUpdate()->pluck('id');
            $vacante = self::consulta()->where('id', $cupo)->lockForUpdate()->first();
            abort_if($vacante === null, 404);
            $saldo = self::resumen(collect([$vacante]))[$cupo]['saldo'];
            if ($saldo <= 0 || $saldo !== $horas) {
                throw ValidationException::withMessages(['opcion' => 'Las horas pendientes cambiaron. Revise la cobertura actual de la vacante.']);
            }

            // Los formularios previos enviaban únicamente el identificador de la opción.
            $grupos = $grupo !== null ? [$grupo] : ($opcion === 'nueva' ? ['nueva'] : ['extension', 'destinacion', 'baja']);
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
            if (in_array($tipo, ['destinacion', 'baja'], true)) {
                $this->disposicion->guardar(array_replace($seleccion, [
                    'destino_id' => $vacante->establecimiento_id, 'horas' => $saldo / 100,
                    'destino_cupo' => DotacionDisposicionCupos::claveVacante($vacante),
                    'solicitud_uuid' => (string) Str::uuid(),
                ]), $usuario, vacanteCobertura: $cupo);
                return;
            }

            self::consulta()->where('id', $cupo)->update(['cobertura_2027' => json_encode([
                'id' => (string) Str::uuid(), 'tipo' => $tipo, 'horas' => $saldo / 100,
                'rut' => $seleccion['rut'] ?? null, 'nombre' => $seleccion['nombre'],
                'usuario_id' => $usuario, 'registrada_at' => now()->toDateTimeString(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        }, 3);
    }

    public function liberar(int $cupo, string $id): void
    {
        abort_unless(self::disponible(), 503);
        DB::transaction(function () use ($cupo, $id): void {
            $vacante = self::consulta()->where('id', $cupo)->first();
            abort_if($vacante === null, 404);
            Establecimiento::whereKey($vacante->establecimiento_id)->lockForUpdate()->firstOrFail();
            $vacante = self::consulta()->where('id', $cupo)->lockForUpdate()->first();
            abort_unless($vacante && (self::plan($vacante)['id'] ?? null) === $id, 409);
            self::consulta()->where('id', $cupo)->update(['cobertura_2027' => null, 'updated_at' => now()]);
        }, 3);
    }

    private static function centavos(mixed $horas): int
    {
        return (int) round((float) $horas * 100);
    }
}
