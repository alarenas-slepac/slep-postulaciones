<?php

namespace App\Services\Funcionarios;

use App\Models\CarpetaFuncionaria;
use App\Models\User;
use App\Services\Padron\PadronVigenciaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CarpetaFuncionariaService
{
    public const ROLES_CENTRALES = ['admin', 'coordinador_gdp'];

    public const ROLES_ESTABLECIMIENTO = [
        'funcionario_estab', 'funcionario_establecimiento',
        'funcionario_directivo_estab', 'funcionario_directivo_establecimiento',
    ];

    public function __construct(
        private VinculosPadronService $padron,
        private PadronVigenciaService $vigencia,
    ) {}

    public function crear(string $rut): array
    {
        $resultado = $this->padron->consultarConFuentes([$rut])[0];
        if ($resultado['estado'] !== 'encontrado') {
            return [
                'estado' => 'revision_requerida',
                'motivo' => $resultado['motivo'] ?? ($resultado['estado'] === 'sin_coincidencia' ? 'sin_coincidencia' : 'vinculos_inconsistentes'),
                'vinculos' => $resultado['vinculos'],
            ];
        }

        return DB::transaction(function () use ($rut, $resultado): array {
            // El INSERT precede a toda lectura de carpetas dentro de la transacción.
            $carpeta = CarpetaFuncionaria::query()->createOrFirst(
                ['rut_normalizado' => $rut],
                ['id' => (string) Str::uuid()],
            );
            if (!$carpeta->wasRecentlyCreated) {
                CarpetaFuncionaria::query()->lockForUpdate()->findOrFail($carpeta->id);
            }
            $nuevosVinculos = array_map(fn ($vinculo) => [
                'carpeta_id' => $carpeta->id,
                'establecimiento_id' => $vinculo['establecimiento_id'],
                'rbd' => $vinculo['rbd'],
                'anio' => VinculosPadronService::ANIO,
                'mes' => VinculosPadronService::MES,
            ], $resultado['vinculos']);

            $carpeta->vinculos()->upsert(
                $nuevosVinculos,
                ['carpeta_id', 'establecimiento_id', 'anio', 'mes'],
                ['rbd'],
            );
            $periodo = $carpeta->vinculos()
                ->where('anio', VinculosPadronService::ANIO)->where('mes', VinculosPadronService::MES);

            (clone $periodo)->whereNotIn('establecimiento_id', array_column($nuevosVinculos, 'establecimiento_id'))->delete();

            return [
                'estado' => $carpeta->wasRecentlyCreated ? 'creada' : 'reutilizada',
                'id' => $carpeta->id,
                'vinculos' => $periodo->orderBy('establecimiento_id')->get(['establecimiento_id', 'rbd'])->toArray(),
            ];
        }, 3);
    }

    public function esCentral(User $user): bool
    {
        return in_array($user->activeRoleName(), self::ROLES_CENTRALES, true);
    }

    public function visibles(User $user): Builder
    {
        $carpetas = CarpetaFuncionaria::query();
        if ($this->esCentral($user)) {
            return $carpetas;
        }

        abort_unless(in_array($user->activeRoleName(), self::ROLES_ESTABLECIMIENTO, true)
            && $user->establecimiento_id, 403);

        $hoy = today()->toDateString();
        $vigentes = $this->vigencia->consultaActual()
            ->where('reemplazos_personal.establecimiento_id', $user->establecimiento_id)
            ->whereColumn('reemplazos_personal.rut_consulta_api', 'carpetas_funcionarias.rut_normalizado')
            ->where('reemplazos_personal.rbd', '>', 0)
            ->whereHas('establecimiento', fn ($query) => $query->whereColumn('establecimientos.rbd', 'reemplazos_personal.rbd'))
            ->where(fn ($query) => $query->whereNull('fecha_ingreso')->orWhere('fecha_ingreso', '<=', $hoy))
            ->where(fn ($query) => $query->whereNull('fecha_termino')->orWhere('fecha_termino', '>=', $hoy));

        return $carpetas->whereExists($vigentes->select('reemplazos_personal.id')->toBase());
    }
}
