<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

final class DiasCalendario
{
    public static function inclusivos(?CarbonInterface $inicio, ?CarbonInterface $termino): int
    {
        if (! $inicio || ! $termino) {
            return 0;
        }

        // Recrear las fechas en UTC evita desfases al cambiar la hora local.
        $desde = CarbonImmutable::createFromFormat('!Y-m-d', $inicio->toDateString(), 'UTC');
        $hasta = CarbonImmutable::createFromFormat('!Y-m-d', $termino->toDateString(), 'UTC');

        return max(0, (int) $desde->diffInDays($hasta, false) + 1);
    }
}
