<?php

namespace App\Exports;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use ZipArchive;

/** Edita únicamente entradas y extensiones de rangos; conserva las fórmulas y objetos nativos. */
class DotacionPal2027Export
{
    protected const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    protected const COLUMNA_TRAMO = 'T';
    private const TITULO_TRAMO = 'Tramo docente';
    private ?array $tablasHoras = null;

    public function template(): string
    {
        return resource_path('templates/dotacion/resumen_dotacion_pal_2027.xlsx');
    }

    public function tablas(): array
    {
        if ($this->tablasHoras !== null) { return $this->tablasHoras; }
        $reader = IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true)->setLoadSheetsOnly(['Tabla 65-35', 'Tabla 60-40']);
        $reader->setReadFilter(new class implements IReadFilter {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= 48 && strlen($columnAddress) === 1 && $columnAddress <= 'J';
            }
        });
        $book = $reader->load($this->template());
        try {
            $tablas = [];
            foreach (['65/35' => 'Tabla 65-35', '60/40' => 'Tabla 60-40'] as $proporcion => $name) {
                $sheet = $book->getSheetByName($name);
                // Es el mismo rango exacto de BUSCARV que utiliza la plantilla.
                for ($i = 4; $i <= 47; $i++) {
                    $aula = $sheet->getCell('A'.$i)->getCalculatedValue();
                    $lectivas = $sheet->getCell('B'.$i)->getCalculatedValue();
                    $noLectivas = $sheet->getCell('C'.$i)->getCalculatedValue();
                    if (! is_numeric($aula) || ! is_numeric($lectivas) || ! is_numeric($noLectivas)) { continue; }
                    $key = number_format((float) $aula, 4, '.', '');
                    // BUSCARV exacto toma la primera coincidencia.
                    $tablas[$proporcion][$key] ??= ['contrato' => (float) $lectivas + (float) $noLectivas,
                        'lectivas' => (float) $lectivas, 'no_lectivas' => (float) $noLectivas];
                }
            }
            return $this->tablasHoras = $tablas;
        } finally { $book->disconnectWorksheets(); }
    }

    public function download(array $reporte, string $rbd, iterable $otrosReportes = [])
    {
        // Se prepara antes de enviar cabeceras: un fallo no entrega un archivo parcial.
        $path = tempnam(sys_get_temp_dir(), 'sga-pal-');
        if ($path === false) { throw new \RuntimeException('No se pudo preparar la descarga PAL.'); }
        // tempnam crea el archivo con 0600 en Unix; cerrar antes de ZipArchive
        // permite el reemplazo atómico también en Windows.
        $limpiar = static function () use ($path): void { if (is_file($path)) { unlink($path); } };
        register_shutdown_function($limpiar);
        try { $this->guardar($reporte + ['rbd' => $rbd], $path, $otrosReportes); }
        catch (\Throwable $error) { $limpiar(); throw $error; }
        return response()->streamDownload(function () use ($path, $limpiar): void {
            try { readfile($path); }
            finally { $limpiar(); }
        }, 'borrador_pal_2027_rbd_'.preg_replace('/[^0-9]/', '', $rbd).'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function guardar(array $reporte, string $path, iterable $otrosReportes = []): void
    {
        if (count($reporte['docentes']) > 10000 || count($reporte['cursos']) > 1000
            || count($reporte['asistentes'] ?? []) > 10000 || count($reporte['vtf'] ?? []) > 10000) {
            throw ValidationException::withMessages(['pal' => 'La cantidad de filas supera el límite de esta descarga por establecimiento.']);
        }
        if (! copy($this->template(), $path)) { throw new \RuntimeException('No se pudo leer la plantilla PAL.'); }
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) { throw new \RuntimeException('No se pudo abrir el archivo PAL.'); }
        $exclusiones = null;
        try {
            $partes = $this->partes($zip);
            $styles = $this->xml($zip, 'xl/styles.xml');
            $exclusiones = new DotacionPalExclusiones2027Export($styles);
            $exclusiones->agregar($reporte['excluidos'] ?? []);
            $resumenes = new DotacionPalResumenesRbd2027($this->tablas(), $styles);
            $resumenes->agregar($reporte);
            if ($reporte['docentes'] !== []) {
                foreach ($otrosReportes as $otro) { $resumenes->agregar($otro, mostrar: false); }
            }
            $last = max(94, count($reporte['docentes']) + 2);
            $doc = $this->xml($zip, $partes['Info Funcionario (DOCENTE)']);
            $this->prepararColumnaTramo($doc, 94);
            $this->rellenar($doc, $reporte['docentes'], 3, 94, ['J','N','O'], $styles);
            $this->validaciones($doc, $last);
            $zip->addFromString($partes['Info Funcionario (DOCENTE)'], $doc->saveXML());
            $this->ampliarTablaDocentes($zip, $last);
            $ee = $this->xml($zip, $partes['Info Establecimiento']);
            $this->rellenar($ee, $reporte['cursos'], 4, 34, ['G'], $styles);
            $zip->addFromString($partes['Info Establecimiento'], $ee->saveXML());
            $personalLast = [];
            foreach (['asistentes' => ['Info Funcionario(AE)', 204, ['B','M']], 'vtf' => ['Info Funcionario (VTF)', 133, ['B','J']]] as $key => [$hoja, $fin, $textos]) {
                if (empty($reporte[$key])) {
                    if ($key === 'vtf') {
                        $personal = $this->xml($zip, $partes[$hoja]);
                        $this->validacionProfesionalVtf($personal);
                        $zip->addFromString($partes[$hoja], $personal->saveXML());
                    }
                    continue;
                }
                $personal = $this->xml($zip, $partes[$hoja]);
                $personalLast[$hoja] = max($fin, count($reporte[$key]) + 2);
                $this->rellenar($personal, $reporte[$key], 3, $fin, [], $styles, $textos);
                if ($key === 'vtf') { $this->validacionProfesionalVtf($personal); }
                $this->validaciones($personal, $personalLast[$hoja]);
                $zip->addFromString($partes[$hoja], $personal->saveXML());
            }
            $zip->addFromString('xl/styles.xml', $styles->saveXML());
            if ($last > 176 || $personalLast !== []) {
                $summary = $this->xml($zip, $partes['Resumen']);
                $docEnd = max(176, $last);
                foreach ($summary->getElementsByTagNameNS(self::NS, 'f') as $formula) {
                    $formula->nodeValue = str_replace(["'Info Funcionario (DOCENTE)'!$".'A$3:$A$176', "'Info Funcionario (DOCENTE)'!$".'C$3:$C$176', "'Info Funcionario (DOCENTE)'!$".'G$3:$G$176'],
                        ["'Info Funcionario (DOCENTE)'!$".'A$3:$A$'.$docEnd, "'Info Funcionario (DOCENTE)'!$".'C$3:$C$'.$docEnd, "'Info Funcionario (DOCENTE)'!$".'G$3:$G$'.$docEnd], $formula->textContent);
                }
                $this->extenderResumenPersonal($summary, $personalLast);
                $zip->addFromString($partes['Resumen'], $summary->saveXML());
            }
            $exclusiones->incorporar($zip, $resumenes);
        } finally { $zip->close(); $exclusiones?->cerrar(); }
    }

    protected function partes(ZipArchive $zip): array
    {
        $rels = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
        $targets = [];
        foreach ($rels->documentElement->childNodes as $rel) {
            if ($rel instanceof DOMElement) { $targets[$rel->getAttribute('Id')] = ltrim($rel->getAttribute('Target'), '/'); }
        }
        $result = [];
        foreach ($this->xml($zip, 'xl/workbook.xml')->getElementsByTagNameNS(self::NS, 'sheet') as $sheet) {
            $target = $targets[$sheet->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id')];
            $result[$sheet->getAttribute('name')] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
        }
        return $result;
    }

    protected function xml(ZipArchive $zip, string $part): DOMDocument
    {
        $bytes = $zip->getFromName($part);
        $doc = new DOMDocument;
        if ($bytes === false || ! $doc->loadXML($bytes, LIBXML_NONET)) { throw new \RuntimeException('La plantilla PAL no contiene una estructura válida.'); }
        return $doc;
    }

    protected function prepararColumnaTramo(DOMDocument $doc, int $finModelo): void
    {
        // Al agregar la columna a la derecha, los rangos y fórmulas de la plantilla mantienen sus referencias.
        $cols = $doc->getElementsByTagNameNS(self::NS, 'cols')->item(0);
        $col = $doc->createElementNS(self::NS, 'col');
        foreach (['min' => '20', 'max' => '20', 'width' => '27', 'customWidth' => '1'] as $atributo => $valor) {
            $col->setAttribute($atributo, $valor);
        }
        $cols->appendChild($col);
        $dimension = $doc->getElementsByTagNameNS(self::NS, 'dimension')->item(0);
        $dimension->setAttribute('ref', preg_replace('/S(?=\d+$)/', self::COLUMNA_TRAMO, $dimension->getAttribute('ref')));

        foreach ($doc->getElementsByTagNameNS(self::NS, 'row') as $row) {
            $numero = (int) $row->getAttribute('r');
            if ($numero > $finModelo) { break; }

            $modelo = $row->getElementsByTagNameNS(self::NS, 'c')->item($numero === 1 ? 0 : 4);
            $cell = $doc->createElementNS(self::NS, 'c');
            $cell->setAttribute('r', self::COLUMNA_TRAMO.$numero);
            if ($modelo?->hasAttribute('s')) { $cell->setAttribute('s', $modelo->getAttribute('s')); }
            if ($numero <= 2) {
                $cell->setAttribute('t', 'inlineStr');
                $texto = $doc->createElementNS(self::NS, 't', $numero === 1 ? self::TITULO_TRAMO : mb_strtoupper(self::TITULO_TRAMO));
                $cell->appendChild($doc->createElementNS(self::NS, 'is'))->appendChild($texto);
            }
            $row->appendChild($cell);
            $row->setAttribute('spans', '1:20');
        }
    }

    protected function ampliarTablaDocentes(ZipArchive $zip, int $last): void
    {
        $part = 'xl/tables/table1.xml';
        $table = $this->xml($zip, $part);
        $rango = 'A1:'.self::COLUMNA_TRAMO.$last;
        $table->documentElement->setAttribute('ref', $rango);
        foreach ($table->getElementsByTagNameNS(self::NS, 'autoFilter') as $filter) { $filter->setAttribute('ref', $rango); }
        $columnas = $table->getElementsByTagNameNS(self::NS, 'tableColumns')->item(0);
        $id = 0;
        foreach ($columnas->getElementsByTagNameNS(self::NS, 'tableColumn') as $existente) {
            $id = max($id, (int) $existente->getAttribute('id'));
        }
        $columna = $table->createElementNS(self::NS, 'tableColumn');
        $columna->setAttribute('id', (string) ($id + 1));
        $columna->setAttribute('name', self::TITULO_TRAMO);
        $columnas->appendChild($columna);
        $columnas->setAttribute('count', (string) $columnas->getElementsByTagNameNS(self::NS, 'tableColumn')->length);
        if (! $zip->addFromString($part, $table->saveXML())) { throw new \RuntimeException('No se pudo ampliar la tabla docente del PAL.'); }
    }

    private function rellenar(DOMDocument $doc, array $datos, int $inicio, int $originalFin, array $calculadas, ?DOMDocument $styles = null, ?array $textos = null): void
    {
        $xpath = new DOMXPath($doc); $xpath->registerNamespace('m', self::NS);
        $sheetData = $xpath->query('//m:sheetData')->item(0);
        $filas = [];
        foreach ($sheetData->childNodes as $row) {
            if ($row instanceof DOMElement) { $filas[(int) $row->getAttribute('r')] = $row; }
        }
        $modelo = $filas[$originalFin];
        $wrapped = [];
        $fin = max($originalFin, $inicio + count($datos) - 1);
        for ($numero = $inicio; $numero <= $fin; $numero++) {
            $nuevo = $numero > $originalFin;
            $row = $nuevo ? $modelo->cloneNode(true) : $filas[$numero];
            $row->setAttribute('r', (string) $numero);
            if ($nuevo) {
                if (isset($filas[$numero])) { $sheetData->replaceChild($row, $filas[$numero]); }
                else {
                    $next = null;
                    foreach ($sheetData->childNodes as $candidate) {
                        if ($candidate instanceof DOMElement && (int) $candidate->getAttribute('r') > $numero) { $next = $candidate; break; }
                    }
                    $sheetData->insertBefore($row, $next);
                }
            }
            $entries = $datos[$numero - $inicio] ?? [];
            $this->rellenarFila($doc, $row, $entries, $calculadas, $styles, $wrapped, $textos);
        }
        $dimension = $xpath->query('//m:dimension')->item(0);
        if ($fin > $originalFin) {
            preg_match('/([A-Z]+)(\d+)$/', $dimension->getAttribute('ref'), $limite);
            $dimension->setAttribute('ref', 'A1:'.$limite[1].max($fin, (int) $limite[2]));
        }
    }

    protected function rellenarFila(DOMDocument $doc, DOMElement $row, array $entries, array $calculadas, ?DOMDocument $styles, array &$wrapped, ?array $textos = null): void
    {
            $numero = (int) $row->getAttribute('r');
            foreach ($row->childNodes as $cell) {
                if (! $cell instanceof DOMElement || $cell->localName !== 'c') { continue; }
                $column = preg_replace('/\d+/', '', $cell->getAttribute('r'));
                $cell->setAttribute('r', $column.$numero);
                if (in_array($column, $calculadas, true)) {
                    if ($numero > 34 && $column === 'G') {
                        while ($cell->firstChild) { $cell->removeChild($cell->firstChild); }
                        $cell->appendChild($doc->createElementNS(self::NS, 'f', '+E'.$numero.'*F'.$numero));
                    }
                    continue;
                }
                while ($cell->firstChild) { $cell->removeChild($cell->firstChild); }
                $cell->removeAttribute('t');
                $value = $entries[$column] ?? null;
                if ($value === null) { continue; }
                if (is_int($value) || is_float($value)) {
                    $cell->appendChild($doc->createElementNS(self::NS, 'v', (string) $value));
                } else {
                    $cell->setAttribute('t', 'inlineStr');
                    $is = $doc->createElementNS(self::NS, 'is');
                    $text = $doc->createElementNS(self::NS, 't');
                    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', ' ', (string) $value);
                    if (mb_strlen($clean) > 32767) { $clean = mb_substr($clean, 0, 32720).' [Detalle abreviado; revisar SGA]'; }
                    $text->appendChild($doc->createTextNode($clean));
                    $is->appendChild($text); $cell->appendChild($is);
                    $esDocente = in_array('J', $calculadas, true);
                    $identidadSintetica = $column === 'A' && str_starts_with((string) $value, 'VACANTE-');
                    $envolver = $textos !== null ? in_array($column, $textos, true)
                        : ($column === 'S' || ($esDocente ? $identidadSintetica || $column === self::COLUMNA_TRAMO : in_array($column, ['A','C'], true)));
                    if ($styles && $envolver) {
                        $porLinea = $textos !== null ? ($column === 'B' ? 18 : 26)
                            : match ($column) { 'A' => 13, 'C' => 25, self::COLUMNA_TRAMO => 26, default => 50 };
                        $height = min(409, max((float) $row->getAttribute('ht'), ceil(mb_strlen($clean) / $porLinea) * 14 + 6));
                        $row->setAttribute('ht', (string) $height); $row->setAttribute('customHeight', '1');
                        if ($styles) {
                            $id = (int) $cell->getAttribute('s');
                            if (! isset($wrapped[$id])) {
                                $xfs = $styles->getElementsByTagNameNS(self::NS, 'cellXfs')->item(0);
                                $style = $xfs->getElementsByTagNameNS(self::NS, 'xf')->item($id)->cloneNode(true);
                                $alignment = $style->getElementsByTagNameNS(self::NS, 'alignment')->item(0);
                                if (! $alignment) { $alignment = $styles->createElementNS(self::NS, 'alignment'); $style->appendChild($alignment); }
                                $alignment->setAttribute('wrapText', '1'); $style->setAttribute('applyAlignment', '1');
                                $wrapped[$id] = $xfs->getElementsByTagNameNS(self::NS, 'xf')->length;
                                $xfs->appendChild($style); $xfs->setAttribute('count', (string) ($wrapped[$id] + 1));
                            }
                            $cell->setAttribute('s', (string) $wrapped[$id]);
                        }
                    }
                }
            }
    }

    protected function validaciones(DOMDocument $doc, int $last): void
    {
        foreach ($doc->getElementsByTagNameNS(self::NS, 'dataValidation') as $rule) {
            $range = $rule->getAttribute('sqref');
            if (preg_match('/^([A-Z]+)3:\1\d+$/', $range, $m)) { $rule->setAttribute('sqref', $m[1].'3:'.$m[1].$last); }
        }
    }

    protected function validacionProfesionalVtf(DOMDocument $doc): void
    {
        // La nueva opción debe caber junto a la flecha del selector de Excel.
        foreach ($doc->getElementsByTagNameNS(self::NS, 'col') as $col) {
            if ($col->getAttribute('min') === '5' && $col->getAttribute('max') === '5') {
                $col->setAttribute('width', (string) max(16.5, (float) $col->getAttribute('width')));
                $col->setAttribute('customWidth', '1');
            }
        }
        foreach ($doc->getElementsByTagNameNS(self::NS, 'dataValidation') as $rule) {
            if (! preg_match('/^E3:E\d+$/', $rule->getAttribute('sqref'))) { continue; }
            $formula = $rule->getElementsByTagNameNS(self::NS, 'formula1')->item(0);
            $opciones = array_values(array_filter(array_map('trim', explode(',', trim($formula->textContent, '"')))));
            if (! in_array('PROFESIONAL', $opciones, true)) { $opciones[] = 'PROFESIONAL'; }
            $formula->nodeValue = '"'.implode(',', $opciones).'"';
        }
    }

    /** Conserva las funciones/criterios nativos y amplía sus rangos finitos por hoja. */
    protected function extenderResumenPersonal(DOMDocument $doc, array $ultimas): void
    {
        foreach ($doc->getElementsByTagNameNS(self::NS, 'f') as $formula) {
            $text = $formula->textContent;
            foreach ($ultimas as $hoja => $last) {
                $text = preg_replace_callback("/'".preg_quote($hoja, '/')."'!\\$([A-Z]+)\\$3:\\$\\1\\$100(?!\\d)/",
                    fn ($m) => "'".$hoja."'!$".$m[1].'$3:$'.$m[1].'$'.max(100, $last), $text);
            }
            $formula->nodeValue = $text;
        }
    }
}
