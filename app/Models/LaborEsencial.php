<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LaborEsencial extends Model
{
    protected $table = 'labores_esenciales';

    public const LABORES = [
        'mantencion' => 'Labores de reparación, aseo y mantención',
        'seguridad' => 'Labores de seguridad y vigilancia',
        'administrativas' => 'Labores administrativas',
        'matricula' => 'Labores de apoyo a matrícula escolar',
    ];

    public function establecimiento(): BelongsTo
    {
        return $this->belongsTo(Establecimiento::class);
    }

    public function periodoPadron(): string
    {
        return sprintf('%02d/%04d', $this->periodo_padron % 100, intdiv($this->periodo_padron, 100));
    }
}
