<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class DotacionSobredotacionJustificacion extends Model
{
    public const AJUSTE = 'ajuste';
    public const DESTINACION = 'destinacion';
    public const ETIQUETA_DESTINACION = 'Destinación';

    public const NIVELES_ENSENANZA = [
        'basica' => 'Enseñanza Básica', 'media' => 'Enseñanza Media',
        'parvularia' => 'Educación de Párvulos', 'epja' => 'EPJA',
        'especial' => 'Educación Especial', 'pie' => 'PIE',
    ];

    protected $table = 'dotacion_sobredotacion_justificaciones';

    protected $fillable = [
        'establecimiento_id', 'anio', 'docente_rut_normalizado', 'bloque',
        'tipo_horas', 'horas_detectadas', 'justificacion', 'created_by', 'updated_by',
        'nivel_ensenanza', 'areas_ensenanza', 'decision', 'destino_id', 'destinos_propuestos',
    ];

    protected $casts = [
        'horas_detectadas' => 'decimal:2',
        'areas_ensenanza' => 'array',
        'destinos_propuestos' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public static function ensenanzaDisponible(): bool
    {
        return Schema::hasTable('dotacion_sobredotacion_justificaciones')
            && Schema::hasColumns('dotacion_sobredotacion_justificaciones', ['nivel_ensenanza', 'areas_ensenanza']);
    }

    public static function decisionDisponible(): bool
    {
        return Schema::hasColumn('dotacion_sobredotacion_justificaciones', 'decision');
    }

    public static function destinoDisponible(): bool
    {
        return Schema::hasColumn('dotacion_sobredotacion_justificaciones', 'destino_id');
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(Establecimiento::class, 'destino_id');
    }

    public static function variosDestinosDisponibles(): bool
    {
        return Schema::hasColumn('dotacion_sobredotacion_justificaciones', 'destinos_propuestos');
    }

    public static function areasDocentesActivas(): Collection
    {
        return Schema::hasTable('areas_desempeno')
            ? AreaDesempeno::activos()->docente()->orderBy('nombre')->get(['id', 'nombre']) : collect();
    }

    public function nivelEnsenanzaNombre(): ?string
    {
        return self::NIVELES_ENSENANZA[$this->getAttribute('nivel_ensenanza') ?? ''] ?? null;
    }

    public function areasEnsenanzaIds(): array
    {
        return collect($this->getAttribute('areas_ensenanza') ?? [])->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    public function areasEnsenanzaNombres(): array
    {
        return collect($this->getAttribute('areas_ensenanza') ?? [])->pluck('nombre')
            ->filter(fn ($nombre) => is_string($nombre) && trim($nombre) !== '')->unique()->values()->all();
    }

    public function fundamentoCompleto(): string
    {
        $partes = [(string) $this->justificacion];
        if ($this->esDestinacion()) { $partes[] = 'Decisión: '.self::ETIQUETA_DESTINACION; }
        if ($destino = $this->destinoEtiqueta()) {
            $partes[] = (count($this->destinosPropuestos()) > 1 ? 'Destinos propuestos: ' : 'Destino propuesto: ').$destino;
        }
        if ($nivel = $this->nivelEnsenanzaNombre()) { $partes[] = 'Nivel de enseñanza: '.$nivel; }
        if ($areas = $this->areasEnsenanzaNombres()) { $partes[] = 'Área de enseñanza: '.implode(', ', $areas); }
        return implode("\n", $partes);
    }

    public function esDestinacion(): bool
    {
        return $this->getAttribute('decision') === self::DESTINACION;
    }

    /** @return list<array{id: int, nombre: string, horas: float|null}> */
    public function destinosPropuestos(): array
    {
        if (! $this->esDestinacion()) {
            return [];
        }

        $propuestas = $this->getAttribute('destinos_propuestos');
        if ($propuestas !== null) {
            return $propuestas;
        }

        $destino = $this->getAttribute('destino_id') ? $this->destino : null;

        return $destino ? [[
            'id' => (int) $destino->id,
            'nombre' => $destino->rbd.' · '.$destino->nombre_establecimiento,
            'horas' => null,
        ]] : [];
    }

    public function destinoEtiqueta(): ?string
    {
        $propuestas = $this->destinosPropuestos();
        if ($propuestas === []) {
            return null;
        }

        return collect($propuestas)->map(fn (array $destino) => $destino['nombre'].($destino['horas'] === null
            ? '' : ' · '.\App\Support\DotacionEstablecimientoCalculator::formatHoras($destino['horas']).' h'))->implode(' | ');
    }

    public static function clave(string $bloque, string $rut, string $tipo): string
    {
        return $bloque.'|'.\App\Support\DotacionEstablecimientoCalculator::normalizeRut($rut).'|'.$tipo;
    }

    public function vigentePara(float $horas): bool
    {
        return abs((float) $this->horas_detectadas - $horas) < 0.01;
    }

    public static function registrosPara(int $establecimientoId, int $anio): Collection
    {
        if (! Schema::hasTable('dotacion_sobredotacion_justificaciones')) {
            return collect();
        }

        return self::query()->with('destino:id,rbd,nombre_establecimiento')
            ->where('establecimiento_id', $establecimientoId)->where('anio', $anio)->get();
    }

    /** Una justificación registrada retira al docente de otras funciones de ese año y establecimiento. */
    public static function rutsJustificados(int $establecimientoId, int $anio, ?Collection $registros = null): array
    {
        return ($registros ?? self::registrosPara($establecimientoId, $anio))
            ->where('establecimiento_id', $establecimientoId)->where('anio', $anio)
            ->whereIn('bloque', ['plan_estudio', 'parvularia', 'pie'])
            ->whereIn('tipo_horas', ['titular', 'contrata'])->where('horas_detectadas', '>', 0)
            ->filter(fn (self $registro) => trim((string) $registro->justificacion) !== '')
            ->map(fn (self $registro) => \App\Support\DotacionEstablecimientoCalculator::normalizeRut($registro->docente_rut_normalizado))
            ->filter()->unique()->values()->all();
    }

    public static function horasVacantes(array $sobredotacion, string $bloque, string $rut, string $tipo): float
    {
        if (! in_array($bloque, ['plan_estudio', 'parvularia', 'pie'], true)
            || ! in_array($tipo, ['titular', 'contrata'], true)) {
            return 0.0;
        }

        $rutNormalizado = \App\Support\DotacionEstablecimientoCalculator::normalizeRut($rut);
        if ($rutNormalizado === '') {
            return 0.0;
        }

        $docente = collect(data_get($sobredotacion, 'vacantes_por_bloque.'.$bloque.'.items', []))
            ->first(fn (array $item) => \App\Support\DotacionEstablecimientoCalculator::normalizeRut($item['rut']) === $rutNormalizado);
        $campo = $tipo === 'titular' ? 'horas_sobredotacion_planta' : 'horas_sobredotacion_contrata';

        return round((float) ($docente[$campo] ?? 0), 2);
    }
}
