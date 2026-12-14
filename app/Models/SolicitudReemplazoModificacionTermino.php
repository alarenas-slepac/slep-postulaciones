<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class SolicitudReemplazoModificacionTermino extends Model
{
    public const REDUCCION_LICENCIA_REPOSO = 'reduccion_licencia_reposo';
    public const ADELANTO_DERIVADA_SLEP = 'adelanto_derivada_slep';
    public const RESTAURACION_REINICIO_SLEP = 'restauracion_reinicio_slep';

    public const CAUSALES = [
        'reduccion_reposo_mutualidad' => 'Disminución de reposo médico por mutualidad',
        'renuncia_voluntaria' => 'Renuncia voluntaria del trabajador',
        self::REDUCCION_LICENCIA_REPOSO => 'Término anticipado por reducción de licencia médica o reposo mutualidad',
    ];

    protected $table = 'solicitudes_reemplazo_modificaciones_termino';

    protected $fillable = [
        'solicitud_reemplazo_id',
        'causal',
        'estado_origen',
        'fecha_termino_anterior',
        'fecha_termino_nueva',
        'motivo',
        'carta_renuncia_path',
        'resolucion_renuncia_path',
        'respaldo_licencia_path',
        'orden_trabajo_anterior_path',
        'orden_trabajo_anterior_creada_at',
        'resolucion_docente_docx_anterior_path',
        'resolucion_docente_firmada_anterior_path',
        'orden_trabajo_requiere_regeneracion',
        'orden_trabajo_regenerada_at',
        'resolucion_docente_requiere_regeneracion',
        'resolucion_docente_regenerada_at',
        'finalizada_at',
        'reabierta_por_user_id',
    ];

    protected $casts = [
        'fecha_termino_anterior' => 'date',
        'fecha_termino_nueva' => 'date',
        'orden_trabajo_anterior_creada_at' => 'datetime',
        'orden_trabajo_requiere_regeneracion' => 'boolean',
        'orden_trabajo_regenerada_at' => 'datetime',
        'resolucion_docente_requiere_regeneracion' => 'boolean',
        'resolucion_docente_regenerada_at' => 'datetime',
        'finalizada_at' => 'datetime',
    ];

    public function solicitud()
    {
        return $this->belongsTo(SolicitudReemplazo::class, 'solicitud_reemplazo_id');
    }

    public function getCausalLabelAttribute(): string
    {
        return match ($this->causal) {
            self::ADELANTO_DERIVADA_SLEP => 'Término anticipado en gestión SLEP',
            self::RESTAURACION_REINICIO_SLEP => 'Término original restaurado al reiniciar la gestión SLEP',
            default => self::CAUSALES[$this->causal] ?? (string) $this->causal,
        };
    }

    public function esReduccionDeTermino(): bool
    {
        return ($this->causal === self::ADELANTO_DERIVADA_SLEP || isset(self::CAUSALES[$this->causal]))
            && $this->fecha_termino_anterior && $this->fecha_termino_nueva
            && $this->fecha_termino_nueva->lt($this->fecha_termino_anterior);
    }

    /** Tras una restauración, el nombre sin versión puede pertenecer a un documento del historial. */
    public static function versionTrasRestauracion(SolicitudReemplazo $solicitud): ?int
    {
        if (! Schema::hasTable('solicitudes_reemplazo_modificaciones_termino')) {
            return null;
        }

        $historial = $solicitud->modificacionesTermino()->reorder()->orderByDesc('id')->get(['id', 'causal']);

        return $historial->contains('causal', self::RESTAURACION_REINICIO_SLEP) ? $historial->first()->id : null;
    }

    public function reabiertaPor()
    {
        return $this->belongsTo(User::class, 'reabierta_por_user_id');
    }
}
