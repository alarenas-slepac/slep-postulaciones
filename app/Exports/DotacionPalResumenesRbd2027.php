<?php

namespace App\Exports;

use App\Support\DotacionDocenteAcumulado;
use App\Support\DotacionDocenteProporcional;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionPal2027;
use App\Support\DotacionPalFilas2027;
use DOMDocument;
use Illuminate\Support\Str;
use XMLWriter;

class DotacionPalResumenesRbd2027
{
    private array $establecimientos = [];
    private array $ofertas = [];
    private DotacionDocenteAcumulado $subvenciones;
    private DotacionPalFilas2027 $filasPal;
    private array $estilos;

    public function __construct(private readonly array $tablas, DOMDocument $styles)
    {
        $this->subvenciones = new DotacionDocenteAcumulado;
        $this->filasPal = new DotacionPalFilas2027;
        $this->estilos = $this->crearEstilos($styles);
    }

    /** Los demás RBD aportan al denominador territorial incluso en la descarga individual. */
    public function agregar(array $reporte, bool $mostrar = true): void
    {
        $rbd = (int) ($reporte['rbd'] ?? $reporte['cursos'][0]['B'] ?? $reporte['docentes'][0]['C'] ?? 0);
        if ($rbd <= 0) { return; }
        if ($mostrar) {
            $this->establecimientos[$rbd] = (string) ($reporte['establecimiento'] ?? $reporte['cursos'][0]['A']
                ?? $reporte['docentes'][0]['B'] ?? '');
            if (isset($reporte['oferta_educativa'])) { $this->ofertas[$rbd] = $reporte['oferta_educativa']; }
        }
        foreach ($reporte['docentes'] as $fila) {
            $rut = DotacionPal2027::identidad($fila['A'] ?? null);
            $partes = $this->filasPal->horasPorComponente($fila, $this->tablas);
            $horas = $this->filasPal->horasPorSubvencion($fila, $partes);
            foreach ($horas as $fuente => $cantidad) {
                $this->subvenciones->agregar($rbd, $fuente, $rut, $cantidad, $rut !== '');
            }
        }
    }

    public function hojas(): array
    {
        ksort($this->establecimientos, SORT_NUMERIC);
        uasort($this->establecimientos, fn ($a, $b) => strnatcasecmp(Str::ascii($a), Str::ascii($b)));
        return [
            'Subvención docente por RBD' => $this->tabla39(),
            'Profesional de apoyo PIE' => $this->tabla47(),
            'Oferta educativa' => $this->tabla48(),
        ];
    }

    private function crearEstilos(DOMDocument $doc): array
    {
        $ns = $doc->documentElement->namespaceURI;
        $formatos = $doc->getElementsByTagNameNS($ns, 'numFmts')->item(0);
        if ($formatos === null) {
            $formatos = $doc->createElementNS($ns, 'numFmts');
            $doc->documentElement->insertBefore($formatos, $doc->documentElement->firstChild);
        }
        $decimal = 164;
        foreach ($formatos->getElementsByTagNameNS($ns, 'numFmt') as $formato) {
            $decimal = max($decimal, (int) $formato->getAttribute('numFmtId') + 1);
        }
        $formato = $doc->createElementNS($ns, 'numFmt');
        $formato->setAttribute('numFmtId', (string) $decimal);
        $formato->setAttribute('formatCode', '#,##0.0');
        $formatos->appendChild($formato);
        $formatos->setAttribute('count', (string) $formatos->childElementCount);

        // Fuente, bordes y encabezado azul claro de la plantilla PAL versionada.
        $fuentes = $doc->getElementsByTagNameNS($ns, 'fonts')->item(0);
        $italica = $fuentes->getElementsByTagNameNS($ns, 'font')->item(2)->cloneNode(true);
        $italica->appendChild($doc->createElementNS($ns, 'i'));
        $fuenteTitulo = $fuentes->childElementCount;
        $fuentes->appendChild($italica);
        $fuentes->setAttribute('count', (string) $fuentes->childElementCount);
        $xfs = $doc->getElementsByTagNameNS($ns, 'cellXfs')->item(0);
        $crear = function (int $numFmt, int $fuente, int $borde, int $fondo = 0, bool $ajustarTexto = false) use ($xfs, $doc, $ns): int {
            $xf = $doc->createElementNS($ns, 'xf');
            foreach (['numFmtId' => $numFmt, 'fontId' => $fuente, 'fillId' => $fondo, 'borderId' => $borde,
                'xfId' => 0, 'applyFont' => 1, 'applyFill' => 1, 'applyBorder' => 1, 'applyNumberFormat' => 1] as $key => $valor) {
                $xf->setAttribute($key, (string) $valor);
            }
            if ($ajustarTexto) {
                $alineacion = $doc->createElementNS($ns, 'alignment');
                $alineacion->setAttribute('wrapText', '1');
                $alineacion->setAttribute('vertical', 'center');
                $xf->appendChild($alineacion);
                $xf->setAttribute('applyAlignment', '1');
            }
            $id = $xfs->childElementCount;
            $xfs->appendChild($xf);
            return $id;
        };
        $estilos = ['cabecera' => 143, 'titulo' => $crear(0, $fuenteTitulo, 0), 'celda' => $crear(0, 0, 1),
            'nombre' => $crear(0, 0, 1, ajustarTexto: true)];
        $estilos['columnasSubvenciones'][1] = $estilos['nombre'];
        foreach (['columnasSubvenciones' => [0, 0], 'totalesSubvenciones' => [2, 4]] as $key => [$fuente, $fondo]) {
            $docentes = $crear($decimal, $fuente, 1, $fondo);
            $horas = $crear(4, $fuente, 1, $fondo);
            foreach (range(2, 9) as $i) { $estilos[$key][$i] = $i % 2 === 0 ? $docentes : $horas; }
        }
        $xfs->setAttribute('count', (string) $xfs->childElementCount);
        return $estilos;
    }

