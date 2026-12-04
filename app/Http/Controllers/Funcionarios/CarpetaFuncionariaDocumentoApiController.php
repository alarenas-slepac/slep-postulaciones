<?php

namespace App\Http\Controllers\Funcionarios;

use App\Http\Controllers\Controller;
use App\Models\CarpetaFuncionaria;
use App\Models\CarpetaFuncionariaDocumento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;

class CarpetaFuncionariaDocumentoApiController extends Controller
{
    private const MAX_KIB = 25 * 1024;

    public function store(Request $request, string $carpeta): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'drive_id' => ['required', 'string', 'max:300'],
            'item_id' => ['required', 'string', 'max:300'],
            'ruta_relativa' => ['required', 'string', 'max:512'],
            'programa' => ['required', 'in:01,02'],
            'rbd' => ['required_if:programa,02', 'prohibited_if:programa,01', 'nullable', 'integer', 'between:1,2147483647'],
            'archivo' => ['required', 'file', 'max:'.self::MAX_KIB],
        ]);
        if ($validator->fails()) {
            return response()->json(['estado' => 'archivo_invalido', 'campos' => array_keys($validator->errors()->messages())], 422);
        }

        $datos = $validator->validated();
        $ruta = $datos['ruta_relativa'];
        if (str_contains($ruta, '\\') || preg_match('/[\x00-\x1f\x7f]/u', $ruta) || array_intersect(explode('/', $ruta), ['', '.', '..'])) {
            return response()->json(['estado' => 'ruta_invalida'], 422);
        }

        $registro = CarpetaFuncionaria::query()->find($carpeta);
        if (!$registro) {
            return response()->json(['estado' => 'carpeta_no_encontrada'], 404);
        }
        $rbd = $datos['programa'] === '02' ? (int) $datos['rbd'] : null;
        if ($rbd !== null && !$registro->vinculos()->where('rbd', $rbd)->exists()) {
            return response()->json(['estado' => 'rbd_sin_vinculo'], 422);
        }

        $archivo = $datos['archivo'];
        try {
            $sha = hash_file('sha256', $archivo->getPathname());
            if ($sha === false) {
                throw new RuntimeException('No se pudo leer el archivo.');
            }
            $origen = hash('sha256', json_encode([$datos['drive_id'], $datos['item_id'], $rbd, $ruta], JSON_THROW_ON_ERROR));
            $clave = ['carpeta_id' => $registro->id, 'origen_hash' => $origen, 'sha256' => $sha];
            $documento = new CarpetaFuncionariaDocumento($clave);
            $disco = Storage::disk(CarpetaFuncionaria::DISCO_DOCUMENTOS);
            $this->guardarArchivo($archivo->getPathname(), $disco->path($documento->rutaAlmacenamiento($registro)));

            $documento = CarpetaFuncionariaDocumento::query()->createOrFirst($clave, [
                'id' => (string) Str::uuid(), 'ruta_relativa' => $ruta, 'rbd' => $rbd, 'bytes' => $archivo->getSize(),
            ]);
            if (!$disco->fileExists($documento->rutaAlmacenamiento($registro))) {
                throw new RuntimeException('El archivo importado no está disponible en el disco privado.');
            }

            $nuevo = $documento->wasRecentlyCreated;
            return response()->json([
                'estado' => $nuevo ? 'copiado' : 'ya_importado',
                'id' => $documento->id,
                'carpeta_id' => $documento->carpeta_id,
                'bytes' => $documento->bytes,
            ], $nuevo ? 201 : 200);
        } catch (\Throwable) {
            return response()->json(['estado' => 'servicio_no_disponible'], 503);
        }
    }

    private function guardarArchivo(string $origen, string $destino): void
    {
        if (is_file($destino)) {
            return;
        }

        $directorio = dirname($destino);
        File::ensureDirectoryExists($directorio, 0700, true);
        $temporal = tempnam($directorio, 'adp-');
        if ($temporal === false) {
            throw new RuntimeException('No se pudo preparar el archivo.');
        }

        try {
            if (!copy($origen, $temporal) || (!@rename($temporal, $destino) && !is_file($destino))) {
                throw new RuntimeException('No se pudo guardar el archivo.');
            }
        } finally {
            if (is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }
}
