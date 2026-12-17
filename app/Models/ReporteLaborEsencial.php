<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReporteLaborEsencial extends Model
{
    protected $table = 'labores_esenciales_reportes';

    public const PROCESO = 'Vacaciones Verano 2027';
    public const INICIO = '2027-01-01';
    public const FIN = '2027-01-15';

    protected $casts = ['cantidad' => 'integer', 'revision' => 'integer'];

    /** Fechas de servicio, independientes del momento en que se envía el reporte. */
    public static function dias(): array
    {
        $dias = [];
        $fin = CarbonImmutable::parse(self::FIN);
        for ($dia = CarbonImmutable::parse(self::INICIO)->locale('es'); $dia <= $fin; $dia = $dia->addDay()) {
            $dias[$dia->toDateString()] = $dia;
        }

        return $dias;
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(LaborEsencialDiaria::class, 'reporte_id')->orderBy('id');
    }
}
