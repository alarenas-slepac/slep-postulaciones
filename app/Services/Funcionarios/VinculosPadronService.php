<?php

namespace App\Services\Funcionarios;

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
