<?php

namespace App\Exports;

use App\Models\LaborEsencial;
use App\Support\Rut;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LaboresEsencialesExport
{
    public function descargar(Collection $nomina, int $verano): StreamedResponse
    {
        return response()->streamDownload(function () use ($nomina, $verano): void {
            $libro = new Spreadsheet;
            try {
                $hoja = $libro->getActiveSheet()->setTitle('Labores esenciales');
                $hoja->setShowGridlines(false);
                $hoja->mergeCells('A1:H1')->setCellValue('A1', 'Labores esenciales · Verano '.$verano);
                $hoja->getStyle('A1')->getFont()->setSize(16)->setBold(true)->getColor()->setRGB('0B3D91');
                $hoja->getRowDimension(1)->setRowHeight(30);
                $hoja->fromArray(['Comuna', 'RBD', 'Establecimiento', 'RUT', 'Asistente de la educación', 'Categoría', 'Labor esencial', 'Padrón'], null, 'A3');
                $hoja->getStyle('A3:H3')->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B3D91']],
                ]);
                $hoja->getRowDimension(3)->setRowHeight(24);
                foreach (['A' => 22, 'B' => 12, 'C' => 45, 'D' => 18, 'E' => 42, 'F' => 22, 'G' => 48, 'H' => 15] as $columna => $ancho) {
                    $hoja->getColumnDimension($columna)->setWidth($ancho);
                }
                $fila = 4;
                foreach ($nomina as $registro) {
                    $valores = [
                        $registro->comuna, $registro->rbd, $registro->nombre_establecimiento, Rut::format($registro->rut),
                        $registro->nombre, $registro->categoria, LaborEsencial::LABORES[$registro->labor], $registro->periodoPadron(),
                    ];
                    foreach ($valores as $indice => $valor) {
                        $hoja->setCellValueExplicit([$indice + 1, $fila], (string) $valor, DataType::TYPE_STRING);
                    }
                    $fila++;
                }
                if ($nomina->isNotEmpty()) {
                    $hoja->getStyle('A4:H'.($fila - 1))->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
                }
                $hoja->setAutoFilter('A3:H'.($fila - 1));
                $hoja->freezePane('D4');
                (new Xlsx($libro))->save('php://output');
            } finally {
                $libro->disconnectWorksheets();
            }
        }, 'labores_esenciales_verano_'.$verano.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
