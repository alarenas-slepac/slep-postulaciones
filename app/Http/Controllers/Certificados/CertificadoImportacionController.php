<?php

namespace App\Http\Controllers\Certificados;

use App\Http\Controllers\Controller;
use App\Jobs\ProcesarCertificadoImportacion;
use App\Models\CertificadoImportacion;
use App\Services\Certificados\BaseHistoricaContratos;
use App\Services\Certificados\ContratoHistoricoImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CertificadoImportacionController extends Controller
{
    public function __construct(
        private readonly ContratoHistoricoImportService $importService,
        private readonly BaseHistoricaContratos $bases,
    ) {}

    public function index(): View
    {
        $this->autorizarOperador();

        $importaciones = CertificadoImportacion::query()
            ->with('subidaPor')
            ->latest('id')
            ->paginate(20);

        $baseVigente = $this->bases->vigente()->withCount('contratos')->first();

        return view('certificados.importaciones.index', compact('importaciones', 'baseVigente'));
    }

    public function create(Request $request): View|RedirectResponse
    {
        $this->autorizarOperador();

        $esComplemento = $request->routeIs('certificados.importaciones.carga-masiva');
        $baseVigente = $esComplemento ? $this->bases->vigente()->first() : null;
        if ($esComplemento && ! $baseVigente) {
            return redirect()->route('certificados.importaciones.index')->withErrors([
                'base' => 'Activa una base histórica para incorporar contratos.',
            ]);
        }

        return view('certificados.importaciones.create', compact('esComplemento', 'baseVigente'));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->autorizarOperador();

        $esComplemento = $request->routeIs('certificados.importaciones.carga-masiva.store');
        $datos = $request->validate([
            'excel' => ['required', 'file', 'mimes:xlsx,xls', 'max:51200'],
            ...($esComplemento ? ['base_destino_id' => ['required', 'integer', 'min:1']] : []),
        ], [
            'excel.required' => 'Selecciona el archivo histórico de contratos.',
            'excel.mimes' => 'El archivo debe ser Excel (.xlsx o .xls).',
            'excel.max' => 'El archivo no puede superar los 50 MB.',
        ]);
        $base = $esComplemento ? $this->bases->exigirVigente((int) $datos['base_destino_id']) : null;

        try {
            $importacion = $this->importService->encolar(
                $request->file('excel'),
                (int) $request->user()->id,
                $base?->id,
            );
            ProcesarCertificadoImportacion::dispatch($importacion->id);

            return redirect()
                ->route('certificados.importaciones.show', $importacion)
                ->with(
                    'status',
                    'Archivo recibido. La importación se procesará en segundo plano.'
                );
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('No fue posible encolar la base histórica de certificados', [
                'message' => $e->getMessage(),
            ]);

            return back()->withErrors([
                'excel' => 'No fue posible iniciar la importación.',
            ]);
        }
    }

    public function crearRegistro(): View|RedirectResponse
    {
        $this->autorizarOperador();
        $baseVigente = $this->bases->vigente()->first();
        if (! $baseVigente) {
            return redirect()->route('certificados.importaciones.index')->withErrors([
                'base' => 'Activa una base histórica para incorporar contratos.',
            ]);
        }

        return view('certificados.importaciones.registro', compact('baseVigente'));
    }

    public function guardarRegistro(Request $request): RedirectResponse
    {
        $this->autorizarOperador();
        $datos = $request->validate([
            'base_destino_id' => ['required', 'integer', 'min:1'],
            'rut' => ['required', 'string', 'max:16'],
            'nombre' => ['required', 'string', 'max:255'],
            'establecimiento' => ['required', 'string', 'max:255'],
            'comuna' => ['required', 'string', 'max:160'],
            'fecha_ingreso' => ['required', 'date_format:d-m-Y,d/m/Y,Y-m-d'],
            'fecha_finiquito' => ['required', 'string', 'regex:/^(?:indefinido|\d{2}([-\/])\d{2}\1\d{4}|\d{4}-\d{2}-\d{2})$/iD'],
            'calidad_juridica' => ['required', 'string', 'max:160'],
            'regimen_juridico' => ['required', 'string', 'max:500'],
        ], [
            'fecha_ingreso.date_format' => 'Indica la fecha de ingreso en formato DD-MM-AAAA.',
            'fecha_finiquito.regex' => 'Indica la fecha de término en formato DD-MM-AAAA o escribe «Indefinido».',
        ]);

        $contrato = $this->importService->normalizarRegistroManual($datos);
        $registro = $this->bases->registrar((int) $datos['base_destino_id'], $contrato, (int) $request->user()->id);

        return redirect()->route('certificados.importaciones.show', $registro)
            ->with('status', 'El contrato se incorporó a la base vigente.');
    }

    public function show(CertificadoImportacion $importacion): View
    {
        $this->autorizarOperador();

        $importacion->load(['subidaPor', 'baseDestino']);
        $importacion->loadCount('contratos');

        return view('certificados.importaciones.show', compact('importacion'));
    }

    public function incorporar(CertificadoImportacion $importacion): RedirectResponse
    {
        $this->autorizarOperador();
        $total = $this->bases->incorporar($importacion);
        $mensaje = $total === 0 ? 'Los contratos de esta carga ya estaban en la base vigente.'
            : 'Contratos incorporados a la base vigente: '.number_format($total, 0, ',', '.').'.';

        return redirect()->route('certificados.importaciones.show', $importacion)->with('status', $mensaje);
    }

    public function activar(CertificadoImportacion $importacion): RedirectResponse
    {
        $this->autorizarOperador();

        $this->bases->activar($importacion);

        return back()->with(
            'status',
            'La base histórica seleccionada quedó activa para nuevas emisiones.'
        );
    }

    private function autorizarOperador(): void
    {
        $user = request()->user();
        $rolActivo = Str::lower(trim((string) $user?->activeRoleName()));

        abort_unless(
            in_array(
                $rolActivo,
                (array) config('certificados.roles_emision_general', []),
                true
            ),
            403
        );
    }
}
