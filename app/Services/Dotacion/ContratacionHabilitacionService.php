<?php

namespace App\Services\Dotacion;

use App\Models\Establecimiento;
use App\Support\DotacionAsignacionCalculator;
use App\Support\DotacionEstablecimientoCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ContratacionHabilitacionService
{
    public const BLOQUES = ['plan_estudio', 'parvularia', 'pie'];

    public static function rutVirtual(int $id): string
    {
        return 'VACANTE-'.$id;
    }

    public static function idVirtual(?string $rut): ?int
    {
        return preg_match('/^VACANTE[-_](\d+)$/i', trim((string) $rut), $matches)
            ? (int) $matches[1]
            : null;
    }

    public static function esRutVirtual(?string $rut): bool
    {
        return self::idVirtual($rut) !== null;
    }

    /** @return Collection<int, array<string, mixed>> */
    public function docentesVirtuales(Establecimiento $establecimiento, int $anio, bool $incluirAsignaciones = true): Collection
    {
        if (! Schema::hasTable('dotacion_contrata_habilitaciones')) {
            return collect();
        }

        $cupos = DB::table('dotacion_contrata_habilitaciones')
            ->where('establecimiento_id', $establecimiento->getKey())
            ->where('anio', $anio)
            ->orderBy('id')
            ->get();
        $asignaciones = $incluirAsignaciones && $cupos->isNotEmpty()
            ? DotacionAsignacionCalculator::assignmentsByRut($establecimiento, $anio) : [];

        return $cupos->map(function ($cupo) use ($asignaciones): array {
            $rut = self::rutVirtual((int) $cupo->id);
            $rutNormalizado = DotacionEstablecimientoCalculator::normalizeRut($rut);
            $detalle = $asignaciones[$rutNormalizado] ?? [];
            $horas = (float) $cupo->horas;
            $asignadas = round((float) collect($detalle['items'] ?? [])->sum('horas_contrato'), 2);
            $parvularia = $cupo->bloque === 'parvularia';
            $diferencia = round($horas - $asignadas, 2);
            [$estadoKey, $estadoLabel, $estadoClase, $estadoDetalle] = match (true) {
                $diferencia < -0.01 => ['sobrecarga', 'Sobrecarga', 'text-bg-danger', 'Las horas asignadas superan las horas del cupo.'],
                $diferencia > 0.01 && $asignadas <= 0.01 => ['pendiente_asignacion', 'Pendiente asignación', 'text-bg-secondary', 'El cupo suma contrato al bloque y aún no registra asignaciones.'],
                $diferencia > 0.01 => ['faltan_horas', 'Faltan horas', 'text-bg-info', 'El cupo mantiene horas disponibles para asignar.'],
                default => ['cuadra', 'Cuadra', 'text-bg-success', 'Las horas del cupo y sus asignaciones cuadran.'],
            };

            return [
                'rut' => $rut,
                'rut_normalizado' => $rutNormalizado,
                'nombre' => 'Docente por contratar #'.$cupo->id.' · '.(NoRenovacionService::BLOQUES[$cupo->bloque] ?? $cupo->bloque),
                'titulo' => $cupo->titulo ?? ($parvularia ? 'Pedagogía en Educación de Párvulos' : ($cupo->bloque === 'pie' ? 'Pedagogía en Educación Diferencial' : 'Sin título declarado')),
                'funcion' => $cupo->funcion ?? ($parvularia ? 'Educadora de Párvulos por contratar' : ($cupo->bloque === 'pie' ? 'Educadora Diferencial por contratar' : 'Docente por contratar')),
                'estamento' => 'Docente',
                'estamento_cobertura' => 'docente',
                'horas_contrato' => $horas,
                'horas_contrato_base' => $horas,
                'horas_excluidas' => 0.0,
                'horas_planta' => 0.0,
                'horas_contrata' => $horas,
                'horas_asignadas_total' => $asignadas,
                'horas_aula' => (float) ($detalle['aula'] ?? 0),
                'horas_aula_65_35' => (float) ($detalle['aula_65_35'] ?? 0),
                'horas_aula_60_40' => (float) ($detalle['aula_60_40'] ?? 0),
                'horas_contrato_65_35' => (float) ($detalle['contrato_65_35'] ?? 0),
                'horas_contrato_60_40' => (float) ($detalle['contrato_60_40'] ?? 0),
                'horas_contrato_especial' => (float) ($detalle['contrato_especial'] ?? 0),
                'horas_funciones_total' => (float) ($detalle['funciones_total'] ?? 0),
                'horas_reservadas_no_normativas' => (float) ($detalle['reservadas_no_normativas'] ?? 0),
                'horas_directivas' => (float) ($detalle['directivas'] ?? 0),
                'horas_tecnico_pedagogicas' => (float) ($detalle['tecnico_pedagogicas'] ?? 0),
                'horas_pie' => (float) ($detalle['pie'] ?? 0),
                'horas_planes' => (float) ($detalle['planes'] ?? 0),
                'horas_otras_funciones' => (float) ($detalle['otras'] ?? 0),
                'diferencia' => $diferencia,
                'estado_cuadratura' => ['key' => $estadoKey, 'label' => $estadoLabel, 'class' => $estadoClase, 'detalle' => $estadoDetalle],
                'asignaciones' => $detalle['items'] ?? collect(),
                'financiamiento' => collect($detalle['subvenciones'] ?? [])->pluck('subvencion')->join(' / ') ?: 'Por definir',
                'niveles_declarados' => 'Cupo planificado',
                'tipo_contrato' => 'Por contratar',
                'fecha_antiguedad' => null,
                'tramo' => null,
                'declaracion' => null,
                'fuente_contrato' => 'dotacion_contrata_habilitaciones',
                'cupo_contrata_id' => (int) $cupo->id,
                'cupo_bloque' => (string) $cupo->bloque,
                'mes' => null,
                'anio' => (int) $cupo->anio,
            ];
        });
    }

    public function docenteVirtual(Establecimiento $establecimiento, int $anio, string $rut): ?array
    {
        $id = self::idVirtual($rut);
        if ($id === null) {
            return null;
        }

        return $this->docentesVirtuales($establecimiento, $anio)
            ->first(fn (array $docente) => $docente['cupo_contrata_id'] === $id);
    }

    public static function brecha(array $resumen, string $bloque): float
    {
        return match ($bloque) {
            'plan_estudio' => round((float) ($resumen['brecha_dotacion_general'] ?? 0), 2),
            'parvularia' => round((float) ($resumen['contrato_educacion_parvularia_mas_trabajo_colaborativo_pie'] ?? 0)
                - (float) ($resumen['horas_contrato_docentes_parvularia'] ?? 0), 2),
            'pie' => round((float) ($resumen['horas_contrato_pie_necesarias'] ?? 0)
                - (float) ($resumen['horas_contrato_docente_pie'] ?? 0), 2),
            default => throw ValidationException::withMessages(['bloque' => 'Bloque de dotación no válido.']),
        };
    }

    public function habilitar(Establecimiento $establecimiento, int $anio, string $bloque, int $cantidad, float $horas, ?int $userId): void
    {
        if ($anio < 2020 || $anio > 2100) {
            throw ValidationException::withMessages(['anio' => 'Seleccione un año entre 2020 y 2100.']);
        }
        if (! in_array($bloque, self::BLOQUES, true)) {
            throw ValidationException::withMessages(['bloque' => 'Bloque de dotación no válido.']);
        }

        $horasCent = (int) round($horas * 100);
        if ($cantidad < 1 || $cantidad > 100 || $horasCent < 1 || $horasCent > 4400) {
            throw ValidationException::withMessages(['horas' => 'Indique entre 0,01 y 44 horas por funcionario y una cantidad entre 1 y 100.']);
        }

        DB::transaction(function () use ($establecimiento, $anio, $bloque, $cantidad, $horasCent, $userId): void {
            // Serializa la creación y el retiro de cupos del establecimiento.
            Establecimiento::query()->whereKey($establecimiento->getKey())->lockForUpdate()->firstOrFail();

            $now = now();
            $rows = [];
            for ($index = 0; $index < $cantidad; $index++) {
                $rows[] = [
                    'establecimiento_id' => $establecimiento->getKey(),
                    'anio' => $anio,
                    'bloque' => $bloque,
                    'horas' => $horasCent / 100,
                    'created_by' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('dotacion_contrata_habilitaciones')->insert($rows);
        });
    }

    public function revocar(Establecimiento $establecimiento, int $anio, int $id): bool
    {
        return DB::transaction(function () use ($establecimiento, $anio, $id): bool {
            Establecimiento::query()->whereKey($establecimiento->id)->lockForUpdate()->firstOrFail();
            $cupo = DB::table('dotacion_contrata_habilitaciones')
                ->where('id', $id)
                ->where('establecimiento_id', $establecimiento->getKey())
                ->where('anio', $anio)
                ->lockForUpdate()
                ->first();
            if (! $cupo) {
                return false;
            }
            DotacionVacanteCobertura2027::verificarCupoLibre($cupo);

            if (! empty($cupo->no_renovacion_id)) {
                return app(NoRenovacionService::class)->anular($establecimiento, $anio, (int) $cupo->no_renovacion_id, auth()->id());
            }

            $asignado = Schema::hasTable('dotacion_docente_asignaciones') && DB::table('dotacion_docente_asignaciones')
                ->where('establecimiento_id', $establecimiento->getKey())
                ->where('anio', $anio)
                ->where('docente_rut_normalizado', DotacionEstablecimientoCalculator::normalizeRut(self::rutVirtual($id)))
                ->where('estado', 'activa')
                ->exists();
            if ($asignado) {
                throw ValidationException::withMessages([
                    'habilitacion' => 'Retire primero las horas asignadas al docente por contratar.',
                ]);
            }

            return DB::table('dotacion_contrata_habilitaciones')->where('id', $id)->delete() === 1;
        });
    }

    protected function resumen(Establecimiento $establecimiento, int $anio): array
    {
        return DotacionEstablecimientoCalculator::build($establecimiento, $anio)['resumen'];
    }
}
