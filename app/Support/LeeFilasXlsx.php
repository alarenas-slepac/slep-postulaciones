<?php

namespace App\Support;

use XMLReader;
use ZipArchive;

trait LeeFilasXlsx
{
    /**
     * @return array<int, string>
     */
    private function xlsxSharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false || trim($xml) === '') {
            return [];
        }

        $reader = new XMLReader;
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        $strings = [];
        $actual = '';
        $enString = false;

        while ($reader->read()) {
            if (
                $reader->nodeType === XMLReader::ELEMENT
                && $reader->localName === 'si'
            ) {
                $enString = true;
                $actual = '';
            } elseif (
                $enString
                && $reader->nodeType === XMLReader::ELEMENT
                && $reader->localName === 't'
            ) {
                $actual .= $reader->readString();
            } elseif (
                $reader->nodeType === XMLReader::END_ELEMENT
                && $reader->localName === 'si'
            ) {
                $strings[] = $actual;
                $enString = false;
            }
        }
        $reader->close();

        return $strings;
    }

    /**
     * @return array<string, string>
     */
    private function xlsxSheets(ZipArchive $zip): array
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $relacionesXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook === false || $relacionesXml === false) {
            return [];
        }

        $relaciones = [];
        $reader = new XMLReader;
        $reader->XML($relacionesXml, null, LIBXML_NONET | LIBXML_COMPACT);
        while ($reader->read()) {
            if (
                $reader->nodeType !== XMLReader::ELEMENT
                || $reader->localName !== 'Relationship'
            ) {
                continue;
            }

            $id = $reader->getAttribute('Id');
            $target = ltrim((string) $reader->getAttribute('Target'), '/');
            if ($id && $target !== '') {
                $relaciones[$id] = str_starts_with($target, 'xl/')
                    ? $target
                    : 'xl/'.$target;
            }
        }
        $reader->close();

        $hojas = [];
        $reader = new XMLReader;
        $reader->XML($workbook, null, LIBXML_NONET | LIBXML_COMPACT);
        while ($reader->read()) {
            if (
                $reader->nodeType !== XMLReader::ELEMENT
                || $reader->localName !== 'sheet'
            ) {
                continue;
            }

            $nombre = trim((string) $reader->getAttribute('name'));
            $relacionId = $reader->getAttribute('r:id')
                ?: $reader->getAttribute('id');
            if ($nombre !== '' && $relacionId && isset($relaciones[$relacionId])) {
                $hojas[$nombre] = $relaciones[$relacionId];
            }
        }
        $reader->close();

        return $hojas;
    }

    /**
     * @return \Generator<int, array<int, mixed>>
     */
    private function xlsxRows(
        string $rutaCompleta,
        string $entrada,
        array $sharedStrings
    ): \Generator {
        $uri = 'zip://'.str_replace('\\', '/', $rutaCompleta).'#'.$entrada;
        $reader = new XMLReader;
        if (! $reader->open($uri, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new \RuntimeException('No fue posible leer la hoja principal del XLSX.');
        }

        while ($reader->read()) {
            if (
                $reader->nodeType !== XMLReader::ELEMENT
                || $reader->localName !== 'row'
            ) {
                continue;
            }

            $numeroFila = (int) ($reader->getAttribute('r') ?: 0);
            $valores = [];
            if ($reader->isEmptyElement) {
                yield $numeroFila => [];
                continue;
            }
            $profundidadFila = $reader->depth;

            while ($reader->read()) {
                if (
                    $reader->nodeType === XMLReader::END_ELEMENT
                    && $reader->localName === 'row'
                    && $reader->depth === $profundidadFila
                ) {
                    break;
                }

                if (
                    $reader->nodeType !== XMLReader::ELEMENT
                    || $reader->localName !== 'c'
                ) {
                    continue;
                }

                $referencia = (string) $reader->getAttribute('r');
                $tipo = (string) $reader->getAttribute('t');
                $indice = $this->columnIndexFromCellRef($referencia)
                    ?? count($valores);
                $valores[$indice] = $this->xlsxCellValue(
                    $reader,
                    $tipo,
                    $sharedStrings
                );
            }

            yield ($numeroFila > 0 ? $numeroFila : 1) => $valores;
        }

        $reader->close();
    }

    private function xlsxCellValue(
        XMLReader $reader,
        string $tipo,
        array $sharedStrings
    ): ?string {
        if ($reader->isEmptyElement) {
            return null;
        }

        $valor = null;
        $texto = '';
        $profundidad = $reader->depth;

        while ($reader->read()) {
            if (
                $reader->nodeType === XMLReader::END_ELEMENT
                && $reader->localName === 'c'
                && $reader->depth === $profundidad
            ) {
                break;
            }

            if (
                $reader->nodeType === XMLReader::ELEMENT
                && $reader->localName === 'v'
            ) {
                $valor = $reader->readString();
            } elseif (
                $reader->nodeType === XMLReader::ELEMENT
                && $reader->localName === 't'
            ) {
                $texto .= $reader->readString();
            }
        }

        if ($tipo === 's') {
            $indice = is_numeric($valor) ? (int) $valor : null;

            return $indice !== null ? ($sharedStrings[$indice] ?? null) : null;
        }

        if ($tipo === 'inlineStr') {
            return $texto !== '' ? $texto : null;
        }

        if ($tipo === 'b') {
            return $valor === '1' ? 'SI' : 'NO';
        }

        return $valor !== null ? (string) $valor : ($texto !== '' ? $texto : null);
    }

    private function columnIndexFromCellRef(string $referencia): ?int
    {
        if (! preg_match('/^([A-Z]+)/i', $referencia, $coincidencias)) {
            return null;
        }

        $letras = strtoupper($coincidencias[1]);
        $numero = 0;
        for ($indice = 0; $indice < strlen($letras); $indice++) {
            $numero = ($numero * 26) + (ord($letras[$indice]) - 64);
        }

        return $numero - 1;
    }
}
