<?php

namespace App\Http\Controllers\Votaciones;

use App\Http\Controllers\Controller;
use App\Models\ProcesoVotacion;
use App\Support\Votaciones\PapeletasVotacion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PapeletaVotacionController extends Controller
{
    public function edit(ProcesoVotacion $proceso): View
    {
        $catalogo = PapeletasVotacion::catalogo([$proceso->codigo]);
        $enUso = PapeletasVotacion::enUso($proceso);
        $exclusivas = $proceso->jornadas()->whereIn('slug', array_keys(config('votaciones.papeleta_por_jornada')))->get();

        return view('votaciones.admin.papeleta', compact('proceso', 'catalogo', 'enUso', 'exclusivas'));
    }

    public function update(Request $request, ProcesoVotacion $proceso): RedirectResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'max:80'],
            'titulo' => ['required', 'string', 'max:120'],
            'pregunta' => ['required', 'string', 'max:300'],
            'opciones' => ['required', 'string', 'max:3000'],
        ]);
        $opciones = $this->opciones($data['opciones']);

        DB::transaction(function () use ($proceso, $data, $opciones): void {
            $actual = ProcesoVotacion::query()->lockForUpdate()->findOrFail($proceso->id);
            if (PapeletasVotacion::catalogo([$actual->codigo]) || PapeletasVotacion::enUso($actual)) {
                throw ValidationException::withMessages(['papeleta' => 'Las papeletas predefinidas o con escrutinios registrados son de solo lectura.']);
            }
            if (($actual->papeleta['clave'] ?? 'nueva') !== $data['version']) {
                throw ValidationException::withMessages(['papeleta' => 'Otra persona modificó la papeleta. Vuelve a abrirla antes de guardar.']);
            }

            // Una ficha de ingreso abierta antes de la edición no puede enviar votos a otras alternativas.
            $actual->papeleta = [
                'clave' => 'proceso_'.$actual->id.'_'.Str::random(12),
                'titulo' => $data['titulo'], 'pregunta' => $data['pregunta'], 'opciones' => $opciones,
            ];
            $actual->save();
        });

        return redirect()->route('votaciones.admin.procesos.index')->with('success', 'Papeleta guardada para '.$proceso->nombre.'.');
    }

    private function opciones(string $texto): array
    {
        $opciones = [];
        $usadas = ['nulo', 'nulos', 'blanco', 'blancos'];
        foreach (preg_split('/\R/u', $texto) as $linea) {
            $nombre = Str::squish($linea);
            if ($nombre === '') {
                continue;
            }
            $normalizado = Str::lower($nombre);
            if (in_array($normalizado, $usadas, true) || mb_strlen($nombre) > 120) {
                throw ValidationException::withMessages(['opciones' => 'Usa nombres distintos de hasta 120 caracteres. Nulos y blancos se agregan automáticamente.']);
            }
            $usadas[] = $normalizado;
            $opciones['opcion_'.(count($opciones) + 1)] = $nombre;
        }
        if (count($opciones) < 2 || count($opciones) > 20) {
            throw ValidationException::withMessages(['opciones' => 'Ingresa entre 2 y 20 alternativas, una por línea.']);
        }

        return $opciones;
    }
}
