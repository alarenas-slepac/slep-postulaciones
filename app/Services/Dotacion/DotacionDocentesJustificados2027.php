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
            $horas = round((float) $vigentes->sum('horas'), 2);
            $titulares = $vigentes->where('tipo_horas', 'titular');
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
                'contrato' => $total, 'consideradas' => $consideradas,
                'mantenidas' => $consideradas === null ? null : max(0, round((float) $consideradas - $horas, 2)),
                'horas' => $horas, 'tipos' => $tipos,
                'bloques' => $vigentes->pluck('bloque')->unique()->values(),
                'destinaciones' => $filas->flatMap(fn ($fila) => $fila['historial'])->whereNull('anulada_at')->sortBy('id')->values(),
            ];
        })->filter()->sortBy([['establecimiento', 'asc'], ['nombre', 'asc']])->values();
    }
}
