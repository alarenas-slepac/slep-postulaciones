<?php

namespace App\Jobs;

use App\Services\MaeCostoReemplazoReader;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ProcesarCostosMaeReemplazo implements ShouldQueue
{
    use Queueable;

    public const CONEXION = 'sga_mae_reemplazos';
    public const COLA = 'mae-reemplazos';
    public const TIMEOUT = 480;

    public int $tries = 1;
    public int $timeout = self::TIMEOUT;
    public bool $failOnTimeout = true;

    public function __construct(public int $cargaId)
    {
        $this->onConnection(self::CONEXION)->onQueue(self::COLA);
    }

    public function handle(MaeCostoReemplazoReader $reader): void
    {
        $consulta = DB::table('reemplazo_mae_cargas')->where('id', $this->cargaId);
        if (! (clone $consulta)->where('estado', 'pendiente')->update(['estado' => 'procesando', 'updated_at' => now()])) {
            return;
        }
        $carga = $consulta->first();
        try {
            $hojas = $reader->leer(Storage::disk('local')->path($carga->archivo), $carga->periodo);
            DB::transaction(function () use ($hojas, $carga, $consulta) {
                foreach ($hojas as $hoja => $filas) {
                    DB::table('reemplazo_mae_hojas')->insert([
                        'carga_id' => $carga->id, 'periodo' => $carga->periodo, 'hoja' => $hoja,
                        'registros' => json_encode($filas, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ]);
                }
                $consulta->update(['estado' => 'procesada', 'filas' => array_sum(array_map('count', $hojas)), 'updated_at' => now()]);
            });
        } catch (ValidationException $error) {
            $consulta->update(['estado' => 'fallida', 'error' => $error->validator->errors()->first(), 'updated_at' => now()]);
        } catch (Throwable) {
            // Una excepción SQL podría contener la nómina en los parámetros de la consulta.
            throw new \RuntimeException('No fue posible procesar la carga MAE de reemplazos.');
        } finally {
            Storage::disk('local')->delete($carga->archivo);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $consulta = DB::table('reemplazo_mae_cargas')->where('id', $this->cargaId)->whereIn('estado', ['pendiente', 'procesando']);
        if ($archivo = $consulta->value('archivo')) {
            $consulta->update(['estado' => 'fallida', 'error' => 'La importación se interrumpió. Vuelva a cargar el MAE.', 'updated_at' => now()]);
            Storage::disk('local')->delete($archivo);
        }
    }
}
