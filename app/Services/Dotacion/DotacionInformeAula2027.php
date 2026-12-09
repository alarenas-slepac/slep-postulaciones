<?php

namespace App\Services\Dotacion;

use App\Models\DotacionDocenteAsignacion;
use App\Models\DotacionDocenteDistribucion;
use App\Support\DotacionAsignacionCalculator;
use App\Support\DotacionComparacionDocentes2027;
use App\Support\DotacionEstablecimientoCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class DotacionInformeAula2027
{
    private const FUNCIONES = ['normativa', 'no_normativa', 'directiva', 'otras'];

    public function listado(Collection $establecimientosSeleccionados): array
    {
        $grupos = ['a-aula' => collect(), 'sin-asignacion' => collect()];
        if ($establecimientosSeleccionados->isEmpty() || ! Schema::hasTable('dotacion_docente_asignaciones')) {
            return $grupos;
        }

        $asignaciones = $this->asignacionesAnuales();
        $coberturas = $this->rutsConCobertura();
        $seleccion = array_fill_keys($establecimientosSeleccionados->all(), true);
        foreach ($asignaciones[2026] as $rut => $base) {
            $actual = $asignaciones[2027][$rut] ?? null;
            $tipo = match (true) {
                empty($base['aula_establecimientos']) && ! empty($base['funciones']) && ! empty($actual['aula_establecimientos']) => 'a-aula',
                ! empty($base['aula_establecimientos']) && $actual === null && ! isset($coberturas[$rut]) => 'sin-asignacion',
                default => null,
            };
            if ($tipo === null) {
                continue;
            }

            $previos = $tipo === 'a-aula' ? $base['funciones_establecimientos'] : $base['aula_establecimientos'];
            $actuales = $actual['aula_establecimientos'] ?? [];
            if (array_intersect_key($previos + $actuales, $seleccion) === []) {
                continue;
            }

            $grupos[$tipo]->push([
                'nombre' => $actual['nombre'] ?? $base['nombre'] ?? 'Docente sin nombre informado',
                'rut' => $actual['rut'] ?? $base['rut'],
                'establecimientos_2026' => array_keys($previos),
                'establecimientos_2027' => array_keys($actuales),
                'funciones_2026' => $base['funciones'] ?? [],
                'aula_2026' => $base['aula'] ?? null,
                'aula_2027' => $actual['aula'] ?? null,
            ]);
        }

        return array_map(fn (Collection $grupo) => $grupo->sortBy([['nombre', 'asc'], ['rut', 'asc']])->values(), $grupos);
    }

    private function asignacionesAnuales(): array
    {
        $consulta = DotacionDocenteAsignacion::query()
            ->select(['id', 'anio', 'establecimiento_id', 'docente_rut', 'docente_rut_normalizado', 'docente_nombre',
                'tipo_asignacion', 'dotacion_funcion_id', 'horas_plan_pedagogicas', 'horas_contrato', 'estado']);
        if (Schema::hasColumn('dotacion_docente_asignaciones', 'estamento_cobertura')) {
            $consulta->addSelect('estamento_cobertura');
        }
        $filas = $consulta->whereIn('anio', [2026, 2027])->where('estado', 'activa')
            ->where(fn ($q) => $q->where('horas_contrato', '>', 0)->orWhere('horas_plan_pedagogicas', '>', 0))
            ->toBase()->lazyById(1500);

        // Se consolida por docente en el SLEP antes de aplicar los filtros de la vista.
        $asignaciones = [2026 => [], 2027 => []];
        foreach ($filas as $fila) {
            $anio = (int) $fila->anio;
            $rut = DotacionEstablecimientoCalculator::normalizeRut($fila->docente_rut_normalizado ?: $fila->docente_rut);
            $esDocente = DotacionAsignacionCalculator::esAsignacionDocenteReal($fila);
            $asistenteActual = $anio === 2027 && DotacionAsignacionCalculator::coverageEstamento($fila) === 'asistente';
            if ($rut === '' || ContratacionHabilitacionService::esRutVirtual($rut)
                || (! $esDocente && ! $asistenteActual)) {
                continue;
            }

            $resumen = $asignaciones[$anio][$rut] ?? ['rut' => $fila->docente_rut ?: $rut];
            $nombre = trim((string) $fila->docente_nombre);
            if ($nombre !== '') {
                $resumen['nombre'] = $nombre;
            }
            $concepto = $esDocente ? DotacionComparacionDocentes2027::concepto($fila) : null;
            if ($concepto === 'aula') {
                $resumen['aula_establecimientos'][$fila->establecimiento_id] = true;
                if ((float) $fila->horas_plan_pedagogicas > 0) {
                    $resumen['aula'] = round(($resumen['aula'] ?? 0) + (float) $fila->horas_plan_pedagogicas, 2);
                }
            } elseif ($anio === 2026 && in_array($concepto, self::FUNCIONES, true) && (float) $fila->horas_contrato > 0) {
                $resumen['funciones_establecimientos'][$fila->establecimiento_id] = true;
                $resumen['funciones'][$concepto] = round(($resumen['funciones'][$concepto] ?? 0) + (float) $fila->horas_contrato, 2);
            }

            $asignaciones[$anio][$rut] = $resumen;
        }

        return $asignaciones;
    }

    private function rutsConCobertura(): array
    {
        $destinaciones = Schema::hasTable('dotacion_docente_distribuciones')
            ? DotacionDocenteDistribucion::query()->where('anio', 2027)->whereNull('anulada_at')
                ->where('horas', '>', 0)->distinct()->pluck('docente_rut_normalizado')
            : collect();

        return DotacionVacanteCobertura2027::rutsConExtension()->concat($destinaciones)
            ->map(DotacionEstablecimientoCalculator::normalizeRut(...))->flip()->all();
    }
}
