<?php

namespace App\Exports;

use App\Models\DescuentoCgr;
use App\Services\Remuneraciones\CronogramaDescuentoCgrService;
use App\Services\Remuneraciones\ReemplazoPersonalRutService;
use App\Support\Rut;
use App\Support\StreamingXlsxWriter;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DescuentosCgrEtapaExport
{
    public function __construct(private readonly CronogramaDescuentoCgrService $cronograma) {}

    public function download(string $estado): StreamedResponse
    {
        $etapa = DescuentoCgr::ETAPAS[$estado];
        $nombre = 'descuentos_cgr_'.Str::slug($etapa, '_').'_'.now()->format('Ymd_His').'.xlsx';

        return response()->streamDownload(function () use ($estado, $etapa): void {
            $directorio = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sga-cgr-'.Str::uuid();
            if (! mkdir($directorio, 0700)) {
                throw new RuntimeException('No se pudo preparar el archivo de Descuentos CGR.');
            }

            $ruta = $directorio.DIRECTORY_SEPARATOR.'descuentos.xlsx';
            try {
                $libro = new StreamingXlsxWriter($ruta);
                $this->escribir($libro, $estado, $etapa);
                $libro->close();
                readfile($ruta);
            } finally {
                unset($libro);
                if (is_file($ruta)) {
                    unlink($ruta);
                }
                rmdir($directorio);
            }
        }, $nombre, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function escribir(StreamingXlsxWriter $libro, string $estado, string $etapa): void
    {
        $registros = $libro->addSheet('Registros', [
            'ID registro', 'Etapa', 'RUT', 'Nombre', 'Tipo de funcionario', 'Estamento',
            'Institución de reintegro', 'N.º resolución', 'Fecha resolución', 'Deuda definitiva ($)',
            'Deuda equivalente (UTM)', 'Cuota pactada (UTM)', 'N.º de cuotas', 'Interés anual (%)',
            'Interés mensual (%)', 'Primer mes de descuento', 'Último mes de descuento',
            'Capital calculado ($)', 'Interés calculado ($)', 'Descuento calculado ($)',
            'Saldo final (UTM)', 'Cuotas sin valor UTM', 'Observaciones',
            'Excedente a 11-2026 ($)', 'Abonos desde 12-2026 ($)', 'Excedente pendiente ($)',
        ], [14, 28, 16, 35, 25, 24, 29, 19, 18, 22, 24, 22, 15, 19, 20, 25, 26, 22, 22, 24, 18, 22, 42, 26, 24, 26]);
        $cuotas = $libro->addSheet('Cuotas', [
            'ID registro', 'RUT', 'N.º resolución', 'N.º de cuota', 'Período', 'Valor UTM ($)',
            'Saldo inicial (UTM)', 'Capital (UTM)', 'Saldo final (UTM)', 'Saldo inicial ($)',
            'Capital ($)', 'Interés ($)', 'Descuento ($)', 'Estado del cálculo',
            'Excedente del mes ($)', 'Abono al interés ($)', 'Saldo a favor final ($)', 'Interés nominal de referencia ($)',
        ], [14, 16, 19, 15, 14, 18, 22, 18, 20, 21, 20, 20, 20, 24, 24, 22, 26, 32]);
        $origenes = ReemplazoPersonalRutService::opcionesOrigen();

        foreach (DescuentoCgr::query()->where('estado', $estado)->lazyById() as $descuento) {
            $calculo = $this->cronograma->calcular($descuento);
            $filas = $calculo['filas'];
            $faltantes = count($calculo['utm_faltantes']);
            $totales = $faltantes === count($filas) ? [] : $calculo['totales'];
            $rut = Rut::format($descuento->rut) ?? $descuento->rut;

            $libro->appendRow($registros, [
                $descuento->id, $etapa, $rut, $descuento->nombre,
                $origenes[$descuento->origen_funcionario] ?? 'Sin clasificar',
                $descuento->estamento_funcionario, $descuento->institucion_reintegro,
                $descuento->numero_resolucion, $descuento->fecha_resolucion?->toDateString(),
                $descuento->deuda_definitiva_pesos, (float) $descuento->deuda_equivalente_utm,
                (float) $descuento->cuota_utm, $descuento->numero_cuotas,
                (float) $descuento->tasa_interes_anual, (float) $descuento->tasa_interes_mensual,
                $filas[0]['periodo']->format('Y-m'), $filas[array_key_last($filas)]['periodo']->format('Y-m'),
                $totales['capital_pesos'] ?? null, $totales['interes_pesos'] ?? null,
                $totales['descuento_pesos'] ?? null, $calculo['saldo_final_utm'],
                $faltantes, $descuento->observaciones,
                $calculo['ajuste']['excedente_pesos'], $calculo['ajuste']['abono_pesos'], $calculo['ajuste']['pendiente_pesos'],
            ]);

            foreach ($filas as $fila) {
                $libro->appendRow($cuotas, [
                    $descuento->id, $rut, $descuento->numero_resolucion, $fila['numero'],
                    $fila['periodo']->format('Y-m'), $fila['valor_utm'], $fila['saldo_inicial_utm'],
                    $fila['capital_utm'], $fila['saldo_final_utm'], $fila['saldo_inicial_pesos'],
                    $fila['capital_pesos'], $fila['interes_pesos'], $fila['descuento_pesos'],
                    $fila['pendiente_utm'] ? 'UTM pendiente' : 'Calculado',
                    $fila['pendiente_utm'] ? null : $fila['excedente_pesos'], $fila['abono_pesos'],
                    $fila['saldo_favor_final_pesos'], $fila['interes_nominal_pesos'],
                ]);
            }
        }
    }
}
