<?php

namespace App\Services\Dotacion;

use App\Models\DotacionDocenteDistribucion;
use App\Models\Establecimiento;
use App\Support\DotacionDisposicionCupos;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionLecturaCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DotacionContrataCobertura2027
{
    public function __construct(private DocentesDisposicionService $disposicion, private DotacionVacanteCobertura2027 $vacantes) {}

    public static function grupos(): array
    {
        return array_intersect_key(DotacionVacanteCobertura2027::GRUPOS, array_flip(['destinacion', 'baja']));
    }

    public static function disponible(): bool
    {
        return Schema::hasTable('dotacion_docente_distribuciones') && DotacionRevisionService::disponible();
    }

    public function paraEstablecimientos(Collection $grupos, string $bloque): Collection
    {
        $ids = $grupos->pluck('establecimiento.id');
        $finalizados = DotacionRevisionService::vigentes(2027)->whereIn('establecimiento_id', $ids)->pluck('establecimiento_id');
        $destinaciones = DotacionDocenteDistribucion::query()->where('anio', 2027)->whereIn('destino_id', $ids)
            ->whereNull('anulada_at')->orderBy('id')->get()->groupBy('destino_id');

        return $grupos->map(function ($grupo) use ($finalizados, $destinaciones, $bloque) {
            $ee = $grupo['establecimiento'];
            $cupos = $this->cupos($ee, $grupo['docentes'], $destinaciones->get($ee->id, collect()))
                ->where('bloque', $bloque)->groupBy('persona');
            $grupo['finalizado'] = $finalizados->contains($ee->id);
            $grupo['docentes'] = $grupo['docentes']->map(fn ($docente) => $docente + [
                'reemplazos' => $cupos->get($docente['rut_normalizado'], collect()),
            ]);

            return $grupo;
        });
    }

    public function cargar(int $establecimiento, string $clave): array
    {
        abort_unless(self::disponible(), 503);
        $ee = DocentesDisposicionService::establecimientos()->where('rbd', '>', 0)->findOrFail($establecimiento);
        $destinaciones = $this->registros($establecimiento, $clave)->whereNull('anulada_at')->orderBy('id')->get();
        $cupos = DotacionLecturaCache::ejecutar(fn () => $this->cupos(
            $ee, DotacionEstablecimientoCalculator::docentes($ee, 2027), $destinaciones
        ));
        $cupo = $cupos->firstWhere('clave', $clave);
        abort_unless($cupo, 404);

        return $cupo;
    }

    private function cupos(Establecimiento $ee, Collection $docentes, Collection $destinaciones): Collection
    {
        $registros = $destinaciones->groupBy(fn ($registro) => data_get($registro->antecedente, 'destino_cupo.clave'));

        return DotacionDisposicionCupos::opciones(DotacionDisposicionDatos::referenciasContratas($ee, $docentes, 2027), $destinaciones)
            ->map(fn ($cupo) => array_replace($cupo, [
                'establecimiento_id' => $ee->id,
                'id_modal' => $ee->id.'-'.$cupo['clave'],
                'saldo' => (int) round($cupo['disponibles'] * 100),
                'exceso' => max(0, (int) round(($cupo['destinadas'] - $cupo['horas']) * 100)),
                'destinaciones' => $registros->get($cupo['clave'], collect()),
            ]));
    }

    public function opciones(array $cupo, string $grupo, array $filtros = [], bool $usarCache = true): Collection
    {
        return $cupo['saldo'] > 0
            ? DotacionLecturaCache::ejecutar(fn () => $this->vacantes->destinaciones((object) $cupo, $grupo, $usarCache, $filtros, soloTitulares: true))
            : collect();
    }

    public function guardar(int $establecimiento, string $clave, array $datos, int $usuario): string
    {
        $cupo = $this->cargar($establecimiento, $clave);
        if ($cupo['saldo'] <= 0 || $cupo['saldo'] !== (int) $datos['horas_pendientes']) {
            throw ValidationException::withMessages(['opcion' => 'Las horas pendientes de la contrata cambiaron. Revise la cobertura actual.']);
        }
        $docente = $this->opciones($cupo, $datos['grupo'], usarCache: false)->firstWhere('opcion', $datos['opcion']);
        if (! $docente) {
            throw ValidationException::withMessages(['opcion' => 'El titular seleccionado ya no está disponible para este reemplazo.']);
        }
        $this->disposicion->guardar(array_replace($docente, [
            'destino_id' => $establecimiento, 'destino_cupo' => $clave, 'horas' => $datos['horas'],
            'horas_pendientes' => $datos['horas_pendientes'], 'solicitud_uuid' => (string) Str::uuid(),
        ]), $usuario, reemplazoContrata: true);

        return $cupo['bloque'];
    }

    public function ajustar(int $establecimiento, string $clave, int $id, array $datos, int $usuario): string
    {
        $registro = $this->registros($establecimiento, $clave)->where('tipo_horas', 'titular')->findOrFail($id);
        $this->disposicion->guardar(array_replace($datos, [
            'anio' => 2027, 'origen_id' => $registro->origen_id, 'destino_id' => $establecimiento,
            'rut' => $registro->docente_rut_normalizado, 'bloque' => $registro->bloque, 'tipo_horas' => $registro->tipo_horas,
            'destino_cupo' => $clave, 'observacion' => $registro->observacion,
        ]), $usuario, corregirId: $registro->id, reemplazoContrata: true);

        return $registro->antecedente['destino_cupo']['bloque'] ?? $registro->bloque;
    }

    public function liberar(int $establecimiento, string $clave, string $uuid, int $usuario): string
    {
        $registro = $this->registros($establecimiento, $clave)->where('solicitud_uuid', $uuid)->firstOrFail();
        $this->disposicion->anular($registro->id, 2027, 'Liberación desde Horas a contrata que se mantienen.', $usuario);

        return $registro->antecedente['destino_cupo']['bloque'] ?? $registro->bloque;
    }

    private function registros(int $establecimiento, string $clave)
    {
        abort_unless(self::disponible(), 503);

        return DotacionDocenteDistribucion::query()->where('anio', 2027)->where('destino_id', $establecimiento)
            ->where('antecedente->destino_cupo->tipo', 'contrata')->where('antecedente->destino_cupo->clave', $clave);
    }
}
