<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Reglas compartidas por el selector y la validación de asignaciones de 2027. */
final class DotacionAsignacionElegibilidad2027
{
    /** Usar la necesidad del plan vigente, no el nombre enviado en el formulario. */
    public static function esReligion(array $necesidad): bool
    {
        if (($necesidad['tipo_asignacion'] ?? '') !== 'plan_estudio') { return false; }
        $nombre = trim((string) ($necesidad['asignatura_oficial'] ?? ''));
        if ($nombre === '') { $nombre = (string) ($necesidad['asignatura_nombre'] ?? $necesidad['titulo'] ?? ''); }

        return preg_match('/\bRELIGION\b/', Str::upper(Str::ascii($nombre))) === 1;
    }

    public static function esLibreDisposicion(array $necesidad): bool
    {
        return ($necesidad['tipo_asignacion'] ?? '') === 'plan_estudio'
            && (($necesidad['subtipo_asignacion'] ?? '') === 'libre_disposicion'
                || (($necesidad['curso_combinado'] ?? false)
                    && ($necesidad['curso_combinado_libre_disposicion'] ?? false)));
    }

    public static function cupoGeneralPuedeImpartirLibreDisposicion(array $persona, array $necesidad): bool
    {
        return ! empty($persona['cupo_contrata_id'])
            && ($persona['cupo_bloque'] ?? '') === 'plan_estudio'
            && self::esLibreDisposicion($necesidad);
    }

    public static function cupoGeneralAdmiteSaldoFraccionario(array $persona, array $necesidad, float $saldo): bool
    {
        // Con saldo cero, las horas de aula ya asignadas podrían cubrir
        // otra fracción dentro del mismo tramo. Al guardar se valida el total.
        return self::cupoGeneralPuedeImpartirLibreDisposicion($persona, $necesidad)
            && ($saldo > 0 || ($saldo === 0.0 && (float) ($persona['horas_aula'] ?? 0) > 0));
    }

    public static function esTrabajoColaborativoSinPrelacion(array $asignacion): bool
    {
        return ($asignacion['tipo_asignacion'] ?? '') === 'pie_colaborativo';
    }

    public static function cupoDiferencialPuedeCubrirTrabajoColaborativo(array $persona, array $asignacion): bool
    {
        if (! self::esTrabajoColaborativoSinPrelacion($asignacion)
            || empty($persona['cupo_contrata_id'])
            || ($persona['cupo_bloque'] ?? '') !== 'pie'
            || ! DotacionProfesionDocenteResolver::perfilTitulo($persona)['es_educacion_diferencial']) {
            return false;
        }

        $perfil = Str::upper(Str::ascii(($persona['funcion'] ?? '').' '.($persona['titulo'] ?? '').' '.($persona['estamento'] ?? '')));

        return ! (str_contains($perfil, 'COORDINADOR') && str_contains($perfil, 'PIE'));
    }

    /** La asociación se comprueba por separado, tanto en el selector como al guardar. */
    public static function cupoGeneralPuedeImpartirParvularia(array $persona, array $necesidad, int $anio): bool
    {
        $curso = $necesidad['curso'] ?? null;

        return DotacionProceso2027Calculator::aplica($anio)
            && ! empty($persona['cupo_contrata_id'])
            && ($persona['estamento_cobertura'] ?? 'docente') === 'docente'
            && ($persona['cupo_bloque'] ?? '') === 'plan_estudio'
            && ($necesidad['tipo_asignacion'] ?? '') === 'plan_estudio'
            && $curso instanceof \App\Models\EstablecimientoCurso
            && DotacionProfesionDocenteResolver::esCursoNt($curso)
            && (DotacionParvulariaCalculator::conJec($curso, $necesidad['proporcion_key'] ?? null)
                || DotacionProfesionDocenteResolver::perfilTitulo($persona)['es_educacion_parvulos']);
    }

    /** Excepción específica para la asignatura del plan; no para Orientador(a). */
    public static function cupoDiferencialPuedeImpartirOrientacion(array $persona, array $necesidad): bool
    {
        if (empty($persona['cupo_contrata_id']) || ($persona['cupo_bloque'] ?? '') !== 'pie'
            || ! DotacionProfesionDocenteResolver::perfilTitulo($persona)['es_educacion_diferencial']
            || ($necesidad['tipo_asignacion'] ?? '') !== 'plan_estudio') {
            return false;
        }
        $curso = $necesidad['curso'] ?? $necesidad['establecimientoCurso'] ?? null;
        if (($necesidad['nivel'] ?? '') === 'parvularia'
            || ($curso instanceof \App\Models\EstablecimientoCurso && DotacionProfesionDocenteResolver::esCursoNt($curso))) {
            return false;
        }
        $nombre = trim((string) ($necesidad['asignatura_oficial'] ?? ''));
        if ($nombre === '') {
            $nombre = (string) ($necesidad['asignatura_nombre'] ?? $necesidad['titulo'] ?? $necesidad['nombre'] ?? '');
        }

        return Str::of($nombre)->ascii()->upper()->squish()->toString() === 'ORIENTACION';
    }

    public static function esFuncionSinPrelacion(array $asignacion): bool
    {
        return in_array($asignacion['tipo_asignacion'] ?? '', [
            'funcion_directiva', 'funcion_tecnico_pedagogica', 'plan_normativo', 'otra_funcion',
        ], true);
    }

    public static function puedeRecibirBolsaDiferencial(array $persona): bool
    {
        $perfil = DotacionProfesionDocenteResolver::perfilTitulo($persona);

        // La profesión declarada es autoritativa. Sólo la ausencia de título
        // y los marcadores de ausencia usados por el SGA admiten la excepción.
        return $perfil['es_educacion_diferencial']
            || in_array($perfil['titulo_normalizado'], ['', 'SIN TITULO', 'SIN TITULO DECLARADO'], true);
    }

    public static function excluidoDeOtrasFunciones(array $docente, array $asignacion): bool
    {
        return (bool) ($docente['sobredotacion_justificada'] ?? false)
            && (self::esFuncionSinPrelacion($asignacion)
                || ($asignacion['tipo_asignacion'] ?? '') === 'reserva_no_normativa');
    }

    public static function excluidoDeAsignacion(array $docente, array $asignacion): bool
    {
        return (bool) ($docente['no_renovacion_activa'] ?? false)
            || self::excluidoDeOtrasFunciones($docente, $asignacion)
            || ((bool) ($docente['sobredotacion_justificada'] ?? false)
                && in_array($asignacion['tipo_asignacion'] ?? '', [
                    'plan_estudio', 'acompanamiento_parvularia', 'pie_colaborativo', 'pie_educadora_diferencial',
                ], true));
    }

    /** @param Collection<int, array<string, mixed>> $docentes */
    public static function candidatosParaPrelacion(Collection $docentes, array $asignacion): Collection
    {
        $docentes = $docentes->reject(fn (array $docente) => self::excluidoDeAsignacion($docente, $asignacion))->values();

        return ($asignacion['tipo_asignacion'] ?? '') === 'pie_educadora_diferencial'
            ? $docentes->filter(fn (array $docente) => self::puedeRecibirBolsaDiferencial($docente))->values()
            : $docentes;
    }
}
