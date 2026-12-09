<?php

namespace App\Services\Dotacion;

use Illuminate\Support\Collection;

class DotacionDocentesJustificados2027
{
    public function __construct(private DocentesDisposicionService $disposicion, private DotacionMatriculaRevision2027 $matricula) {}

    public function listado(array $origenes): Collection
    {
        if ($origenes === []) {
            return collect();
        }
        $matriculas = $this->matricula->porRbd();
        $porDocente = $this->disposicion->listado(2027, true, $origenes, soloFinalizados: false)
            ->groupBy(fn ($fila) => $fila['origen_id'].'|'.$fila['rut']);

        return $porDocente->map(function (Collection $filas) use ($matriculas) {
            $vigentes = $filas->where('estado_justificacion', 'Vigente')->reject(fn ($fila) => ! empty($fila['sin_origen']));
            $docente = $vigentes->first();
            if (! $docente) {
                return null;
            }
            $tendencia = $matriculas->get($docente['rbd'])?->matricula;
            $total = $docente['contrato_total'] ?? $docente['contrato'];
            $consideradas = $docente['contrato'] ?? $total;
            $titulares = $vigentes->where('tipo_horas', 'titular');
            $porSuprimir = [
                'titular' => round((float) $titulares->sum('horas'), 2),
                'contrata' => round((float) $vigentes->where('tipo_horas', 'contrata')->sum('horas'), 2),
            ];
            $horas = round(array_sum($porSuprimir), 2);
            $mantenidas = $consideradas === null ? null : max(0, round((float) $consideradas - $horas, 2));
            $jornadas = $docente['contrato_por_tipo'] ?? [];
            $tipos = [];
            if ($titulares->isNotEmpty()) {
                $tipos[] = match (true) {
                    $tendencia === 'sube' => 'Destinación',
                    $consideradas === null => 'Supresión sin clasificar',
                    $horas >= (float) $consideradas - 0.005 => 'Supresión total',
                    default => 'Supresión parcial',
                };
            }
            if ($vigentes->contains('tipo_horas', 'contrata')) {
                $tipos[] = 'No renovación';
            }

            return [
                'nombre' => $docente['nombre'], 'establecimiento' => $docente['establecimiento'], 'rbd' => $docente['rbd'],
                'contrato' => $total, 'consideradas' => $consideradas, 'mantenidas' => $mantenidas,
                'horas' => $horas, 'tipos' => $tipos,
                'horas_por_tipo' => [
                    'contrato' => $this->desglosarContrato($total, $jornadas),
                    'mantenidas' => $this->desglosarMantenidas($mantenidas, $consideradas, $jornadas, $porSuprimir),
                    'horas' => $porSuprimir,
                ],
                'bloques' => $vigentes->pluck('bloque')->unique()->values(),
                'destinaciones' => $filas->flatMap(fn ($fila) => $fila['historial'])->whereNull('anulada_at')->sortBy('id')->values(),
            ];
        })->filter()->sortBy([['establecimiento', 'asc'], ['nombre', 'asc']])->values();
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
