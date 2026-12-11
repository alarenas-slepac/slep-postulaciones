<?php

namespace App\Services\Dotacion;

use App\Models\DotacionDocenteAsignacion;
use App\Models\DotacionSobredotacionJustificacion;
use App\Models\EstablecimientoCurso;
use App\Support\DotacionAsignacionCalculator;
use App\Support\DotacionEstablecimientoCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DotacionVacanteEnsenanza2027
{
    public const TABLA = 'dotacion_contrata_habilitaciones';

    public static function disponible(): bool
    {
        return Schema::hasColumn(self::TABLA, 'ensenanza_revision');
    }

    public static function asignacionesPorCupo(Collection $cupos, bool $incluirCursos = false): Collection
    {
        if ($cupos->isEmpty() || ! Schema::hasTable('dotacion_docente_asignaciones')) {
            return collect();
        }

        $ruts = $cupos->map(fn ($cupo) => ContratacionHabilitacionService::rutVirtual((int) $cupo->id));
        $identidades = $ruts->map(DotacionEstablecimientoCalculator::normalizeRut(...));
        $rutsHistoricos = $ruts->concat($identidades);
        $hayCursos = $incluirCursos && Schema::hasTable('establecimiento_cursos') && Schema::hasTable('cursos');
        $asignaciones = DotacionDocenteAsignacion::query()
            ->whereIn('anio', $cupos->pluck('anio')->unique())->where('estado', 'activa')
            ->where('tipo_asignacion', '!=', 'reserva_no_normativa')
            ->whereIn('establecimiento_id', $cupos->pluck('establecimiento_id')->unique())
            ->where(fn ($q) => $q->whereIn('docente_rut_normalizado', $rutsHistoricos)->orWhereIn('docente_rut', $rutsHistoricos))
            ->where(fn ($q) => $q->where('horas_contrato', '>', 0)->orWhere('horas_plan_pedagogicas', '>', 0))
            ->when($hayCursos, fn ($q) => $q->with('establecimientoCurso.curso'))
            ->when($hayCursos && Schema::hasTable('dotacion_curso_combinado_miembros'),
                fn ($q) => $q->with('cursoCombinado.miembros.curso.curso'))
            ->orderBy('id')->get()
            ->filter(fn ($fila) => DotacionAsignacionCalculator::coverageEstamento($fila) === 'docente')
            ->groupBy(fn ($fila) => $fila->establecimiento_id.'|'.$fila->anio.'|'.DotacionEstablecimientoCalculator::normalizeRut(
                $fila->docente_rut_normalizado ?: $fila->docente_rut
            ));

        return $cupos->mapWithKeys(fn ($cupo, $indice) => [
            $cupo->id => $asignaciones->get($cupo->establecimiento_id.'|'.$cupo->anio.'|'.$identidades[$indice], collect()),
        ]);
    }

    public function paraCupos(Collection $cupos, ?Collection $asignadas = null): Collection
    {
        $asignadas ??= self::asignacionesPorCupo($cupos, incluirCursos: true);

        return $cupos->mapWithKeys(function ($cupo) use ($asignadas): array {
            $referencias = $this->referencias($asignadas->get($cupo->id, collect()));
            $perfil = self::perfilGuardado($cupo);

            return [$cupo->id => $referencias + [
                'niveles' => $perfil['niveles'] ?? $referencias['niveles_asignados'],
                'areas' => $perfil['areas'] ?? [],
            ]];
        });
    }

    public static function perfilGuardado(object $cupo): array
    {
        return json_decode($cupo->ensenanza_revision ?? 'null', true) ?? [];
    }

    public static function opcionesAreas(array $areasGuardadas): Collection
    {
        return DotacionSobredotacionJustificacion::areasDocentesActivas()->pluck('nombre', 'id')
            ->union(collect($areasGuardadas)->pluck('nombre', 'id'));
    }

    public function referencias(Collection $asignaciones): array
    {
        $niveles = $cursos = $asignaturas = $funciones = [];
        foreach ($asignaciones as $asignacion) {
            $grupo = $asignacion->getRelations()['cursoCombinado'] ?? null;
            $combinado = $grupo && $grupo->establecimiento_id === $asignacion->establecimiento_id && $grupo->anio === $asignacion->anio;
            $secciones = $combinado ? $grupo->miembros->pluck('curso') : collect([$asignacion->getRelations()['establecimientoCurso'] ?? null]);
            $secciones = $secciones->filter(fn ($seccion) => $seccion && $seccion->establecimiento_id === $asignacion->establecimiento_id
                && $seccion->anio === $asignacion->anio);
            if ($combinado) {
                $miembros = $secciones->sortBy([['curso.orden', 'asc'], ['id', 'asc']])->map($this->nombreSeccion(...))->implode(' + ');
                $cursos['combinado-'.$grupo->id] = $miembros === '' ? $grupo->nombre : $grupo->nombre.' ('.$miembros.')';
            } elseif ($seccion = $secciones->first()) {
                $cursos[$seccion->id] = $this->nombreSeccion($seccion);
            }

            foreach ($secciones as $seccion) {
                $nivel = Str::lower(Str::ascii($seccion->curso?->nivel_educativo ?? ''));
                $clave = match (true) {
                    Str::contains($nivel, ['epja', 'adult']) => 'epja',
                    Str::contains($nivel, ['especial', 'laboral']) => 'especial',
                    str_contains($nivel, 'parvul') => 'parvularia',
                    str_contains($nivel, 'basic') => 'basica',
                    str_contains($nivel, 'media') => 'media',
                    default => null,
                };
                if ($clave !== null) {
                    $niveles[$clave] = true;
                }
            }

            if (in_array($asignacion->tipo_asignacion, ['pie_colaborativo', 'pie_educadora_diferencial'], true)) {
                $niveles['pie'] = true;
            } elseif ($asignacion->tipo_asignacion === 'acompanamiento_parvularia') {
                $niveles['parvularia'] = true;
            }

            $nombre = trim((string) $asignacion->asignatura_nombre);
            $tipoFuncion = match ($asignacion->tipo_asignacion) {
                'otra_funcion' => 'Función no normativa',
                'plan_normativo', 'funcion_directiva', 'funcion_tecnico_pedagogica' => $asignacion->dotacion_funcion_id > 0
                    ? 'Función no normativa' : $asignacion->tipo_label,
                default => null,
            };
            if ($tipoFuncion !== null) {
                $funcion = $nombre !== '' && Str::lower($tipoFuncion) !== Str::lower($nombre) ? $tipoFuncion.' · '.$nombre : $tipoFuncion;
                $funciones[Str::lower($funcion)] ??= $funcion;
            } elseif ($nombre !== '' && ($asignacion->asignatura_id
                || in_array($asignacion->tipo_asignacion, ['plan_estudio', 'acompanamiento_parvularia'], true))) {
                $asignaturas[Str::lower($nombre)] ??= $nombre;
            }
        }

        return [
            'niveles_asignados' => array_keys(array_intersect_key(DotacionSobredotacionJustificacion::NIVELES_ENSENANZA, $niveles)),
            'cursos' => array_values(array_unique($cursos)),
            'asignaturas' => array_values($asignaturas),
            'funciones' => array_values($funciones),
        ];
    }

    private function nombreSeccion(EstablecimientoCurso $seccion): string
    {
        $nombre = trim((string) $seccion->nombre_seccion) ?: ($seccion->curso?->nombre ?? 'Curso');
        return $seccion->letra && ! str_ends_with($nombre, ' '.$seccion->letra)
            ? $nombre.' '.$seccion->letra : $nombre;
    }
}
