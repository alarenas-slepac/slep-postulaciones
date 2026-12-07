<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Dotacion\DocentesDisposicionService;
use App\Services\Dotacion\DotacionMatriculaRevision2027;
use App\Support\DotacionDisposicionDatos;
use App\Support\DotacionEstablecimientoCalculator;
use App\Support\DotacionLecturaCache;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class DotacionRevision2027Controller extends Controller
{
    public function index(Request $request)
    {
        $filtros = $request->validate([
            'vista' => ['nullable', Rule::in(['contratas', 'vacantes'])],
            'bloque' => ['nullable', Rule::in(array_keys(DotacionDisposicionDatos::BLOQUES))],
            'comuna' => ['nullable', 'string', 'max:100'],
            'establecimiento_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $vista = $filtros['vista'] ?? 'contratas';
        $bloque = $filtros['bloque'] ?? 'plan_estudio';
        $base = DocentesDisposicionService::establecimientos()->where('rbd', '>', 0);
        $establecimientos = (clone $base)->orderBy('comuna')->orderBy('nombre_establecimiento')
            ->get(['id', 'nombre_establecimiento', 'rbd', 'comuna']);
        $seleccion = $establecimientos->filter(fn ($ee) => (empty($filtros['comuna']) || $ee->comuna === $filtros['comuna'])
            && (empty($filtros['establecimiento_id']) || (int) $ee->id === (int) $filtros['establecimiento_id']));
        $ids = $seleccion->pluck('id');
        $escuelas = $vista === 'contratas' ? $base->whereKey($ids->all())->orderBy('comuna')
            ->orderBy('nombre_establecimiento')->orderBy('id')->paginate(8)->withQueryString() : null;
        $contratas = $escuelas === null ? collect() : DotacionLecturaCache::ejecutar(fn () => $escuelas->getCollection()
            ->map(fn ($ee) => ['establecimiento' => $ee, 'docentes' => self::contratasMantenidas(
                DotacionEstablecimientoCalculator::docentes($ee, 2027)
            )]));

        $vacantes = $vista === 'vacantes' && Schema::hasTable('dotacion_contrata_habilitaciones')
            ? DB::table('dotacion_contrata_habilitaciones as cupo')->join('establecimientos as ee', 'ee.id', '=', 'cupo.establecimiento_id')
                ->where('cupo.anio', 2027)->where('cupo.bloque', $bloque)->whereIn('cupo.establecimiento_id', $ids)
                ->orderBy('ee.comuna')->orderBy('ee.nombre_establecimiento')->orderBy('cupo.id')->paginate(30, ['cupo.*'])->withQueryString()
            : null;

        return view('admin.dotacion-establecimiento.revision-2027', compact(
            'vista', 'bloque', 'filtros', 'establecimientos', 'escuelas', 'contratas', 'vacantes'
        ) + ['bloques' => DotacionDisposicionDatos::BLOQUES, 'matriculaDisponible' => DotacionMatriculaRevision2027::disponible()]);
    }

    public function importarMatricula(Request $request, DotacionMatriculaRevision2027 $matricula)
    {
        abort_unless(DotacionMatriculaRevision2027::disponible(), 503);
        $archivo = $request->validate(['archivo' => ['required', 'file', 'mimes:xlsx', 'max:5120']])['archivo'];
        $cantidad = $matricula->importar($archivo->getPathname());

        return redirect()->route('admin.dotacion-establecimiento.disposicion.index', ['anio' => 2027])
            ->with('matricula_importada', $cantidad);
    }

    public static function contratasMantenidas(Collection $docentes): Collection
    {
        return $docentes->reject(fn ($docente) => $docente['no_renovacion_activa'] ?? false)
            ->map(function (array $docente): array {
                $planta = max(0.0, (float) ($docente['horas_planta'] ?? 0));
                $contrata = min((float) ($docente['horas_contrata'] ?? 0), max(0.0, (float) ($docente['horas_contrato'] ?? 0) - $planta));
                $comprometidas = max(0.0, (float) ($docente['horas_asignadas_total'] ?? 0) - $planta);
                $docente['contrata_considerada'] = round($contrata, 2);
                $docente['contrata_mantenida'] = round(min($contrata, $comprometidas), 2);

                return $docente;
            })->filter(fn ($docente) => $docente['contrata_considerada'] > 0)->sortBy('nombre')->values();
    }
}
