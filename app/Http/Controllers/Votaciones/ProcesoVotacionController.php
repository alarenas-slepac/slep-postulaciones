<?php

namespace App\Http\Controllers\Votaciones;

use App\Http\Controllers\Controller;
use App\Models\ProcesoVotacion;
use App\Support\Votaciones\PapeletasVotacion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProcesoVotacionController extends Controller
{
    public function index(): View
    {
        return view('votaciones.admin.procesos', [
            'procesos' => ProcesoVotacion::query()->withCount('jornadas')
                ->with(['jornadas' => fn ($q) => $q->whereIn('slug', array_keys(config('votaciones.papeleta_por_jornada')))])
                ->orderBy('nombre')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:50', 'alpha_dash', 'unique:procesos_votacion,codigo'],
            'nombre' => ['required', 'string', 'max:255'],
        ]);

        ProcesoVotacion::create($data + ['activo' => true]);

        return back()->with('success', 'Proceso de votación creado.');
    }

    public function update(Request $request, ProcesoVotacion $proceso): RedirectResponse
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:50', 'alpha_dash', Rule::unique('procesos_votacion', 'codigo')->ignore($proceso->id)],
            'nombre' => ['required', 'string', 'max:255'],
            'activo' => ['nullable', 'boolean'],
        ]);

        DB::transaction(function () use ($proceso, $data, $request): void {
            $actual = ProcesoVotacion::query()->lockForUpdate()->findOrFail($proceso->id);
            if ($actual->papeleta && PapeletasVotacion::catalogo([$data['codigo']])) {
                throw ValidationException::withMessages(['codigo' => 'Este proceso ya tiene una papeleta propia. Elige un código sin papeletas predefinidas.']);
            }
            $actual->update($data + ['activo' => $request->boolean('activo')]);
        });

        return back()->with('success', 'Proceso de votación actualizado.');
    }
}
