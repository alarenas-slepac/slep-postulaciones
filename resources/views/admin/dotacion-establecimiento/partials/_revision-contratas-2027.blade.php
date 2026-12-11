<p class="slep-listing__muted">Las horas mantenidas corresponden a asignaciones y reservas 2027 que utilizan contrata, después de cubrir la planta. Se excluyen las no renovaciones registradas.</p>
@forelse ($contratas as $grupo)
    @php($ee = $grupo['establecimiento'])
    <section class="slep-listing__panel" aria-labelledby="contrata-ee-{{ $ee->id }}">
        <div class="slep-listing__panel-header">
            <div>
                <h2 id="contrata-ee-{{ $ee->id }}">{{ $ee->nombre_establecimiento }}</h2>
                <p class="mb-0 slep-listing__muted">RBD {{ $ee->rbd }} · {{ $ee->comuna }} · {{ $fmt($grupo['docentes']->sum('contrata_mantenida_bloque')) }} h a contrata mantenidas en {{ $bloques[$bloque] }}</p>
                @if ($contrataDisponible && ! $grupo['finalizado'] && $grupo['docentes']->sum('contrata_mantenida_bloque') > 0)
                    <p class="small text-warning-emphasis mb-0">Finaliza la revisión anual del establecimiento para asignar reemplazos.</p>
                @endif
            </div>
        </div>
        <div class="slep-listing__table-wrap"><table class="slep-listing__table" role="table">
            <thead><tr>
                <th scope="col">Docente</th><th scope="col">Función</th>
                <th scope="col">Asignaturas</th><th scope="col">Cursos</th>
                <th scope="col">Contrata considerada (anual)</th><th scope="col">Contrata mantenida en el bloque</th>
                <th scope="col">Saldo de contrata (anual)</th>
                @if ($contrataDisponible)<th scope="col" class="text-md-end">Acción</th>@endif
            </tr></thead>
            <tbody>
            @forelse ($grupo['docentes'] as $docente)
                <tr>
                    <td data-label="Docente"><strong>{{ $docente['nombre'] }}</strong><div class="small">{{ $docente['rut'] }}</div></td>
                    <td data-label="Función">{{ $docente['funcion'] }}</td>
                    <td data-label="Asignaturas">
                        @if ($docente['asignaturas_bloque'])
                            {{ implode(', ', $docente['asignaturas_bloque']) }}
                        @else
                            <span class="slep-listing__muted">Sin asignaturas a contrata en el bloque</span>
                        @endif
                    </td>
                    <td data-label="Cursos">
                        @if ($docente['cursos_bloque'])
                            {{ implode(', ', $docente['cursos_bloque']) }}
                        @else
                            <span class="slep-listing__muted">Sin cursos a contrata en el bloque</span>
                        @endif
                    </td>
                    <td data-label="Contrata considerada (anual)">{{ $fmt($docente['contrata_considerada']) }} h</td>
                    <td data-label="Contrata mantenida en el bloque">
                        <strong>{{ $fmt($docente['contrata_mantenida_bloque']) }} h</strong>
                        @foreach ($docente['reemplazos'] ?? [] as $cupoContrata)
                            @if ($cupoContrata['destinaciones']->isNotEmpty())
                                <div class="mt-2">
                                    <span class="slep-status-pill slep-status-pill--{{ $cupoContrata['saldo'] > 0 ? 'warning' : 'success' }}">
                                        {{ $cupoContrata['saldo'] > 0 ? $fmt($cupoContrata['saldo'] / 100).' h pendientes' : 'Reemplazo cubierto' }}
                                        · {{ $bloques[$cupoContrata['bloque']] }}
                                    </span>
                                </div>
                                @if ($cupoContrata['exceso'] > 0)
                                    <div class="small slep-listing__muted">{{ $fmt($cupoContrata['exceso'] / 100) }} h sobre lo requerido</div>
                                @endif
                                @foreach ($cupoContrata['destinaciones'] as $destinacion)
                                    @php($origen = array_intersect_key($destinacion->antecedente, array_flip(['anio', 'origen_id', 'rut', 'bloque', 'tipo_horas'])))
                                    <a class="d-block small mt-1" href="{{ route('admin.dotacion-establecimiento.disposicion.gestionar', $origen) }}">
                                        {{ $destinacion->antecedente['nombre'] ?? 'Docente a disposición' }} · {{ $fmt($destinacion->horas) }} h destinadas
                                    </a>
                                @endforeach
                            @endif
                        @endforeach
                    </td>
                    <td data-label="Saldo de contrata (anual)">{{ $fmt($docente['contrata_considerada'] - $docente['contrata_mantenida']) }} h</td>
                    @if ($contrataDisponible)
                        <td class="text-md-end" data-label="Acción">
                            @forelse ($docente['reemplazos'] as $cupoContrata)
                                @php($parametros = ['establecimiento' => $ee->id, 'clave' => $cupoContrata['clave']])
                                <div class="d-grid gap-2 mb-2" id="contrata-{{ $cupoContrata['id_modal'] }}">
                                    <span class="small slep-listing__muted">{{ $bloques[$cupoContrata['bloque']] }} · {{ $fmt($cupoContrata['horas']) }} h</span>
                                    @if ($grupo['finalizado'] && $cupoContrata['saldo'] > 0)
                                        <a class="slep-listing__button slep-listing__button--primary slep-listing__button--compact"
                                           id="asignar-vacante-{{ $cupoContrata['id_modal'] }}" aria-haspopup="dialog"
                                           href="{{ route($ruta, $filtrosVista + ['asignar' => $cupoContrata['id_modal']]) }}#contrata-{{ $cupoContrata['id_modal'] }}"
                                           aria-label="Asignar reemplazo de {{ $docente['nombre'] }} en {{ $bloques[$cupoContrata['bloque']] }}"
                                           data-cobertura-cupo="{{ $cupoContrata['id_modal'] }}" data-cobertura-saldo="{{ $fmt($cupoContrata['saldo'] / 100) }}"
                                           data-cobertura-titulo="Asignar reemplazo de {{ $docente['nombre'] }}"
                                           data-cobertura-comuna="{{ \App\Support\ComunaSlep::clave($ee->comuna) }}"
                                           data-cobertura-referencia="{{ $ee->nombre_establecimiento }} · {{ $bloques[$cupoContrata['bloque']] }}"
                                           data-cobertura-opciones="{{ route('admin.dotacion-establecimiento.disposicion.contratas.cobertura.opciones', $parametros) }}"
                                           data-cobertura-guardar="{{ route('admin.dotacion-establecimiento.disposicion.contratas.cobertura.store', $parametros + ['bloque' => $bloque] + $filtrosCobertura) }}">Asignar reemplazo</a>
                                    @endif
                                    @foreach ($cupoContrata['destinaciones'] as $destinacion)
                                        @include('admin.dotacion-establecimiento.partials._vacante-destinacion-acciones-2027', [
                                            'referenciaLiberar' => 'la contrata de '.$docente['nombre'].' · '.$bloques[$cupoContrata['bloque']],
                                            'urlAjustar' => route($ruta, $filtrosVista + ['ajustar' => $destinacion->id]).'#ajuste-vacante',
                                            'urlLiberar' => route('admin.dotacion-establecimiento.disposicion.contratas.cobertura.destroy', $parametros + ['bloque' => $bloque] + $filtrosCobertura),
                                        ])
                                    @endforeach
                                </div>
                            @empty
                                <span class="small slep-listing__muted">Sin horas reemplazables</span>
                            @endforelse
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $contrataDisponible ? 8 : 7 }}" class="p-3">Sin horas a contrata consideradas en este bloque.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
@empty
    <div class="slep-listing__panel p-4">{{ isset($filtros['asignatura']) ? 'No hay contratas que coincidan con la asignatura y los filtros de este bloque.' : 'No hay establecimientos para la selección.' }}</div>
@endforelse
@include('partials.ui.paginacion', ['paginador' => $escuelas, 'etiqueta' => 'Páginas de establecimientos'])
