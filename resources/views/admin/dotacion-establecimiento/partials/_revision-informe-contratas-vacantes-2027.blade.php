@php
    $coberturasInforme = \App\Services\Dotacion\DotacionInformeContratasVacantes2027::COBERTURAS;
    $decisionesInforme = \App\Services\Dotacion\DotacionInformeContratasVacantes2027::DECISIONES;
    $mostrarOtras = collect($informeDotacion)->sum('vacantes.resumen.otras.horas') > 0;
    $mostrarExceso = collect($informeDotacion)->sum('vacantes.exceso') > 0;
    $mostrarSinClasificar = collect($informeDotacion)->sum('docentes.resumen.sin_clasificar.horas') > 0;
    $referenciaEe = fn ($id) => $escuelasPorId->get($id)?->nombre_establecimiento ?? 'Establecimiento no disponible';
    $urlDetalle = fn ($clave) => route($ruta, array_replace($filtros, ['bloque' => $clave])).'#informe-detalle';
@endphp

<section class="slep-listing__panel" aria-labelledby="informe-vacantes">
    <div class="slep-listing__panel-header">
        <div>
            <h2 id="informe-vacantes">Vacantes y docentes por contratar</h2>
            <p class="slep-listing__muted mb-0">Concurso corresponde a Nueva contratación 2027. Si un cupo tiene varias coberturas o queda parcialmente pendiente, aparece en cada fila que corresponda. Las horas se imputan hasta completar el cupo.</p>
        </div>
    </div>
    <div class="slep-listing__table-wrap">
        <table class="slep-listing__table" aria-labelledby="informe-vacantes">
            <thead><tr>
                <th scope="col">Forma de cobertura</th>
                @foreach ($bloques as $nombre)
                    <th scope="col" class="text-md-end">{{ $nombre }}</th>
                @endforeach
            </tr></thead>
            <tbody>
                @foreach (['horas' => 'Total de cupos y horas'] + $coberturasInforme as $tipo => $etiqueta)
                    @continue($tipo === 'otras' && ! $mostrarOtras)
                    <tr>
                        <th scope="row" class="d-block d-md-table-cell w-auto">{{ $etiqueta }}</th>
                        @foreach ($bloques as $clave => $nombre)
                            @php($totales = $informeDotacion[$clave]['vacantes']['resumen'][$tipo])
                            <td data-label="{{ $nombre }}" class="text-md-end">
                                <strong>{{ $totales['cantidad'] }}</strong> {{ $totales['cantidad'] === 1 ? 'cupo' : 'cupos' }} · {{ $fmt($totales['horas']) }} h
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                @if ($mostrarExceso)
                    <tr>
                        <th scope="row" class="d-block d-md-table-cell w-auto">Horas registradas sobre lo requerido</th>
                        @foreach ($bloques as $clave => $nombre)
                            <td data-label="{{ $nombre }}" class="text-md-end">{{ $fmt($informeDotacion[$clave]['vacantes']['exceso']) }} h</td>
                        @endforeach
                    </tr>
                @endif
            </tbody>
        </table>
    </div>
</section>

<section class="slep-listing__panel" aria-labelledby="informe-docentes">
    <div class="slep-listing__panel-header">
        <div>
            <h2 id="informe-docentes">Docentes a Suprimir</h2>
            <p class="slep-listing__muted mb-0">El total con ajuste incluye las horas justificadas de destinación, supresión y no renovación. Las horas pendientes de destinar forman parte de Destinación. A renovar muestra las horas a contrata mantenidas después de los reemplazos activos. Cada docente se cuenta una vez por concepto y bloque.</p>
        </div>
    </div>
    <div class="slep-listing__table-wrap">
        <table class="slep-listing__table" aria-labelledby="informe-docentes">
            <thead><tr>
                <th scope="col">Decisión</th>
                @foreach ($bloques as $nombre)
                    <th scope="col" class="text-md-end">{{ $nombre }}</th>
                @endforeach
            </tr></thead>
            <tbody>
                @foreach (['horas' => 'Total de docentes y horas con ajuste'] + $decisionesInforme as $tipo => $etiqueta)
                    @continue($tipo === 'sin_clasificar' && ! $mostrarSinClasificar)
                    <tr>
                        <th scope="row" class="d-block d-md-table-cell w-auto">{{ $etiqueta }}</th>
                        @foreach ($bloques as $clave => $nombre)
                            @php($totales = $informeDotacion[$clave]['docentes']['resumen'][$tipo])
                            <td data-label="{{ $nombre }}" class="text-md-end">
                                <strong>{{ $totales['cantidad'] }}</strong> {{ $totales['cantidad'] === 1 ? 'docente' : 'docentes' }} · {{ $fmt($totales['horas']) }} h
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                <tr>
                    <th scope="row" class="d-block d-md-table-cell w-auto">Destinaciones registradas</th>
                    @foreach ($bloques as $clave => $nombre)
                        @php($destinos = $informeDotacion[$clave]['docentes']['destinaciones'])
                        <td data-label="{{ $nombre }}" class="text-md-end">
                            <strong>{{ $destinos->count() }}</strong> {{ $destinos->count() === 1 ? 'registro' : 'registros' }} · {{ $fmt($destinos->sum('horas')) }} h
                        </td>
                    @endforeach
                </tr>
            </tbody>
        </table>
    </div>
</section>

