<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DotacionInformeAula2027Export
{
    private const FUNCIONES = ['normativa', 'no_normativa', 'directiva', 'otras'];

    public function download(array $grupos, Collection $establecimientos): StreamedResponse
    {
        $libro = new Spreadsheet;
        $this->escribirHoja($libro->getActiveSheet(), 'De funciones a aula', $grupos['a-aula'], $establecimientos, incorporaAula: true);
        $this->escribirHoja($libro->createSheet(), 'Sin asignación en 2027', $grupos['sin-asignacion'], $establecimientos, incorporaAula: false);

        return response()->streamDownload(function () use ($libro): void {
            try {
                (new Xlsx($libro))->save('php://output');
            } finally {
                $libro->disconnectWorksheets();
            }
        }, 'nomina_variacion_aula_2026_2027.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function escribirHoja(Worksheet $hoja, string $titulo, Collection $docentes, Collection $establecimientos, bool $incorporaAula): void
    {
        $hoja->setTitle($titulo);
        $hoja->setShowGridlines(false);
        $hoja->mergeCells('A1:J1')->setCellValue('A1', $titulo.' · Nómina 2026–2027');
        $hoja->mergeCells('A2:J2')->setCellValue('A2', 'Docentes en la selección · '.$docentes->count().'. Una celda de aula vacía indica horas pedagógicas sin informar.');
        $hoja->fromArray([
            'Docente', 'RUT', 'Establecimientos 2026', 'Establecimientos 2027',
            'Horas pedagógicas de aula 2026', 'Horas pedagógicas de aula 2027',
            'Horas de contrato 2026 · Funciones normativas', 'Horas de contrato 2026 · Funciones no normativas',
            'Horas de contrato 2026 · Funciones directivas', 'Horas de contrato 2026 · Otras funciones',
        ], null, 'A3');

        foreach ($docentes->values() as $indice => $docente) {
            $fila = $indice + 4;
            $textos = [
                $docente['nombre'], $docente['rut'],
                $this->nombresEstablecimientos($docente['establecimientos_2026'], $establecimientos),
                $incorporaAula ? $this->nombresEstablecimientos($docente['establecimientos_2027'], $establecimientos) : 'Sin asignación registrada',
            ];
            foreach ($textos as $columna => $texto) {
                $hoja->setCellValueExplicit([$columna + 1, $fila], (string) $texto, DataType::TYPE_STRING);
            }
            $horas = [
                $incorporaAula ? 0 : $docente['aula_2026'],
                $incorporaAula ? $docente['aula_2027'] : 0,
                ...array_map(fn ($funcion) => $docente['funciones_2026'][$funcion] ?? 0, self::FUNCIONES),
            ];
            foreach ($horas as $columna => $cantidad) {
                if ($cantidad !== null) {
                    $hoja->setCellValue([$columna + 5, $fila], (float) $cantidad);
                }
            }
        }
        $ultimaFila = max(4, $docentes->count() + 3);
        if ($docentes->isEmpty()) {
            $hoja->setCellValue('A4', 'No hay docentes para la selección.');
        } else {
            $hoja->setAutoFilter('A3:J'.$ultimaFila);
        }

        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('0B3D91');
        $hoja->getStyle('A3:J3')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B3D91']],
        ]);
        $hoja->getStyle('A3:J'.$ultimaFila)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $hoja->getStyle('E4:J'.$ultimaFila)->getNumberFormat()->setFormatCode('#,##0.00');
        $hoja->getRowDimension(1)->setRowHeight(28);
        $hoja->getRowDimension(3)->setRowHeight(42);
        foreach (['A' => 36, 'B' => 16, 'C' => 48, 'D' => 48, 'E' => 21, 'F' => 21, 'G' => 25, 'H' => 25, 'I' => 25, 'J' => 25] as $columna => $ancho) {
            $hoja->getColumnDimension($columna)->setWidth($ancho);
        }
        $hoja->freezePane('C4');
    }

    private function nombresEstablecimientos(array $ids, Collection $establecimientos): string
    {
        return implode("\n", array_map(function ($id) use ($establecimientos): string {
            $ee = $establecimientos->get($id);

            return $ee ? $ee->nombre_establecimiento.' · RBD '.$ee->rbd : 'Establecimiento sin RBD informado';
        }, $ids));
    }
}
