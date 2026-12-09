@php
    $conceptos = \App\Support\DotacionComparacionDocentes2027::CONCEPTOS;
@endphp
@foreach ($variacionesAula as $grupo => $docentes)
    @php
        $aAula = $grupo === 'a-aula';
        $titulo = $aAula ? 'De funciones a aula' : 'Sin asignación en 2027';
        $unidad = $docentes->total() === 1 ? 'docente' : 'docentes';
        $descripcion = $aAula
            ? 'Tenían horas en funciones normativas, no normativas, directivas u otras funciones en 2026 e incorporan aula en 2027.'
            : 'Tenían aula en 2026 y en 2027 figuran sin horas asignadas, destinaciones activas ni extensiones para cubrir vacantes en el SLEP.';
    @endphp
    <section class="slep-listing__panel" id="variacion-{{ $grupo }}" aria-labelledby="titulo-variacion-{{ $grupo }}">
        <div class="slep-listing__panel-header">
            <div>
                <h2 id="titulo-variacion-{{ $grupo }}">{{ $titulo }}</h2>
                <p class="slep-listing__muted mb-0">{{ $descripcion }}</p>
            </div>
            <span class="slep-listing__chip">{{ $docentes->total() }} {{ $unidad }}</span>
        </div>
        <div class="slep-listing__table-wrap">
            <table class="slep-listing__table" role="table" aria-labelledby="titulo-variacion-{{ $grupo }}">
                <thead>
                    <tr><th scope="col">Docente</th><th scope="col" class="w-auto">2026</th><th scope="col" class="w-auto">2027</th></tr>
                </thead>
                <tbody>
                    @forelse ($docentes as $docente)
                        <tr>
                            <td data-label="Docente"><strong>{{ $docente['nombre'] }}</strong><div class="small slep-listing__muted">{{ $docente['rut'] }}</div></td>
                            @foreach ([2026, 2027] as $anio)
                                <td data-label="{{ $anio }}" class="w-auto">
                                    @if ($aAula && $anio === 2026)
                                        @foreach ($docente['funciones_2026'] as $funcion => $horas)
                                            <div>{{ $conceptos[$funcion] }} · <strong>{{ $fmt($horas) }} h de contrato</strong></div>
                                        @endforeach
                                    @elseif (! $aAula && $anio === 2027)
                                        <span class="slep-status-pill slep-status-pill--warning">Sin asignación registrada</span>
                                    @else
                                        @php($horasAula = $docente['aula_'.$anio])
                                        <strong>{{ $horasAula === null ? 'Aula con horas pedagógicas sin informar' : $fmt($horasAula).' h pedagógicas de aula' }}</strong>
                                    @endif
                                    @foreach ($docente['establecimientos_'.$anio] as $id)
                                        @php($ee = $escuelasPorId->get($id))
                                        <div class="small slep-listing__muted mt-1">
                                            {{ $ee ? $ee->nombre_establecimiento.' · RBD '.$ee->rbd : 'Establecimiento sin RBD informado' }}
                                        </div>
                                    @endforeach
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="3" class="p-3">No hay docentes en este grupo para la selección.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('partials.ui.paginacion', ['paginador' => $docentes, 'etiqueta' => 'Páginas de '.$titulo, 'unidad' => $unidad])
    </section>
@endforeach