<nav id="informe-detalle" class="slep-listing__actions mb-3" aria-label="Bloque del detalle del informe">
    @foreach ($bloques as $clave => $nombre)
        <a class="slep-listing__button slep-listing__button--{{ $bloque === $clave ? 'primary' : 'secondary' }}"
           href="{{ $urlDetalle($clave) }}" @if ($bloque === $clave) aria-current="page" @endif>{{ $nombre }}</a>
    @endforeach
</nav>

<section class="slep-listing__panel" id="informe-vacantes-detalle" aria-labelledby="informe-vacantes-detalle-titulo">
    <div class="slep-listing__panel-header">
        <h2 id="informe-vacantes-detalle-titulo">Detalle de cupos · {{ $bloques[$bloque] }}</h2>
    </div>
    <div class="slep-listing__table-wrap">
        <table class="slep-listing__table" aria-labelledby="informe-vacantes-detalle-titulo">
            <thead><tr><th scope="col">Cupo y establecimiento</th><th scope="col">Horas del cupo</th><th scope="col">Cobertura y horas</th><th scope="col">Docentes asignados</th></tr></thead>
            <tbody>
                @forelse ($detalleDotacion['vacantes'] as $cupo)
                    <tr>
                        <td data-label="Cupo y establecimiento">
                            <strong>Docente por contratar #{{ $cupo['id'] }}</strong>
                            <div>{{ $referenciaEe($cupo['establecimiento_id']) }}</div>
                            @if ($cupo['titulo'] !== '')<div class="small slep-listing__muted">{{ $cupo['titulo'] }}</div>@endif
                        </td>
                        <td data-label="Horas del cupo">{{ $fmt($cupo['horas']) }} h</td>
                        <td data-label="Cobertura y horas">
                            @foreach ($coberturasInforme as $tipo => $etiqueta)
                                @if ($cupo[$tipo] > 0)
                                    <div>{{ $etiqueta }} · <strong>{{ $fmt($cupo[$tipo]) }} h</strong></div>
                                @endif
                            @endforeach
                            @if ($cupo['exceso'] > 0)
                                <div class="small slep-listing__muted">{{ $fmt($cupo['exceso']) }} h registradas sobre lo requerido</div>
                            @endif
                        </td>
                        <td data-label="Docentes asignados">
                            @foreach ($cupo['extensiones'] as $extension)
                                <div>{{ $extension['nombre'] ?? 'Docente con extensión' }} · {{ $fmt($extension['horas']) }} h de extensión</div>
                            @endforeach
                            @foreach ($cupo['destinos'] as $destino)
                                <div>{{ $destino->antecedente['nombre'] ?? 'Docente destinado' }} · {{ $fmt($destino->horas) }} h desde {{ $referenciaEe($destino->origen_id) }}</div>
                            @endforeach
                            @if ($cupo['extensiones']->isEmpty() && $cupo['destinos']->isEmpty())
                                <span class="slep-listing__muted">Sin docente individualizado</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-3">No hay cupos en este bloque para la selección.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('partials.ui.paginacion', ['paginador' => $detalleDotacion['vacantes'], 'etiqueta' => 'Páginas del detalle de cupos', 'unidad' => 'cupos'])
</section>

<section class="slep-listing__panel" id="informe-docentes-detalle" aria-labelledby="informe-docentes-detalle-titulo">
    <div class="slep-listing__panel-header">
        <h2 id="informe-docentes-detalle-titulo">Detalle de docentes · {{ $bloques[$bloque] }}</h2>
    </div>
    <div class="slep-listing__table-wrap">
        <table class="slep-listing__table" aria-labelledby="informe-docentes-detalle-titulo">
            <thead><tr><th scope="col">Docente y establecimiento</th><th scope="col">Horas con ajuste</th><th scope="col">Decisión y horas</th><th scope="col">Destinos</th></tr></thead>
            <tbody>
                @forelse ($detalleDotacion['docentes'] as $docente)
                    <tr>
                        <td data-label="Docente y establecimiento">
                            <strong>{{ $docente['nombre'] }}</strong>
                            <div class="small slep-listing__muted">{{ $docente['rut'] }} · {{ $docente['establecimiento'] }}</div>
                        </td>
                        <td data-label="Horas con ajuste">{{ $fmt($docente['horas']) }} h</td>
                        <td data-label="Decisión y horas">
                            @foreach ($decisionesInforme as $tipo => $etiqueta)
                                @if ($docente[$tipo] > 0)
                                    <div>{{ $etiqueta }} · <strong>{{ $fmt($docente[$tipo]) }} h</strong></div>
                                @endif
                            @endforeach
                        </td>
                        <td data-label="Destinos">
                            @foreach ($docente['propuestas'] as $propuesta)
                                <div>{{ $propuesta['nombre'] }} · {{ $propuesta['horas'] === null ? 'Horas por definir' : $fmt($propuesta['horas']).' h propuestas' }}</div>
                            @endforeach
                            @foreach ($docente['destinos'] as $destino)
                                <div>{{ $referenciaEe($destino->destino_id) }} · {{ $fmt($destino->horas) }} h registradas</div>
                                @if ($destino->observacion)<div class="small text-break slep-listing__muted">{{ $destino->observacion }}</div>@endif
                            @endforeach
                            @if ($docente['propuestas']->isEmpty() && $docente['destinos']->isEmpty())
                                <span class="slep-listing__muted">Sin destino registrado</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="p-3">No hay docentes con ajustes o renovaciones en este bloque para la selección.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('partials.ui.paginacion', ['paginador' => $detalleDotacion['docentes'], 'etiqueta' => 'Páginas del detalle de docentes', 'unidad' => 'registros docentes'])
</section>
