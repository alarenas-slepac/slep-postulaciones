<?php

namespace App\Services;

use App\Support\LeeFilasXlsx;
use App\Support\MaeColumnNormalizer;
use App\Support\RutChile;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class MaeCostoReemplazoReader
{
    use LeeFilasXlsx;

    public const DOMINIOS = [
        'SANTA JUANA' => 'Santa Juana', 'CORONEL' => 'Coronel', 'LOTA' => 'Lota',
        'SPP' => 'San Pedro de la Paz', 'JUNJI' => 'JUNJI', 'P01' => 'Administración central',
    ];

    public function leer(string $ruta, string $periodo): array
    {
        $zip = new ZipArchive;
        if ($zip->open($ruta) !== true) {
            throw $this->error('El archivo debe ser un Excel XLSX legible.');
        }
        try {
            $hojas = $this->xlsxSheets($zip);
            $textos = $this->xlsxSharedStrings($zip);
        } finally {
            $zip->close();
        }

        $resultado = [];
        $verificoPeriodo = false;
        foreach ($hojas as $nombre => $entrada) {
            $dominio = MaeColumnNormalizer::normalizeHeader($nombre);
            $dominio = match ($dominio) {
                'SAN PEDRO', 'SAN PEDRO DE LA PAZ' => 'SPP',
                'STA JUANA' => 'SANTA JUANA',
                'VTF' => 'JUNJI',
                'ADMINISTRACION CENTRAL' => 'P01',
                default => $dominio,
            };
            if (! isset(self::DOMINIOS[$dominio])) {
                continue;
            }
            if (isset($resultado[$dominio])) {
                throw $this->error("Dos hojas corresponden a {$dominio}.");
            }
            $mapa = null;
            $resultado[$dominio] = [];
            foreach ($this->xlsxRows($ruta, $entrada, $textos) as $numero => $celdas) {
                if ($mapa === null) {
                    $mapa = $this->columnas($celdas, $nombre);
                    continue;
                }
                $valor = static fn (string $campo) => trim((string) ($celdas[$mapa[$campo] ?? -1] ?? ''));
                $tipo = $valor('tipo');
                if ($valor('rut') === '' && $tipo === '') {
                    continue;
                }
                if (sprintf('%04d-%02d', (int) $valor('anio'), (int) $valor('mes')) !== $periodo) {
                    throw $this->error("{$nombre}, fila {$numero}: el período de remuneración difiere del seleccionado.");
                }
                $verificoPeriodo = true;
                if (! preg_match('/^(?:suplencia|reemplazo)$|^\(s\)|\(s\)$/iuD', $tipo)) {
                    continue;
                }
                $rut = RutChile::normalize($valor('rut'));
                $bruto = $this->pesos($valor('haberes'));
                if (($rut['status'] ?? '') !== 'ok' || $valor('nombre') === '' || $bruto === null) {
                    throw $this->error("{$nombre}, fila {$numero}: revisa el RUT, el nombre y el total de haberes.");
                }
                $empleador = $this->pesos($valor('costo'));
                if ($empleador === null && $mapa['aportes'] !== []) {
                    $suma = $bruto;
                    foreach ($mapa['aportes'] as $indice) {
                        $aporte = $this->pesos($celdas[$indice] ?? null);
                        if ($aporte === null) {
                            $suma = null;
                            break;
                        }
                        $suma += $aporte;
                    }
                    $empleador = $suma;
                }
                $planta = MaeColumnNormalizer::normalizeHeader($valor('planta'));
                $estamento = match (true) {
                    (bool) preg_match('/^(DOC\b|DOCENTE|EDUCADOR|PROFESOR)/', $planta) => 'docente',
                    (bool) preg_match('/^(ADMINISTRATIV|AUXILIAR|TECNIC|PROFESIONAL|ASISTENTE|AAEE)/', $planta) => 'aaee',
                    default => 'sin_estamento',
                };
                $resultado[$dominio][] = [
                    'rut' => $rut['rut'], 'nombre' => $valor('nombre'), 'contrato' => $tipo,
                    'lugar' => $valor('lugar'), 'estamento' => $estamento, 'haberes' => $bruto, 'empleador' => $empleador,
                    'comuna_laboral' => $dominio === 'JUNJI' ? $this->comunaDepartamento($valor('departamento')) : self::DOMINIOS[$dominio],
                    'inicio' => $this->fecha($valor('inicio')), 'termino' => $this->fecha($valor('termino')),
                ];
            }
            if ($mapa === null) {
                throw $this->error("Faltan los encabezados de {$nombre}.");
            }
        }
        if (! $verificoPeriodo) {
            throw $this->error('El consolidado debe contener hojas de remuneraciones con año y mes verificables.');
        }

        return $resultado;
    }

    private function columnas(array $celdas, string $hoja): array
    {
        $alias = [
            'RUT' => 'rut', 'NOMBRE' => 'nombre', 'NOMBRES' => 'nombre', 'NOMBRE COMPLETO' => 'nombre',
            'TIPO DE CONTRATO' => 'tipo', 'TIPO CONTRATO' => 'tipo', 'ANO REMUN' => 'anio', 'MES REMUN' => 'mes',
            'TOTAL HABERES' => 'haberes', 'COSTO TOTAL' => 'costo', 'PLANTA' => 'planta',
            'UBICACION' => 'lugar', 'UBICACI N' => 'lugar', 'ESTABLECIMIENTO' => 'lugar',
            'FECHAING' => 'inicio', 'FECHAFIN' => 'termino', 'DEPARTAMENTO' => 'departamento',
        ];
        $mapa = [];
        $componentes = [];
        foreach ($celdas as $indice => $etiqueta) {
            $clave = MaeColumnNormalizer::normalizeHeader($etiqueta);
            if (isset($alias[$clave])) {
                $mapa[$alias[$clave]] = $indice;
            }
            // Los conceptos Hxxx anteriores al total ya están considerados en la planilla.
            if (! isset($mapa['haberes'])) {
                continue;
            }
            $componente = match ($clave) {
                'SEG INV SOB EMP' => 'sis',
                'SEG CESANTIA EMP', 'SEG CESANTIA EMPLEADOR', 'AP FONDO RETIRO' => 'seguro_o_fondo',
                'ACHS' => 'mutual',
                'APORTE ADICIONAL AFP' => 'afp',
                'COTIZACION EXPECTATIVA DE VI', 'COTIZACION EXPECTATIVA DE VIDA' => 'expectativa',
                default => null,
            };
            if ($componente !== null) {
                $componentes[$componente][] = $indice;
            }
        }
        foreach (['rut', 'nombre', 'anio', 'mes', 'tipo', 'haberes'] as $campo) {
            if (! isset($mapa[$campo])) {
                throw $this->error("Falta la columna de {$campo} en {$hoja}.");
            }
        }
        $mapa['aportes'] = count($componentes) === 5 && max(array_map('count', $componentes)) === 1
            ? array_column(array_values($componentes), 0) : [];

        return $mapa;
    }

    private function comunaDepartamento(string $departamento): ?string
    {
        $etiqueta = MaeColumnNormalizer::normalizeHeader($departamento);
        if (! preg_match('/\b(SAN PEDRO(?: DE LA PAZ)?|SPP|SANTA JUANA|STA JUANA|LOTA|CORONEL)\b/', $etiqueta, $match)) {
            return null;
        }

        return $match[1] === 'SPP' ? 'San Pedro de la Paz' : InformeSolicitudesReemplazo::comuna($match[1]);
    }

    private function pesos(mixed $valor): ?int
    {
        $texto = trim((string) $valor);
        if (preg_match('/^-?\d+(?:\.0+)?$/D', $texto)) {
            return (int) $texto;
        }
        return null;
    }

    private function fecha(string $texto): ?string
    {
        foreach (['!d/m/Y', '!d-m-Y', '!Y-m-d'] as $formato) {
            $fecha = \DateTimeImmutable::createFromFormat($formato, $texto);
            if ($fecha && ! \DateTimeImmutable::getLastErrors()) {
                return $fecha->format('Y-m-d');
            }
        }
        if (ctype_digit($texto) && (int) $texto > 0 && (int) $texto < 100000) {
            return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((int) $texto)->format('Y-m-d');
        }
        return null;
    }

    private function error(string $mensaje): ValidationException
    {
        return ValidationException::withMessages(['mae' => $mensaje]);
    }
}
