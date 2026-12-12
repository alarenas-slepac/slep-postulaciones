<?php

namespace App\Services\Dotacion;

use App\Models\Establecimiento;
use Illuminate\Support\Collection;

class DotacionDestinacionesProyectadas2027
{
    public function __construct(private DocentesDisposicionService $disposicion) {}

    public function filas(array $origenes, Collection $establecimientos, Collection $matriculas, ?int $area): Collection
    {
        if ($origenes === []) {
            return collect();
        }
        $filas = $this->disposicion->listado(2027, true, $origenes, soloFinalizados: false);
        $movimientos = collect();
        foreach ($filas as $fila) {
            if ($area !== null && ! collect($fila['areas_ensenanza'] ?? [])->pluck('id')->contains($area)) {
                continue;
            }
            $tendencia = $matriculas->get($fila['rbd'])?->matricula;
            foreach ($this->porDestino($fila, $tendencia) as $id => $destino) {
                $clave = $fila['origen_id'].'|'.$fila['rut'].'|'.$id;
                $movimientos->push([
                    'clave' => $clave, 'nombre' => $fila['nombre'], 'funcion' => $fila['funcion'] ?? null,
                    'origen' => $this->establecimiento($establecimientos->get($fila['origen_id']), $fila['rbd'].' · '.$fila['establecimiento']),
                    'destino' => $this->establecimiento($establecimientos->get($id), $destino['nombre']),
                    'horas' => $destino['horas'], 'fundamentos' => $destino['fundamentos'],
                ]);
            }
        }

        return $movimientos->groupBy('clave')->map(function (Collection $grupo) {
            $fila = $grupo->first();
            $funcion = trim((string) $fila['funcion']);

            return [$fila['nombre'], $funcion !== '' && $funcion !== 'Sin información' ? $funcion : 'Docente',
                $fila['origen'], $fila['destino'], round($grupo->sum('horas'), 2),
                $grupo->pluck('fundamentos')->flatten()->filter()->unique()->implode("\n\n")];
        })->sortBy([[2, 'asc'], [0, 'asc'], [3, 'asc']])->values();
    }

    private function establecimiento(?Establecimiento $ee, string $respaldo): string
    {
        return $ee ? $ee->nombre_establecimiento."\nRBD ".$ee->rbd.' · '.($ee->comuna ?: 'Comuna sin informar') : $respaldo;
    }

    private function porDestino(array $fila, ?string $tendencia): array
    {
        $destinos = [];
        $activas = $fila['historial']->whereNull('anulada_at');
        foreach ($activas->groupBy('destino_id') as $id => $grupo) {
            $destinos[$id] = [
                'nombre' => 'Establecimiento de destino #'.$id, 'horas' => (float) $grupo->sum('horas'),
                'fundamentos' => $grupo->map(fn ($registro) => $registro->observacion ?: ($fila['justificacion'] ?? null))->all(),
            ];
        }

        $saldo = round($fila['horas'] - array_sum(array_column($destinos, 'horas')), 2);
        if ($saldo <= 0 || ! empty($fila['sin_origen']) || ($fila['estado_justificacion'] ?? null) !== 'Vigente'
            || ! DotacionDocentesJustificados2027::proyectaDestinacion($fila, $tendencia)) {
            return $destinos;
        }

        $propuestas = $fila['destinos_propuestos'] ?? [];
        if ($propuestas === [] && ! empty($fila['destino_propuesto_id'])) {
            $propuestas[] = ['id' => $fila['destino_propuesto_id'], 'nombre' => $fila['destino_propuesto'] ?? '', 'horas' => null];
        }
        $pendientes = [];
        foreach ($propuestas as $propuesta) {
            $id = $propuesta['id'];
            $proyectadas = $propuesta['horas'] ?? (count($propuestas) === 1 ? $fila['horas'] : 0);
            $pendiente = round($proyectadas - ($destinos[$id]['horas'] ?? 0), 2);
            if ($pendiente > 0) {
                $pendientes[$id] = ['nombre' => $propuesta['nombre'], 'horas' => $pendiente];
            }
        }
        // Si cambió el destino de parte de una propuesta múltiple, el saldo puede quedar sin reparto inequívoco.
        if (count($pendientes) === 1 || round(array_sum(array_column($pendientes, 'horas')), 2) <= $saldo) {
            foreach ($pendientes as $id => $pendiente) {
                $horas = min($saldo, $pendiente['horas']);
                $destinos[$id] ??= ['nombre' => $pendiente['nombre'], 'horas' => 0, 'fundamentos' => []];
                $destinos[$id]['horas'] += $horas;
                $destinos[$id]['fundamentos'][] = $fila['justificacion'] ?? null;
                $saldo = round($saldo - $horas, 2);
            }
        }
        if ($saldo > 0) {
            $destinos[0] = ['nombre' => 'Destino por definir', 'horas' => $saldo, 'fundamentos' => [$fila['justificacion'] ?? null]];
        }

        return $destinos;
    }
}
