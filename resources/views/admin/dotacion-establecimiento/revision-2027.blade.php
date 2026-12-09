@extends('layouts.app')

@push('styles')
    @vite($coberturaDisponible ? 'resources/js/dotacion-vacante-cobertura.js' : 'resources/js/slep-listados.js')
@endpush

@section('content')
@php
    $ruta = 'admin.dotacion-establecimiento.disposicion.revision-2027';
    $fmt = fn ($horas) => \App\Support\DotacionEstablecimientoCalculator::formatHoras($horas);
    $escuelasPorId = $establecimientos->keyBy('id');
@endphp
<div class="slep-listing" data-slep-listing>
    <header class="slep-listing__header">
        <div class="slep-listing__heading">
            <span class="slep-listing__icon"><i class="bi bi-briefcase" aria-hidden="true"></i></span>
            <div><p class="slep-listing__eyebrow">Dotación establecimiento · 2027</p><h1>Contratas y vacantes</h1></div>
        </div>
        <a class="slep-listing__button slep-listing__button--secondary" href="{{ route('admin.dotacion-establecimiento.index', ['anio' => 2027]) }}">Volver a dotación</a>
    </header>

    @if ($errors->any())
        <div class="slep-listing__notice slep-listing__notice--danger" role="alert"><ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if (session('ensenanza_guardada'))
        <div class="alert alert-success" role="status">{{ session('ensenanza_guardada') }}</div>
    @endif
    @if (session('cobertura_guardada'))
        <div class="alert alert-success" role="status">{{ session('cobertura_guardada') }}</div>
    @endif

    <nav class="slep-listing__actions mb-3" aria-label="Nóminas 2027">
        @foreach (['contratas' => 'Horas a contrata que se mantienen', 'vacantes' => 'Vacantes y docentes por contratar'] as $clave => $nombre)
            <a class="slep-listing__button slep-listing__button--{{ $vista === $clave ? 'primary' : 'secondary' }}" href="{{ route($ruta, array_replace($filtros, ['vista' => $clave])) }}" @if ($vista === $clave) aria-current="page" @endif>{{ $nombre }}</a>
        @endforeach
    </nav>

    <section class="slep-listing__panel" aria-labelledby="revision-2027-filtros">
        <div class="slep-listing__panel-header"><h2 id="revision-2027-filtros">Filtrar establecimientos</h2></div>
        <form class="slep-listing__filters" method="GET" action="{{ route($ruta) }}" data-slep-filter-form>
            <input type="hidden" name="vista" value="{{ $vista }}">
            <div class="row g-3">
                <div class="col-md-4"><label for="revision-comuna" class="form-label">Comuna</label>
                    <select id="revision-comuna" class="form-select" name="comuna"><option value="">Todas</option>
                        @foreach ($establecimientos->pluck('comuna')->filter()->unique() as $comuna)<option value="{{ $comuna }}" @selected(($filtros['comuna'] ?? null) === $comuna)>{{ $comuna }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-8"><label for="revision-ee" class="form-label">Establecimiento</label>
                    <select id="revision-ee" class="form-select" name="establecimiento_id" data-slep-select="search"><option value="">Todos</option>
                        @foreach ($establecimientos as $ee)<option value="{{ $ee->id }}" @selected(($filtros['establecimiento_id'] ?? null) == $ee->id)>{{ $ee->rbd }} · {{ $ee->nombre_establecimiento }}</option>@endforeach
                    </select>
                </div>
            </div>
            @if ($vista === 'vacantes')<input type="hidden" name="bloque" value="{{ $bloque }}">@endif
            <div class="slep-listing__filter-actions justify-content-end">
                <a class="slep-listing__button slep-listing__button--secondary" href="{{ route($ruta, ['vista' => $vista, 'bloque' => $bloque]) }}">Limpiar</a>
                <button class="slep-listing__button slep-listing__button--primary" type="submit" data-slep-submit><span data-slep-submit-label>Filtrar</span></button>
            </div>
        </form>
    </section>

    @if ($vista === 'contratas')
        <p class="slep-listing__muted">Las horas mantenidas corresponden a asignaciones y reservas 2027 que utilizan contrata, después de cubrir la planta. Se excluyen las no renovaciones registradas.</p>
        @forelse ($contratas as $grupo)
            @php
                $ee = $grupo['establecimiento'];
            @endphp
            <section class="slep-listing__panel" aria-labelledby="contrata-ee-{{ $ee->id }}">
                <div class="slep-listing__panel-header"><div>
                    <h2 id="contrata-ee-{{ $ee->id }}">{{ $ee->nombre_establecimiento }}</h2>
                    <p class="mb-0 slep-listing__muted">RBD {{ $ee->rbd }} · {{ $ee->comuna }} · {{ $fmt($grupo['docentes']->sum('contrata_mantenida')) }} h a contrata mantenidas</p>
                </div></div>
                <div class="slep-listing__table-wrap"><table class="slep-listing__table" role="table">
                    <thead><tr><th scope="col">Docente</th><th scope="col">Función</th><th scope="col">Contrata considerada</th><th scope="col">Contrata mantenida</th><th scope="col">Saldo de contrata</th></tr></thead>
                    <tbody>
                    @forelse ($grupo['docentes'] as $docente)
                        <tr><td data-label="Docente"><strong>{{ $docente['nombre'] }}</strong><div class="small">{{ $docente['rut'] }}</div></td>
                            <td data-label="Función">{{ $docente['funcion'] }}</td>
                            <td data-label="Contrata considerada">{{ $fmt($docente['contrata_considerada']) }} h</td>
                            <td data-label="Contrata mantenida"><strong>{{ $fmt($docente['contrata_mantenida']) }} h</strong></td>
                            <td data-label="Saldo de contrata">{{ $fmt($docente['contrata_considerada'] - $docente['contrata_mantenida']) }} h</td></tr>
                    @empty
                        <tr><td colspan="5" class="p-3">Sin horas a contrata consideradas para 2027.</td></tr>
                    @endforelse
                    </tbody>
                </table></div>
            </section>
        @empty
            <div class="slep-listing__panel p-4">No hay establecimientos para la selección.</div>
        @endforelse
        @include('partials.ui.paginacion', ['paginador' => $escuelas, 'etiqueta' => 'Páginas de establecimientos'])
    @else
        <nav class="slep-listing__actions mb-3" aria-label="Bloques para contratar">
            @foreach ($bloques as $clave => $nombre)
                <a class="slep-listing__button slep-listing__button--{{ $bloque === $clave ? 'primary' : 'secondary' }}" href="{{ route($ruta, array_replace($filtros, ['vista' => 'vacantes', 'bloque' => $clave])) }}" @if ($bloque === $clave) aria-current="page" @endif>{{ $nombre }}</a>
            @endforeach
        </nav>
        @php
            $filtrosVacantes = array_replace($filtros, ['vista' => 'vacantes', 'bloque' => $bloque, 'page' => $vacantes?->currentPage()]);
            $nombresNiveles = fn (array $claves) => implode(', ', array_intersect_key($nivelesEnsenanza, array_flip($claves)));
            $filtrosCobertura = array_intersect_key($filtrosVacantes, array_flip(['comuna', 'establecimiento_id', 'page']));
            $accionesVacante = $ensenanzaDisponible || $coberturaDisponible;
        @endphp
        @if ($cupoEditar)
            @include('admin.dotacion-establecimiento.partials._vacante-ensenanza-2027', [
                'perfil' => $perfiles[$cupoEditar->id], 'ee' => $escuelasPorId[$cupoEditar->establecimiento_id],
            ])
        @endif
        @if ($ajuste)
            @include('admin.dotacion-establecimiento.partials._vacante-ajuste-cobertura-2027')
        @endif
        <section class="slep-listing__panel" aria-labelledby="vacantes-2027-nomina">
            <div class="slep-listing__panel-header"><div>
                <h2 id="vacantes-2027-nomina">{{ $bloques[$bloque] }}</h2>
                <p class="mb-0 slep-listing__muted">{{ $vacantes?->total() ?? 0 }} cupo(s) habilitados en el bloque.</p>
            </div></div>
            <div class="slep-listing__table-wrap"><table class="slep-listing__table" role="table">
                <thead><tr>
                    <th class="w-auto" scope="col">Establecimiento</th><th class="w-auto" scope="col">Cupo</th>
                    <th class="w-auto text-nowrap" scope="col">Función</th><th class="w-auto" scope="col">Título</th>
                    <th scope="col">Nivel de enseñanza</th><th scope="col">Área de enseñanza</th>
                    <th class="text-md-end text-nowrap" scope="col">Horas por contratar</th>
                    @if ($accionesVacante)<th class="text-md-end" scope="col">Acción</th>@endif
                </tr></thead>
                <tbody>
                    @forelse ($vacantes ?? [] as $cupo)
                        @php
                            $ee = $escuelasPorId[$cupo->establecimiento_id];
                            $perfil = $perfiles[$cupo->id];
                            $cobertura = $coberturas->get($cupo->id);
                        @endphp
                        <tr id="vacante-{{ $cupo->id }}"><td data-label="Establecimiento"><strong>{{ $ee->nombre_establecimiento }}</strong><div class="small">RBD {{ $ee->rbd }} · {{ $ee->comuna }}</div></td>
                            <td data-label="Cupo">Docente por contratar #{{ $cupo->id }}</td>
                            <td class="text-nowrap" data-label="Función">DOCENTE</td>
                            <td data-label="Título">{{ $cupo->titulo ?? 'Sin título informado' }}</td>
                            <td data-label="Nivel de enseñanza">
                                <strong>{{ $nombresNiveles($perfil['niveles']) ?: 'Sin nivel asignado' }}</strong>
                                @if ($perfil['niveles_asignados'] && $perfil['niveles'] !== $perfil['niveles_asignados'])
                                    <div class="small slep-listing__muted">Detectado por las horas asignadas: {{ $nombresNiveles($perfil['niveles_asignados']) }}</div>
                                @endif
                                <div class="small slep-listing__muted">{{ $perfil['cursos'] ? 'Cursos asignados: '.implode(', ', $perfil['cursos']) : 'Sin cursos asignados' }}</div>
                            </td>
                            <td data-label="Área de enseñanza">
                                <strong>{{ collect($perfil['areas'])->pluck('nombre')->implode(', ') ?: 'Sin área asignada' }}</strong>
                                <div class="small slep-listing__muted">
                                    @include('admin.dotacion-establecimiento.partials._vacante-referencias-2027')
                                </div>
                            </td>
                            <td class="text-md-end" data-label="Horas por contratar">
                                <strong class="text-nowrap">{{ $fmt($cupo->horas) }} h</strong>
                                @if ($cobertura && ($cobertura['planes'] || $cobertura['destinaciones']->isNotEmpty()))
                                    <div class="my-1">
                                        <span class="slep-status-pill slep-status-pill--{{ $cobertura['saldo'] > 0 ? 'warning' : 'success' }}">
                                            {{ $cobertura['saldo'] > 0 ? $fmt($cobertura['saldo'] / 100).' h pendientes' : 'Cobertura registrada' }}
                                        </span>
                                    </div>
                                    @if ($cobertura['exceso'] > 0)
                                        <div class="small slep-listing__muted">{{ $fmt($cobertura['exceso'] / 100) }} h sobre lo requerido</div>
                                    @endif
                                    @foreach ($cobertura['destinaciones'] as $destinacion)
                                        @php
                                            $nombre = $destinacion->antecedente['nombre'] ?? 'Docente a disposición';
                                            $origen = array_intersect_key($destinacion->antecedente, array_flip(['anio', 'origen_id', 'rut', 'bloque', 'tipo_horas']));
                                        @endphp
                                        <div class="mt-2 pt-2 border-top">
                                            <a class="d-block small" href="{{ route('admin.dotacion-establecimiento.disposicion.gestionar', $origen) }}">{{ $nombre }} · {{ $fmt($destinacion->horas) }} h destinadas</a>
                                            <div class="d-flex flex-wrap gap-2 justify-content-md-end mt-2">
                                                @if ($destinacion->tipo_horas === 'titular')
                                                    <a class="slep-listing__button slep-listing__button--secondary slep-listing__button--compact"
                                                       href="{{ route($ruta, $filtrosVacantes + ['ajustar' => $destinacion->id]) }}#ajuste-vacante"
                                                       aria-label="Modificar horas de {{ $nombre }} en el cupo {{ $cupo->id }}">Modificar horas</a>
                                                @endif
                                                @include('admin.dotacion-establecimiento.partials._vacante-liberar-cobertura-2027', [
                                                    'idCobertura' => $destinacion->solicitud_uuid, 'nombreCobertura' => $nombre,
                                                    'horasCobertura' => $destinacion->horas, 'esDestinacion' => true,
                                                ])
                                            </div>
                                        </div>
                                    @endforeach
                                    @foreach ($cobertura['planes'] as $plan)
                                        <div class="mt-2 pt-2 border-top">
                                            <div class="small mb-2">{{ $plan['nombre'] }} · {{ $fmt($plan['horas']) }} h{{ $plan['tipo'] === 'extension' ? ' de extensión' : '' }}</div>
                                            @include('admin.dotacion-establecimiento.partials._vacante-liberar-cobertura-2027', [
                                                'idCobertura' => $plan['id'], 'nombreCobertura' => $plan['nombre'],
                                                'horasCobertura' => $plan['horas'], 'esDestinacion' => false,
                                            ])
                                        </div>
                                    @endforeach
                                @endif
                            </td>
                            @if ($accionesVacante)
                                <td class="text-md-end" data-label="Acción">
                                    <div class="d-grid gap-2">
                                        @if ($cobertura && $cobertura['saldo'] > 0)
                                            <a class="slep-listing__button slep-listing__button--primary slep-listing__button--compact" id="asignar-vacante-{{ $cupo->id }}"
                                               href="{{ route($ruta, $filtrosVacantes + ['asignar' => $cupo->id]) }}#vacante-{{ $cupo->id }}"
                                               aria-label="Asignar docente al cupo {{ $cupo->id }}" aria-haspopup="dialog"
                                               data-cobertura-cupo="{{ $cupo->id }}" data-cobertura-saldo="{{ $fmt($cobertura['saldo'] / 100) }}"
                                               data-cobertura-comuna="{{ $ee->comuna }}"
                                               data-cobertura-referencia="{{ $ee->nombre_establecimiento }} · {{ $bloques[$cupo->bloque] }}"
                                               data-cobertura-opciones="{{ route('admin.dotacion-establecimiento.disposicion.vacantes.cobertura.opciones', ['cupo' => $cupo->id]) }}"
                                               data-cobertura-guardar="{{ route('admin.dotacion-establecimiento.disposicion.vacantes.cobertura.store', ['cupo' => $cupo->id] + $filtrosCobertura) }}">Asignar docente</a>
                                        @endif
                                        @if ($ensenanzaDisponible)
                                            <a class="slep-listing__button slep-listing__button--secondary slep-listing__button--compact"
                                               href="{{ route($ruta, $filtrosVacantes + ['editar' => $cupo->id]) }}#ensenanza-vacante"
                                               aria-label="Editar enseñanza del cupo {{ $cupo->id }}">Editar enseñanza</a>
                                        @endif
                                    </div>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $accionesVacante ? 8 : 7 }}" class="p-3">No hay cupos por contratar para esta selección.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if ($vacantes) @include('partials.ui.paginacion', ['paginador' => $vacantes, 'etiqueta' => 'Páginas de vacantes']) @endif
        </section>
        @if ($coberturaDisponible && $coberturas->contains(fn ($cobertura) => $cobertura['saldo'] > 0))
            @include('admin.dotacion-establecimiento.partials._vacante-cobertura-2027')
        @endif
    @endif

    @if ($matriculaDisponible)
        <section class="slep-listing__panel" aria-labelledby="revision-2027-matricula">
            <div class="slep-listing__panel-header"><h2 id="revision-2027-matricula">Matrícula para docentes a disposición</h2></div>
            <form class="slep-listing__filters" method="POST" action="{{ route('admin.dotacion-establecimiento.disposicion.matricula.importar') }}" enctype="multipart/form-data">
                @csrf
                <label class="form-label" for="revision-archivo">Planilla Excel con la hoja EQUIPOS</label>
                <input class="form-control" name="archivo" id="revision-archivo" type="file" accept=".xlsx" required>
                <div class="form-text">La carga actualiza comuna, equipo y clasificación de matrícula por RBD para 2027.</div>
                <div class="slep-listing__filter-actions justify-content-end"><button class="slep-listing__button slep-listing__button--primary" type="submit">Importar EQUIPOS</button></div>
            </form>
        </section>
    @endif
</div>
@endsection
