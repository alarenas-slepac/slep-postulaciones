<?php

namespace App\Services\Funcionarios;

use App\Models\Establecimiento;
use App\Models\LaborEsencial;
use App\Models\User;
use App\Services\Padron\PadronConciliador;
use App\Services\Padron\PadronEscrituraService;
use App\Services\Padron\PadronVigenciaService;
use App\Support\Rut;
use App\Support\TramiteBieniosCarta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LaboresEsencialesService
{
    public const ROLES_CENTRALES = ['admin', 'funcionario_slep', 'coordinador_gdp'];
    public const ROLES_ESTABLECIMIENTO = [
        'funcionario_estab', 'funcionario_establecimiento',
        'funcionario_directivo_estab', 'funcionario_directivo_establecimiento',
    ];
    public const ROLES = [...self::ROLES_ESTABLECIMIENTO, ...self::ROLES_CENTRALES];
    public const MAXIMO = 4;

    public function __construct(private PadronVigenciaService $padron, private PadronEscrituraService $escritura) {}

    public function veranoActual(): int
    {
        // El verano se identifica por el año de enero y febrero. En julio se abre el siguiente.
        $hoy = today();

        return $hoy->year + (int) ($hoy->month >= 7);
    }

    public function establecimiento(User $usuario, bool $bloquear = false): Establecimiento
    {
        $consulta = Establecimiento::query()->whereKey($usuario->establecimiento_id);
        if ($bloquear) {
            $consulta->lockForUpdate();
        }

        return $consulta->first() ?? abort(403, 'Necesitas un establecimiento asociado para informar labores esenciales.');
    }

    public function elegibles(Establecimiento $establecimiento): Collection
    {
        $hoy = today()->toDateString();
        $filas = $this->padron->consultaActual()
            ->delEstablecimiento($establecimiento->id)->where('rbd', $establecimiento->rbd)
            ->where(fn ($q) => $q->whereNull('fecha_ingreso')->orWhere('fecha_ingreso', '<=', $hoy))
            ->where(fn ($q) => $q->whereNull('fecha_termino')->orWhere('fecha_termino', '>=', $hoy))
            ->orderByDesc('id')->get(['rut', 'nombre', 'estatuto', 'escalafon', 'anio', 'mes']);

        // La misma persona puede figurar en varias líneas de financiamiento.
        return $filas->groupBy(fn ($fila) => ltrim(Rut::normalize($fila->rut) ?? '', '0'))
            ->map(function (Collection $contratos, $rut): ?array {
                if ($rut === '') {
                    return null;
                }
                // Otro contrato del mismo RUT no debe habilitar labores ajenas al escalafón profesional.
                $profesionales = $contratos->filter(fn ($fila) => str_contains(PadronConciliador::text($fila->escalafon), 'PROFESIONAL'));
                if ($profesionales->isNotEmpty()) {
                    $contratos = $profesionales;
                }
                foreach ($contratos as $fila) {
                    $categoria = match (PadronConciliador::text($fila->escalafon)) {
                        'AUXILIAR', 'AUXILIARES' => 'Auxiliar',
                        'ADMINISTRATIVO', 'ADMINISTRATIVA', 'ADMINISTRATIVOS' => 'Administrativo',
                        'TECNICO', 'TECNICA', 'TECNICOS' => 'Técnico',
                        'PROFESIONAL', 'PROFESIONALES' => 'Profesional',
                        default => null,
                    };
                    $estatuto = str_replace('A A E E', 'AAEE', PadronConciliador::text($fila->estatuto));
                    if ($categoria && TramiteBieniosCarta::esAaee($estatuto, '')) {
                        return [
                            'rut' => (string) $rut, 'nombre' => $fila->nombre, 'categoria' => $categoria,
                            'solo_labor' => $categoria === 'Profesional' ? 'matricula' : null,
                            'periodo_padron' => $fila->anio * 100 + $fila->mes,
                        ];
                    }
                }

                return null;
            })->filter()->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE);
    }

    public function nomina(Establecimiento $establecimiento, int $verano): Builder
    {
        return LaborEsencial::query()->where('establecimiento_id', $establecimiento->id)->where('verano', $verano);
    }

    public function guardar(User $usuario, int $verano, int $revision, array $asignaciones): void
    {
        $this->escritura->ejecutar(function () use ($usuario, $verano, $revision, $asignaciones): void {
            DB::transaction(function () use ($usuario, $verano, $revision, $asignaciones): void {
                // Ambos roles comparten la misma nómina, incluso antes del primer registro.
                $ee = $this->establecimiento($usuario, bloquear: true);
                $nomina = $this->nomina($ee, $verano);
                if ((int) (clone $nomina)->max('revision') !== $revision) {
                    throw ValidationException::withMessages([
                        'revision' => 'Otra persona actualizó la nómina. Revisa la versión guardada antes de volver a enviar.',
                    ]);
                }

                $elegibles = $this->elegibles($ee);
                $filas = [];
                foreach ($asignaciones as $indice => $asignacion) {
                    if (! isset($asignacion['rut'])) {
                        continue;
                    }
                    $persona = $elegibles->get($asignacion['rut']);
                    if (! $persona) {
                        throw ValidationException::withMessages([
                            "asignaciones.$indice.rut" => 'Selecciona a un asistente habilitado del padrón vigente de tu establecimiento.',
                        ]);
                    }
                    if ($persona['solo_labor'] !== null && $persona['solo_labor'] !== $asignacion['labor']) {
                        throw ValidationException::withMessages([
                            "asignaciones.$indice.rut" => 'Los profesionales solo pueden realizar labores de apoyo a matrícula escolar.',
                        ]);
                    }
                    unset($persona['solo_labor']);
                    $filas[] = $persona + [
                        'establecimiento_id' => $ee->id, 'verano' => $verano, 'labor' => $asignacion['labor'],
                        'registrado_por' => $usuario->id, 'revision' => $revision + 1,
                    ];
                }
                if (! $filas) {
                    throw ValidationException::withMessages(['asignaciones' => 'Informa al menos un asistente y su labor.']);
                }

                $nomina->whereNotIn('rut', array_column($filas, 'rut'))->delete();
                LaborEsencial::upsert($filas, ['establecimiento_id', 'verano', 'rut'],
                    ['nombre', 'categoria', 'periodo_padron', 'labor', 'registrado_por', 'revision']);
            });
        });
    }

    public function consultaCentral(array $filtros): Builder
    {
        return LaborEsencial::query()
            ->join('establecimientos as ee', 'ee.id', '=', 'labores_esenciales.establecimiento_id')
            ->select('labores_esenciales.*', 'ee.nombre_establecimiento', 'ee.comuna', 'ee.rbd')
            ->where('verano', $filtros['verano'])
            ->when($filtros['comuna'] ?? null, fn ($q, $comuna) => $q->where('ee.comuna', $comuna))
            ->when($filtros['establecimiento_id'] ?? null, fn ($q, $id) => $q->where('establecimiento_id', $id))
            ->when($filtros['labor'] ?? null, fn ($q, $labor) => $q->where('labor', $labor))
            ->orderBy('ee.comuna')->orderBy('ee.nombre_establecimiento')
            ->orderBy('labores_esenciales.nombre')->orderBy('labores_esenciales.id');
    }
}
