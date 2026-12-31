<?php

namespace App\Services\Funcionarios;

use App\Models\Establecimiento;
use App\Models\LaborEsencial;
use App\Models\LaborEsencialDiaria;
use App\Models\ReporteLaborEsencial;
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
    public const MAXIMO_AMPLIADO = 6;

    public function __construct(private PadronVigenciaService $padron, private PadronEscrituraService $escritura) {}

    public function registroHabilitado(): bool
    {
        return config('labores_esenciales.registro_habilitado', false) === true;
    }

    public function exigirRegistroHabilitado(): void
    {
        abort_unless($this->registroHabilitado(), 403, 'El registro de labores esenciales está cerrado.');
    }

    public function cupoDiario(Establecimiento $establecimiento): int
    {
        return $establecimiento->labores_seis_cupos_2027 ? self::MAXIMO_AMPLIADO : self::MAXIMO;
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

    public function reportes(Establecimiento $establecimiento): Builder
    {
        return ReporteLaborEsencial::query()
            ->where('establecimiento_id', $establecimiento->id)
            ->whereBetween('fecha', [ReporteLaborEsencial::INICIO, ReporteLaborEsencial::FIN]);
    }

    public function guardar(User $usuario, string $fecha, int $revision, array $asignaciones, bool $sinPersonal): int
    {
        $this->exigirRegistroHabilitado();

        if (! isset(ReporteLaborEsencial::dias()[$fecha])) {
            throw ValidationException::withMessages(['fecha' => 'Elige un día del proceso Vacaciones Verano 2027.']);
        }

        return $this->escritura->ejecutar(function () use ($usuario, $fecha, $revision, $asignaciones, $sinPersonal): int {
            return DB::transaction(function () use ($usuario, $fecha, $revision, $asignaciones, $sinPersonal): int {
                // Ambos roles comparten el reporte, incluso antes del primer envío de ese día.
                $ee = $this->establecimiento($usuario, bloquear: true);
                $reporte = $this->reportes($ee)->where('fecha', $fecha)->lockForUpdate()->first();
                if ((int) $reporte?->revision !== $revision) {
                    throw ValidationException::withMessages([
                        'revision' => 'Otra persona actualizó este día. Revisa el reporte guardado antes de volver a enviarlo.',
                    ]);
                }

                $filas = $this->filasDelDia($ee, $asignaciones, $sinPersonal);
                $reporte ??= new ReporteLaborEsencial;
                $reporte->establecimiento_id = $ee->id;
                $reporte->fecha = $fecha;
                $reporte->cantidad = count($filas);
                $reporte->registrado_por = $usuario->id;
                $reporte->revision = $revision + 1;
                $reporte->save();

                // Cero personas conserva la cabecera y retira únicamente el detalle de esta fecha.
                LaborEsencialDiaria::where('reporte_id', $reporte->id)->whereNotIn('rut', array_column($filas, 'rut'))->delete();
                if ($filas) {
                    $detalle = array_map(fn ($fila) => $fila + ['reporte_id' => $reporte->id], $filas);
                    LaborEsencialDiaria::upsert($detalle, ['reporte_id', 'rut'], ['nombre', 'categoria', 'periodo_padron', 'labor']);
                }

                return $reporte->cantidad;
            });
        });
    }

    private function filasDelDia(Establecimiento $ee, array $asignaciones, bool $sinPersonal): array
    {
        $asignaciones = array_filter($asignaciones, fn ($fila) => isset($fila['rut']) || isset($fila['labor']));
        if ($sinPersonal && $asignaciones) {
            throw ValidationException::withMessages(['sin_personal' => 'Limpia las filas o desmarca la opción de enviar sin personal.']);
        }
        if ($sinPersonal) {
            return [];
        }
        if (! $asignaciones) {
            throw ValidationException::withMessages(['asignaciones' => 'Selecciona asistentes o confirma que este día no habrá personal.']);
        }

        // El establecimiento está bloqueado. El cupo pudo cambiar desde que se abrió el formulario.
        $maximo = $this->cupoDiario($ee);
        if (count($asignaciones) > $maximo) {
            throw ValidationException::withMessages([
                'asignaciones' => "Puedes informar hasta $maximo asistentes por día en este establecimiento.",
            ]);
        }

        $elegibles = $this->elegibles($ee);
        $filas = [];
        foreach ($asignaciones as $indice => $asignacion) {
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
            $filas[] = $persona + ['labor' => $asignacion['labor']];
        }

        return $filas;
    }

    public function consultaCentral(array $filtros): Builder
    {
        $labor = $filtros['labor'] ?? null;
        if (isset($filtros['verano'])) {
            // Las nóminas de verano anteriores siguen disponibles sin atribuirles una fecha.
            $consulta = LaborEsencial::query()
                ->join('establecimientos as ee', 'ee.id', '=', 'labores_esenciales.establecimiento_id')
                ->select('labores_esenciales.*')
                ->where('verano', $filtros['verano'])
                ->when($labor, fn ($q) => $q->where('labor', $labor));
        } else {
            $consulta = ReporteLaborEsencial::query()
                ->join('establecimientos as ee', 'ee.id', '=', 'labores_esenciales_reportes.establecimiento_id')
                ->select('labores_esenciales_reportes.*')
                ->whereBetween('fecha', [ReporteLaborEsencial::INICIO, ReporteLaborEsencial::FIN])
                ->when($filtros['fecha'] ?? null, fn ($q, $fecha) => $q->where('fecha', $fecha))
                ->orderBy('fecha');
            if ($labor) {
                $consulta->withWhereHas('asignaciones', fn ($q) => $q->where('labor', $labor));
            } else {
                $consulta->with('asignaciones');
            }
        }

        return $consulta->addSelect('ee.nombre_establecimiento', 'ee.comuna', 'ee.rbd')
            ->when($filtros['comuna'] ?? null, fn ($q, $comuna) => $q->where('ee.comuna', $comuna))
            ->when($filtros['establecimiento_id'] ?? null, fn ($q, $id) => $q->where('ee.id', $id))
            ->orderBy('ee.comuna')->orderBy('ee.nombre_establecimiento')->orderBy('ee.id')
            ->when(isset($filtros['verano']), fn ($q) => $q->orderBy('labores_esenciales.nombre')->orderBy('labores_esenciales.id'));
    }
}
