<?php

namespace App\Services;

use App\Models\Establecimiento;
use App\Models\SolicitudReemplazo;
use App\Support\ClasificacionSolicitudReemplazo;
use App\Support\Rut;
use App\Support\TipoReemplazo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class InformeCostosMaeReemplazo
{
    public function resumir(int $anio, int $desde, int $hasta, array $filtros, bool $conDetalle): array
    {
        $inicio = CarbonImmutable::create($anio, $desde, 1)->startOfDay();
        $fin = CarbonImmutable::create($anio, $hasta, 1)->endOfMonth();
        $vigentes = DB::table('reemplazo_mae_hojas')
            ->whereBetween('periodo', [$inicio->format('Y-m'), $fin->format('Y-m')])
            ->select('periodo', 'hoja')->selectRaw('MAX(carga_id) AS carga_id')->groupBy('periodo', 'hoja');
        $hojas = DB::table('reemplazo_mae_hojas as h')->joinSub($vigentes, 'v', function ($join) {
            $join->on('h.carga_id', '=', 'v.carga_id')->on('h.hoja', '=', 'v.hoja')->on('h.periodo', '=', 'v.periodo');
        })->select('h.periodo', 'h.hoja', 'h.registros')->orderBy('h.periodo')->orderBy('h.hoja')->get();

        $mensual = [];
        $detalle = [];
        $porGrupo = [];
        foreach (range($desde, $hasta) as $mes) {
            $mensual[$mes] = ['hojas' => [], 'lineas' => 0, 'haberes' => 0, 'empleador' => 0,
                'faltantes' => 0, 'vinculadas' => 0, 'haberes_periodo' => 0, 'empleador_periodo' => 0, 'faltantes_periodo' => 0];
        }
        if ($hojas->isEmpty()) {
            return compact('mensual', 'detalle', 'porGrupo');
        }
        $candidatas = $this->candidatas($inicio, $fin);
        $jardines = Establecimiento::where('sala_cuna', true)->get(['nombre_establecimiento', 'comuna'])
            ->groupBy(fn ($ee) => $this->lugar($ee->nombre_establecimiento));

        foreach ($hojas as $hoja) {
            $mes = (int) substr($hoja->periodo, 5);
            $esJunji = $hoja->hoja === 'JUNJI';
            $ambito = $esJunji ? 'junji' : 'general';
            $comunaHoja = MaeCostoReemplazoReader::DOMINIOS[$hoja->hoja];
            if (isset($filtros['ambito']) && $filtros['ambito'] !== $ambito
                || ! $esJunji && isset($filtros['comuna']) && $filtros['comuna'] !== $comunaHoja) {
                continue;
            }
            $mensual[$mes]['hojas'][] = $hoja->hoja;
            $mesInicio = $hoja->periodo.'-01';
            $mesFin = CarbonImmutable::parse($mesInicio)->endOfMonth()->toDateString();
            foreach (json_decode($hoja->registros, true, flags: JSON_THROW_ON_ERROR) as $fila) {
                $lugar = $this->lugar($fila['lugar']);
                $comuna = $fila['comuna_laboral'] ?? ($esJunji ? null : $comunaHoja);
                if ($comuna === null && ($lugares = $jardines->get($lugar)) && $lugares->count() === 1) {
                    $comuna = InformeSolicitudesReemplazo::comuna($lugares->first()->comuna);
                }
                $desdeContrato = max($mesInicio, $fila['inicio'] ?? $mesInicio);
                $hastaContrato = min($mesFin, $fila['termino'] ?? $mesFin);
                $posibles = $candidatas[Rut::normalize($fila['rut'])] ?? [];
                $posibles = array_filter($posibles, fn ($s) => $desdeContrato <= $hastaContrato
                    && $s['inicio'] <= $hastaContrato && $s['fin'] >= $desdeContrato && $s['ambito'] === $ambito
                    && ($comuna === null || $s['comuna'] === $comuna)
                    && ($fila['estamento'] === 'sin_estamento' || ! $s['estamento'] || $fila['estamento'] === $s['estamento']));
                $mismoLugar = array_filter($posibles, fn ($s) => $lugar !== '' && $s['lugar'] === $lugar);
                $posibles = $lugar !== '' ? $mismoLugar : $posibles;
                $solicitud = count($posibles) === 1 ? reset($posibles) : null;
                $comuna ??= $solicitud['comuna'] ?? 'Sin comuna informada';
                $estamento = $solicitud ? ($solicitud['estamento'] ?? 'sin_estamento') : $fila['estamento'];
                if ((isset($filtros['tipo']) && ($solicitud['tipo'] ?? null) !== $filtros['tipo'])
                    || (isset($filtros['comuna']) && $comuna !== $filtros['comuna'])
                    || (isset($filtros['estamento']) && $estamento !== $filtros['estamento'])) {
                    continue;
                }
                $enPeriodo = $solicitud && $solicitud['ingreso'] >= $inicio->toDateString() && $solicitud['ingreso'] <= $fin->toDateString();
                $mensual[$mes]['lineas']++;
                $mensual[$mes]['haberes'] += $fila['haberes'];
                $mensual[$mes]['empleador'] += $fila['empleador'] ?? 0;
                $mensual[$mes]['faltantes'] += (int) ($fila['empleador'] === null);
                if ($enPeriodo) {
                    $clave = InformeSolicitudesReemplazo::claveGrupo((int) substr($solicitud['ingreso'], 5, 2), $solicitud['tipo'], $solicitud['comuna'], $estamento, $ambito);
                    $porGrupo[$clave] ??= ['haberes' => 0, 'empleador' => 0, 'faltantes' => 0];
                    $porGrupo[$clave]['haberes'] += $fila['haberes'];
                    $porGrupo[$clave]['empleador'] += $fila['empleador'] ?? 0;
                    $porGrupo[$clave]['faltantes'] += (int) ($fila['empleador'] === null);
                    $mensual[$mes]['vinculadas']++;
                    $mensual[$mes]['haberes_periodo'] += $fila['haberes'];
                    $mensual[$mes]['empleador_periodo'] += $fila['empleador'] ?? 0;
                    $mensual[$mes]['faltantes_periodo'] += (int) ($fila['empleador'] === null);
                }
                if ($conDetalle) {
                    $detalle[] = [
                        $hoja->periodo, $hoja->hoja, $fila['rut'], $fila['nombre'], $fila['contrato'], $fila['lugar'],
                        $comuna, InformeSolicitudesReemplazo::ESTAMENTOS[$estamento], $solicitud['id'] ?? null,
                        $solicitud['tipo'] ?? null, $solicitud['ingreso'] ?? null, $fila['haberes'], $fila['empleador'],
                        $enPeriodo ? 'Solicitud del período' : ($solicitud ? 'Solicitud de otro período' : (count($posibles) > 1 ? 'Varias solicitudes posibles' : 'Sin coincidencia')),
                    ];
                }
            }
        }

        return compact('mensual', 'detalle', 'porGrupo');
    }

    private function candidatas(CarbonImmutable $inicio, CarbonImmutable $fin): array
    {
        $resultado = [];
        $solicitudes = SolicitudReemplazo::query()->select([
            'id', 'created_at', 'fecha_inicio', 'fecha_inicio_trabajo', 'fecha_termino', 'tipo_reemplazo', 'establecimiento_id',
            'contrato_trabajo_postulant_profile_id', 'postulant_profile_id', 'rut_reemplazo_normalizado', 'reemplazo_personal_id',
            'area_desempeno_id', 'aaee_categoria', 'contrato_trabajo_docx_path', 'resolucion_docente_docx_path',
            'resolucion_docente_firmada_pdf_path',
        ])->whereIn(DB::raw('LOWER(TRIM(estado))'), InformeSolicitudesReemplazo::ESTADOS_REALES)
            ->whereRaw('COALESCE(fecha_inicio_trabajo, fecha_inicio) <= ?', [$fin->toDateString()])
            ->where('fecha_termino', '>=', $inicio->toDateString())
            ->with(['establecimiento:id,nombre_establecimiento,comuna,sala_cuna', 'funcionarioTitular:id,estatuto',
                'areaDesempeno:id,slug,estamento', 'jornadas:id,solicitud_reemplazo_id,financiamiento',
                'contratoPostulante:id,user_id', 'postulante:id,user_id',
                'contratoPostulante.user' => fn ($q) => $q->withTrashed()->select('id', 'rut'),
                'postulante.user' => fn ($q) => $q->withTrashed()->select('id', 'rut'),
            ])->lazyById(500);
        foreach ($solicitudes as $s) {
            $rut = Rut::normalize($s->contratoPostulante?->user?->rut ?: ($s->postulante?->user?->rut ?: $s->rut_reemplazo_normalizado));
            if (! $rut) {
                continue;
            }
            $resultado[$rut][] = [
                'id' => $s->id, 'ingreso' => $s->created_at?->toDateString(),
                'inicio' => ($s->fecha_inicio_trabajo ?? $s->fecha_inicio)->toDateString(), 'fin' => $s->fecha_termino->toDateString(),
                'comuna' => InformeSolicitudesReemplazo::comuna($s->establecimiento?->comuna),
                'lugar' => $this->lugar($s->establecimiento?->nombre_establecimiento),
                'ambito' => ClasificacionSolicitudReemplazo::esJunji($s) ? 'junji' : 'general',
                'estamento' => ClasificacionSolicitudReemplazo::estamento($s) ?? ClasificacionSolicitudReemplazo::estamentoArea($s),
                'tipo' => TipoReemplazo::etiqueta(trim((string) $s->tipo_reemplazo)) ?: 'Sin tipo informado',
            ];
        }

        return $resultado;
    }

    private function lugar(?string $valor): string
    {
        $texto = str_replace('.', '', Str::upper(Str::ascii((string) $valor)));
        $texto = preg_replace('/\b(?:ESCUELA|ESC|COLEGIO|LICEO|SALA CUNA|SC|JARDIN INFANTIL)\b/', '', $texto);
        return preg_replace('/[^A-Z0-9]/', '', $texto);
    }
}
