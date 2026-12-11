<?php

namespace App\Support;

use Illuminate\Support\Str;

final class ComunaSlep
{
    private const NOMBRES = [
        'san pedro de la paz' => 'San Pedro de la Paz',
        'santa juana' => 'Santa Juana',
    ];

    public static function clave(?string $valor): string
    {
        $clave = Str::lower(Str::ascii(Str::squish((string) $valor)));

        return match ($clave) {
            'san pedro' => 'san pedro de la paz',
            'sta. juana', 'sta juana' => 'santa juana',
            default => $clave,
        };
    }

    public static function nombre(?string $valor): ?string
    {
        $nombre = Str::squish((string) $valor);

        return $nombre === '' ? null : (self::NOMBRES[self::clave($nombre)] ?? Str::title($nombre));
    }
}
