<?php

namespace App\Services\Dotacion;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DotacionMatriculaRevision2027
{
    private const TABLA = 'dotacion_matricula_revision_2027';

    public const ETIQUETAS = ['baja' => 'Baja', 'mantiene' => 'Se mantiene', 'sube' => 'Sube'];

    public static function disponible(): bool
    {
        return Schema::hasTable(self::TABLA);
    }

    public function porRbd(): Collection
    {
        return self::disponible() ? DB::table(self::TABLA)->get()->keyBy('rbd') : collect();
    }

    public function importar(string $archivo): int
    {
        $filas = $this->leer($archivo);
        DB::table(self::TABLA)->upsert($filas, ['rbd'], ['comuna', 'equipo', 'matricula']);

        return count($filas);
    }

    public function leer(string $archivo): array
    {
        $lector = (new Xlsx)->setReadDataOnly(true)->setLoadSheetsOnly('EQUIPOS');
        $lector->setReadFilter(new class implements IReadFilter
        {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return in_array($columnAddress, ['B', 'C', 'D', 'E', 'G'], true);
            }
        });

        try {
            $libro = $lector->load($archivo);
        } catch (ReaderException) {
            throw ValidationException::withMessages(['archivo' => 'No se pudo leer el archivo Excel.']);
        }

        try {
            $hoja = $libro->getSheetByName('EQUIPOS');
            if (! $hoja) {
                throw ValidationException::withMessages(['archivo' => 'El archivo debe contener la hoja EQUIPOS.']);
            }
            foreach (['B' => 'comuna', 'C' => 'rbd', 'D' => 'establecimiento', 'E' => 'equipo', 'G' => 'matricula'] as $columna => $titulo) {
                if ($this->normalizar($this->valor($hoja, $columna.'1')) !== $titulo) {
                    throw ValidationException::withMessages(['archivo' => 'La hoja EQUIPOS debe conservar los encabezados Comuna, RBD, Establecimiento, Equipo y Matrícula en sus columnas originales.']);
                }
            }

            $filas = [];
            $ultimaFila = $hoja->getHighestDataRow();
            for ($i = 2; $i <= $ultimaFila; $i++) {
                $rbd = $this->valor($hoja, 'C'.$i);
                $comuna = $this->valor($hoja, 'B'.$i);
                $nombre = $this->valor($hoja, 'D'.$i);
                $equipo = $this->valor($hoja, 'E'.$i);
                $matricula = $this->normalizar($this->valor($hoja, 'G'.$i));
                if ($rbd === '' && $comuna === '' && $nombre === '' && $equipo === '' && $matricula === '') {
                    continue;
                }
                $matricula = $matricula === 'se mantiene' ? 'mantiene' : $matricula;
                if (! ctype_digit($rbd) || (int) $rbd < 1 || strlen($rbd) > 9 || isset($filas[(int) $rbd])) {
                    throw ValidationException::withMessages(['archivo' => "Fila {$i} de EQUIPOS con RBD inválido o repetido."]);
                }
                if (! isset(self::ETIQUETAS[$matricula]) || $comuna === '' || $equipo === '' || $nombre === ''
                    || mb_strlen($comuna) > 100 || mb_strlen($equipo) > 80) {
                    throw ValidationException::withMessages(['archivo' => "Revisa comuna, establecimiento, equipo y matrícula en la fila {$i} de EQUIPOS. Si matrícula usa una fórmula, guarda el Excel con los resultados calculados."]);
                }
                $filas[(int) $rbd] = ['rbd' => (int) $rbd, 'comuna' => $comuna, 'equipo' => $equipo, 'matricula' => $matricula];
            }
            if ($filas === []) {
                throw ValidationException::withMessages(['archivo' => 'La hoja EQUIPOS no contiene registros.']);
            }

            return array_values($filas);
        } finally {
            $libro->disconnectWorksheets();
        }
    }

    private function valor(Worksheet $hoja, string $coordenada): string
    {
        $celda = $hoja->getCell($coordenada);

        return trim((string) ($celda->isFormula() ? $celda->getOldCalculatedValue() : $celda->getValue()));
    }

    private function normalizar(string $valor): string
    {
        return Str::lower(Str::ascii(Str::squish($valor)));
    }
}
