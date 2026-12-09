<?php

namespace App\Support;

use App\Models\Establecimiento;
use Illuminate\Support\Collection;

class DotacionComparacionDocentes2027
{
    private const BLOQUES = ['bloque_1' => 'plan_estudio', 'bloque_2' => 'parvularia', 'bloque_3' => 'pie'];

    public const CONCEPTOS = [
        'aula' => 'Aula asignada (h pedagógicas)',
        'plan_estudio' => 'Plan de estudio (h contrato)',
        'parvularia' => 'Educación Parvularia (h contrato)',
        'pie' => 'PIE (h contrato)',
        'normativa' => 'Funciones normativas',
        'directiva' => 'Funciones directivas',
        'no_normativa' => 'Funciones no normativas',
        'otras' => 'Otras funciones',
        'reserva' => 'Reserva sin función asignada',
    ];

    public static function paraEstablecimiento(Establecimiento $establecimiento, Collection $docentes): array
    {
        $base = DotacionEstablecimientoCalculator::docentes($establecimiento, 2026, false)
            ->where('anio', 2026)->keyBy('rut_normalizado');
        $asignaciones = DotacionAsignacionCalculator::assignmentsFor($establecimiento, 2026)
            ->filter(DotacionAsignacionCalculator::esAsignacionDocenteReal(...))
            ->groupBy(fn ($fila) => DotacionEstablecimientoCalculator::normalizeRut($fila->docente_rut_normalizado ?: $fila->docente_rut));

        return $docentes->filter(fn ($docente) => ! isset($docente['cupo_contrata_id']) && empty($docente['es_plaza_por_asumir']))
            ->keyBy('rut_normalizado')->map(function ($docente, $rut) use ($base, $asignaciones): array {
                $previas = $asignaciones->get($rut, collect());
                $perfil = $base->get($rut);

                return self::comparar(
                    $perfil !== null || $previas->isNotEmpty() ? self::horas($previas, $perfil ?? $docente) : null,
                    self::horas(collect($docente['asignaciones'] ?? []), $docente),
                );
            })->all();
    }

    public static function horas(Collection $asignaciones, array $docente): array
    {
        $totales = array_fill_keys(array_keys(self::CONCEPTOS), 0.0);
        foreach ($asignaciones->filter(DotacionAsignacionCalculator::esAsignacionDocenteReal(...)) as $asignacion) {
            $horas = (float) data_get($asignacion, 'horas_contrato');
            $concepto = self::concepto($asignacion);
            $bloque = DotacionProceso2027Calculator::bloqueFuncionPorDocente($asignacion, $docente)
                ?? DotacionProceso2027Calculator::bloqueLibreDisposicionNtOtroDocente($asignacion, null, $docente)
                ?? DotacionProceso2027Calculator::bloqueParaAsignacion($asignacion);
            if (isset(self::BLOQUES[$bloque]) && $concepto !== 'reserva') {
                $totales[self::BLOQUES[$bloque]] += $horas;
            }

            if ($concepto !== null) {
                $totales[$concepto] += $concepto === 'aula' ? (float) data_get($asignacion, 'horas_plan_pedagogicas') : $horas;
            }
        }

        return array_map(fn (float $horas): float => round($horas, 2), $totales);
    }

    public static function concepto(object|array $asignacion): ?string
    {
        $tipo = (string) data_get($asignacion, 'tipo_asignacion');

        return match (true) {
            in_array($tipo, ['plan_estudio', 'acompanamiento_parvularia'], true) => 'aula',
            $tipo === 'funcion_directiva' => 'directiva',
            $tipo === 'reserva_no_normativa' => 'reserva',
            (int) data_get($asignacion, 'dotacion_funcion_id') > 0 => 'no_normativa',
            in_array($tipo, ['plan_normativo', 'funcion_tecnico_pedagogica'], true) => 'normativa',
            in_array($tipo, ['pie_colaborativo', 'pie_educadora_diferencial'], true) => null,
            default => 'otras',
        };
    }

    public static function comparar(?array $base, array $actual): array
    {
        $cambios = [];
        foreach (self::CONCEPTOS as $clave => $etiqueta) {
            $antes = $base[$clave] ?? null;
            $ahora = $actual[$clave];
            $cambios[$clave] = ['concepto' => $etiqueta, 'antes' => $antes, 'ahora' => $ahora,
                'diferencia' => $antes === null ? null : round($ahora - $antes, 2)];
        }

        $funciones = fn (array $horas): float => $horas['normativa'] + $horas['directiva'] + $horas['no_normativa'] + $horas['otras'];
        $diferenciaAula = $cambios['aula']['diferencia'] ?? 0;
        [$estado, $filtro] = match (true) {
            $base === null => ['Sin antecedente 2026', null],
            $base['aula'] <= 0 && $actual['aula'] > 0 && $funciones($base) > 0 => ['De funciones a aula', 'incorpora-aula'],
            $base['aula'] > 0 && $actual['aula'] <= 0 && $funciones($actual) > 0 => ['De aula a funciones', 'deja-aula'],
            $base['aula'] <= 0 && $actual['aula'] > 0 => ['Incorpora aula', 'incorpora-aula'],
            $base['aula'] > 0 && $actual['aula'] <= 0 => ['Sin aula asignada en 2027', 'deja-aula'],
            $diferenciaAula > 0 => [$funciones($actual) < $funciones($base) ? 'Aumenta aula y disminuyen funciones' : 'Aumentan las horas de aula', 'incorpora-aula'],
            $diferenciaAula < 0 => [$funciones($actual) > $funciones($base) ? 'Disminuye aula y aumentan funciones' : 'Disminuyen las horas de aula', 'deja-aula'],
            collect($cambios)->contains(fn ($fila) => $fila['diferencia'] != 0) => ['Variación de horas', null],
            default => ['Sin variación', null],
        };

        return compact('cambios', 'estado', 'filtro');
    }
}
