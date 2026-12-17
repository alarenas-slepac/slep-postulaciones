<?php

namespace App\Exports;

use App\Services\Dotacion\DotacionInformeContratasVacantes2027 as Informe;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DotacionInformeContratasVacantes2027Export
{
    public function download(array $informe, Collection $establecimientos, array $filtros): StreamedResponse
    {
        $establecimiento = isset($filtros['establecimiento_id'])
            ? $this->nombreEstablecimiento($establecimientos, $filtros['establecimiento_id'])
            : null;
        $seleccion = collect([$filtros['comuna'] ?? null, $establecimiento])->filter()->implode(' · ');
        $alcance = 'Selección · '.($seleccion ?: 'Todos los establecimientos');
        $libro = new Spreadsheet;
        $this->escribirHoja($libro->getActiveSheet(), 'Resumen', $alcance, [
            'Bloque' => 26, 'Sección' => 31, 'Indicador' => 41, 'Cantidad' => 12, 'Unidad' => 14, 'Horas' => 14,
        ], $this->resumen($informe), 'Concurso corresponde a Nueva contratación 2027. Un cupo con cobertura mixta puede aparecer en varias categorías. A renovar descuenta los reemplazos activos.');
        $this->escribirHoja($libro->createSheet(), 'Vacantes', $alcance, [
            'Cupo' => 12, 'Establecimiento' => 38, 'RBD' => 12, 'Bloque' => 25, 'Título' => 35, 'Horas del cupo' => 15,
        ] + $this->columnasHoras(Informe::COBERTURAS) + [
            'Horas sobre lo requerido' => 18, 'Docentes asignados' => 70,
        ], $this->vacantes($informe, $establecimientos));
        $this->escribirHoja($libro->createSheet(), 'Docentes', $alcance, [
            'Docente' => 37, 'RUT' => 15, 'Establecimiento de origen' => 36, 'RBD' => 12, 'Bloque' => 25, 'Horas con ajuste' => 16,
        ] + $this->columnasHoras(Informe::DECISIONES) + [
            'Destinaciones registradas' => 18, 'Horas registradas de destinación' => 20, 'Destinos y observaciones' => 76,
            'Fecha de antigüedad' => 20, 'Tramo' => 24,
        ], $this->docentes($informe, $establecimientos));

        return response()->streamDownload(function () use ($libro): void {
            try {
                (new Xlsx($libro))->save('php://output');
            } finally {
                $libro->disconnectWorksheets();
            }
        }, 'informe_contratas_y_vacantes_2027.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function resumen(array $informe): iterable
    {
        foreach (DotacionDisposicionDatos::BLOQUES as $bloque => $nombre) {
            $vacantes = $informe[$bloque]['vacantes'];
            foreach (['horas' => 'Total de cupos y horas'] + Informe::COBERTURAS as $tipo => $indicador) {
                $totales = $vacantes['resumen'][$tipo];
                yield [$nombre, 'Vacantes', $indicador, $totales['cantidad'], 'Cupos', $totales['horas']];
            }
            yield [$nombre, 'Vacantes', 'Horas registradas sobre lo requerido', null, null, $vacantes['exceso']];

            $docentes = $informe[$bloque]['docentes'];
            foreach (['horas' => 'Total de docentes y horas con ajuste'] + Informe::DECISIONES as $tipo => $indicador) {
                $totales = $docentes['resumen'][$tipo];
                yield [$nombre, 'Docentes a Suprimir', $indicador, $totales['cantidad'], 'Docentes', $totales['horas']];
            }
            $destinos = $docentes['destinaciones'];
            yield [$nombre, 'Docentes a Suprimir', 'Destinaciones registradas', $destinos->count(), 'Registros', (float) $destinos->sum('horas')];
        }
    }

    private function vacantes(array $informe, Collection $establecimientos): iterable
    {
        foreach (DotacionDisposicionDatos::BLOQUES as $bloque => $nombre) {
            foreach ($informe[$bloque]['vacantes']['filas'] as $cupo) {
                $asignados = $cupo['extensiones']->map(fn ($extension) => ($extension['nombre'] ?? 'Docente con extensión')
                    .' · '.$this->horas($extension['horas']).' de extensión')
                    ->concat($cupo['destinos']->map(fn ($destino) => ($destino->antecedente['nombre'] ?? 'Docente destinado')
                        .' · '.$this->horas($destino->horas).' desde '.$this->nombreEstablecimiento($establecimientos, $destino->origen_id)));
                yield [
                    $cupo['id'], $this->nombreEstablecimiento($establecimientos, $cupo['establecimiento_id']),
                    $establecimientos->get($cupo['establecimiento_id'])?->rbd, $nombre, $cupo['titulo'], $cupo['horas'],
                    ...array_map(fn ($tipo) => $cupo[$tipo], array_keys(Informe::COBERTURAS)),
                    $cupo['exceso'], $asignados->implode("\n"),
                ];
            }
        }
    }

    private function docentes(array $informe, Collection $establecimientos): iterable
    {
        foreach (DotacionDisposicionDatos::BLOQUES as $bloque => $nombre) {
            foreach ($informe[$bloque]['docentes']['filas'] as $docente) {
                $destinos = $docente['propuestas']->map(fn ($propuesta) => $propuesta['nombre'].' · '.($propuesta['horas'] === null
                    ? 'Horas por definir' : $this->horas($propuesta['horas']).' propuestas'))
                    ->concat($docente['destinos']->map(fn ($destino) => $this->nombreEstablecimiento($establecimientos, $destino->destino_id)
                        .' · '.$this->horas($destino->horas).' registradas'.($destino->observacion ? ' · '.$destino->observacion : '')));
                yield [
                    $docente['nombre'], $docente['rut'], $docente['establecimiento'],
                    $establecimientos->get($docente['establecimiento_id'])?->rbd, $nombre, $docente['horas'],
                    ...array_map(fn ($tipo) => $docente[$tipo], array_keys(Informe::DECISIONES)),
                    $docente['destinos']->count(), (float) $docente['destinos']->sum('horas'), $destinos->implode("\n"),
                    $this->fechaExcel($docente['fecha_antiguedad'] ?? null), $docente['tramo'] ?? null,
                ];
            }
        }
    }

    private function escribirHoja(Worksheet $hoja, string $titulo, string $alcance, array $columnas, iterable $filas, string $nota = ''): void
    {
        $ultimaColumna = Coordinate::stringFromColumnIndex(count($columnas));
        $hoja->setTitle($titulo);
        $hoja->setShowGridlines(false);
        $hoja->mergeCells('A1:'.$ultimaColumna.'1')->setCellValue('A1', $titulo.' · Contratas y vacantes 2027');
        $hoja->mergeCells('A2:'.$ultimaColumna.'2')->setCellValueExplicit('A2', $alcance, DataType::TYPE_STRING);
        if ($nota !== '') {
            $hoja->mergeCells('A3:'.$ultimaColumna.'3')->setCellValue('A3', $nota);
            $hoja->getStyle('A3')->getAlignment()->setWrapText(true);
            $hoja->getRowDimension(3)->setRowHeight(30);
        }
        $hoja->fromArray(array_keys($columnas), null, 'A4');

        $fila = 5;
        foreach ($filas as $valores) {
            foreach ($valores as $indice => $valor) {
                if (is_string($valor)) {
                    $hoja->setCellValueExplicit([$indice + 1, $fila], $valor, DataType::TYPE_STRING);
                } elseif ($valor !== null) {
                    $hoja->setCellValue([$indice + 1, $fila], $valor);
                }
            }
            $fila++;
        }
        if ($fila === 5) {
            $hoja->setCellValue('A5', 'No hay registros para la selección.');
        } else {
            $hoja->setAutoFilter('A4:'.$ultimaColumna.($fila - 1));
        }
        $ultimaFila = max(5, $fila - 1);
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB('0B3D91');
        $hoja->getStyle('A4:'.$ultimaColumna.'4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0B3D91']],
        ]);
        $hoja->getStyle('A4:'.$ultimaColumna.$ultimaFila)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $hoja->getRowDimension(1)->setRowHeight(28);
        $hoja->getRowDimension(4)->setRowHeight(42);
        $indice = 1;
        foreach ($columnas as $columna => $ancho) {
            $letra = Coordinate::stringFromColumnIndex($indice++);
            $hoja->getColumnDimension($letra)->setWidth($ancho);
            if (str_starts_with($columna, 'Horas')) {
                $hoja->getStyle($letra.'5:'.$letra.$ultimaFila)->getNumberFormat()->setFormatCode('#,##0.00');
            } elseif ($columna === 'Fecha de antigüedad') {
                $hoja->getStyle($letra.'5:'.$letra.$ultimaFila)->getNumberFormat()->setFormatCode('dd-mm-yyyy');
            }
        }
        $hoja->freezePane('C5');
    }

    private function fechaExcel(?string $valor): float|string|null
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $fecha = \DateTimeImmutable::createFromFormat('!Y-m-d', $valor);

        return $fecha && $fecha->format('Y-m-d') === $valor ? Date::PHPToExcel($fecha) : $valor;
    }

    private function columnasHoras(array $indicadores): array
    {
        return array_fill_keys(array_map(fn ($indicador) => 'Horas · '.$indicador, array_values($indicadores)), 21);
    }

    private function nombreEstablecimiento(Collection $establecimientos, int|string $id): string
    {
        return $establecimientos->get($id)?->nombre_establecimiento ?? 'Establecimiento no disponible';
    }

    private function horas(mixed $horas): string
    {
        return DotacionEstablecimientoCalculator::formatHoras($horas).' h';
    }
}
