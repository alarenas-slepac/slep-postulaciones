<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CarpetaFuncionariaDocumento extends Model
{
    protected $table = 'carpetas_funcionarias_documentos';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['id', 'carpeta_id', 'ruta_relativa', 'rbd', 'origen_hash', 'sha256', 'bytes'];
    protected $casts = ['rbd' => 'integer', 'bytes' => 'integer'];

    public function rutaAlmacenamiento(CarpetaFuncionaria $carpeta): string
    {
        return $carpeta->directorioDocumentos().'/'.$this->origen_hash.'-'.$this->sha256;
    }
}
