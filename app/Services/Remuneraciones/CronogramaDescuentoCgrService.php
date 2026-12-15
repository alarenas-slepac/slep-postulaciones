<?php

namespace App\Services\Remuneraciones;

use App\Models\DescuentoCgr;
use App\Models\UtmValor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class CronogramaDescuentoCgrService
{
    public function ajustesParaListado(Collection $descuentos): array
    {
        $anteriores = $descuentos->filter(fn (DescuentoCgr $registro) =>
            $registro->estadoActual() !== 'cerrado'
            && $registro->fecha_primer_descuento->format('Y-m') < DescuentoCgr::INTERES_NOMINAL_DESDE);
        if ($anteriores->isEmpty()) {
            return [];
        }

        // Los intereses nominales posteriores al corte no dependen del valor de la UTM.
        $valores = $this->valoresUtm($anteriores->min('fecha_primer_descuento')->year, (int) substr(DescuentoCgr::INTERES_NOMINAL_DESDE, 0, 4));
        $ajustes = [];
        foreach ($anteriores as $registro) {
            $ajustes[$registro->id] = $this->calcularConValores($registro, $valores)['ajuste'];
        }

        return $ajustes;
    }

    private function valoresUtm(int $primerAnio, int $ultimoAnio): Collection
    {
        return UtmValor::query()->whereBetween('anio', [$primerAnio, $ultimoAnio])
            ->get(['anio', 'mes', 'valor'])
            ->keyBy(fn (UtmValor $utm) => sprintf('%04d-%02d', $utm->anio, $utm->mes));
    }

    public function calcular(DescuentoCgr $descuento): array
    {
        $inicio = CarbonImmutable::parse($descuento->fecha_primer_descuento)->startOfMonth();
        $fin = $inicio->addMonthsNoOverflow(max(0, $descuento->numero_cuotas - 1));

        return $this->calcularConValores($descuento, $this->valoresUtm($inicio->year, $fin->year));
    }

    private function calcularConValores(DescuentoCgr $descuento, Collection $utmPorPeriodo): array
    {
        $inicio = CarbonImmutable::parse($descuento->fecha_primer_descuento)->startOfMonth();
        $numeroCuotas = max(1, (int) $descuento->numero_cuotas);

        $saldoUtm = round((float) $descuento->deuda_equivalente_utm, 4);
        $cuotaUtm = round((float) $descuento->cuota_utm, 4);
        $tasaMensual = (float) $descuento->tasa_interes_mensual / 100;
        $desdeNominal = $descuento->inicioInteresNominal();
        $excedente = 0;
        $saldoFavor = 0;
        $abonoDiciembre = null;
        $usaNominal = $descuento->usaInteresNominal();
        $filas = [];
        $totales = ['capital_pesos' => 0.0, 'interes_pesos' => 0.0, 'descuento_pesos' => 0.0];

        for ($indice = 0; $indice < $numeroCuotas; $indice++) {
            $periodo = $inicio->addMonthsNoOverflow($indice);
            $saldoInicialUtm = $saldoUtm;
            $capitalUtm = round(min($cuotaUtm, $saldoInicialUtm), 4);
            $saldoUtm = round(max(0, $saldoInicialUtm - $capitalUtm), 4);
            $mes = $periodo->format('Y-m');
            $utm = $utmPorPeriodo->get($mes);
            $valorUtm = $utm ? (float) $utm->valor : null;

            $esAnterior = $desdeNominal !== null && $mes < $desdeNominal;
            $esNominal = $usaNominal && ! $esAnterior;
            $decimalesPesos = $esNominal ? 0 : 6;
            $saldoInicialPesos = $valorUtm === null ? null : round($saldoInicialUtm * $valorUtm, $decimalesPesos);
            $capitalPesos = $valorUtm === null ? null : round($capitalUtm * $valorUtm, $decimalesPesos);
            // Dictamen CGR 22.963/2019. Incluye la cuota en curso en el saldo nominal.
            $saldoNominal = $descuento->deuda_definitiva_pesos * ($numeroCuotas - $indice) / $numeroCuotas;
            $interesNominal = round($saldoNominal * $tasaMensual);
            $excedenteCuota = 0;
            $abono = 0;
            $saldoFavorInicial = $saldoFavor;
            if ($esNominal) {
                // El abono se programa contra el interés, aun si falta la UTM para calcular el capital.
                $abono = min($saldoFavor, (int) $interesNominal);
                $interesPesos = $interesNominal - $abono;
                $saldoFavor -= $abono;
                if ($mes === $desdeNominal) {
                    $abonoDiciembre = $abono;
                }
            } else {
                // Se conserva el cobro original. Solo se comparan intereses en pesos enteros.
                $interesPesos = $saldoInicialPesos === null ? null : round($saldoInicialPesos * $tasaMensual, 6);
                if ($esAnterior && $interesPesos !== null) {
                    $excedenteCuota = max(0, (int) round($interesPesos) - (int) $interesNominal);
                    $excedente += $excedenteCuota;
                    $saldoFavor += $excedenteCuota;
                }
            }
            $descuentoPesos = $capitalPesos === null ? null : round($capitalPesos + $interesPesos, $decimalesPesos);

            if ($capitalPesos !== null) {
                $totales['capital_pesos'] += $capitalPesos;
                $totales['interes_pesos'] += $interesPesos;
                $totales['descuento_pesos'] += $descuentoPesos;
            }

            $filas[] = [
                'numero' => $indice + 1,
                'periodo' => $periodo,
                'valor_utm' => $valorUtm,
                'saldo_inicial_utm' => $saldoInicialUtm,
                'capital_utm' => $capitalUtm,
                'saldo_final_utm' => $saldoUtm,
                'saldo_inicial_pesos' => $saldoInicialPesos,
                'capital_pesos' => $capitalPesos,
                'interes_pesos' => $interesPesos,
                'es_nominal' => $esNominal,
                'interes_nominal_pesos' => $usaNominal ? $interesNominal : null,
                'excedente_pesos' => $excedenteCuota,
                'saldo_favor_inicial_pesos' => $saldoFavorInicial,
                'abono_pesos' => $abono,
                'saldo_favor_final_pesos' => $saldoFavor,
                'descuento_pesos' => $descuentoPesos,
                'pendiente_utm' => $valorUtm === null,
            ];
        }

        return [
            'filas' => $filas,
            'totales' => array_map(fn (float $valor) => round($valor, 6), $totales),
            'ajuste' => [
                'excedente_pesos' => $excedente,
                'abono_pesos' => $excedente - $saldoFavor,
                'abono_diciembre_pesos' => $abonoDiciembre,
                'pendiente_pesos' => $saldoFavor,
            ],
            'saldo_final_utm' => $saldoUtm,
            'utm_faltantes' => collect($filas)
                ->where('pendiente_utm', true)
                ->pluck('periodo')
                ->map(fn (CarbonImmutable $periodo) => $periodo->format('m-Y'))
                ->values()
                ->all(),
        ];
    }
}
