<?php

namespace App\Exports;

use App\Support\DotacionInformeFunciones;
use App\Support\DotacionLecturaCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DotacionNominaFuncionesNormativas2027Export
{
    public function __construct(private readonly DotacionInformeFunciones $informe) {}

    public function download(Builder $establecimientos): StreamedResponse
    {
        @set_time_limit(240);
        $libro = new Spreadsheet;
        $libro->getProperties()->setCreator('SGA SLEP Andalién Costa')->setTitle('Funciones normativas 2027');
        $hoja = $libro->getActiveSheet()->setTitle('Funciones normativas 2027');
        $hoja->fromArray(['RUT', 'Nombre completo', 'RBD', 'Establecimiento', 'Función', 'Horas', 'Estamento']);
        $hoja->getStyle('A1:G1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $hoja->getStyle('A1:G1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('0B3D91');
        $hoja->getRowDimension(1)->setRowHeight(26);
        foreach (['A' => 18, 'B' => 44, 'C' => 12, 'D' => 48, 'E' => 44, 'F' => 13, 'G' => 18] as $columna => $ancho) {
            $hoja->getColumnDimension($columna)->setWidth($ancho);
        }

        $linea = 1;
        foreach ((clone $establecimientos)->lazy(10) as $establecimiento) {
            try {
                $filas = DotacionLecturaCache::ejecutar(fn () => $this->informe->nominaFuncionesNormativas2027($establecimiento));
            } catch (\Throwable $exception) {
                $libro->disconnectWorksheets();
                report($exception);
                throw ValidationException::withMessages([
                    'export_funciones_normativas' => 'No se pudo generar la nómina. Revise la dotación del RBD '.$establecimiento->rbd.' y vuelva a descargar.',
                ]);
            }
            foreach ($filas as $fila) {
                $linea++;
                foreach (['rut', 'nombre', 'rbd', 'establecimiento', 'funcion'] as $indice => $campo) {
                    $hoja->setCellValueExplicit([$indice + 1, $linea], $fila[$campo], DataType::TYPE_STRING);
                }
                $hoja->setCellValueExplicit('F'.$linea, $fila['horas'], DataType::TYPE_NUMERIC);
                $hoja->setCellValueExplicit('G'.$linea, $fila['estamento'], DataType::TYPE_STRING);
                if ($linea % 2 === 0) {
                    $hoja->getStyle('A'.$linea.':G'.$linea)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F0F6FF');
                }
            }
        }
        if ($linea > 1) {
            $hoja->getStyle('F2:F'.$linea)->getNumberFormat()->setFormatCode('#,##0.00');
        }
        $hoja->getStyle('A1:G'.$linea)->getAlignment()->setWrapText(true)->setVertical('center');
        $hoja->setAutoFilter('A1:G'.$linea);
        $hoja->freezePane('A2');

        return response()->streamDownload(function () use ($libro): void {
            try {
                (new Xlsx($libro))->save('php://output');
            } finally {
                $libro->disconnectWorksheets();
            }
        }, 'nomina_funciones_normativas_2027.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
