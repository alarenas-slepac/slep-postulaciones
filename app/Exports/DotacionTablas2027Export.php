<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DotacionTablas2027Export
{
    public function supresiones(Collection $filas): StreamedResponse
    {
        return $this->descargar('Tabla 3', 'Detalle de ajustes de la dotación docente en cada RBD',
            ['RBD', 'Nombre del EE', 'Función del o la docente', 'Tramo docente', 'Tipo de acción', 'N° de horas a suprimir',
                'Horas totales 2027', 'Fundamentación técnico-pedagógica y normativa'],
            [11, 28, 23, 15, 19, 16, 16, 78], $filas, 'tabla_3_supresiones_titulares_2027.xlsx');
    }

    public function destinaciones(Collection $filas): StreamedResponse
    {
        return $this->descargar('Tabla 6', 'Detalle de las destinaciones de docentes y asistentes proyectadas para 2027',
            ['Nombre funcionario', 'Estamento', 'Establecimiento de origen (RBD y comuna)', 'Establecimiento de destinación (RBD y comuna)',
                'Horas totales 2027', 'Fundamentación'],
            [30, 23, 38, 38, 16, 76], $filas, 'tabla_6_destinaciones_2027.xlsx');
    }

    private function descargar(string $tabla, string $titulo, array $columnas, array $anchos, Collection $filas, string $archivo): StreamedResponse
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet()->setTitle($tabla);
        $fin = Coordinate::stringFromColumnIndex(count($columnas));
        $hoja->mergeCells("A1:{$fin}1")->setCellValue('A1', $tabla.'. '.$titulo);
        $hoja->getStyle('A1')->getFont()->setBold(true)->setItalic(true)->setSize(13);
        $hoja->getRowDimension(1)->setRowHeight(27);
        $hoja->fromArray($columnas, null, 'A2');
        $hoja->getStyle("A2:{$fin}2")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4472C4']],
        ]);
        $hoja->getRowDimension(2)->setRowHeight(42);
        foreach ($anchos as $indice => $ancho) {
            $hoja->getColumnDimension(Coordinate::stringFromColumnIndex($indice + 1))->setWidth($ancho);
        }
        $numero = 2;
        foreach ($filas as $fila) {
            $numero++;
            foreach ($fila as $i => $valor) {
                if ($valor !== null) {
                    $tipo = is_int($valor) || is_float($valor) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING;
                    $hoja->setCellValueExplicit([$i + 1, $numero], $valor, $tipo);
                }
            }
        }
        if ($filas->isEmpty()) {
            $hoja->setCellValue('A3', 'Sin registros para la selección.');
        } else {
            $hoja->setAutoFilter("A2:{$fin}{$numero}");
        }
        $hoja->getStyle("A2:{$fin}{$numero}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $hoja->getStyle("A2:{$fin}{$numero}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('ADB5BD');
        $hoja->freezePane('A3')->setShowGridlines(false);
        $hoja->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 2);

        return response()->streamDownload(function () use ($libro): void {
            try {
                (new Xlsx($libro))->save('php://output');
            } finally {
                $libro->disconnectWorksheets();
            }
        }, $archivo, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
