<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CarpetaFuncionariaVinculo extends Model
{
    protected $table = 'carpeta_funcionaria_vinculos';

    public $timestamps = false;

    protected $casts = [
        'establecimiento_id' => 'integer', 'rbd' => 'integer', 'anio' => 'integer', 'mes' => 'integer',
    ];

    public function establecimiento(): BelongsTo
    {
        return $this->belongsTo(Establecimiento::class);
    }
}
