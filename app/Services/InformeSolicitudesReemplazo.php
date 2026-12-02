<?php

namespace App\Services;

use App\Models\SolicitudReemplazo;
use App\Support\ClasificacionSolicitudReemplazo;
use App\Support\DiasCalendario;
use App\Support\TipoReemplazo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class InformeSolicitudesReemplazo
{
    public const ESTADOS_REALES = ['aceptada', 'aceptado', 'cerrada', 'cerrado'];

    public const ESTAMENTOS = [
        'docente' => 'Docentes',
        'aaee' => 'Asistentes de la Educación',
        'sin_estamento' => 'Sin estamento informado',
    ];

    public const AMBITOS = ['general' => 'General', 'junji' => 'JUNJI'];

    public const DESGLOSES = ['grupo' => 'Estamento y JUNJI', 'tipo' => 'Tipo de reemplazo', 'comuna' => 'Comuna'];

    private const TIPOS_HORAS = ['titular', 'solicitadas', 'reemplazadas'];

    public function resumir(int $anio, int $desde = 1, int $hasta = 12): Collection
    {
        $inicio = CarbonImmutable::create($anio, $desde, 1)->startOfDay();
        $columnas = [
            'id', 'created_at', 'estado', 'tipo_reemplazo', 'establecimiento_id', 'area_desempeno_id',
            'reemplazo_personal_id', 'aaee_categoria', 'contrato_trabajo_docx_path',
            'resolucion_docente_docx_path', 'resolucion_docente_firmada_pdf_path',
            'fecha_inicio', 'fecha_inicio_trabajo', 'fecha_termino',
            'reemplazo_ajuste_at',
        ];
        if (Schema::hasColumn('solicitudes_reemplazo', 'padron_personal_snapshot')) {
            $columnas[] = 'padron_personal_snapshot';
        }

        $solicitudes = SolicitudReemplazo::query()->select($columnas)
            ->where('created_at', '>=', $inicio)
            ->where('created_at', '<', CarbonImmutable::create($anio, $hasta, 1)->startOfDay()->addMonth())
            ->with([
                'establecimiento:id,comuna,sala_cuna',
                'funcionarioTitular:id,estatuto',
                'areaDesempeno:id,slug,estamento',
                'jornadas:id,solicitud_reemplazo_id,financiamiento,titular_total,solicitado_total,reemplazo_total',
            ])
            ->lazyById(500);

        $resumen = [];
        foreach ($solicitudes as $solicitud) {
            $mes = (int) $solicitud->created_at->month;
            $tipo = TipoReemplazo::etiqueta(trim((string) $solicitud->tipo_reemplazo)) ?: 'Sin tipo informado';
            $comuna = self::comuna($solicitud->establecimiento?->comuna);
            $estamento = ClasificacionSolicitudReemplazo::estamento($solicitud)
                ?? ClasificacionSolicitudReemplazo::estamentoArea($solicitud)
                ?? 'sin_estamento';
            $ambito = ClasificacionSolicitudReemplazo::esJunji($solicitud) ? 'junji' : 'general';
            $grupo = ($ambito === 'junji' ? 'JUNJI · ' : '').self::ESTAMENTOS[$estamento];

            $clave = self::claveGrupo($mes, $tipo, $comuna, $estamento, $ambito);
            $resumen[$clave] ??= compact('clave', 'mes', 'tipo', 'comuna', 'estamento', 'ambito', 'grupo') + [
                'total' => 0, 'reales' => 0, 'dias_solicitados' => 0, 'dias_autorizados' => 0,
            ];
            $resumen[$clave]['total']++;
            $real = in_array(strtolower(trim((string) $solicitud->estado)), self::ESTADOS_REALES, true);
            $resumen[$clave]['reales'] += (int) $real;
            $resumen[$clave]['dias_solicitados'] += DiasCalendario::inclusivos($solicitud->fecha_inicio, $solicitud->fecha_termino);
            $resumen[$clave]['dias_autorizados'] += DiasCalendario::inclusivos($solicitud->fecha_inicio_trabajo, $solicitud->fecha_termino);
            foreach ($this->horasDeSolicitud($solicitud, $real) as $medida => $horas) {
                if ($horas !== null) {
                    $resumen[$clave]['horas_contrato'][$medida] ??= ['total' => 0, 'casos' => 0];
                    $resumen[$clave]['horas_contrato'][$medida]['total'] += $horas;
                    $resumen[$clave]['horas_contrato'][$medida]['casos']++;
                }
            }
        }

        return collect($resumen)
            ->map(function (array $fila) {
                $fila['horas_contrato'] = $this->resumirHoras(collect([$fila]));

                return $fila;
            })
            ->sortBy([['mes', 'asc'], ['comuna', 'asc'], ['tipo', 'asc'], ['grupo', 'asc']])->values();
    }

    public function grafico(Collection $filas, string $desglose, int $desde = 1, int $hasta = 12): array
    {
        $colores = [
            '#0b3d91', '#007c83', '#915115', '#7952b3', '#216e42', '#a13659', '#126baf',
            '#526175', '#8c351c', '#463fb3', '#476617', '#8b3e89', '#00756b', '#695629',
        ];
        $series = $filas->pluck($desglose)->unique()->sort()->values()->mapWithKeys(
            fn (string $nombre, int $indice) => [$nombre => $colores[$indice % count($colores)]],
        );
        $porMes = $filas->groupBy('mes');
        $meses = collect(range($desde, $hasta))->map(function (int $mes) use ($porMes, $desglose) {
            $filasMes = $porMes->get($mes, collect());
            return [
                'etiqueta' => CarbonImmutable::create(2000, $mes, 1)->locale('es')->isoFormat('MMMM'),
                'mes' => $mes, 'total' => $filasMes->sum('total'), 'reales' => $filasMes->sum('reales'),
                'dias_solicitados' => $filasMes->sum('dias_solicitados'),
                'dias_autorizados' => $filasMes->sum('dias_autorizados'),
                'horas_contrato' => $this->resumirHoras($filasMes),
                'series' => $filasMes->groupBy($desglose)->map->sum('total'),
            ];
        });

        return ['meses' => $meses, 'series' => $series, 'maximo' => max(1, $meses->max('total'))];
    }

    public function resumirHoras(Collection $filas): array
    {
        $resultado = [];
        foreach (self::TIPOS_HORAS as $medida) {
            $casos = $filas->sum("horas_contrato.{$medida}.casos");
            $total = $casos > 0 ? round($filas->sum("horas_contrato.{$medida}.total"), 2) : null;
            $resultado[$medida] = ['total' => $total, 'casos' => $casos, 'promedio' => $casos > 0 ? round($total / $casos, 2) : null];
        }

        return $resultado;
    }

    private function horasDeSolicitud(SolicitudReemplazo $solicitud, bool $real): array
    {
        $jornadas = $solicitud->jornadas;
        if ($jornadas->isEmpty()) {
            return [];
        }

        // En solicitudes antiguas sin ajuste, la jornada registrada corresponde a la solicitada.
        $campoSolicitado = $solicitud->reemplazo_ajuste_at ? 'solicitado_total' : 'reemplazo_total';
        $solicitadas = $jornadas->map(fn ($jornada) => $jornada->solicitado_total ?? $jornada->{$campoSolicitado});

        return [
            'titular' => $jornadas->sum('titular_total'),
            'solicitadas' => $solicitadas->containsStrict(null) ? null : $solicitadas->sum(),
            'reemplazadas' => $real ? $jornadas->sum('reemplazo_total') : null,
        ];
    }

    public static function claveGrupo(int $mes, string $tipo, string $comuna, string $estamento, string $ambito): string
    {
        return serialize([$mes, $tipo, $comuna, $estamento, $ambito]);
    }

    public static function comuna(?string $valor): string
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
