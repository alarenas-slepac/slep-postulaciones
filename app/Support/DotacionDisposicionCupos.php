<?php

namespace App\Support;

use App\Services\Dotacion\ContratacionHabilitacionService;
use Illuminate\Support\Collection;

/** Cupos por persona y bloque; la ocupación se lee siempre del registro vigente. */
class DotacionDisposicionCupos
{
    public static function clave(string $bloque, string $tipo, string $persona): string
    {
        return hash('sha256', implode('|', [$bloque, $tipo, $persona]));
    }

    public static function identidadVacante(object $vacante): string
    {
        return DotacionEstablecimientoCalculator::normalizeRut(ContratacionHabilitacionService::rutVirtual((int) $vacante->id));
    }

    public static function claveVacante(object $vacante): string
    {
        return self::clave($vacante->bloque, 'cupos', self::identidadVacante($vacante));
    }

    public static function opciones(array $referencias, Collection $distribuciones, array $horasPlanificadas = []): Collection
    {
        $cupos = collect();
        foreach ($referencias as $bloque => $referencia) {
            foreach ($referencia['detalles'] ?? [] as $detalle) {
                $persona = (string) ($detalle['persona'] ?? '');
                if ($persona === '' || (float) ($detalle['horas'] ?? 0) <= 0) { continue; }
                $tipo = (string) $detalle['tipo'];
                $clave = self::clave($bloque, $tipo, $persona);
                $cupo = $cupos->get($clave, [
                    'clave' => $clave, 'bloque' => $bloque, 'tipo' => $tipo, 'persona' => $persona,
                    'nombre' => $detalle['nombre'] ?? (($tipo === 'cupos' ? 'Cupo ' : 'Contrata ').$persona),
                    'titulo' => $detalle['titulo'] ?? 'Sin título declarado', 'areas' => [], 'niveles' => [], 'horas' => 0,
                ]);
                $cupo['horas'] += (int) round((float) $detalle['horas'] * 100);
                $cupo['areas'] = array_values(array_unique([...$cupo['areas'], ...array_filter([$detalle['area'] ?? ''])]));
                $cupo['niveles'] = array_values(array_unique([...$cupo['niveles'], ...($detalle['niveles'] ?? [])]));
                $cupos->put($clave, $cupo);
            }
        }
        $porCupo = $distribuciones->groupBy(fn ($r) => $r->antecedente['destino_cupo']['clave'] ?? '');

        return $cupos->map(function ($cupo) use ($porCupo, $horasPlanificadas): array {
            $registros = $porCupo->get($cupo['clave'], collect());
            $destinadas = (int) round((float) $registros->sum('horas') * 100);
            $planificadas = $horasPlanificadas[$cupo['clave']] ?? 0;
            $cupo['disponibles'] = max(0, $cupo['horas'] - $destinadas - $planificadas) / 100;
            $cupo['horas'] /= 100;
            $cupo['destinadas'] = $destinadas / 100;
            $cupo['planificadas'] = $planificadas / 100;
            $cupo['estado'] = match (true) {
                $cupo['disponibles'] <= 0 => 'Ya destinado',
                $planificadas > 0 => 'Cobertura parcial',
                $destinadas > 0 => 'Parcialmente destinado',
                default => 'Disponible',
            };
            $cupo['destinaciones'] = $registros->map(fn ($r) => [
                'id' => $r->id, 'nombre' => $r->antecedente['nombre'] ?? 'Docente',
                'origen' => $r->antecedente['establecimiento'] ?? '', 'horas' => (float) $r->horas,
            ])->values()->all();
            $cupo['label'] = (DotacionDisposicionDatos::BLOQUES[$cupo['bloque']] ?? $cupo['bloque']).' · '.$cupo['nombre']
                .' · '.$cupo['titulo'].' · '.DotacionEstablecimientoCalculator::formatHoras($cupo['disponibles']).' h disponibles'
                .' · '.$cupo['estado'].($planificadas > 0 ? ' · '.DotacionEstablecimientoCalculator::formatHoras($cupo['planificadas']).' h de cobertura planificada' : '');

            return $cupo;
        })->values();
    }
}
