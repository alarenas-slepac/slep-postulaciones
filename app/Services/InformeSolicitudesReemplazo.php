<?php

namespace App\Services;

use App\Models\SolicitudReemplazo;
use App\Support\ClasificacionSolicitudReemplazo;
use App\Support\TipoReemplazo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class InformeSolicitudesReemplazo
{
    public const ESTAMENTOS = [
        'docente' => 'Docentes',
        'aaee' => 'Asistentes de la Educación',
        'sin_estamento' => 'Sin estamento informado',
    ];

    public const AMBITOS = ['general' => 'General', 'junji' => 'JUNJI'];

    public const DESGLOSES = ['grupo' => 'Estamento y JUNJI', 'tipo' => 'Tipo de reemplazo', 'comuna' => 'Comuna'];

    public function resumir(int $anio): Collection
    {
        $inicio = CarbonImmutable::create($anio, 1, 1)->startOfDay();
        $columnas = [
            'id', 'created_at', 'tipo_reemplazo', 'establecimiento_id', 'area_desempeno_id',
            'reemplazo_personal_id', 'aaee_categoria', 'contrato_trabajo_docx_path',
            'resolucion_docente_docx_path', 'resolucion_docente_firmada_pdf_path',
        ];
        if (Schema::hasColumn('solicitudes_reemplazo', 'padron_personal_snapshot')) {
            $columnas[] = 'padron_personal_snapshot';
        }

        $solicitudes = SolicitudReemplazo::query()->select($columnas)
            ->where('created_at', '>=', $inicio)
            ->where('created_at', '<', $inicio->addYear())
            ->with([
                'establecimiento:id,comuna,sala_cuna',
                'funcionarioTitular:id,estatuto',
                'areaDesempeno:id,slug,estamento',
                'jornadas:id,solicitud_reemplazo_id,financiamiento',
            ])
            ->lazyById(500);

        $resumen = [];
        foreach ($solicitudes as $solicitud) {
            $mes = (int) $solicitud->created_at->month;
            $tipo = TipoReemplazo::etiqueta(trim((string) $solicitud->tipo_reemplazo)) ?: 'Sin tipo informado';
            $comuna = $this->comuna($solicitud->establecimiento?->comuna);
            $estamento = ClasificacionSolicitudReemplazo::estamento($solicitud)
                ?? ClasificacionSolicitudReemplazo::estamentoArea($solicitud)
                ?? 'sin_estamento';
            $ambito = ClasificacionSolicitudReemplazo::esJunji($solicitud) ? 'junji' : 'general';
            $grupo = ($ambito === 'junji' ? 'JUNJI · ' : '').self::ESTAMENTOS[$estamento];

            $clave = serialize([$mes, $tipo, $comuna, $estamento, $ambito]);
            $resumen[$clave] ??= compact('mes', 'tipo', 'comuna', 'estamento', 'ambito', 'grupo') + ['total' => 0];
            $resumen[$clave]['total']++;
        }

        return collect($resumen)->sortBy([['mes', 'asc'], ['comuna', 'asc'], ['tipo', 'asc'], ['grupo', 'asc']])->values();
    }

    public function grafico(Collection $filas, string $desglose): array
    {
        $colores = [
            '#0b3d91', '#007c83', '#915115', '#7952b3', '#216e42', '#a13659', '#126baf',
            '#526175', '#8c351c', '#463fb3', '#476617', '#8b3e89', '#00756b', '#695629',
        ];
        $series = $filas->pluck($desglose)->unique()->sort()->values()->mapWithKeys(
            fn (string $nombre, int $indice) => [$nombre => $colores[$indice % count($colores)]],
        );
        $porMes = $filas->groupBy('mes');
        $meses = collect(range(1, 12))->map(function (int $mes) use ($porMes, $desglose) {
            $filasMes = $porMes->get($mes, collect());
            return [
                'etiqueta' => CarbonImmutable::create(2000, $mes, 1)->locale('es')->isoFormat('MMMM'),
                'total' => $filasMes->sum('total'),
                'series' => $filasMes->groupBy($desglose)->map->sum('total'),
            ];
        });

        return ['meses' => $meses, 'series' => $series, 'maximo' => max(1, $meses->max('total'))];
    }

    private function comuna(?string $valor): string
    {
        $nombre = Str::squish((string) $valor);

        return match (Str::lower(Str::ascii($nombre))) {
            '' => 'Sin comuna informada',
            'san pedro', 'san pedro de la paz' => 'San Pedro de la Paz',
            'sta. juana', 'sta juana', 'santa juana' => 'Santa Juana',
            default => Str::title($nombre),
        };
    }
}
