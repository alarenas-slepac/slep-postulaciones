<?php

namespace App\Support\Votaciones;

use App\Models\JornadaVotacion;
use App\Models\ProcesoVotacion;
use App\Models\ResultadoDiarioVotacion;
use Illuminate\Support\Collection;

final class PapeletasVotacion
{
    public static function para(JornadaVotacion $jornada, ?ResultadoDiarioVotacion $dia = null): array
    {
        if ($dia) {
            return self::deDias(collect([$dia]));
        }
        $exclusiva = self::exclusiva($jornada);
        if ($exclusiva) {
            return self::conCampos($exclusiva);
        }

        $papeletas = self::catalogo($jornada->procesos->pluck('codigo')->all());
        foreach ($jornada->procesos->sortBy('id') as $proceso) {
            $papeletas += self::personalizada($proceso);
        }

        return self::conCampos($papeletas);
    }

    public static function exclusiva(JornadaVotacion $jornada): array
    {
        $clave = config('votaciones.papeleta_por_jornada')[strtolower($jornada->slug)] ?? null;

        return $clave ? [$clave => config('votaciones.papeletas')[$clave]] : [];
    }

    public static function catalogo(array $codigos): array
    {
        $codigos = array_map('strtoupper', $codigos);

        return array_filter(config('votaciones.papeletas'), fn (array $p) => in_array($p['proceso'], $codigos, true));
    }

    private static function personalizada(ProcesoVotacion $proceso): array
    {
        $papeleta = $proceso->papeleta;

        return $papeleta ? [$papeleta['clave'] => $papeleta] : [];
    }

    public static function enUso(ProcesoVotacion $proceso): bool
    {
        // También protege días de jornadas que ya no tienen asociado este proceso.
        return $proceso->papeleta && ResultadoDiarioVotacion::query()
            ->whereNotNull('conteos->'.$proceso->papeleta['clave'])->exists();
    }

    public static function deDias(Collection $dias): array
    {
        $claves = $dias->flatMap(fn ($dia) => array_keys($dia->conteos))->unique()->all();
        $papeletas = array_intersect_key(config('votaciones.papeletas'), array_flip($claves));
        $personalizadas = array_filter($claves, fn ($clave) => str_starts_with($clave, 'proceso_'));
        if ($personalizadas) {
            // El orden debe ser el mismo en la revisión y en la huella del consolidado.
            $procesos = ProcesoVotacion::query()->whereIn('papeleta->clave', $personalizadas)->orderBy('id')->get();
            foreach ($procesos as $proceso) {
                $papeletas += self::personalizada($proceso);
            }
        }

        return self::conCampos($papeletas);
    }

    private static function conCampos(array $papeletas): array
    {
        foreach ($papeletas as &$papeleta) {
            $papeleta['campos'] = $papeleta['opciones'] + ['nulos' => 'Nulos', 'blancos' => 'Blancos'];
        }

        return $papeletas;
    }

    /** Totales por papeleta: nunca sumar papeletas diferentes como personas. */
    public static function resumir(array $papeletas, Collection $dias): array
    {
        $resumen = [];
        foreach ($papeletas as $clave => $papeleta) {
            $conteos = array_fill_keys(array_keys($papeleta['campos']), 0);
            foreach ($dias as $dia) {
                foreach ($conteos as $opcion => &$cantidad) {
                    $cantidad += (int) ($dia->conteos[$clave][$opcion] ?? 0);
                }
                unset($cantidad);
            }
            $validos = array_sum(array_intersect_key($conteos, $papeleta['opciones']));
            $resumen[$clave] = array_replace($papeleta, ['conteos' => $conteos, 'validos' => $validos, 'emitidos' => array_sum($conteos)]);
        }

        return $resumen;
    }
}
