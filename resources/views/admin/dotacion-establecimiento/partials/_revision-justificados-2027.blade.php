@php
    $tiposHoras = ['titular' => 'titulares (planta)', 'contrata' => 'a contrata', 'sin_tipo' => 'sin tipo informado'];
    $columnasHoras = ['contrato' => 'Contrato total por tipo', 'mantenidas' => 'Horas que se mantienen', 'horas' => 'Horas a suprimir o destinar'];
@endphp
<section class="slep-listing__panel" aria-labelledby="justificados-2027">
    <div class="slep-listing__panel-header">
        <div>
            <h2 id="justificados-2027">{{ $nombresVistas['justificados'] }}</h2>
            <p class="slep-listing__muted mb-0">Justificaciones vigentes y destinaciones activas de los establecimientos de esta página.</p>
        </div>
    </div>
    <div class="slep-listing__table-wrap"><table class="slep-listing__table" role="table">
        <thead><tr>
            <th scope="col" class="w-auto">Docente y origen</th><th scope="col" class="w-auto">Tipo de justificación</th>
            @foreach ($columnasHoras as $etiqueta)
                <th scope="col" class="w-auto">{{ $etiqueta }}</th>
            @endforeach
            <th scope="col" class="w-25">Destinaciones registradas</th>
        </tr></thead>
        <tbody>
        @forelse ($justificados as $docente)
            <tr>
                <td data-label="Docente y origen">
                    <strong>{{ $docente['nombre'] }}</strong>
                    <div class="small slep-listing__muted">{{ $docente['establecimiento'] }} · RBD {{ $docente['rbd'] }}</div>
                </td>
                <td data-label="Tipo de justificación">
                    @foreach ($docente['tipos'] as $tipo)
                        <span class="slep-status-pill slep-status-pill--{{ $tipo === 'Destinación' ? 'info' : 'warning' }}">{{ $tipo }}</span>
                    @endforeach
                    <div class="small slep-listing__muted mt-1">{{ $docente['bloques']->map(fn ($bloque) => $bloques[$bloque])->implode(' · ') }}</div>
                </td>
                @foreach ($columnasHoras as $campo => $etiqueta)
                    <td data-label="{{ $etiqueta }}">
                        <span @class(['fw-bold' => $campo === 'horas'])>{{ $docente[$campo] === null ? 'Sin informar' : $fmt($docente[$campo]).' h' }}</span>
                        @foreach ($docente['horas_por_tipo'][$campo] as $tipo => $horas)
                            @if ($horas > 0)
                                <div class="small slep-listing__muted">{{ $fmt($horas) }} h {{ $tiposHoras[$tipo] }}</div>
                            @endif
                        @endforeach
                        @if ($campo === 'contrato' && $docente['consideradas'] !== null && (float) $docente['consideradas'] !== (float) $docente['contrato'])
                            <div class="small slep-listing__muted">{{ $fmt($docente['consideradas']) }} h consideradas</div>
                        @endif
                    </td>
                @endforeach
                <td class="w-25" data-label="Destinaciones registradas">
                    @forelse ($docente['destinaciones'] as $registro)
                        @php
                            $vinculo = $registro->antecedente['destino_cupo'] ?? [];
                            $destino = $escuelasPorId->get($registro->destino_id);
                            $motivo = match ($vinculo['tipo'] ?? null) {
                                'contrata' => 'Reemplazo de contrata',
                                'cupos' => 'Cobertura de vacante o cupo por contratar',
                                default => 'Destinación sin cupo vinculado',
                            };
                            $origen = array_intersect_key($registro->antecedente, array_flip(['anio', 'origen_id', 'rut', 'bloque', 'tipo_horas']));
                        @endphp
                        <div class="mb-2">
                            <a href="{{ route('admin.dotacion-establecimiento.disposicion.gestionar', $origen) }}">
                                {{ $destino?->nombre_establecimiento ?? 'Establecimiento no disponible' }} · {{ $fmt($registro->horas) }} h {{ $tiposHoras[$registro->tipo_horas] ?? $tiposHoras['sin_tipo'] }}
                            </a>
                            <div class="small slep-listing__muted">
                                {{ $motivo }}@if (! empty($vinculo['nombre'])) · {{ $vinculo['nombre'] }}@endif
                                @if (isset($bloques[$vinculo['bloque'] ?? ''])) · {{ $bloques[$vinculo['bloque']] }}@endif
                            </div>
                        </div>
                    @empty
                        <span class="slep-listing__muted">Sin destinaciones activas</span>
                    @endforelse
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="p-3">No hay docentes con justificación vigente para esta selección.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @include('partials.ui.paginacion', ['paginador' => $escuelas, 'etiqueta' => 'Páginas de establecimientos', 'unidad' => 'establecimientos'])
</section>
