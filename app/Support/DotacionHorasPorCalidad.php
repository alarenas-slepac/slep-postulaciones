<?php

namespace App\Support;

class DotacionHorasPorCalidad
{
    private const CALIDADES = ['titular' => 0.0, 'contrata' => 0.0, 'otras' => 0.0];

    public static function jornada(array $docente): array
    {
        $consideradas = self::horas($docente['horas_contrato'] ?? 0);
        $excluidas = data_get($docente, 'exclusion_docente.motivo') === 'proceso_bir' ? 0.0
            : self::horas($docente['horas_excluidas'] ?? data_get($docente, 'exclusion_docente.horas', 0));
        $base = self::horas($docente['horas_contrato_base'] ?? ($consideradas + $excluidas));
        $titular = min($base, self::horas($docente['horas_planta'] ?? 0));
        $contrata = min(self::horas($base - $titular), self::horas($docente['horas_contrata'] ?? 0));
        $original = ['titular' => $titular, 'contrata' => $contrata, 'otras' => self::horas($base - $titular - $contrata)];
        $reservas = self::imputacionesFijas($docente);
        $sinReservas = self::restar($original, $reservas);

        // Una reserva con origen registrado ya ocupa su calidad contractual.
        // La situación usa primero la parte libre de planta y luego la de contrata.
        $excluidas = min($excluidas, self::horas($base - $consideradas));
        $situacion = self::imputar($sinReservas, $excluidas);
        $exceso = self::imputar(self::restar($original, $sinReservas), self::horas($excluidas - array_sum($situacion)));
        foreach ($situacion as $calidad => $horas) {
            $situacion[$calidad] = self::horas($horas + $exceso[$calidad]);
        }

        return [
            'original' => $original,
            'situacion' => $situacion,
            'consideradas' => self::imputar(self::restar($original, $situacion), $consideradas),
            'imputaciones_fijas' => $reservas,
        ];
    }

    public static function imputar(array $saldo, float $horas, ?string $origen = null): array
    {
        $horas = self::horas($horas);
        $resultado = self::CALIDADES;
        foreach ($resultado as $calidad => $_) {
            if ($origen !== null && $calidad !== $origen) {
                continue;
            }
            $resultado[$calidad] = min($saldo[$calidad], $horas);
            $horas = self::horas($horas - $resultado[$calidad]);
        }

        return $resultado;
    }

    public static function saldos(array $jornada, float $asignadas): array
    {
        $libres = self::restar($jornada['consideradas'], $jornada['imputaciones_fijas']);
        $ordinarias = self::horas($asignadas - array_sum($jornada['imputaciones_fijas']));

        return self::restar($libres, self::imputar($libres, $ordinarias));
    }

    public static function restar(array $saldo, array $usadas): array
    {
        foreach ($saldo as $calidad => $horas) {
            $saldo[$calidad] = self::horas($horas - $usadas[$calidad]);
        }

        return $saldo;
    }

    public static function origen(object|array $asignacion): ?string
    {
        if (DotacionReservaNoNormativa::esVinculacionTitularParvularia($asignacion)) {
            return 'titular';
        }

        return data_get($asignacion, 'tipo_asignacion') === 'reserva_no_normativa'
            ? match (data_get($asignacion, 'subtipo_asignacion')) {
                'titular' => 'titular',
                'contrata' => 'contrata',
                default => null,
            } : null;
    }

    private static function imputacionesFijas(array $docente): array
    {
        $horas = self::CALIDADES;
        foreach ($docente['asignaciones'] ?? [] as $asignacion) {
            $origen = self::origen($asignacion);
            if ($origen !== null && DotacionAsignacionCalculator::esAsignacionDocenteReal($asignacion)) {
                $horas[$origen] = self::horas($horas[$origen] + (float) data_get($asignacion, 'horas_contrato', 0));
            }
        }

        return $horas;
    }

    private static function horas(float|int|string|null $valor): float
    {
        return max(0.0, round((float) $valor, 2));
    }
}
