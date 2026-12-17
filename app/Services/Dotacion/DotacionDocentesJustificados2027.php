<?php

namespace App\Services\Dotacion;

use App\Models\Establecimiento;
use App\Models\DotacionSobredotacionJustificacion;
use App\Support\DotacionAsignacionCalculator;
use App\Support\DotacionComparacionDocentes2027;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionLecturaCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class DotacionDocentesJustificados2027
{
    public const TIPOS_SUPRESION = [
        'total' => 'Supresión total',
        'parcial' => 'Supresión parcial',
        'no_renovacion' => 'No renovación',
        DotacionSobredotacionJustificacion::DESTINACION => DotacionSobredotacionJustificacion::ETIQUETA_DESTINACION,
    ];

    public function __construct(private DocentesDisposicionService $disposicion, private DotacionMatriculaRevision2027 $matricula) {}

    public function listado(Collection $establecimientos, string $bloque, ?Collection $filas = null): Collection
    {
        if ($establecimientos->isEmpty()) {
            return collect();
        }

        return DotacionLecturaCache::ejecutar(function () use ($establecimientos, $bloque, $filas) {
            $ids = $establecimientos->pluck('id');
            $filas = $filas === null ? $this->filasEnBloque($ids->all(), $bloque) : $filas->whereIn('origen_id', $ids)->values();
            $porOrigen = $filas->groupBy('origen_id');
            $finalizados = $porOrigen->isNotEmpty() && DotacionRevisionService::disponible() && Schema::hasTable('dotacion_docente_distribuciones')
                ? DotacionRevisionService::vigentes(2027)->whereIn('establecimiento_id', $porOrigen->keys())->pluck('establecimiento_id')->flip()
                : collect();
            $variaciones = $establecimientos->whereIn('id', $porOrigen->keys())->mapWithKeys(fn ($ee) => [
                $ee->id => $this->variaciones($ee, $porOrigen->get($ee->id)),
            ]);

            return $filas->map(fn ($fila) => $fila + [
                'variacion' => $variaciones[$fila['origen_id']][$fila['rut']] ?? null,
                'origen_finalizado' => $finalizados->has($fila['origen_id']),
            ]);
        });
    }

    public function filasEnBloque(array $origenes, string $bloque, ?int $area = null, ?string $supresion = null): Collection
    {
        if ($origenes === []) {
            return collect();
        }

        return $this->resumirBloque($this->fuentesPorDocente($origenes), $this->matricula->porRbd(), $bloque, $area, $supresion);
    }

    public function filasInforme(array $origenes): array
    {
        $porDocente = $this->fuentesPorDocente($origenes);
        $matriculas = $this->matricula->porRbd();
        $bloques = [];
        foreach (array_keys(DotacionDisposicionDatos::BLOQUES) as $bloque) {
            $bloques[$bloque] = $this->resumirBloque($porDocente, $matriculas, $bloque, descontarDestinadas: true);
        }

        return $bloques;
    }

    private function fuentesPorDocente(array $origenes): Collection
    {
        return $origenes === [] ? collect() : $this->disposicion->listado(2027, true, $origenes, soloFinalizados: false)
            ->groupBy(fn ($fila) => $fila['origen_id'].'|'.$fila['rut']);
    }

    public function supresionesTitulares(array $origenes, Collection $matriculas, ?int $area, ?string $supresion): Collection
    {
        return $this->fuentesPorDocente($origenes)->map(function (Collection $filas) use ($matriculas, $area, $supresion) {
            $vigentes = $filas->where('estado_justificacion', 'Vigente')->reject(fn ($fila) => ! empty($fila['sin_origen']));
            $docente = $vigentes->where('tipo_horas', 'titular')->first();
            if (! $docente) {
                return null;
            }
            [, $desvincular] = $this->separarDestinaciones($vigentes, $matriculas->get($docente['rbd'])?->matricula, true);
            $titulares = $desvincular->where('tipo_horas', 'titular')->where('horas', '>', 0);
            if ($titulares->isEmpty() || ($area !== null && ! $titulares->flatMap(fn ($f) => $f['areas_ensenanza'] ?? [])->pluck('id')->contains($area))) {
                return null;
            }
            $consideradas = $docente['contrato'] ?? $docente['contrato_total'] ?? null;
            $tipo = $this->tipoSupresion($consideradas, $desvincular);
            if (! in_array($tipo, [self::TIPOS_SUPRESION['parcial'], self::TIPOS_SUPRESION['total']], true)
                || ($supresion !== null && $tipo !== self::TIPOS_SUPRESION[$supresion])) {
                return null;
            }

            return [(string) $docente['rbd'], $docente['establecimiento'], ($docente['funcion'] ?? '') ?: 'Sin información',
                ($docente['tramo'] ?? '') ?: 'Sin información', $tipo, round($titulares->sum('horas'), 2),
                $this->horasMantenidas($consideradas, $vigentes->sum('horas')),
                $titulares->pluck('justificacion')->filter()->unique()->implode("\n\n")];
        })->filter()->sortBy(0, SORT_NATURAL)->values();
    }

    public static function proyectaDestinacion(array $fila, ?string $tendencia): bool
    {
        return ($fila['tipo'] ?? null) === DotacionSobredotacionJustificacion::ETIQUETA_DESTINACION
            || ($tendencia === 'sube' && $fila['tipo_horas'] === 'titular' && empty($fila['decision']));
    }

    private function separarDestinaciones(Collection $vigentes, ?string $tendencia, bool $descontarDestinadas): array
    {
        [$destinar, $desvincular] = $vigentes->partition(fn ($fila) => self::proyectaDestinacion($fila, $tendencia));
        if ($descontarDestinadas) {
            foreach ($desvincular as $clave => $fila) {
                $destinadas = min((float) $fila['horas'], $fila['distribuidas']);
                if ($destinadas > 0) {
                    $destinar->push(array_replace($fila, ['horas' => $destinadas]));
                    $desvincular->put($clave, array_replace($fila, ['horas' => round($fila['horas'] - $destinadas, 2)]));
                }
            }
        }

        return [$destinar, $desvincular];
    }

    private function tipoSupresion(?float $consideradas, Collection $desvincular): string
    {
        return match (true) {
            $consideradas === null => 'Supresión sin clasificar',
            $desvincular->sum('horas') >= $consideradas - 0.005 => self::TIPOS_SUPRESION['total'],
            default => self::TIPOS_SUPRESION['parcial'],
        };
    }

    private function horasMantenidas(?float $consideradas, float $justificadas): ?float
    {
        return $consideradas === null ? null : max(0, round($consideradas - $justificadas, 2));
    }

    private function resumirBloque(Collection $porDocente, Collection $matriculas, string $bloque, ?int $area = null,
        ?string $supresion = null, bool $descontarDestinadas = false): Collection
    {
        return $porDocente->map(function (Collection $filas) use ($matriculas, $bloque, $area, $supresion, $descontarDestinadas) {
            $vigentes = $filas->where('estado_justificacion', 'Vigente')->reject(fn ($fila) => ! empty($fila['sin_origen']));
            $enBloque = $vigentes->where('bloque', $bloque);
            $docente = $enBloque->first();
            if (! $docente) {
                return null;
            }
            $areasEnBloque = $enBloque->flatMap(fn ($fila) => $fila['areas_ensenanza'] ?? []);
            if ($area !== null && ! $areasEnBloque->pluck('id')->contains($area)) {
                return null;
            }
            $tendencia = $matriculas->get($docente['rbd'])?->matricula;
            $total = $docente['contrato_total'] ?? $docente['contrato'];
            $consideradas = $docente['contrato'] ?? $total;
            [$destinar, $desvincular] = $this->separarDestinaciones($vigentes, $tendencia, $descontarDestinadas);
            $destinarEnBloque = $destinar->where('bloque', $bloque);
            $porDestinar = $this->horasJustificadas($destinarEnBloque);
            $porDesvincular = $this->horasJustificadas($desvincular->where('bloque', $bloque));
            $saldoBloque = $this->horasJustificadas($enBloque);
            $saldoAnual = $this->horasJustificadas($vigentes);
            $horas = round(array_sum($saldoBloque), 2);
            $totalJustificado = round(array_sum($saldoAnual), 2);
            $mantenidas = $this->horasMantenidas($consideradas, $totalJustificado);
            $jornadas = $docente['contrato_por_tipo'] ?? [];
            $jornadasConsideradas = ($docente['contrato_considerado_por_tipo'] ?? []) ?: $jornadas;
            $tipos = array_sum($porDestinar) > 0 ? [DotacionSobredotacionJustificacion::ETIQUETA_DESTINACION] : [];
            if ($porDesvincular['titular'] > 0) {
                $tipos[] = $this->tipoSupresion($consideradas, $desvincular);
            }
            if ($porDesvincular['contrata'] > 0) {
                $tipos[] = self::TIPOS_SUPRESION['no_renovacion'];
            }
            if ($supresion !== null && ! in_array(self::TIPOS_SUPRESION[$supresion] ?? null, $tipos, true)) {
                return null;
            }

            return [
                'nombre' => $docente['nombre'], 'establecimiento' => $docente['establecimiento'], 'rbd' => $docente['rbd'],
                'origen_id' => $docente['origen_id'], 'rut' => $docente['rut'], 'titulo' => $docente['titulo'] ?? '',
                'fecha_antiguedad' => $docente['fecha_antiguedad'] ?? null, 'tramo' => $docente['tramo'] ?? null,
                'matricula' => $tendencia, 'areas_ensenanza' => $areasEnBloque->pluck('nombre')->filter()->unique()->values(),
                'contrato' => $total, 'consideradas' => $consideradas, 'mantenidas' => $mantenidas,
                'horas' => $horas, 'tipos' => $tipos,
                'por_destinar' => $porDestinar, 'por_desvincular' => $porDesvincular,
                'saldos_para_destinar' => $enBloque->where('saldo', '>', 0)->pluck('saldo', 'tipo_horas'),
                'destinos_propuestos' => $destinarEnBloque->whereNotNull('destino_propuesto')
                    ->flatMap(fn ($fila) => collect($fila['destinos_propuestos'] ?? [
                        ['nombre' => $fila['destino_propuesto'], 'horas' => $fila['horas']],
                    ])->map(fn ($propuesta) => $propuesta + ['tipo_horas' => $fila['tipo_horas']]))->values(),
                'horas_por_tipo' => [
                    'contrato' => $this->desglosarContrato($total, $jornadas),
                    'mantenidas' => $this->desglosarMantenidas($mantenidas, $consideradas, $jornadasConsideradas, $saldoAnual),
                    'horas' => $saldoBloque,
                ],
                'destinaciones' => ($descontarDestinadas ? $enBloque : $filas->where('bloque', $bloque))->flatMap(fn ($fila) => $fila['historial'])
                    ->whereNull('anulada_at')->sortBy('id')->values(),
            ];
        })->filter()->sortBy([['establecimiento', 'asc'], ['nombre', 'asc']])->values();
    }

    private function horasJustificadas(Collection $filas): array
    {
        return [
            'titular' => round((float) $filas->where('tipo_horas', 'titular')->sum('horas'), 2),
            'contrata' => round((float) $filas->where('tipo_horas', 'contrata')->sum('horas'), 2),
        ];
    }

    private function variaciones(Establecimiento $ee, Collection $filas): array
    {
        $nomina = DotacionEstablecimientoCalculator::docentes($ee, 2027, incluirExcluidosProyeccion: true)->keyBy('rut_normalizado');
        $faltantes = $filas->pluck('rut')->diff($nomina->keys());
        $asignaciones = $faltantes->isEmpty() ? [] : DotacionAsignacionCalculator::assignmentsByRut($ee, 2027);
        $docentes = $filas->map(fn ($fila) => $nomina->get($fila['rut']) ?? [
            'rut_normalizado' => $fila['rut'],
            'titulo' => $fila['titulo'],
            'asignaciones' => $asignaciones[$fila['rut']]['items'] ?? collect(),
        ]);

        return DotacionComparacionDocentes2027::paraEstablecimiento($ee, $docentes);
    }

    private function desglosarContrato(?float $total, array $jornadas): array
    {
        if ($total === null || $total <= 0) {
            return [];
        }
        $titular = round(min($total, max(0, (float) ($jornadas['titular'] ?? 0))), 2);
        $contrata = round(min(max(0, $total - $titular), max(0, (float) ($jornadas['contrata'] ?? 0))), 2);

        return ['titular' => $titular, 'contrata' => $contrata, 'sin_tipo' => max(0, round($total - $titular - $contrata, 2))];
    }

    private function desglosarMantenidas(?float $mantenidas, ?float $consideradas, array $jornadas, array $porSuprimir): array
    {
        if ($mantenidas === null || $mantenidas <= 0) {
            return [];
        }
        $base = $this->desglosarContrato($consideradas, $jornadas);
        $titular = max(0, round($base['titular'] - $porSuprimir['titular'], 2));
        $contrata = max(0, round($base['contrata'] - $porSuprimir['contrata'], 2));
        $sinTipo = round($mantenidas - $titular - $contrata, 2);
        // Una justificación histórica puede superar las horas registradas de su tipo.
        if ($sinTipo < 0) {
            return ['sin_tipo' => $mantenidas];
        }

        return ['titular' => $titular, 'contrata' => $contrata, 'sin_tipo' => $sinTipo];
    }
}
