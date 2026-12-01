<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Services\InformeSolicitudesReemplazo;
use App\Support\StreamingXlsxWriter;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class InformeSolicitudesReemplazoController extends Controller
{
    public function __invoke(Request $request, InformeSolicitudesReemplazo $informe)
    {
        $filtros = $request->validate([
            'anio' => ['nullable', 'integer', 'between:1000,9998'],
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

        $resumen = $informe->resumir($anio);
        $filas = $resumen;
        foreach (['tipo', 'comuna', 'estamento', 'ambito'] as $campo) {
            if (isset($filtros[$campo])) {
                $filas = $filas->whereStrict($campo, $filtros[$campo]);
            }
        }

        if ($formato === 'excel') {
            return $this->excel($filas, $anio);
        }

        $grafico = $informe->grafico($filas, $desglose);
        $total = $filas->sum('total');
        $estamentos = InformeSolicitudesReemplazo::ESTAMENTOS;
        $ambitos = InformeSolicitudesReemplazo::AMBITOS;
        $desgloses = InformeSolicitudesReemplazo::DESGLOSES;
        $datos = compact('anio', 'desglose', 'filtros', 'grafico', 'total', 'estamentos', 'ambitos', 'desgloses');

        if ($formato === 'pdf') {
            return Pdf::loadView('pdf.informe-solicitudes-reemplazo', $datos)
                ->setPaper('a4', 'portrait')
                ->download("grafico-solicitudes-reemplazo-{$anio}.pdf");
        }

        $tipos = $resumen->pluck('tipo')->unique()->sort();
        $comunas = $resumen->pluck('comuna')->unique()->sort();
        $pagina = LengthAwarePaginator::resolveCurrentPage();
        $paginador = new LengthAwarePaginator($filas->forPage($pagina, 30)->values(), $filas->count(), 30, $pagina, [
            'path' => $request->url(), 'query' => $filtros,
        ]);

        return view('gestion.informes.solicitudes-reemplazo', $datos + compact('paginador', 'tipos', 'comunas'));
    }

    private function excel(Collection $filas, int $anio): BinaryFileResponse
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
                'Mes de ingreso', 'Tipo de reemplazo', 'Comuna', 'Estamento', 'Ámbito', 'Solicitudes',
            ], [17, 72, 27, 33, 15, 15]);
            foreach ($filas as $fila) {
                $libro->appendRow($hoja, [
                    sprintf('%04d-%02d', $anio, $fila['mes']),
                    $fila['tipo'], $fila['comuna'], InformeSolicitudesReemplazo::ESTAMENTOS[$fila['estamento']],
                    InformeSolicitudesReemplazo::AMBITOS[$fila['ambito']], $fila['total'],
                ]);
            }
            $libro->appendRow($hoja, ['Total', '', '', '', '', $filas->sum('total')], [
                1 => StreamingXlsxWriter::STYLE_HEADER, 6 => StreamingXlsxWriter::STYLE_HEADER,
            ]);
            $libro->close();
        } catch (Throwable $error) {
            File::delete($ruta);
            throw $error;
        }

        return response()->download($ruta, "solicitudes-reemplazo-{$anio}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }
}
