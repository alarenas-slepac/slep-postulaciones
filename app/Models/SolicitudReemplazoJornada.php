<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SolicitudReemplazoJornada extends Model
{
    protected $fillable = [
        'solicitud_reemplazo_id',
        'financiamiento',
        'titular_basica',
        'titular_media',
        'titular_total',
        'reemplazo_basica',
        'reemplazo_media',
        'reemplazo_total',
    ];

    protected $casts = [
        'titular_basica' => 'decimal:2',
        'titular_media' => 'decimal:2',
        'titular_total' => 'decimal:2',
        'reemplazo_basica' => 'decimal:2',
        'reemplazo_media' => 'decimal:2',
        'reemplazo_total' => 'decimal:2',
        'solicitado_total' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $jornada): void {
            // La recepción o corrección de la solicitud crea las filas. Los ajustes del SLEP actualizan el reemplazo.
            $jornada->solicitado_total = $jornada->reemplazo_total;
        });
    }
}
