<?php

namespace App\Support;

use App\Models\DotacionDocenteDistribucion;
use App\Models\Establecimiento;
use App\Services\Dotacion\DotacionVacanteCobertura2027;
use App\Services\Dotacion\DotacionVacanteEnsenanza2027;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class DotacionPalCoberturaCupos2027
{
    /** Salidas vigentes que el PAL incorpora en un cupo de otro establecimiento. */
    public function salidas(Establecimiento $ee, Collection $docentes): Collection
    {
        if ($docentes->isEmpty() || ! Schema::hasTable('dotacion_docente_distribuciones')
            || ! Schema::hasTable(DotacionVacanteEnsenanza2027::TABLA)) {
            return collect();
        }
        $movimientos = DotacionDocenteDistribucion::query()->where('anio', 2027)->where('origen_id', $ee->id)
            ->whereIn('docente_rut_normalizado', $docentes->map(fn ($d) => DotacionPal2027::identidad($d['rut'] ?? null))->unique())
            ->whereNull('anulada_at')->get();
        if ($movimientos->isEmpty()) {
            return collect();
        }
        $destinos = DotacionVacanteCobertura2027::consulta()->whereIn('establecimiento_id', $movimientos->pluck('destino_id')->unique())
            ->get(['id', 'bloque', 'establecimiento_id'])->keyBy(fn ($c) => $c->establecimiento_id.'|'.DotacionDisposicionCupos::claveVacante($c));

        return $movimientos->filter(fn ($m) => $destinos->has($m->destino_id.'|'.data_get($m->antecedente, 'destino_cupo.clave')))
            ->groupBy('docente_rut_normalizado');
    }

    public function proyectar(Establecimiento $ee, Collection $cupos, Collection $docentes): Collection
    {
        if ($cupos->isEmpty() || ! Schema::hasTable(DotacionVacanteEnsenanza2027::TABLA)
            || ! Schema::hasTable('dotacion_docente_distribuciones')) {
            return $cupos;
        }
        $registros = DotacionVacanteCobertura2027::consulta()->where('establecimiento_id', $ee->id)
            ->whereIn('id', $cupos->pluck('cupo_contrata_id'))->get();
        $resumen = DotacionVacanteCobertura2027::resumen($registros);
        $personas = $docentes->keyBy(fn ($d) => DotacionPal2027::identidad($d['rut'] ?? null));

        return $cupos->flatMap(function ($cupo) use ($resumen, $personas) {
            $cobertura = $resumen->get($cupo['cupo_contrata_id']);
            if (! $cobertura) {
                return [$cupo];
            }
            $partes = [];
            foreach ($cobertura['destinaciones']->sortBy('id') as $movimiento) {
                $origen = $movimiento->antecedente ?? [];
                $partes[] = ['tipo' => 'Destinación', 'horas' => (float) $movimiento->horas,
                    'rut' => $movimiento->docente_rut_normalizado, 'titular' => $movimiento->tipo_horas === 'titular',
                    'persona' => $origen, 'origen' => $origen['establecimiento'] ?? null];
            }
            foreach ($cobertura['planes'] as $plan) {
                $tipo = match ($plan['tipo']) {
                    'extension' => 'Extensión horaria',
                    'nueva' => 'Concurso',
                    DotacionVacanteCobertura2027::CONFIANZA_ADP => 'Cargo de confianza ADP',
                    default => 'Otra cobertura',
                };
                $partes[] = ['tipo' => $tipo, 'horas' => (float) $plan['horas'], 'rut' => $plan['rut'] ?? null,
                    'persona' => ['nombre' => $plan['nombre'] ?? $tipo]];
            }
            if ($cobertura['saldo'] > 0) {
                $partes[] = ['tipo' => 'Sin cubrir', 'horas' => $cobertura['saldo'] / 100];
            }

            $total = round(array_sum(array_column($partes, 'horas')), 2);
            $asignaciones = collect($cupo['asignaciones'] ?? [])->filter(DotacionAsignacionCalculator::esAsignacionDocenteReal(...))
                ->filter(fn ($a) => (data_get($a, 'estado') ?? 'activa') === 'activa'
                    && data_get($a, 'tipo_asignacion') !== 'reserva_no_normativa');
            $disponibles = $asignaciones->map(fn ($a) => (int) round((float) data_get($a, 'horas_contrato') * 100))->all();
            $base = min($total, array_sum($disponibles) / 100);
            $acumulado = 0;
            $resultado = [];
            foreach ($partes as $parte) {
                $horas = $parte['horas'];
                if ($horas <= 0) {
                    continue;
                }
                $rut = $parte['rut'] ?? null;
                $docente = $parte['persona'] ?? [];
                $ficha = $rut ? $personas->get(DotacionPal2027::identidad($rut), []) : [];
                $proyeccion = $cupo;
                if ($rut) {
                    unset($proyeccion['cupo_contrata_id']);
                    $proyeccion['rut'] = $ficha['rut'] ?? str_replace('.', '', Rut::format($rut));
                    $proyeccion['rut_normalizado'] = DotacionPal2027::identidad($rut);
                    $proyeccion['nombre'] = $docente['nombre'] ?? $ficha['nombre'] ?? $rut;
                    $proyeccion['funcion'] = $docente['funcion'] ?? $ficha['funcion'] ?? 'Docente';
                    $proyeccion['titulo'] = $docente['titulo'] ?? $ficha['titulo'] ?? $cupo['titulo'] ?? '';
                    $proyeccion['tramo'] = $docente['tramo'] ?? $ficha['tramo'] ?? '';
                }
                $proyeccion['horas_contrato'] = $proyeccion['horas_contrato_base'] = $horas;
                $proyeccion['horas_planta'] = ! empty($parte['titular']) ? $horas : 0;
                $proyeccion['horas_contrata'] = $horas - $proyeccion['horas_planta'];
                $proyeccion['pal_cobertura'] = $parte['tipo'].' · cupo #'.$cupo['cupo_contrata_id'].'. '
                    .$horas.' h. Habilitadas: '.$cupo['horas_contrato'].' h. Requeridas: '.($cobertura['horas_requeridas'] / 100).' h.'
                    .($rut ? ' Docente: '.$proyeccion['nombre'].'.' : '')
                    .(! empty($parte['origen']) ? ' Origen: '.$parte['origen'].'.' : '')
                    .($parte['tipo'] === 'Extensión horaria' ? ' La extensión conserva la calidad a plazo fijo del cupo.' : '')
                    .(count($partes) > 1 ? ' Desglose de las actividades del cupo distribuido proporcionalmente entre sus coberturas.' : '');
                $desde = (int) round($base * $acumulado / $total * 100);
                $hasta = (int) round($base * ($acumulado + $horas) / $total * 100);
                $proyeccion['asignaciones'] = $this->actividades($asignaciones, $disponibles, $hasta - $desde, $horas / $total);
                $resultado[] = $proyeccion;
                $acumulado = round($acumulado + $horas, 2);
            }

            return $resultado;
        })->values();
    }

    /** Reparte centésimas acumuladas para que cada parte conserve su jornada y ninguna actividad se duplique. */
    private function actividades(Collection $asignaciones, array &$disponibles, int $cantidad, float $proporcion): Collection
    {
        $suma = array_sum($disponibles);
        $acumuladas = 0;
        $anterior = 0;
        $resultado = collect();
        foreach ($asignaciones as $indice => $a) {
            $contrato = (float) data_get($a, 'horas_contrato');
            $acumuladas += $disponibles[$indice];
            $hasta = $suma ? (int) round($cantidad * $acumuladas / $suma) : 0;
            $parte = $hasta - $anterior;
            $anterior = $hasta;
            $disponibles[$indice] -= $parte;
            $factor = $contrato > 0 ? $parte / (100 * $contrato) : $proporcion;
            $aula = round((float) data_get($a, 'horas_plan_pedagogicas') * $factor, 4);
            if ($parte === 0 && $aula <= 0) {
                continue;
            }
            $valores = ['horas_contrato' => $parte / 100, 'horas_plan_pedagogicas' => $aula];
            if (is_array($a)) {
                $copia = array_replace($a, $valores);
            } else {
                $copia = clone $a;
                foreach ($valores as $campo => $valor) {
                    $copia->$campo = $valor;
                }
            }
            $resultado->push($copia);
        }
        return $resultado;
    }
}
