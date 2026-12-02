<?php

namespace App\Services\Certificados;

use App\Models\CertificadoImportacion;
use App\Support\LeeFilasXlsx;
use App\Support\MaeChunkReadFilter;
use App\Support\RutChile;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use XMLReader;
use ZipArchive;

class ContratoHistoricoImportService
{
    use LeeFilasXlsx;

    public function encolar(UploadedFile $file, int $userId, ?int $baseDestinoId = null): CertificadoImportacion
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'excel' => 'No se pudo subir el archivo histórico. Intenta nuevamente.',
            ]);
        }

        $extension = Str::lower((string) $file->getClientOriginalExtension());
        if (! in_array($extension, ['xlsx', 'xls'], true)) {
            throw ValidationException::withMessages([
                'excel' => 'El archivo histórico debe estar en formato Excel (.xlsx o .xls).',
            ]);
        }

        $hash = hash_file('sha256', $file->getRealPath());
        if ($hash === false) {
            throw ValidationException::withMessages([
                'excel' => 'No fue posible verificar la integridad del archivo histórico.',
            ]);
        }
        if ($baseDestinoId !== null) {
            $hash = hash('sha256', "complemento:{$baseDestinoId}:{$hash}");
        }
        if (CertificadoImportacion::query()->where('hash_archivo', $hash)->exists()) {
            throw ValidationException::withMessages([
                'excel' => 'Este mismo archivo ya fue cargado. Revisa el historial de importaciones.',
            ]);
        }

        $directorio = 'imports/certificados/contratos-historicos/'.now()->format('Y/m');
        Storage::disk('local')->makeDirectory($directorio);
        $nombreSeguro = preg_replace(
            '/[^A-Za-z0-9._-]+/',
            '-',
            $file->getClientOriginalName()
        ) ?: 'historico-contratos.'.$extension;
        $ruta = $file->storeAs(
            $directorio,
            now()->format('Ymd_His').'_'.Str::lower(Str::random(8))
                .'_'.$nombreSeguro,
            'local'
        );

        if (! $ruta || ! Storage::disk('local')->exists($ruta)) {
            throw ValidationException::withMessages([
                'excel' => 'No fue posible guardar el archivo para iniciar la importación.',
            ]);
        }

        return CertificadoImportacion::query()->create([
            'nombre_archivo' => $file->getClientOriginalName(),
            'ruta_archivo' => $ruta,
            'hash_archivo' => $hash,
            'estado' => 'pendiente',
            'es_vigente' => false,
            'subido_por' => $userId,
            ...($baseDestinoId === null ? [] : ['base_destino_id' => $baseDestinoId]),
        ]);
    }

    public function procesar(int $importacionId): CertificadoImportacion
    {
        $importacion = CertificadoImportacion::query()->findOrFail($importacionId);
        if ($importacion->filas_incorporadas !== null) {
            return $importacion;
        }
        $rutaCompleta = Storage::disk('local')->path($importacion->ruta_archivo);

        if (! is_file($rutaCompleta)) {
            throw ValidationException::withMessages([
                'excel' => 'No se encontró el archivo histórico almacenado.',
            ]);
        }

        $inicioProceso = [
            'estado' => 'procesando',
            'total_filas' => 0,
            'filas_validas' => 0,
            'filas_omitidas' => 0,
            'filas_duplicadas' => 0,
            'errores' => null,
            'procesado_at' => null,
        ];
        if ($importacion->base_destino_id !== null) {
            $reclamada = CertificadoImportacion::query()->whereKey($importacionId)
                ->where('estado', 'pendiente')->update($inicioProceso);
            if (! $reclamada) {
                return $importacion->fresh();
            }
        } else {
            $importacion->update($inicioProceso);
        }

        if (
            Str::lower((string) pathinfo($rutaCompleta, PATHINFO_EXTENSION)) === 'xlsx'
            && class_exists(ZipArchive::class)
            && class_exists(XMLReader::class)
        ) {
            return $this->procesarXlsxStreaming($importacion, $rutaCompleta);
        }

        $reader = IOFactory::createReaderForFile($rutaCompleta);
        if (method_exists($reader, 'setReadDataOnly')) {
            $reader->setReadDataOnly(true);
        }
        if (method_exists($reader, 'setReadEmptyCells')) {
            $reader->setReadEmptyCells(false);
        }

        $info = $reader->listWorksheetInfo($rutaCompleta);
        if (empty($info)) {
            throw ValidationException::withMessages([
                'excel' => 'El archivo no contiene hojas legibles.',
            ]);
        }

        $hojaNombre = (string) ($info[0]['worksheetName'] ?? '');
        $ultimaFila = (int) ($info[0]['totalRows'] ?? 0);
        $ultimaColumna = (string) ($info[0]['lastColumnLetter'] ?? 'A');
        $totalColumnas = Coordinate::columnIndexFromString($ultimaColumna);

        if ($ultimaFila < 2) {
            throw ValidationException::withMessages([
                'excel' => 'El archivo no contiene registros para importar.',
            ]);
        }

        $reader->setLoadSheetsOnly([$hojaNombre]);
        $filtro = new MaeChunkReadFilter(1, 1);
        $reader->setReadFilter($filtro);

        $libroEncabezado = $reader->load($rutaCompleta);
        $hojaEncabezado = $libroEncabezado->getActiveSheet();
        $encabezados = $hojaEncabezado
            ->rangeToArray('A1:'.$ultimaColumna.'1', null, true, false)[0] ?? [];
        $encabezados = array_pad($encabezados, $totalColumnas, null);
        $mapa = $this->mapaEncabezados($encabezados);
        $libroEncabezado->disconnectWorksheets();
        unset($hojaEncabezado, $libroEncabezado);

        $requeridos = [
            'rut',
            'nombre',
            'establecimiento',
            'comuna',
            'fecing',
            'fecfiniq',
            'calidadjuridica',
            'regimenjuridico',
        ];
        $faltantes = array_values(array_filter(
            $requeridos,
            static fn (string $campo) => ! array_key_exists($campo, $mapa)
        ));

        if ($faltantes !== []) {
            throw ValidationException::withMessages([
                'excel' => 'Faltan columnas obligatorias: '.implode(', ', $faltantes).'.',
            ]);
        }

        DB::table('certificado_contratos_historicos')
            ->where('importacion_id', $importacion->id)
            ->delete();

        $totalFilas = 0;
        $filasValidas = 0;
        $filasOmitidas = 0;
        $filasDuplicadas = 0;
        $errores = [];
        $maxErrores = max(1, (int) config('certificados.importacion.max_errores_guardados', 200));
        $chunkSize = max(100, (int) config('certificados.importacion.chunk_size', 750));

        for ($inicio = 2; $inicio <= $ultimaFila; $inicio += $chunkSize) {
            $filtro->setRows($inicio, $chunkSize);
            $libro = $reader->load($rutaCompleta);
            $hoja = $libro->getActiveSheet();
            $fin = min($ultimaFila, $inicio + $chunkSize - 1);
            $buffer = [];

            for ($fila = $inicio; $fila <= $fin; $fila++) {
                $valores = $hoja
                    ->rangeToArray(
                        'A'.$fila.':'.$ultimaColumna.$fila,
                        null,
                        true,
                        false
                    )[0] ?? [];
                $valores = array_pad($valores, $totalColumnas, null);

                if ($this->filaVacia($valores)) {
                    continue;
                }

                $totalFilas++;
                $resultado = $this->transformarFila($valores, $mapa, $fila);

                if (isset($resultado['error'])) {
                    $filasOmitidas++;
                    if (count($errores) < $maxErrores) {
                        $errores[] = [
                            'fila' => $fila,
                            'mensaje' => $resultado['error'],
                        ];
                    }

                    continue;
                }

                $datos = $resultado['data'];
                $datos['importacion_id'] = $importacion->id;
                $buffer[] = $datos;
            }

            if ($buffer !== []) {
                [$insertadas, $duplicadas] = $this->guardarBuffer(
                    $buffer,
                    (int) $importacion->id
                );
                $filasValidas += $insertadas;
                $filasDuplicadas += $duplicadas;
            }

            $libro->disconnectWorksheets();
            unset($hoja, $libro);
        }

        return $this->finalizar(
            $importacion,
            $totalFilas,
            $filasValidas,
            $filasOmitidas,
            $filasDuplicadas,
            $errores
        );
    }

    private function procesarXlsxStreaming(
        CertificadoImportacion $importacion,
        string $rutaCompleta
    ): CertificadoImportacion {
        $zip = new ZipArchive;
        if ($zip->open($rutaCompleta) !== true) {
            throw ValidationException::withMessages([
                'excel' => 'No fue posible abrir la estructura interna del archivo XLSX.',
            ]);
        }

        try {
            $sharedStrings = $this->xlsxSharedStrings($zip);
            $hojas = $this->xlsxSheets($zip);
            $entradaHoja = array_values($hojas)[0] ?? null;
        } finally {
            $zip->close();
        }

        if (! $entradaHoja) {
            throw ValidationException::withMessages([
                'excel' => 'El archivo XLSX no contiene una hoja legible.',
            ]);
        }

        $mapa = null;
        $requeridos = [
            'rut',
            'nombre',
            'establecimiento',
            'comuna',
            'fecing',
            'fecfiniq',
            'calidadjuridica',
            'regimenjuridico',
        ];
        $totalFilas = 0;
        $filasValidas = 0;
        $filasOmitidas = 0;
        $filasDuplicadas = 0;
        $errores = [];
        $buffer = [];
        $maxErrores = max(1, (int) config('certificados.importacion.max_errores_guardados', 200));
        $chunkSize = max(100, (int) config('certificados.importacion.chunk_size', 750));

        foreach (
            $this->xlsxRows($rutaCompleta, $entradaHoja, $sharedStrings) as $numeroFila => $valores
        ) {
            if ($mapa === null) {
                $mapa = $this->mapaEncabezados($valores);
                $faltantes = array_values(array_filter(
                    $requeridos,
                    static fn (string $campo) => ! array_key_exists($campo, $mapa)
                ));
                if ($faltantes !== []) {
                    throw ValidationException::withMessages([
                        'excel' => 'Faltan columnas obligatorias: '
                            .implode(', ', $faltantes).'.',
                    ]);
                }

                continue;
            }

            if ($this->filaVacia($valores)) {
                continue;
            }

            $totalFilas++;
            $resultado = $this->transformarFila($valores, $mapa, $numeroFila);
            if (isset($resultado['error'])) {
                $filasOmitidas++;
                if (count($errores) < $maxErrores) {
                    $errores[] = [
                        'fila' => $numeroFila,
                        'mensaje' => $resultado['error'],
                    ];
                }

                continue;
            }

            $datos = $resultado['data'];
            $datos['importacion_id'] = $importacion->id;
            $buffer[] = $datos;

            if (count($buffer) >= $chunkSize) {
                [$insertadas, $duplicadas] = $this->guardarBuffer(
                    $buffer,
                    (int) $importacion->id
                );
                $filasValidas += $insertadas;
                $filasDuplicadas += $duplicadas;
                $buffer = [];
            }
        }

        if ($mapa === null) {
            throw ValidationException::withMessages([
                'excel' => 'El archivo XLSX no contiene una fila de encabezados.',
            ]);
        }

        if ($buffer !== []) {
            [$insertadas, $duplicadas] = $this->guardarBuffer(
                $buffer,
                (int) $importacion->id
            );
            $filasValidas += $insertadas;
            $filasDuplicadas += $duplicadas;
        }

        return $this->finalizar(
            $importacion,
            $totalFilas,
            $filasValidas,
            $filasOmitidas,
            $filasDuplicadas,
            $errores
        );
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function guardarBuffer(array $buffer, int $importacionId): array
    {
        return DB::transaction(function () use ($buffer, $importacionId) {
            $unicas = [];
            $duplicadas = 0;
            foreach ($buffer as $datos) {
                if (isset($unicas[$datos['row_hash']])) {
                    $duplicadas++;

                    continue;
                }
                $unicas[$datos['row_hash']] = $datos;
            }

            $hashesExistentes = DB::table('certificado_contratos_historicos')
                ->where('importacion_id', $importacionId)
                ->whereIn('row_hash', array_keys($unicas))
                ->pluck('row_hash')
                ->flip();
            $nuevas = array_values(array_filter(
                $unicas,
                fn (array $datos) => ! $hashesExistentes->has($datos['row_hash'])
            ));
            $duplicadas += count($unicas) - count($nuevas);

            if ($nuevas !== []) {
                DB::table('certificado_contratos_historicos')->insert($nuevas);
            }

            return [count($nuevas), $duplicadas];
        });
    }

    private function finalizar(
        CertificadoImportacion $importacion,
        int $totalFilas,
        int $filasValidas,
        int $filasOmitidas,
        int $filasDuplicadas,
        array $errores
    ): CertificadoImportacion {
        if ($filasValidas === 0) {
            throw ValidationException::withMessages([
                'excel' => 'No fue posible importar contratos válidos desde el archivo.',
            ]);
        }

        $estado = ($filasOmitidas > 0 || $filasDuplicadas > 0)
            ? 'procesado_con_observaciones'
            : 'procesado';

        $importacion->update([
            'estado' => $estado,
            'total_filas' => $totalFilas,
            'filas_validas' => $filasValidas,
            'filas_omitidas' => $filasOmitidas,
            'filas_duplicadas' => $filasDuplicadas,
            'errores' => $errores !== [] ? $errores : null,
            'procesado_at' => now(),
        ]);

        return $importacion->fresh();
    }

    /**
     * @return array<string, int>
     */
    private function mapaEncabezados(array $encabezados): array
    {
        $mapa = [];
        foreach ($encabezados as $indice => $encabezado) {
            $normalizado = $this->normalizarClave((string) $encabezado);
            if ($normalizado !== '') {
                $mapa[$normalizado] = $indice;
            }
        }

        return $mapa;
    }

    public function normalizarRegistroManual(array $datos): array
    {
        $resultado = $this->normalizarContrato($datos, 0);
        if (isset($resultado['error'])) {
            throw ValidationException::withMessages([$resultado['campo'] => $resultado['error']]);
        }

        return $resultado['data'];
    }

    private function transformarFila(array $fila, array $mapa, int $numeroFila): array
    {
        return $this->normalizarContrato([
            'rut' => $this->valor($fila, $mapa, 'rut'),
            'nombre' => $this->valor($fila, $mapa, 'nombre'),
            'establecimiento' => $this->valor($fila, $mapa, 'establecimiento'),
            'comuna' => $this->valor($fila, $mapa, 'comuna'),
            'calidad_juridica' => $this->valor($fila, $mapa, 'calidadjuridica'),
            'regimen_juridico' => $this->valor($fila, $mapa, 'regimenjuridico'),
            'fecha_ingreso' => $this->valor($fila, $mapa, 'fecing'),
            'fecha_finiquito' => $this->valor($fila, $mapa, 'fecfiniq'),
        ], $numeroFila);
    }

    private function normalizarContrato(array $datos, int $numeroFila): array
    {
        $rut = RutChile::normalize((string) $datos['rut']);
        if (! $rut || ($rut['status'] ?? null) !== 'ok') {
            return ['campo' => 'rut', 'error' => 'RUT inválido o con dígito verificador incorrecto.'];
        }

        $nombre = $this->texto($datos['nombre']);
        $establecimiento = $this->texto($datos['establecimiento']);
        $comuna = $this->texto($datos['comuna']);
        $calidad = $this->texto($datos['calidad_juridica']);
        $regimen = $this->texto($datos['regimen_juridico']);

        foreach ([
            'nombre' => ['nombre', $nombre, 255],
            'establecimiento' => ['establecimiento', $establecimiento, 255],
            'comuna' => ['comuna', $comuna, 160],
            'calidad_juridica' => ['calidad jurídica', $calidad, 160],
            'regimen_juridico' => ['régimen jurídico', $regimen, 500],
        ] as $campo => [$etiqueta, $valor, $limite]) {
            if ($valor === '') {
                return ['campo' => $campo, 'error' => "El campo {$etiqueta} está vacío."];
            }
            if (mb_strlen($valor) > $limite) {
                return ['campo' => $campo, 'error' => "El campo {$etiqueta} supera los {$limite} caracteres."];
            }
        }

        $fechaIngreso = $this->fecha($datos['fecha_ingreso']);
        if (! $fechaIngreso) {
            return ['campo' => 'fecha_ingreso', 'error' => 'La fecha de ingreso es inválida.'];
        }

        $finiquitoCrudo = $datos['fecha_finiquito'];
        $finiquitoTexto = $this->normalizarClave((string) $finiquitoCrudo);
        $indefinido = str_contains($finiquitoTexto, 'indefinid');
        $fechaFiniquito = $indefinido ? null : $this->fecha($finiquitoCrudo);

        if (! $indefinido && ! $fechaFiniquito) {
            return ['campo' => 'fecha_finiquito', 'error' => 'Indica una fecha de término válida o escribe «Indefinido».'];
        }

        if ($fechaFiniquito && $fechaFiniquito->lt($fechaIngreso)) {
            return ['campo' => 'fecha_finiquito', 'error' => 'La fecha de término es anterior a la fecha de ingreso.'];
        }

        $rutNormalizado = Str::upper(
            preg_replace('/[^0-9Kk]/', '', (string) $rut['rut'])
        );
        $datosHash = [
            $rutNormalizado,
            Str::upper($nombre),
            Str::upper($establecimiento),
            Str::upper($comuna),
            $fechaIngreso->format('Y-m-d'),
            $fechaFiniquito?->format('Y-m-d') ?? 'INDEFINIDO',
            Str::upper($calidad),
            Str::upper($regimen),
        ];
        $ahora = now();

        return [
            'data' => [
                'fila_origen' => $numeroFila,
                'rut_normalizado' => $rutNormalizado,
                'nombre' => $nombre,
                'establecimiento' => $establecimiento,
                'comuna' => $comuna,
                'fecha_ingreso' => $fechaIngreso->format('Y-m-d'),
                'fecha_finiquito' => $fechaFiniquito?->format('Y-m-d'),
                'termino_indefinido' => $indefinido,
                'calidad_juridica' => $calidad,
                'regimen_juridico' => $regimen,
                'row_hash' => hash('sha256', implode('|', $datosHash)),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ],
        ];
    }

    private function valor(array $fila, array $mapa, string $campo): mixed
    {
        return $fila[$mapa[$campo]] ?? null;
    }

    private function filaVacia(array $fila): bool
    {
        foreach ($fila as $valor) {
            if (trim((string) ($valor ?? '')) !== '') {
                return false;
            }
        }

        return true;
    }

    private function texto(mixed $valor): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) ($valor ?? '')));
    }

    private function normalizarClave(string $valor): string
    {
        return Str::of($valor)
            ->lower()
            ->ascii()
            ->replaceMatches('/[^a-z0-9]+/', '')
            ->toString();
    }

    private function fecha(mixed $valor): ?CarbonImmutable
    {
        if ($valor instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($valor)->startOfDay();
        }

        if (is_numeric($valor)) {
            try {
                return CarbonImmutable::instance(
                    ExcelDate::excelToDateTimeObject((float) $valor)
                )->startOfDay();
            } catch (\Throwable) {
                return null;
            }
        }

        $texto = trim((string) ($valor ?? ''));
        if ($texto === '') {
            return null;
        }

        foreach (['d-m-Y', 'd/m/Y', 'Y-m-d', 'Y/m/d', 'd.m.Y'] as $formato) {
            try {
                $fecha = CarbonImmutable::createFromFormat('!'.$formato, $texto);
                if ($fecha !== false && \DateTimeImmutable::getLastErrors() === false) {
                    return $fecha->startOfDay();
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }
}
