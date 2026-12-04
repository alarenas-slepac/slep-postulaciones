<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CarpetaFuncionaria extends Model
{
    public const DISCO_DOCUMENTOS = 'local';

    protected $table = 'carpetas_funcionarias';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'rut_normalizado'];

    protected $hidden = ['rut_normalizado'];

    public function vinculos(): HasMany
    {
        return $this->hasMany(CarpetaFuncionariaVinculo::class, 'carpeta_id');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(CarpetaFuncionariaDocumento::class, 'carpeta_id');
    }

    public function directorioDocumentos(): string
    {
        return 'carpetas-funcionarias/'.$this->getKey();
    }
}
