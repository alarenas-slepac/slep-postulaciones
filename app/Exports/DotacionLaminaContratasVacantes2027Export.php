<?php

namespace App\Exports;

use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class DotacionLaminaContratasVacantes2027Export
{
    private const DIAPOSITIVA = 'ppt/slides/slide1.xml';

    private const VACANTES = [
        'horas' => 'Total de cupos',
        'nueva' => 'Concurso',
        'confianza_adp' => 'Confianza ADP',
        'destinacion' => 'Destinación externa',
        'extension' => 'Extensión horaria',
        'otras' => 'Otras coberturas',
        'sin_cobertura' => 'Sin cubrir',
        'exceso' => 'Horas sobre el cupo',
    ];

    private const DOCENTES = [
        'horas' => 'Con ajuste',
        'destinacion' => 'Destinación',
        'registradas' => 'Registros de destino',
        'pendiente_destinacion' => 'Por destinar',
        'total' => 'Supresión total',
        'parcial' => 'Supresión parcial',
        'renovar' => 'A renovar',
        'no_renovacion' => 'No renovación',
        'sin_clasificar' => 'Sin clasificar',
    ];

    public function download(array $informe, Collection $establecimientos, array $filtros): StreamedResponse
    {
        $temp = tempnam(sys_get_temp_dir(), 'sga-lamina-');
        if ($temp === false) {
            throw new RuntimeException('No se pudo preparar el archivo de la lámina.');
        }

        $archivo = new ZipArchive;
        try {
            if (! copy(resource_path('templates/dotacion/lamina_contratas_vacantes_2027.pptx'), $temp) || $archivo->open($temp) !== true) {
                throw new RuntimeException('No se pudo abrir la plantilla de la lámina.');
            }
            try {
                $xml = $this->completarDiapositiva($archivo->getFromName(self::DIAPOSITIVA), $informe, $establecimientos, $filtros);
                if (! $archivo->addFromString(self::DIAPOSITIVA, $xml)) {
                    throw new RuntimeException('No se pudo guardar la diapositiva.');
                }
            } finally {
                $cerrado = $archivo->close();
            }

            $contenido = $cerrado ? file_get_contents($temp) : false;
            if ($contenido === false) {
                throw new RuntimeException('No se pudo leer la lámina generada.');
            }
        } finally {
            unlink($temp);
        }

        return response()->streamDownload(static function () use ($contenido): void {
            echo $contenido;
        }, 'lamina_ejecutiva_contratas_vacantes_2027.pptx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function completarDiapositiva(string|false $xml, array $informe, Collection $establecimientos, array $filtros): string
    {
        $doc = new DOMDocument;
        if ($xml === false || ! $doc->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('La plantilla de la lámina no contiene una diapositiva válida.');
        }
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('p', 'http://schemas.openxmlformats.org/presentationml/2006/main');
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');

        $tablas = $xpath->query('//a:tbl');
        if ($tablas->length !== 2) {
            throw new RuntimeException('La plantilla debe contener las tablas de vacantes y docentes.');
        }
        $this->completarTabla($xpath, $tablas->item(0), $informe, 'vacantes', self::VACANTES);
        $this->completarTabla($xpath, $tablas->item(1), $informe, 'docentes', self::DOCENTES);

        foreach ($this->textos($informe, $establecimientos, $filtros) as $nombre => $valor) {
            $nodos = $xpath->query("//p:sp[p:nvSpPr/p:cNvPr[@name='$nombre']]/p:txBody//a:t");
            if ($nodos->length !== 1) {
                throw new RuntimeException('Falta un indicador en la plantilla de la lámina.');
            }
            $nodos->item(0)->textContent = $valor;
        }

        return $doc->saveXML();
    }

    private function completarTabla(DOMXPath $xpath, DOMElement $tabla, array $informe, string $seccion, array $indicadores): void
    {
        $filas = $xpath->query('./a:tr', $tabla);
        if ($filas->length !== count($indicadores) + 1) {
            throw new RuntimeException('La plantilla contiene una cantidad inesperada de filas.');
        }
        $indice = 1;
        $bloques = array_keys(DotacionDisposicionDatos::BLOQUES);
        foreach ($indicadores as $clave => $etiqueta) {
            $celdas = $xpath->query('./a:tc', $filas->item($indice++));
            if ($celdas->length !== count($bloques) + 2 || trim($celdas->item(0)->textContent) !== $etiqueta) {
                throw new RuntimeException('La plantilla contiene un indicador inesperado.');
            }

            $valores = array_map(fn ($bloque) => $this->indicador($informe[$bloque][$seccion], $clave), $bloques);
            $valores[] = [
                'cantidad' => $clave === 'exceso' ? null : array_sum(array_column($valores, 'cantidad')),
                'horas' => array_sum(array_column($valores, 'horas')),
            ];
            foreach ($valores as $columna => $valor) {
                $texto = $xpath->query('.//a:t', $celdas->item($columna + 1));
                if ($texto->length !== 1) {
                    throw new RuntimeException('Una celda de la plantilla no admite el indicador.');
                }
                $horas = DotacionEstablecimientoCalculator::formatHoras($valor['horas']);
                $texto->item(0)->textContent = $valor['cantidad'] === null
                    ? $horas.' h'
                    : number_format($valor['cantidad'], 0, ',', '.').' / '.$horas;
            }
        }
    }

    private function indicador(array $seccion, string $clave): array
    {
        return match ($clave) {
            'exceso' => ['cantidad' => null, 'horas' => $seccion['exceso']],
            'registradas' => ['cantidad' => $seccion['destinaciones']->count(), 'horas' => (float) $seccion['destinaciones']->sum('horas')],
            default => $seccion['resumen'][$clave],
        };
    }

    private function textos(array $informe, Collection $establecimientos, array $filtros): array
    {
        $comuna = $filtros['comuna'] ?? null;
        $establecimiento = isset($filtros['establecimiento_id'])
            ? ($establecimientos->get($filtros['establecimiento_id'])?->nombre_establecimiento ?? 'Establecimiento sin coincidencias')
            : null;
        $alcance = implode(', ', array_filter([$comuna, $establecimiento])) ?: 'Todos los establecimientos';

        $requeridas = round(array_sum(array_map(fn ($bloque) => $bloque['vacantes']['resumen']['horas']['horas'], $informe)), 2);
        $saldos = array_map(fn ($bloque) => $bloque['vacantes']['resumen']['sin_cobertura']['horas'], $informe);
        $pendientes = round(array_sum($saldos), 2);
        $cubiertas = round($requeridas - $pendientes, 2);
        $fmt = DotacionEstablecimientoCalculator::formatHoras(...);
        $contexto = 'sin cubrir en la selección';
        if ($pendientes > 0) {
            arsort($saldos);
            $mayor = reset($saldos);
            if (count(array_keys($saldos, $mayor, true)) === 1) {
                $contexto = 'sin cubrir. '.DotacionDisposicionDatos::BLOQUES[array_key_first($saldos)].' concentra '.$fmt($mayor).' h.';
            }
        }

        return [
            'Alcance' => Str::limit(Str::squish($alcance), 105),
            'Cobertura horaria' => $requeridas > 0 ? number_format($cubiertas / $requeridas * 100, 1, ',', '.').' %' : '0 h',
            'Base del porcentaje' => $requeridas > 0 ? $fmt($cubiertas).' de '.$fmt($requeridas).' horas con cobertura registrada' : 'Sin horas de cupos en la selección',
            'Horas sin cubrir' => $fmt($pendientes).' h',
            'Contexto de la brecha' => $contexto,
            'Fuente' => 'SGA, Informe de contratas y vacantes 2027, generado el '.now()->format('d/m/Y').'.',
        ];
    }
}
