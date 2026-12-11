@php
    $tiposHoras = ['titular' => 'titulares (planta)', 'contrata' => 'a contrata', 'sin_tipo' => 'sin tipo informado'];
    $columnasHoras = [
        'contrato' => 'Contrato total por tipo (anual)',
        'mantenidas' => 'Horas que se mantienen en el origen (total anual)',
    ];
@endphp
<section class="slep-listing__panel" aria-labelledby="justificados-2027">
    <div class="slep-listing__panel-header">
        <div>
            <h2 id="justificados-2027">{{ $nombresVistas['justificados'] }}</h2>
            <p class="slep-listing__muted mb-0">Justificaciones vigentes y destinaciones activas de {{ $bloques[$bloque] }}. La variación de funciones compara la asignación del docente en el establecimiento entre 2026 y 2027.</p>
        </div>
    </div>
    <div class="slep-listing__table-wrap"><table class="slep-listing__table" role="table">
        <thead><tr>
            <th scope="col" class="w-auto">Docente y origen</th><th scope="col" class="w-auto">Tipo de justificación</th>
            @foreach ($columnasHoras as $etiqueta)
                <th scope="col" class="w-auto">{{ $etiqueta }}</th>
            @endforeach
            <th scope="col" class="w-auto">Horas justificadas en el bloque</th>
            <th scope="col" class="w-auto">Variación de funciones 2026–2027</th>
            <th scope="col" class="w-25">Destinaciones registradas</th>
            <th scope="col" class="text-end">Acción</th>
        </tr></thead>
        <tbody>
        @forelse ($justificados as $docente)
            <tr>
                <td data-label="Docente y origen">
                    <strong>{{ $docente['nombre'] }}</strong>
                    <div class="small slep-listing__muted">{{ $docente['establecimiento'] }} · RBD {{ $docente['rbd'] }}</div>
                    @if (isset($tendenciasMatricula[$docente['matricula'] ?? '']))
                        <div class="small slep-listing__muted">Matrícula · {{ $tendenciasMatricula[$docente['matricula']] }}</div>
                    @endif
                </td>
                <td data-label="Tipo de justificación">
                    @foreach ($docente['tipos'] as $tipo)
                        <span class="slep-status-pill slep-status-pill--{{ $tipo === 'Destinación' ? 'info' : 'warning' }}">{{ $tipo }}</span>
                    @endforeach
                    @if ($docente['areas_ensenanza']->isNotEmpty())
                        <div class="small mt-1">Área de enseñanza · {{ $docente['areas_ensenanza']->implode(', ') }}</div>
                    @endif
                </td>
                @foreach ($columnasHoras as $campo => $etiqueta)
                    <td data-label="{{ $etiqueta }}">
                        <span>{{ $docente[$campo] === null ? 'Sin informar' : $fmt($docente[$campo]).' h' }}</span>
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
                <td data-label="Horas justificadas en el bloque">
                    <strong>{{ $fmt($docente['horas']) }} h</strong>
                    @foreach (['por_destinar' => 'A destinar', 'por_desvincular' => 'A suprimir o no renovar'] as $grupo => $accion)
                        @if (array_sum($docente[$grupo]) > 0)
                            <div class="small fw-semibold mt-1">{{ $accion }}</div>
                            @foreach ($docente[$grupo] as $tipo => $horas)
                                @if ($horas > 0)
                                    <div class="small slep-listing__muted">{{ $fmt($horas) }} h {{ $tiposHoras[$tipo] }}</div>
                                @endif
                            @endforeach
                        @endif
                    @endforeach
                </td>
                <td data-label="Variación de funciones 2026–2027">
                    @if ($variacion = $docente['variacion'])
                        @php
                            $aula = $variacion['cambios']['aula'];
                            $cambios = collect($variacion['cambios'])->except('aula')
                                ->filter(fn ($cambio) => $cambio['diferencia'] !== null && $cambio['diferencia'] != 0);
                        @endphp
                        <span class="slep-status-pill slep-status-pill--{{ $variacion['filtro'] === 'deja-aula' ? 'warning' : 'neutral' }}">{{ $variacion['estado'] }}</span>
                        <div class="small mt-1">{{ $aula['concepto'] }}</div>
                        <div class="small slep-listing__muted">2026 {{ $fmt($aula['antes']) }} · 2027 {{ $fmt($aula['ahora']) }}</div>
                        @if ($cambios->isNotEmpty())
                            <details class="small mt-2">
                                <summary>Ver cambios en las horas</summary>
                                <ul class="list-unstyled mt-2 mb-0">
                                    @foreach ($cambios as $cambio)
                                        <li class="mb-1"><strong>{{ $cambio['concepto'] }}</strong><br>2026 {{ $fmt($cambio['antes']) }} h · 2027 {{ $fmt($cambio['ahora']) }} h</li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                    @else
                        <span class="slep-listing__muted">Sin comparación disponible</span>
                    @endif
                </td>
                <td class="w-25" data-label="Destinaciones registradas">
                    @foreach ($docente['destinos_propuestos'] as $propuesta)
                        <div class="small mb-2">Destino propuesto · {{ $propuesta['nombre'] }}<br>{{ $propuesta['horas'] === null ? 'Horas por definir' : $fmt($propuesta['horas']).' h '.$tiposHoras[$propuesta['tipo_horas']] }}</div>
                    @endforeach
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
                            <a href="{{ route('admin.dotacion-establecimiento.disposicion.gestionar', $origen + ['desde_supresiones' => 1]) }}">
                                {{ $destino?->nombre_establecimiento ?? 'Establecimiento no disponible' }} · {{ $fmt($registro->horas) }} h {{ $tiposHoras[$registro->tipo_horas] ?? $tiposHoras['sin_tipo'] }}
                            </a>
                            <div class="small slep-listing__muted">
                                {{ $motivo }}@if (! empty($vinculo['nombre'])) · {{ $vinculo['nombre'] }}@endif
                                @if (isset($bloques[$vinculo['bloque'] ?? ''])) · {{ $bloques[$vinculo['bloque']] }}@endif
                            </div>
                            @if ($registro->observacion)
                                <div class="small text-break mt-1"><strong>Motivo</strong> · {{ $registro->observacion }}</div>
                            @endif
                        </div>
                    @empty
                        <span class="slep-listing__muted">Sin destinaciones activas</span>
                    @endforelse
                </td>
                <td class="text-end" data-label="Acción">
                    @if ($docente['origen_finalizado'])
                        <div class="d-flex flex-column align-items-end gap-2">
                            @forelse ($docente['saldos_para_destinar'] as $tipo => $horas)
                                <div>
                                    <a class="slep-listing__button slep-listing__button--primary slep-listing__button--compact"
                                       href="{{ route('admin.dotacion-establecimiento.disposicion.gestionar', [
                                           'anio' => 2027, 'origen_id' => $docente['origen_id'], 'rut' => $docente['rut'],
                                           'bloque' => $bloque, 'tipo_horas' => $tipo, 'desde_supresiones' => 1,
                                       ]) }}">
                                        {{ $docente['saldos_para_destinar']->count() === 1 ? 'Destinar docente' : ($tipo === 'titular' ? 'Destinar horas titulares' : 'Destinar horas a contrata') }}
                                    </a>
                                    <div class="small slep-listing__muted mt-1">{{ $fmt($horas) }} h {{ $tiposHoras[$tipo] }} disponibles</div>
                                </div>
                            @empty
                                <span class="small slep-listing__muted">Sin horas disponibles</span>
                            @endforelse
                        </div>
                    @else
                        <span class="small slep-listing__muted">Requiere revisión de origen finalizada</span>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="p-3">No hay docentes con justificación vigente en este bloque para la selección.</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @include('partials.ui.paginacion', ['paginador' => $escuelas, 'etiqueta' => 'Páginas de establecimientos', 'unidad' => 'establecimientos'])
</section>
