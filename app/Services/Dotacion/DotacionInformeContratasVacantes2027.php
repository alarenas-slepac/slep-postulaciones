<?php

namespace App\Services\Dotacion;

use App\Models\DotacionDocenteDistribucion;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionLecturaCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class DotacionInformeContratasVacantes2027
{
    public const COBERTURAS = [
        'nueva' => 'Concurso',
        DotacionVacanteCobertura2027::CONFIANZA_ADP => 'Cargo de confianza ADP',
        'extension' => 'Extensión horaria',
        'otras' => 'Otras coberturas',
        'destinacion' => 'Destinación de otro establecimiento',
        'sin_cobertura' => 'Sin cubrir',
    ];

    public const DECISIONES = [
        'destinacion' => 'Destinación',
        'pendiente_destinacion' => 'Pendiente de destinar',
        'total' => 'Supresión total',
        'parcial' => 'Supresión parcial',
        'renovar' => 'A renovar',
        'no_renovacion' => 'No renovación',
        'sin_clasificar' => 'Supresión sin clasificar',
    ];

    public function __construct(private DotacionDocentesJustificados2027 $justificados) {}

    public function calcular(Collection $establecimientos): array
    {
        return DotacionLecturaCache::ejecutar(function () use ($establecimientos): array {
            $ids = $establecimientos->pluck('id')->all();
            $vacantes = $this->vacantes($ids);
            $ajustes = $this->justificados->filasInforme($ids);
            $renovaciones = $this->renovaciones($establecimientos, $ids);
            $informe = [];
            foreach (array_keys(DotacionDisposicionDatos::BLOQUES) as $bloque) {
                $cupos = $vacantes->get($bloque, collect());
                $docentes = $this->docentes($ajustes[$bloque], $renovaciones[$bloque]);
                $informe[$bloque] = [
                    'vacantes' => [
                        'filas' => $cupos,
                        'resumen' => ['horas' => ['cantidad' => $cupos->count(), 'horas' => round($cupos->sum('horas'), 2)]]
                            + $this->totales($cupos, array_keys(self::COBERTURAS), 'id'),
                        'exceso' => round($cupos->sum('exceso'), 2),
                    ],
                    'docentes' => [
                        'filas' => $docentes,
                        'resumen' => $this->totales($docentes, ['horas', ...array_keys(self::DECISIONES)], 'rut'),
                        'destinaciones' => $docentes->flatMap(fn ($docente) => $docente['destinos']),
                    ],
                ];
            }

            return $informe;
        });
    }

    private function vacantes(array $ids): Collection
    {
        if ($ids === [] || ! Schema::hasTable(DotacionVacanteEnsenanza2027::TABLA)) {
            return collect();
        }

        $cupos = DotacionVacanteCobertura2027::consulta()->whereIn('establecimiento_id', $ids)->orderBy('id')->get();
        $coberturas = DotacionVacanteCobertura2027::resumen($cupos);

        return $cupos->map(function ($cupo) use ($coberturas): array {
            $cobertura = $coberturas->get($cupo->id);
            $planes = collect($cobertura['planes'] ?? []);
            $destinos = $cobertura['destinaciones'] ?? collect();
            $porTipo = $planes->groupBy('tipo')->map->sum('horas');
            $horas = round(isset($cobertura['horas_requeridas']) ? $cobertura['horas_requeridas'] / 100 : (float) $cupo->horas, 2);
            $registradas = [
                'nueva' => $porTipo->get('nueva', 0),
                DotacionVacanteCobertura2027::CONFIANZA_ADP => $porTipo->get(DotacionVacanteCobertura2027::CONFIANZA_ADP, 0),
                'extension' => $porTipo->get('extension', 0),
                'otras' => $porTipo->except(['nueva', DotacionVacanteCobertura2027::CONFIANZA_ADP, 'extension'])->sum(),
                'destinacion' => $destinos->sum('horas'),
            ];
            // Las destinaciones pueden superar el cupo. El desglose sólo imputa horas hasta completarlo.
            $saldo = $horas;
            $imputadas = [];
            foreach ($registradas as $tipo => $cantidad) {
                $imputadas[$tipo] = min($saldo, round((float) $cantidad, 2));
                $saldo = round($saldo - $imputadas[$tipo], 2);
            }

            return [
                'id' => $cupo->id, 'establecimiento_id' => $cupo->establecimiento_id, 'bloque' => $cupo->bloque,
                'titulo' => $cupo->titulo ?? '',
                'horas' => $horas, 'exceso' => max(0, round(array_sum($registradas) - $horas, 2)),
                'sin_cobertura' => $saldo, 'destinos' => $destinos, 'extensiones' => $planes->where('tipo', 'extension'),
            ] + $imputadas;
        })->groupBy('bloque');
    }

    private function renovaciones(Collection $establecimientos, array $ids): array
    {
        $reemplazos = $ids !== [] && Schema::hasTable('dotacion_docente_distribuciones')
            ? DotacionDocenteDistribucion::query()->where('anio', 2027)->whereIn('destino_id', $ids)->whereNull('anulada_at')
                ->where('antecedente->destino_cupo->reemplazo_contrata', true)->get()
                ->groupBy(fn ($registro) => implode('|', [$registro->destino_id, data_get($registro->antecedente, 'destino_cupo.persona'),
                    data_get($registro->antecedente, 'destino_cupo.bloque')]))->map->sum('horas')
            : collect();
        $bloques = array_fill_keys(array_keys(DotacionDisposicionDatos::BLOQUES), []);

        foreach ($establecimientos as $ee) {
            $docentes = DotacionEstablecimientoCalculator::docentes($ee, 2027);
            foreach ($docentes->reject('no_renovacion_activa') as $docente) {
                if (DotacionDisposicionDatos::horasContrataMantenida($docente)['contrata_mantenida'] <= 0) {
                    continue;
                }
                $rut = $docente['rut_normalizado'];
                $detalle = DotacionDisposicionDatos::detalleContrataMantenidaPorBloque($docente, (int) $ee->id, 2027);
                foreach ($detalle['horas'] as $bloque => $horas) {
                    $clave = $ee->id.'|'.$rut;
                    $reemplazables = $detalle['asignaciones']->get($bloque, collect())->sum('horas_contrato');
                    $renovar = round($horas - min($reemplazables, $reemplazos->get($clave.'|'.$bloque, 0)), 2);
                    if ($renovar > 0) {
                        $bloques[$bloque][$clave] = [
                            'nombre' => $docente['nombre'], 'rut' => $rut, 'establecimiento_id' => $ee->id,
                            'fecha_antiguedad' => $docente['fecha_antiguedad'] ?? null, 'tramo' => $docente['tramo'] ?? null,
                            'establecimiento' => $ee->nombre_establecimiento, 'renovar' => $renovar,
                        ];
                    }
                }
            }
        }

        return $bloques;
    }

    private function docentes(Collection $ajustes, array $renovaciones): Collection
    {
        $filas = collect($renovaciones);
        foreach ($ajustes as $docente) {
            $clave = $docente['origen_id'].'|'.$docente['rut'];
            $renovacion = $filas->get($clave, []);
            $titulares = $docente['por_desvincular']['titular'];
            $destinadas = $docente['destinaciones']->groupBy('tipo_horas')->map->sum('horas');
            $pendiente = 0;
            foreach ($docente['por_destinar'] as $tipo => $horas) {
                $pendiente += max(0, $horas - $destinadas->get($tipo, 0));
            }
            $fila = [
                'nombre' => $docente['nombre'], 'rut' => $docente['rut'], 'establecimiento_id' => $docente['origen_id'],
                'fecha_antiguedad' => $docente['fecha_antiguedad'] ?: ($renovacion['fecha_antiguedad'] ?? null),
                'tramo' => $docente['tramo'] ?: ($renovacion['tramo'] ?? null),
                'establecimiento' => $docente['establecimiento'], 'horas' => $docente['horas'],
                'destinacion' => round(array_sum($docente['por_destinar']), 2),
                'pendiente_destinacion' => round($pendiente, 2),
                'no_renovacion' => $docente['por_desvincular']['contrata'],
                'destinos' => $docente['destinaciones'], 'propuestas' => $docente['destinos_propuestos'],
            ];
            if ($titulares > 0) {
                $tipo = match (true) {
                    in_array(DotacionDocentesJustificados2027::TIPOS_SUPRESION['total'], $docente['tipos'], true) => 'total',
                    in_array(DotacionDocentesJustificados2027::TIPOS_SUPRESION['parcial'], $docente['tipos'], true) => 'parcial',
                    default => 'sin_clasificar',
                };
                $fila[$tipo] = $titulares;
            }
            $filas->put($clave, $fila + $renovacion);
        }

        return $filas->map(fn ($fila) => $fila + ['horas' => 0, 'destinos' => collect(), 'propuestas' => collect()]
            + array_fill_keys(array_keys(self::DECISIONES), 0))->sortBy([['establecimiento', 'asc'], ['nombre', 'asc']])->values();
    }

    private function totales(Collection $filas, array $conceptos, string $identificador): array
    {
        $totales = [];
        foreach ($conceptos as $concepto) {
            $conHoras = $filas->where($concepto, '>', 0);
            $totales[$concepto] = [
                'cantidad' => $conHoras->unique($identificador)->count(),
                'horas' => round($conHoras->sum($concepto), 2),
            ];
        }

        return $totales;
    }
}
