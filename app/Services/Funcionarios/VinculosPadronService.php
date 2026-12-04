<?php

namespace App\Services\Funcionarios;

use App\Models\CarpetaFuncionaria;
use App\Models\FuncionarioAcAutorizado;
use App\Models\ReemplazoPersonal;

class VinculosPadronService
{
    public const ANIO = 2026;
    public const MES = 8;

    public static function normalizeRun(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^(?:[0-9]{1,8}|[0-9]{1,2}(?:\.[0-9]{3}){1,2})-?[0-9Kk]$/D', $value)) {
            return null;
        }

        return ConsultaRut::normalize(str_replace(['.', '-'], '', $value));
    }

    public function consultarConFuentes(array $runs): array
    {
        $hoy = now('America/Santiago')->toDateString();
        $vigentesPorRun = FuncionarioAcAutorizado::query()
            ->whereIn('rut_consulta_api', $runs)
            ->where('estado_autorizacion', 'activo')
            ->where(fn ($query) => $query->whereNull('fecha_inicio_autorizacion')->orWhere('fecha_inicio_autorizacion', '<=', $hoy))
            ->where(fn ($query) => $query->whereNull('fecha_fin_autorizacion')->orWhere('fecha_fin_autorizacion', '>=', $hoy))
            ->select('rut_consulta_api')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('rut_consulta_api')
            ->pluck('total', 'rut_consulta_api');
        $carpetas = CarpetaFuncionaria::query()->whereIn('rut_normalizado', $runs)->pluck('id', 'rut_normalizado');

        return array_map(function (array $resultado) use ($vigentesPorRun, $carpetas): array {
            $rut = $resultado['rut'];
            $vigentes = (int) $vigentesPorRun->get($rut, 0);
            $enPadron = $resultado['vinculos'] !== [];
            $motivo = null;
            if ($vigentes > 1 || ($vigentes > 0 && $enPadron)) {
                $resultado['estado'] = 'revision_requerida';
                $motivo = 'dependencia_ac_en_revision';
            } elseif (!$enPadron && $vigentes === 1) {
                $resultado['estado'] = 'encontrado';
            }

            return $resultado + [
                'fuentes' => [
                    'funcionarios_ac_autorizados' => $vigentes > 0,
                    'autorizacion_ac_vigente' => $vigentes > 0,
                    'reemplazos_personal' => $enPadron,
                ],
                'motivo' => $motivo,
                'carpeta_id' => $carpetas->get($rut),
            ];
        }, $this->consultar($runs));
    }

    public function consultar(array $runs): array
    {
        $rows = ReemplazoPersonal::query()
            ->where('anio', self::ANIO)
            ->where('mes', self::MES)
            ->whereIn('rut_consulta_api', $runs)
            ->select(['rut_consulta_api', 'establecimiento_id', 'rbd'])
            ->with('establecimiento:id,rbd')
            ->orderBy('establecimiento_id')->orderBy('rbd')
            ->distinct()
            ->get()
            ->groupBy('rut_consulta_api');

        return array_map(function (string $rut) use ($rows): array {
            $vinculos = ($rows->get($rut) ?? collect())
                ->groupBy(fn (ReemplazoPersonal $row) => $row->establecimiento_id ?? 'sin-establecimiento-'.$row->rbd)
                ->map(function ($contratos): array {
                    $primero = $contratos->first();
                    $rbdCatalogo = (int) $primero->establecimiento?->rbd;
                    $observaciones = [];
                    if (!$primero->establecimiento) {
                        $observaciones[] = 'establecimiento_no_identificado';
                    }
                    if (($primero->establecimiento && $rbdCatalogo < 1) || $contratos->contains(fn ($row) => $row->rbd < 1)) {
                        $observaciones[] = 'rbd_ausente';
                    }
                    if ($rbdCatalogo > 0 && $contratos->contains(fn ($row) => $row->rbd > 0 && $row->rbd !== $rbdCatalogo)) {
                        $observaciones[] = 'rbd_inconsistente';
                    }

                    return [
                        'establecimiento_id' => $primero->establecimiento_id === null ? null : (int) $primero->establecimiento_id,
                        'rbd' => $rbdCatalogo > 0 ? $rbdCatalogo : null,
                        'rbd_padron' => $contratos->pluck('rbd')->filter(fn ($rbd) => $rbd > 0)->unique()->values()->all(),
                        'observaciones' => $observaciones,
                    ];
                })->values();

            $estado = match (true) {
                $vinculos->isEmpty() => 'sin_coincidencia',
                $vinculos->contains(fn ($vinculo) => $vinculo['observaciones'] !== []) => 'revision_requerida',
                default => 'encontrado',
            };

            return ['rut' => $rut, 'estado' => $estado, 'vinculos' => $vinculos->all()];
        }, $runs);
    }
}
