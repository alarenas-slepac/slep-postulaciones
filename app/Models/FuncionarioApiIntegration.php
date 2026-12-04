<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

/** Identidad técnica independiente: no tiene cuenta ni roles de acceso al SGA. */
class FuncionarioApiIntegration extends Authenticatable
{
    use HasApiTokens;

    public const ABILITY = 'funcionarios:consultar';
    public const CONSULTAR_VINCULOS = 'padron:vinculos:consultar';
    public const CREAR_CARPETAS = 'carpetas-funcionarias:crear';
    public const IMPORTAR_DOCUMENTOS = 'carpetas-funcionarias:documentos:importar';

    public const ABILITIES = [
        self::ABILITY => 'Consultar funcionarios',
        self::CONSULTAR_VINCULOS => 'Consultar vínculos del padrón',
        self::CREAR_CARPETAS => 'Crear carpetas funcionarias',
        self::IMPORTAR_DOCUMENTOS => 'Importar documentos a carpetas funcionarias',
    ];

    protected $fillable = ['name', 'enabled', 'requests_per_minute'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'requests_per_minute' => 'integer'];
    }
}