    private function tabla39(): string
    {
        $encabezados = ['RBD', 'Establecimiento'];
        foreach (DotacionDocenteProporcional::SUBVENCIONES as $nombre) {
            $encabezados[] = 'N.º docentes '.$nombre;
            $encabezados[] = 'N.º horas '.$nombre;
        }
        array_push($encabezados, 'N.º total de docentes', 'Total de horas docentes');
        $xml = $this->tabla($encabezados, [12, 52, 16, 16, 15, 15, 15, 15, 16, 16],
            'Tabla 39: Dotación Docente preliminar 2027 por subvención.');
        $datos = $this->subvenciones->resumir();
        $n = 3;
        foreach ($this->establecimientos as $rbd => $nombre) {
            $valores = [(string) $rbd, $nombre];
            foreach (array_keys(DotacionDocenteProporcional::SUBVENCIONES) as $fuente) {
                $valores[] = $datos[$rbd][$fuente]['docentes'] ?? 0;
                $valores[] = $datos[$rbd][$fuente]['horas'] ?? 0;
            }
            $valores[] = ['f' => "C$n+E$n+G$n"];
            $valores[] = ['f' => "D$n+F$n+H$n"];
            $this->fila($xml, $n++, $valores, $this->estilos['celda'], $this->estilos['columnasSubvenciones']);
        }
        $this->totalizar($xml, $n, 'C', 'J', $this->estilos['totalesSubvenciones']);
        return $this->finalizar($xml, 'A2:J'.($n - 1), 'A1:J1');
    }

    private function tabla47(): string
    {
        $datos = DotacionEstablecimientoCalculator::proyeccionPiePorRbd(array_keys($this->establecimientos), 2027);
        $xml = $this->tabla(['N.º', 'RBD', 'Nombre del establecimiento educacional', 'N.º cursos', 'Matrícula NEET',
            'Matrícula NEEP', 'Horas Apoyo Docente', 'Horas Apoyo Profesional A.E.'], [8, 12, 52, 15, 17, 17, 21, 24],
            'Tabla 47: Matrícula y horas de apoyo del Programa de Integración Escolar (PIE) proyectadas por establecimiento educacional para 2027.');
        $n = 3;
        foreach ($this->establecimientos as $rbd => $nombre) {
            if (! array_key_exists($rbd, $datos)) { continue; }
            $pie = $datos[$rbd];
            $this->fila($xml, $n, [$n - 2, (string) $rbd, $nombre, $pie['cursos'] ?? 'Pendiente', $pie['neet'] ?? 'Pendiente',
                $pie['neep'] ?? 'Pendiente', $pie['docente'] ?? 'Pendiente', $pie['profesional_ae'] ?? 'Pendiente'],
                $this->estilos['celda'], [2 => $this->estilos['nombre']]);
            $n++;
        }
        $this->totalizar($xml, $n, 'D', 'H', requiereDatosCompletos: true);
        return $this->finalizar($xml, 'A2:H'.($n - 1), 'A1:H1');
    }

