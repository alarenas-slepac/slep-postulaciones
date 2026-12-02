<?php

namespace App\Services\Certificados;

use App\Models\CertificadoImportacion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BaseHistoricaContratos
{
    private const TABLA = 'certificado_contratos_historicos';

    public function vigente(): Builder
    {
        return CertificadoImportacion::query()->where('es_vigente', true)
            ->whereNull('base_destino_id')
            ->whereIn('estado', CertificadoImportacion::ESTADOS_PROCESADOS)
            ->orderByDesc('activado_at')->orderByDesc('id');
    }

    public function exigirVigente(int $baseId): CertificadoImportacion
    {
        $base = $this->vigente()->first();
        if ($base?->id !== $baseId) {
            throw ValidationException::withMessages([
                'base' => 'La base seleccionada ya no está vigente. Verifica la base activa antes de continuar.',
            ]);
        }

        return $base;
    }

    public function registrar(int $baseId, array $contrato, int $usuarioId): CertificadoImportacion
    {
        return DB::transaction(function () use ($baseId, $contrato, $usuarioId) {
            $this->bloquearCambiosDeBase();
            $base = $this->exigirVigente($baseId);

            if ($base->contratos()->where('row_hash', $contrato['row_hash'])->exists()) {
                throw ValidationException::withMessages(['base' => 'Este contrato ya está en la base vigente.']);
            }

            DB::table(self::TABLA)->insert($contrato + ['importacion_id' => $base->id]);

            return CertificadoImportacion::query()->create([
                'nombre_archivo' => 'Registro manual',
                'ruta_archivo' => '',
                'hash_archivo' => hash('sha256', 'registro-manual:'.Str::uuid()),
                'estado' => 'procesado',
                'base_destino_id' => $base->id,
                'subido_por' => $usuarioId,
                'total_filas' => 1,
                'filas_validas' => 1,
                'filas_incorporadas' => 1,
                'procesado_at' => now(),
            ]);
        }, 3);
    }

    public function incorporar(CertificadoImportacion $carga): int
    {
        return DB::transaction(function () use ($carga) {
            $this->bloquearCambiosDeBase();
            $carga = CertificadoImportacion::query()->lockForUpdate()->findOrFail($carga->id);
            abort_unless(
                $carga->base_destino_id && in_array($carga->estado, CertificadoImportacion::ESTADOS_PROCESADOS, true),
                422,
                'Solo se puede incorporar una carga complementaria procesada.',
            );

            if ($carga->filas_incorporadas !== null) {
                return $carga->filas_incorporadas;
            }
            $base = $this->exigirVigente($carga->base_destino_id);

            $columnas = [
                'fila_origen', 'rut_normalizado', 'nombre', 'establecimiento', 'comuna', 'fecha_ingreso',
                'fecha_finiquito', 'termino_indefinido', 'calidad_juridica', 'regimen_juridico', 'row_hash',
            ];
            $nuevos = DB::table(self::TABLA.' as origen')
                ->leftJoin(self::TABLA.' as destino', function ($join) use ($base) {
                    $join->on('destino.row_hash', '=', 'origen.row_hash')->where('destino.importacion_id', $base->id);
                })
                ->where('origen.importacion_id', $carga->id)
                ->whereNull('destino.id')
                ->selectRaw('? as importacion_id', [$base->id])
                ->addSelect(array_map(fn (string $columna) => 'origen.'.$columna, $columnas))
                ->selectRaw('? as created_at, ? as updated_at', [now(), now()])
                ->orderBy('origen.id');

            $incorporadas = DB::table(self::TABLA)->insertUsing(['importacion_id', ...$columnas, 'created_at', 'updated_at'], $nuevos);
            $carga->update(['filas_incorporadas' => $incorporadas]);

            return $incorporadas;
        }, 3);
    }

    public function activar(CertificadoImportacion $base): void
    {
        DB::transaction(function () use ($base) {
            $this->bloquearCambiosDeBase();
            $base = CertificadoImportacion::query()->lockForUpdate()->findOrFail($base->id);
            abort_unless(
                $base->base_destino_id === null && in_array($base->estado, CertificadoImportacion::ESTADOS_PROCESADOS, true),
                422,
                'Solo se puede activar una base completa procesada.',
            );
            CertificadoImportacion::query()->where('es_vigente', true)->update(['es_vigente' => false]);
            $base->update(['es_vigente' => true, 'activado_at' => now()]);
        }, 3);
    }

    private function bloquearCambiosDeBase(): void
    {
        // Las operaciones de escritura comparten una fila estable aunque cambie la base vigente.
        CertificadoImportacion::query()->orderBy('id')->lockForUpdate()->first(['id']);
    }
}
