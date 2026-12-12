<?php

namespace App\Exports;

use App\Support\DotacionPal2027;
use App\Support\DotacionPalCursos2027;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DotacionHojasPal2027Export
{
    public function __construct(private DotacionPal2027 $pal, private DotacionPal2027Export $plantilla) {}

    public function docentes(Collection $establecimientos): StreamedResponse
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet()->setTitle('Info Funcionario (DOCENTE)');
        $this->encabezadosDocentes($hoja);
        $tablas = $this->plantilla->tablas();
        $rangos = [];
        foreach (['65/35' => ['U', 'W'], '60/40' => ['X', 'Z']] as $proporcion => [$inicio, $fin]) {
            $i = 0;
            foreach ($tablas[$proporcion] as $aula => $valores) {
                $hoja->fromArray([(float) $aula, $valores['lectivas'], $valores['no_lectivas']], null, $inicio.(++$i), true);
            }
            $rangos[$proporcion] = '$'.$inicio.'$1:$'.$fin.'$'.$i;
        }
        foreach (range('U', 'Z') as $columna) {
            $hoja->getColumnDimension($columna)->setVisible(false);
        }
        $numero = 2;
        foreach ($establecimientos->sortBy('rbd') as $ee) {
            $reporte = $this->pal->construir($ee, $this->pal->datos($ee), $tablas);
            foreach ($reporte['docentes'] as $fila) {
                $numero++;
                foreach (range('A', 'S') as $columna) {
                    $valor = $fila[$columna] ?? null;
                    if ($valor !== null) {
                        $tipo = in_array($columna, ['K', 'L', 'P', 'Q', 'R'], true) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING;
                        $hoja->setCellValueExplicit($columna.$numero, $valor, $tipo);
                    }
                }
                // Mismas búsquedas exactas que el PAL, con referencias locales para que la hoja sea autónoma.
                $aula = "SUM(K{$numero}:L{$numero})";
                foreach (['N' => 2, 'O' => 3] as $columna => $indice) {
                    $hoja->setCellValue($columna.$numero, sprintf('=IF(%1$s>0,IF(M%2$d="65/35",VLOOKUP(%1$s,%3$s,%5$d,FALSE),VLOOKUP(%1$s,%4$s,%5$d,FALSE)),0)',
                        $aula, $numero, $rangos['65/35'], $rangos['60/40'], $indice));
                }
                $hoja->setCellValue('J'.$numero, "=SUM(N{$numero}:R{$numero})");
            }
        }
        if ($numero > 2) {
            $hoja->setAutoFilter('A2:S'.$numero);
            $hoja->getStyle('A3:S'.$numero)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            foreach (['J', 'N', 'O'] as $columna) {
                $hoja->getStyle($columna.'3:'.$columna.$numero)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E7E6E6');
            }
        } else {
            $hoja->mergeCells('A3:S3')->setCellValue('A3', 'Sin filas docentes para la selección.');
        }
        $hoja->freezePane('D3');
        $hoja->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A3)
            ->setFitToWidth(1)->setFitToHeight(0)->setPrintArea('A1:S'.max(3, $numero))->setRowsToRepeatAtTopByStartAndEnd(1, 2);

        return $this->descargar($libro, 'info_funcionario_docente_2027.xlsx');
    }

    public function establecimientos(Collection $establecimientos): StreamedResponse
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet()->setTitle('Info Establecimiento');
        $hoja->mergeCells('C1:E1')->setCellValue('C1', 'CANTIDAD DE CURSOS Y ESTUDIANTES POR NIVEL PROYECTADOS');
        $hoja->mergeCells('F1:G1')->setCellValue('F1', 'HRS. PLAN DE ESTUDIO');
        $hoja->fromArray(['Nombre EE', 'RBD', 'Nivel', 'Matrícula por Nivel 2027', 'Cursos por Nivel 2027',
            'Hrs Plan de Estudio/semana', 'Hrs Total Plan Estudio', 'Total Horas Docentes'], null, 'A2');
        foreach (['A1:H1' => '5B9BD5', 'A2:H2' => 'DDEBF7'] as $rango => $color) {
            $hoja->getStyle($rango)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
        }
        $hoja->getStyle('A1:H2')->getFont()->setBold(true);
        $hoja->getStyle('A1:H2')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $hoja->getRowDimension(1)->setRowHeight(32);
        $hoja->getRowDimension(2)->setRowHeight(38);
        foreach ([38, 12, 55, 20, 18, 20, 18, 18] as $i => $ancho) {
            $hoja->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($ancho);
        }
        $cursos = new DotacionPalCursos2027;
        $numero = 2;
        foreach ($establecimientos->sortBy('rbd') as $ee) {
            $filas = $cursos->construir($ee, $this->pal->datos($ee))['filas'];
            if ($filas === []) {
                $filas[] = ['A' => $ee->nombre_establecimiento, 'B' => (string) $ee->rbd,
                    'C' => 'Sin cursos con matrícula registrados para 2027', 'D' => 0, 'E' => 0, 'H' => 0];
            }
            foreach ($filas as $fila) {
                $numero++;
                foreach (['A', 'B', 'C', 'D', 'E', 'F', 'H'] as $columna) {
                    if (isset($fila[$columna])) {
                        $tipo = in_array($columna, ['A', 'B', 'C'], true) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC;
                        $hoja->setCellValueExplicit($columna.$numero, $fila[$columna], $tipo);
                    }
                }
                $hoja->setCellValue('G'.$numero, "=E{$numero}*F{$numero}");
            }
        }
        if ($numero > 2) {
            $hoja->setAutoFilter('A2:H'.$numero);
            $hoja->getStyle('A3:H'.$numero)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        } else {
            $hoja->mergeCells('A3:H3')->setCellValue('A3', 'Sin establecimientos para la selección.');
        }
        $hoja->freezePane('D3');
        $hoja->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 2);

        return $this->descargar($libro, 'info_establecimiento_2027.xlsx');
    }

    private function descargar(Spreadsheet $libro, string $archivo): StreamedResponse
    {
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

    private function encabezadosDocentes(Worksheet $hoja): void
    {
        $hoja->mergeCells('A1:I1')->setCellValue('A1', 'IDENTIFICACIÓN');
        $hoja->mergeCells('J1:R1')->setCellValue('J1', 'DATOS CONTRACTUALES');
        $hoja->fromArray(['RUT Funcionario/a', 'Establecimiento', 'RBD', 'Nivel', 'Estamento', 'Cargo', 'Función', 'Calidad contrato', 'Art 69 Ley',
            "Total hrs contrato\n[cronológicas]\n(automático - No modificar)", "Hrs lectivas BÁSICA\n[pedagógicas]\n(según plan de estudio)",
            "Hrs lectivas MEDIA\n[pedagógicas]\n(según plan de estudio)", "Proporción HA\n(Lectiva - No lectiva)",
            "Horas lectivas\n[cronológicas Bás. y Med.]\n(automático - No modificar)", "Total hrs NO lectivas\n[cronológicas Bás. y Med.]\n(automático - No modificar)",
            "Hrs PIE\n[cronológicas]", "Hrs SEP\n[cronológicas]", 'Otras funciones NO lectivas', 'Observaciones'], null, 'A2');
        foreach (['A1:I1' => '92D050', 'A2:I2' => 'C6EFCE', 'J1:R1' => '159ACC', 'J2:S2' => 'DDEBF7'] as $rango => $color) {
            $hoja->getStyle($rango)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
        }
        $hoja->getStyle('A1:S2')->getFont()->setBold(true);
        $hoja->getStyle('A1:S2')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $hoja->getRowDimension(1)->setRowHeight(23);
        $hoja->getRowDimension(2)->setRowHeight(70);
        foreach ([18, 36, 10, 23, 22, 25, 28, 17, 13, 22, 19, 19, 18, 23, 23, 15, 15, 18, 82] as $indice => $ancho) {
            $hoja->getColumnDimension(Coordinate::stringFromColumnIndex($indice + 1))->setWidth($ancho);
        }
    }
}
