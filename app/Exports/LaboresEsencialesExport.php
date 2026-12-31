<?php

namespace App\Exports;

use App\Models\LaborEsencial;
use App\Models\ReporteLaborEsencial;
use App\Models\User;
use App\Support\Rut;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LaboresEsencialesExport
{
    private const AUDITORIA = ['Registrado por (último envío)', 'Fecha de creación', 'Última modificación'];
    private const ANCHOS_AUDITORIA = [42, 25, 27];

    public function descargar(Collection $nomina, array $filtros, Collection $establecimientos): StreamedResponse
    {
        $verano = $filtros['verano'] ?? null;
        $nombre = $verano ? "labores_esenciales_verano_{$verano}" : 'labores_esenciales_'.($filtros['fecha'] ?? 'vacaciones_verano_2027');

        $autores = User::withTrashed()
            ->whereKey($nomina->pluck('registrado_por')->filter()->unique()->all())
            ->get(['id', 'nombres', 'apellido_paterno', 'apellido_materno'])
            ->pluck('nombre_completo', 'id');

        return response()->streamDownload(function () use ($nomina, $verano, $filtros, $establecimientos, $autores): void {
            $libro = new Spreadsheet;
            try {
                $titulo = $verano ? 'Verano '.$verano : ReporteLaborEsencial::PROCESO;
                $hoja = $libro->getActiveSheet()->setTitle('Labores esenciales');
                $columnas = ['Comuna', 'RBD', 'Establecimiento', 'RUT', 'Asistente de la educación', 'Categoría', 'Labor esencial', 'Padrón'];
                $anchos = [22, 12, 45, 18, 42, 22, 48, 15];
                if (! $verano) {
                    $columnas[] = 'Fecha';
                    $anchos[] = 16;
                }
                $this->encabezado($hoja, 'Labores esenciales · '.$titulo, [...$columnas, ...self::AUDITORIA], [...$anchos, ...self::ANCHOS_AUDITORIA]);
                $fila = 4;
                $dias = ReporteLaborEsencial::dias();
                foreach ($nomina as $registro) {
                    foreach ($verano ? [$registro] : $registro->asignaciones as $persona) {
                        $this->textos($hoja, $fila, [
                            $registro->comuna, $registro->rbd, $registro->nombre_establecimiento, Rut::format($persona->rut),
                            $persona->nombre, $persona->categoria, LaborEsencial::LABORES[$persona->labor],
                            sprintf('%02d/%04d', $persona->periodo_padron % 100, intdiv($persona->periodo_padron, 100)),
                        ]);
                        if (! $verano) {
                            $hoja->setCellValue('I'.$fila, Date::dateTimeToExcel($dias[$registro->fecha]));
                        }
                        $this->auditoria($hoja, $fila, $verano ? 9 : 10, $registro, $autores);
                        $fila++;
                    }
                }
                $this->finalizar($hoja, $fila - 1, $verano ? 'K' : 'L');
                if (! $verano) {
                    if ($fila > 4) {
                        $hoja->getStyle('I4:I'.($fila - 1))->getNumberFormat()->setFormatCode('dd/mm/yyyy');
                    }
                    $this->resumen($libro->createSheet(), $nomina, $filtros, $establecimientos, $autores);
                    $libro->setActiveSheetIndex($fila > 4 ? 0 : 1);
                }
                (new Xlsx($libro))->save('php://output');
            } finally {
                $libro->disconnectWorksheets();
            }
        }, $nombre.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function resumen(Worksheet $hoja, Collection $reportes, array $filtros, Collection $establecimientos, Collection $autores): void
    {
        $hoja->setTitle('Resumen diario');
        $this->encabezado($hoja, ReporteLaborEsencial::PROCESO.' · Resumen diario', [
            'Comuna', 'RBD', 'Establecimiento', 'Fecha', 'Estado', 'Total del día', 'Personas filtradas', 'Último envío',
            ...self::AUDITORIA,
        ], [22, 12, 45, 16, 26, 18, 23, 24, ...self::ANCHOS_AUDITORIA]);
        $porDia = $reportes->keyBy(fn ($reporte) => $reporte->fecha.'-'.$reporte->establecimiento_id);
        $fila = 4;
        foreach (ReporteLaborEsencial::dias() as $clave => $dia) {
            if (isset($filtros['fecha']) && $clave !== $filtros['fecha']) {
                continue;
            }
            foreach ($establecimientos as $ee) {
                $reporte = $porDia->get($clave.'-'.$ee->id);
                if (! $reporte && isset($filtros['labor'])) {
                    continue;
                }
                $this->textos($hoja, $fila, [$ee->comuna, $ee->rbd, $ee->nombre_establecimiento]);
                $hoja->setCellValue('D'.$fila, Date::dateTimeToExcel($dia));
                $hoja->setCellValue('E'.$fila, $reporte ? ($reporte->cantidad ? 'Enviado' : 'Enviado sin personal') : 'Pendiente');
                if ($reporte) {
                    $hoja->setCellValue('F'.$fila, $reporte->cantidad);
                    $hoja->setCellValue('G'.$fila, $reporte->asignaciones->count());
                    if ($envio = $reporte->updated_at ?? $reporte->created_at) {
                        $hoja->setCellValue('H'.$fila, Date::dateTimeToExcel($envio->timezone(config('app.display_timezone'))));
                    }
                    $this->auditoria($hoja, $fila, 9, $reporte, $autores);
                }
                $fila++;
            }
        }
        if ($fila > 4) {
            $hoja->getStyle('D4:D'.($fila - 1))->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $hoja->getStyle('H4:H'.($fila - 1))->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm');
        }
        $this->finalizar($hoja, $fila - 1, 'K');
    }

    private function auditoria(Worksheet $hoja, int $fila, int $columna, LaborEsencial|ReporteLaborEsencial $registro, Collection $autores): void
    {
        if ($nombre = $autores->get($registro->registrado_por)) {
            $hoja->setCellValueExplicit([$columna, $fila], $nombre, DataType::TYPE_STRING);
        }

        $creacion = $registro->created_at;
        $cambio = $registro->updated_at;
        $zona = config('app.display_timezone');
        if ($creacion) {
            $hoja->setCellValue([$columna + 1, $fila], Date::dateTimeToExcel($creacion->timezone($zona)));
        }
        // El primer envío también rellena updated_at. Una segunda revisión puede ocurrir en el mismo segundo.
        if ($cambio && ($registro->revision > 1 || ! $creacion || $cambio->gt($creacion))) {
            $hoja->setCellValue([$columna + 2, $fila], Date::dateTimeToExcel($cambio->timezone($zona)));
        }
    }

    private function encabezado(Worksheet $hoja, string $titulo, array $columnas, array $anchos): void
    {
        $ultima = chr(64 + count($columnas));
        $hoja->setShowGridlines(false);
        $hoja->mergeCells('A1:'.$ultima.'1')->setCellValue('A1', $titulo);
        $hoja->getStyle('A1')->getFont()->setSize(16)->setBold(true)->getColor()->setRGB('0B3D91');
        $hoja->getRowDimension(1)->setRowHeight(30);
        $hoja->fromArray($columnas, null, 'A3');
        $hoja->getStyle('A3:'.$ultima.'3')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B3D91']],
        ]);
        $hoja->getRowDimension(3)->setRowHeight(24);
        foreach ($anchos as $indice => $ancho) {
            $hoja->getColumnDimension(chr(65 + $indice))->setWidth($ancho);
        }
    }

    private function textos(Worksheet $hoja, int $fila, array $valores): void
    {
        foreach ($valores as $indice => $valor) {
            $hoja->setCellValueExplicit([$indice + 1, $fila], (string) $valor, DataType::TYPE_STRING);
        }
    }

    private function finalizar(Worksheet $hoja, int $ultimaFila, string $columna): void
    {
        if ($ultimaFila >= 4) {
            $hoja->getStyle('A4:'.$columna.$ultimaFila)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            $hoja->getStyle(chr(ord($columna) - 1).'4:'.$columna.$ultimaFila)->getNumberFormat()->setFormatCode('dd/mm/yyyy hh:mm:ss');
        }
        $hoja->setAutoFilter('A3:'.$columna.$ultimaFila);
        $hoja->freezePane('D4');
    }
}
