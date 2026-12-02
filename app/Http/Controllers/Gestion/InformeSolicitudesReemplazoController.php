<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Jobs\ProcesarCostosMaeReemplazo;
use App\Services\InformeCostosMaeReemplazo;
use App\Services\InformeSolicitudesReemplazo;
use App\Support\StreamingXlsxWriter;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class InformeSolicitudesReemplazoController extends Controller
{
    private const ENCABEZADOS_HORAS = [
        'Promedio semanal titular (h)', 'Horas de contrato solicitadas (h/semana)',
        'Promedio semanal solicitado (h)', 'Horas de contrato reemplazadas (h/semana)',
        'Promedio semanal reemplazado (h)', 'Solicitudes con horas solicitadas', 'Solicitudes con horas reemplazadas',
    ];

    private const ANCHOS_HORAS = [30, 42, 33, 44, 34, 35, 36];

    public function __invoke(Request $request, InformeSolicitudesReemplazo $informe, InformeCostosMaeReemplazo $mae)
    {
        $filtros = $request->validate([
            'anio' => ['nullable', 'integer', 'between:1000,9998'],
            'desde' => ['nullable', 'integer', 'between:1,12'],
            'hasta' => ['nullable', 'integer', 'between:1,12'],
            'tipo' => ['nullable', 'string', 'max:120'],
            'comuna' => ['nullable', 'string', 'max:120'],
            'estamento' => ['nullable', Rule::in(array_keys(InformeSolicitudesReemplazo::ESTAMENTOS))],
            'ambito' => ['nullable', Rule::in(array_keys(InformeSolicitudesReemplazo::AMBITOS))],
            'desglose' => ['nullable', Rule::in(array_keys(InformeSolicitudesReemplazo::DESGLOSES))],
            'formato' => ['nullable', Rule::in(['pdf', 'excel'])],
        ]);
        $formato = $filtros['formato'] ?? null;
        unset($filtros['formato']);
        $filtros = array_filter($filtros, fn ($valor) => $valor !== null);
        $anio = (int) ($filtros['anio'] ?? now()->year);
        $desglose = $filtros['desglose'] ?? 'grupo';
        $filtros['anio'] = $anio;

        $desde = (int) ($filtros['desde'] ?? 3);
        $hasta = (int) ($filtros['hasta'] ?? 12);
        if ($desde > $hasta) {
            throw ValidationException::withMessages(['hasta' => 'El mes final debe ser igual o posterior al inicial.']);
        }
        $filtros['desde'] = $desde;
        $filtros['hasta'] = $hasta;
        $resumen = $informe->resumir($anio, $desde, $hasta);
        $filas = $resumen;
        foreach (['tipo', 'comuna', 'estamento', 'ambito'] as $campo) {
            if (isset($filtros[$campo])) {
                $filas = $filas->whereStrict($campo, $filtros[$campo]);
            }
        }

        $administra = $request->user()->hasAnyRole(['admin', 'coordinador_gdp']);
        $costos = $mae->resumir($anio, $desde, $hasta, $filtros, $formato === 'excel' && $administra);
        $filas = $filas->map(fn ($fila) => $fila + ['costo' => $costos['porGrupo'][$fila['clave']] ?? null]);
        $grafico = $informe->grafico($filas, $desglose, $desde, $hasta);
        $horasContrato = $informe->resumirHoras($filas);
        $cubiertos = collect($costos['mensual'])->filter(fn ($mes) => $mes['hojas'] !== []);
        $resumenCosto = [
            'meses' => $cubiertos->count(), 'haberes' => $cubiertos->sum('haberes'), 'faltantes' => $cubiertos->sum('faltantes'),
            'empleador' => $cubiertos->sum('empleador'), 'haberes_periodo' => $cubiertos->sum('haberes_periodo'),
            'empleador_periodo' => $cubiertos->sum('empleador_periodo'), 'faltantes_periodo' => $cubiertos->sum('faltantes_periodo'),
            'vinculadas' => $cubiertos->sum('vinculadas'), 'lineas' => $cubiertos->sum('lineas'),
        ];
        if ($formato === 'excel') {
            return $this->excel($filas, $anio, $grafico, $costos, $resumenCosto, $horasContrato);
        }

        $reales = $filas->sum('reales');
        $total = $filas->sum('total');
        $estamentos = InformeSolicitudesReemplazo::ESTAMENTOS;
        $ambitos = InformeSolicitudesReemplazo::AMBITOS;
        $desgloses = InformeSolicitudesReemplazo::DESGLOSES;
        $datos = compact('anio', 'desglose', 'filtros', 'grafico', 'total', 'reales', 'estamentos', 'ambitos', 'desgloses', 'costos', 'resumenCosto', 'desde', 'hasta', 'horasContrato');

        if ($formato === 'pdf') {
            return Pdf::loadView('pdf.informe-solicitudes-reemplazo', $datos)
                ->setPaper('a4', 'portrait')
                ->download("grafico-solicitudes-reemplazo-{$anio}.pdf");
        }

        $tipos = $resumen->pluck('tipo')->unique()->sort();
        $comunas = $resumen->pluck('comuna')->merge(['Lota', 'Coronel', 'San Pedro de la Paz', 'Santa Juana', 'Sin comuna informada', 'Administración central'])->unique()->sort();
        $cargas = $administra ? DB::table('reemplazo_mae_cargas')
            ->whereBetween('periodo', [sprintf('%04d-%02d', $anio, $desde), sprintf('%04d-%02d', $anio, $hasta)])
            ->orderByDesc('id')->limit(15)->get(['periodo', 'estado', 'filas', 'error', 'created_at']) : collect();
        $pagina = LengthAwarePaginator::resolveCurrentPage();
        $paginador = new LengthAwarePaginator($filas->forPage($pagina, 30)->values(), $filas->count(), 30, $pagina, [
            'path' => $request->url(), 'query' => $filtros,
        ]);

        return view('gestion.informes.solicitudes-reemplazo', $datos + compact('paginador', 'tipos', 'comunas', 'cargas', 'administra'));
    }

    public function importar(Request $request)
    {
        $datos = $request->validate(['periodo' => ['required', 'date_format:Y-m'], 'mae' => ['required', 'file', 'mimes:xlsx', 'max:102400']]);
        $ruta = $request->file('mae')->store('imports/costos-reemplazos', 'local');
        if (! $ruta) {
            throw new RuntimeException('No se pudo guardar el MAE.');
        }
        try {
            // La conexión de la cola usa la misma base de datos que la carga.
            DB::transaction(function () use ($datos, $ruta) {
                $id = DB::table('reemplazo_mae_cargas')->insertGetId([
                    'periodo' => $datos['periodo'], 'archivo' => $ruta, 'created_at' => now(), 'updated_at' => now(),
                ]);
                Bus::dispatch(new ProcesarCostosMaeReemplazo($id));
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($ruta);
            throw $e;
        }
        [$anio, $mes] = array_map('intval', explode('-', $datos['periodo']));
        return redirect()->route('gestion.informes.solicitudes-reemplazo', ['anio' => $anio, 'desde' => min(3, $mes), 'hasta' => 12])
            ->with('mae_encolado', 'MAE en cola. Puedes seguir usando el informe mientras se procesa.');
    }

    private function excel(Collection $filas, int $anio, array $grafico, array $costos, array $resumen, array $horasContrato): BinaryFileResponse
    {
        $directorio = storage_path('app/tmp');
        File::ensureDirectoryExists($directorio);
        $ruta = tempnam($directorio, 'solicitudes-reemplazo-');
        if ($ruta === false) {
            throw new RuntimeException('No se pudo preparar la descarga del informe.');
        }

        try {
            $libro = new StreamingXlsxWriter($ruta);
            $hoja = $libro->addSheet('Solicitudes '.$anio, [
                'Mes de ingreso', 'Tipo de reemplazo', 'Comuna', 'Estamento', 'Ámbito', 'Solicitudes', 'Reales', 'Haberes vinculados', 'Costo empleador vinculado',
                'Días solicitados', 'Días autorizados', ...self::ENCABEZADOS_HORAS,
            ], [17, 72, 27, 33, 15, 15, 15, 24, 28, 20, 22, ...self::ANCHOS_HORAS]);
            foreach ($filas as $fila) {
                $libro->appendRow($hoja, [
                    sprintf('%04d-%02d', $anio, $fila['mes']),
                    $fila['tipo'], $fila['comuna'], InformeSolicitudesReemplazo::ESTAMENTOS[$fila['estamento']],
                    InformeSolicitudesReemplazo::AMBITOS[$fila['ambito']], $fila['total'], $fila['reales'], $fila['costo']['haberes'] ?? null,
                    empty($fila['costo']['faltantes']) ? ($fila['costo']['empleador'] ?? null) : null,
                    $fila['dias_solicitados'], $fila['dias_autorizados'],
                    ...$this->celdasHoras($fila['horas_contrato']),
                ]);
            }
            $libro->appendRow($hoja, ['Total', '', '', '', '', $filas->sum('total'), $filas->sum('reales'),
                $resumen['meses'] ? $resumen['haberes_periodo'] : null,
                $resumen['meses'] && ! $resumen['faltantes_periodo'] ? $resumen['empleador_periodo'] : null,
                $filas->sum('dias_solicitados'), $filas->sum('dias_autorizados'), ...$this->celdasHoras($horasContrato)],
                array_fill_keys([1, ...range(6, 11 + count(self::ENCABEZADOS_HORAS))], StreamingXlsxWriter::STYLE_HEADER));
            $mensual = $libro->addSheet('Resumen mensual', ['Mes', 'Solicitudes', 'Reales', 'Hojas MAE cargadas', 'Haberes brutos MAE',
                'Costo empleador MAE', 'Haberes vinculados al período', 'Costo empleador vinculado', 'Pagos vinculados', 'Pagos MAE', 'Costos sin determinar',
                'Días solicitados', 'Días autorizados', ...self::ENCABEZADOS_HORAS],
                [16, 17, 15, 42, 25, 25, 30, 30, 20, 18, 24, 20, 22, ...self::ANCHOS_HORAS]);
            foreach ($grafico['meses'] as $mes) {
                $m = $costos['mensual'][$mes['mes']];
                $cargado = $m['hojas'] !== [];
                $libro->appendRow($mensual, [sprintf('%04d-%02d', $anio, $mes['mes']), $mes['total'], $mes['reales'],
                    $cargado ? implode(', ', $m['hojas']) : 'Sin MAE', $cargado ? $m['haberes'] : null,
                    $cargado && ! $m['faltantes'] ? $m['empleador'] : null, $cargado ? $m['haberes_periodo'] : null,
                    $cargado && ! $m['faltantes_periodo'] ? $m['empleador_periodo'] : null,
                    $cargado ? $m['vinculadas'] : null, $cargado ? $m['lineas'] : null, $cargado ? $m['faltantes'] : null,
                    $mes['dias_solicitados'], $mes['dias_autorizados'], ...$this->celdasHoras($mes['horas_contrato'])]);
            }
            $libro->appendRow($mensual, ['Total del período', $filas->sum('total'), $filas->sum('reales'),
                $resumen['meses'].' de '.$grafico['meses']->count().' meses con MAE',
                $resumen['meses'] ? $resumen['haberes'] : null, $resumen['meses'] && ! $resumen['faltantes'] ? $resumen['empleador'] : null,
                $resumen['meses'] ? $resumen['haberes_periodo'] : null, $resumen['meses'] && ! $resumen['faltantes_periodo'] ? $resumen['empleador_periodo'] : null,
                $resumen['vinculadas'], $resumen['lineas'], $resumen['faltantes'],
                $filas->sum('dias_solicitados'), $filas->sum('dias_autorizados'), ...$this->celdasHoras($horasContrato)]);
            if ($costos['detalle']) {
                $detalle = $libro->addSheet('Conciliación MAE', ['Mes de remuneración', 'Hoja', 'RUT', 'Nombre', 'Tipo de contrato', 'Ubicación',
                    'Comuna', 'Estamento', 'ID solicitud', 'Tipo reemplazo', 'Ingreso solicitud', 'Haberes brutos', 'Costo empleador', 'Conciliación'],
                    [22, 20, 18, 45, 24, 40, 24, 30, 17, 55, 20, 22, 22, 32]);
                foreach ($costos['detalle'] as $pago) {
                    $libro->appendRow($detalle, $pago);
                }
            }
            $libro->close();
        } catch (Throwable $error) {
            File::delete($ruta);
            throw $error;
        }

        return response()->download($ruta, "solicitudes-reemplazo-{$anio}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function celdasHoras(array $horas): array
    {
        return [
            $horas['titular']['promedio'],
            $horas['solicitadas']['total'], $horas['solicitadas']['promedio'],
            $horas['reemplazadas']['total'], $horas['reemplazadas']['promedio'],
            $horas['solicitadas']['casos'], $horas['reemplazadas']['casos'],
        ];
    }
}