    private function tabla48(): string
    {
        $xml = $this->tabla(['RBD', 'Nombre del establecimiento', 'Comuna', 'Modalidad JEC', 'Matrícula proy. 2027',
            'Cursos', 'Horas plan de estudio', 'Contrato equivalente del plan', 'Trabajo colaborativo PIE (contrato)',
            'Contrato plan + trabajo colaborativo PIE'], [12, 49, 24, 25, 17, 12, 17, 22, 25, 26],
            'Tabla 48: Oferta educativa y horas de contratación docente proyectadas por establecimiento educacional para 2027.');
        $n = 3;
        foreach ($this->establecimientos as $rbd => $nombre) {
            if (! isset($this->ofertas[$rbd])) { continue; }
            $oferta = $this->ofertas[$rbd];
            $this->fila($xml, $n, [(string) $rbd, $nombre, $oferta['comuna'], $oferta['modalidad_jec'], $oferta['matricula'],
                $oferta['cursos_despues_de_combinar'], $oferta['horas_plan'], $oferta['contrato_equivalente'],
                $oferta['trabajo_colaborativo_pie'], ['f' => "H$n+I$n"]], $this->estilos['celda'], [1 => $this->estilos['nombre']]);
            $n++;
        }
        $this->totalizar($xml, $n, 'E', 'J');
        return $this->finalizar($xml, 'A2:J'.($n - 1), 'A1:J1');
    }

    private function totalizar(XMLWriter $xml, int $n, string $desde, string $hasta, array $estilosColumnas = [], bool $requiereDatosCompletos = false): void
    {
        $valores = array_fill(0, ord($desde) - ord('A'), null);
        $valores[0] = 'Total';
        foreach (range($desde, $hasta) as $col) {
            $rango = $col.'3:'.$col.($n - 1);
            $suma = 'SUM('.$rango.')';
            $valores[] = $n === 3 ? 0 : ['f' => $requiereDatosCompletos
                ? 'IF(COUNT('.$rango.')=ROWS('.$rango.'),'.$suma.',"Pendiente")' : $suma];
        }
        $this->fila($xml, $n, $valores, $this->estilos['cabecera'], $estilosColumnas);
    }

    private function tabla(array $encabezados, array $anchos, string $titulo): XMLWriter
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, 'worksheet', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $xml->writeRaw('<sheetViews><sheetView workbookViewId="0"><pane ySplit="2" topLeftCell="A3" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>');
        $xml->startElement('cols');
        foreach ($anchos as $i => $ancho) {
            $col = $i + 1;
            $xml->writeRaw('<col min="'.$col.'" max="'.$col.'" width="'.$ancho.'" customWidth="1"/>');
        }
        $xml->endElement();
        $xml->startElement('sheetData');
        $this->fila($xml, 1, [$titulo], $this->estilos['titulo'], altura: 22);
        $this->fila($xml, 2, $encabezados, $this->estilos['cabecera'], altura: 45);
        return $xml;
    }

    private function fila(XMLWriter $xml, int $n, array $valores, int $estilo, array $estilosColumnas = [], ?int $altura = null): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $n);
        if ($altura !== null) {
            $xml->writeAttribute('ht', (string) $altura);
            $xml->writeAttribute('customHeight', '1');
        }
        foreach ($valores as $i => $valor) {
            $xml->startElement('c');
            $xml->writeAttribute('r', chr(65 + $i).$n);
            $xml->writeAttribute('s', (string) ($estilosColumnas[$i] ?? $estilo));
            if (is_array($valor)) {
                $xml->writeElement('f', $valor['f']);
            } elseif (is_int($valor) || is_float($valor)) {
                $xml->writeElement('v', (string) $valor);
            } elseif ($valor !== null) {
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $xml->writeElement('t', preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $valor));
                $xml->endElement();
            }
            $xml->endElement();
        }
        $xml->endElement();
    }

    private function finalizar(XMLWriter $xml, string $filtro, ?string $titulo = null): string
    {
        $xml->endElement();
        $xml->writeRaw('<autoFilter ref="'.$filtro.'"/>');
        if ($titulo !== null) { $xml->writeRaw('<mergeCells count="1"><mergeCell ref="'.$titulo.'"/></mergeCells>'); }
        $xml->endElement();
        $xml->endDocument();
        return $xml->outputMemory();
    }
}
