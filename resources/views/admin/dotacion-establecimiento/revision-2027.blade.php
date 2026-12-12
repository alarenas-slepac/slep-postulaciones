@extends('layouts.app')

@push('styles')
    @vite('resources/js/dotacion-vacante-cobertura.js')
@endpush

@section('content')
@php
    $ruta = 'admin.dotacion-establecimiento.disposicion.revision-2027';
    $nombresVistas = [
        'contratas' => 'Horas a contrata que se mantienen',
        'vacantes' => 'Vacantes y docentes por contratar',
        'justificados' => 'Docentes a Suprimir',
        'informe-dotacion' => 'Informe de contratas y vacantes',
        'variacion-aula' => 'Informe de variación de aula',
    ];
    $fmt = fn ($horas) => \App\Support\DotacionEstablecimientoCalculator::formatHoras($horas);
    $escuelasPorId = $establecimientos->keyBy('id');
    $filtrosVista = array_replace($filtros, ['vista' => $vista, 'bloque' => $bloque, 'page' => ($vacantes ?? $escuelas)?->currentPage()]);
    $filtrosCobertura = array_intersect_key($filtrosVista, array_flip(['comuna', 'establecimiento_id', 'page', 'asignatura']));
    $filtrosOtrasVistas = \Illuminate\Support\Arr::except($filtros, ['asignatura', 'matricula', 'area', 'supresion']);
    $tendenciasMatricula = ['sube' => 'Al alza', 'mantiene' => 'Se mantiene', 'baja' => 'A la baja'];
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
        @foreach ($nombresVistas as $clave => $nombre)
            <a class="slep-listing__button slep-listing__button--{{ $vista === $clave ? 'primary' : 'secondary' }}" href="{{ route($ruta, array_replace($vista === $clave ? $filtros : $filtrosOtrasVistas, ['vista' => $clave])) }}" @if ($vista === $clave) aria-current="page" @endif>{{ $nombre }}</a>
        @endforeach
    </nav>

    <section class="slep-listing__panel" aria-labelledby="revision-2027-filtros">
        <div class="slep-listing__panel-header"><h2 id="revision-2027-filtros">{{ match ($vista) { 'contratas' => 'Filtrar contratas', 'justificados' => 'Filtrar docentes', default => 'Filtrar establecimientos' } }}</h2></div>
        <form class="slep-listing__filters" method="GET" action="{{ route($ruta) }}" data-slep-filter-form>
            <input type="hidden" name="vista" value="{{ $vista }}">
            <div class="row g-3">
                <div class="{{ $vista === 'contratas' ? 'col-md-3' : 'col-md-4' }}"><label for="revision-comuna" class="form-label">Comuna</label>
                    <select id="revision-comuna" class="form-select" name="comuna"><option value="">Todas</option>
                        @foreach ($establecimientos->pluck('comuna')->filter()->unique() as $comuna)<option value="{{ $comuna }}" @selected(($filtros['comuna'] ?? null) === $comuna)>{{ $comuna }}</option>@endforeach
                    </select>
                </div>
                <div class="{{ $vista === 'contratas' ? 'col-md-5' : 'col-md-8' }}"><label for="revision-ee" class="form-label">Establecimiento</label>
                    <select id="revision-ee" class="form-select" name="establecimiento_id" data-slep-select="search">
                        @include('admin.dotacion-establecimiento.partials._revision-opciones-establecimiento-2027', ['comunaOpciones' => $filtros['comuna'] ?? ''])
                    </select>
                    <template id="revision-ee-opciones">
                        @include('admin.dotacion-establecimiento.partials._revision-opciones-establecimiento-2027', ['comunaOpciones' => ''])
                    </template>
                </div>
                @if ($vista === 'contratas')
                    <div class="col-md-4">
                        <label for="revision-asignatura" class="form-label">Asignatura</label>
                        <input id="revision-asignatura" class="form-control" type="search" name="asignatura" value="{{ $filtros['asignatura'] ?? '' }}" maxlength="255">
                    </div>
                @elseif ($vista === 'justificados')
                    <div class="col-md-3">
                        <label for="revision-matricula" class="form-label">Tendencia de matrícula</label>
                        <select id="revision-matricula" class="form-select" name="matricula">
                            <option value="">Todas</option>
                            @foreach ($tendenciasMatricula as $clave => $etiqueta)
                                <option value="{{ $clave }}" @selected(($filtros['matricula'] ?? '') === $clave)>{{ $etiqueta }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label for="revision-area" class="form-label">Área de enseñanza</label>
                        <select id="revision-area" class="form-select" name="area" data-slep-select="search">
                            <option value="">Todas</option>
                            @foreach ($areasJustificados as $area)
                                <option value="{{ $area->id }}" @selected((int) ($filtros['area'] ?? 0) === (int) $area->id)>{{ $area->nombre }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="revision-supresion" class="form-label">Tipo de supresión</label>
                        <select id="revision-supresion" class="form-select" name="supresion">
                            <option value="">Todos</option>
                            @foreach ($tiposSupresion as $clave => $etiqueta)
                                <option value="{{ $clave }}" @selected(($filtros['supresion'] ?? '') === $clave)>{{ $etiqueta }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </div>
            @if ($vista === 'variacion-aula')
                <p class="form-text mt-2">El filtro incluye a docentes con coincidencias en 2026 o 2027. El informe abarca todos los bloques.</p>
            @elseif ($vista === 'justificados')
                <p class="form-text mt-2">Los Excel incluyen todos los bloques. Las hojas del PAL se filtran por comuna, establecimiento y tendencia de matrícula. La Tabla 6 muestra las horas por destino.</p>
            @endif
            <input type="hidden" name="bloque" value="{{ $bloque }}">
            <div class="slep-listing__filter-actions justify-content-end">
                @if ($vista === 'justificados')
                    @foreach (['establecimiento' => 'Info Establecimiento', 'funcionario' => 'Info Funcionario (docente)'] as $tabla => $nombre)
                        <a class="slep-listing__button slep-listing__button--secondary" href="{{ route($ruta, ['vista' => $vista, 'tabla' => $tabla] + \Illuminate\Support\Arr::only($filtros, ['comuna', 'establecimiento_id', 'matricula'])) }}">
                            <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> {{ $nombre }}
                        </a>
                    @endforeach
                    @if (in_array($filtros['supresion'] ?? null, [null, 'parcial', 'total'], true))
                        <a class="slep-listing__button slep-listing__button--secondary" href="{{ route($ruta, ['tabla' => 3] + $filtros) }}">
                            <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Tabla 3 · Supresiones titulares
                        </a>
                    @endif
                    @if (in_array($filtros['supresion'] ?? null, [null, 'destinacion'], true))
                        <a class="slep-listing__button slep-listing__button--secondary" href="{{ route($ruta, ['tabla' => 6] + $filtros) }}">
                            <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Tabla 6 · Destinaciones
                        </a>
                    @endif
                @endif
                @if ($vista === 'informe-dotacion')
                    <a class="slep-listing__button slep-listing__button--secondary"
                       href="{{ route($ruta, ['vista' => $vista, 'descargar_lamina' => 1] + \Illuminate\Support\Arr::only($filtros, ['comuna', 'establecimiento_id'])) }}">
                        <i class="bi bi-file-earmark-ppt" aria-hidden="true"></i> Descargar lámina PowerPoint
                    </a>
                @endif
                @if (in_array($vista, ['variacion-aula', 'informe-dotacion'], true))
                    <a class="slep-listing__button slep-listing__button--secondary"
                       href="{{ route($ruta, ['vista' => $vista, 'descargar' => 1] + \Illuminate\Support\Arr::only($filtros, ['comuna', 'establecimiento_id'])) }}">
                        <i class="bi bi-file-earmark-excel" aria-hidden="true"></i>
                        {{ $vista === 'informe-dotacion' ? 'Descargar informe Excel' : 'Descargar nómina Excel' }}
                    </a>
                @endif
                <a class="slep-listing__button slep-listing__button--secondary" href="{{ route($ruta, ['vista' => $vista, 'bloque' => $bloque]) }}">Limpiar</a>
                <button class="slep-listing__button slep-listing__button--primary" type="submit" data-slep-submit><span data-slep-submit-label>Filtrar</span></button>
            </div>
        </form>
    </section>

    @if (! in_array($vista, ['variacion-aula', 'informe-dotacion'], true))
        <nav class="slep-listing__actions mb-3" aria-label="Bloques de {{ $nombresVistas[$vista] }}">
            @foreach ($bloques as $clave => $nombre)
                <a class="slep-listing__button slep-listing__button--{{ $bloque === $clave ? 'primary' : 'secondary' }}"
                   href="{{ route($ruta, array_replace($filtros, ['vista' => $vista, 'bloque' => $clave])) }}"
                   @if ($bloque === $clave) aria-current="page" @endif>{{ $nombre }}</a>
            @endforeach
        </nav>
    @endif

    @if ($ajuste)
        @include('admin.dotacion-establecimiento.partials._vacante-ajuste-cobertura-2027')
    @endif
    @if ($vista === 'contratas')
        @include('admin.dotacion-establecimiento.partials._revision-contratas-2027')
    @elseif ($vista === 'justificados')
        @include('admin.dotacion-establecimiento.partials._revision-justificados-2027')
    @elseif ($vista === 'variacion-aula')
        @include('admin.dotacion-establecimiento.partials._revision-variacion-aula-2027')
    @elseif ($vista === 'informe-dotacion')
        @include('admin.dotacion-establecimiento.partials._revision-informe-contratas-vacantes-2027')
    @else
        @php
            $filtrosVacantes = $filtrosVista;
            $nombresNiveles = fn (array $claves) => implode(', ', array_intersect_key($nivelesEnsenanza, array_flip($claves)));
            $accionesVacante = $ensenanzaDisponible || $coberturaDisponible;
        @endphp
        @if ($cupoEditar)
            @include('admin.dotacion-establecimiento.partials._vacante-ensenanza-2027', [
                'perfil' => $perfiles[$cupoEditar->id], 'ee' => $escuelasPorId[$cupoEditar->establecimiento_id],
            ])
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
                                <strong class="text-nowrap">{{ $fmt($cobertura ? $cobertura['horas_requeridas'] / 100 : $cupo->horas) }} h requeridas</strong>
                                @if ($cobertura)
                                    @if ($cobertura['horas_requeridas'] < (int) round((float) $cupo->horas * 100))
                                        <div class="small slep-listing__muted">{{ $fmt($cupo->horas) }} h habilitadas</div>
                                    @endif
                                    <div class="my-1">
                                        <span class="slep-status-pill slep-status-pill--{{ $cobertura['saldo'] > 0 ? 'warning' : 'success' }}">
                                            {{ $cobertura['saldo'] > 0 ? $fmt($cobertura['saldo'] / 100).' h pendientes de destinar' : 'Cobertura completa' }}
                                        </span>
                                    </div>
                                    @if ($cobertura['horas_cubiertas'] > 0)
                                        <div class="small slep-listing__muted">{{ $fmt($cobertura['horas_cubiertas'] / 100) }} h cubiertas</div>
                                    @endif
                                    @if ($cobertura['exceso'] > 0)
                                        <div class="small slep-listing__muted">{{ $fmt($cobertura['exceso'] / 100) }} h sobre lo requerido</div>
                                    @endif
                                    @foreach ($cobertura['destinaciones'] as $destinacion)
                                        @php
                                            $nombre = $destinacion->antecedente['nombre'] ?? 'Docente a disposición';
                                            $origen = array_intersect_key($destinacion->antecedente, array_flip(['anio', 'origen_id', 'rut', 'bloque', 'tipo_horas']));
                                        @endphp
                                        <a class="d-block small mt-2" href="{{ route('admin.dotacion-establecimiento.disposicion.gestionar', $origen) }}">{{ $nombre }} · {{ $fmt($destinacion->horas) }} h destinadas{{ $destinacion->tipo_horas === 'contrata' ? ' · Contrata' : '' }}</a>
                                    @endforeach
                                    @foreach ($cobertura['planes'] as $plan)
                                        <div class="small mt-2">{{ $plan['nombre'] }} · {{ $fmt($plan['horas']) }} h{{ $plan['tipo'] === 'extension' ? ' de extensión' : '' }}</div>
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
                                               data-cobertura-comuna="{{ \App\Support\ComunaSlep::clave($ee->comuna) }}"
                                               data-cobertura-referencia="{{ $ee->nombre_establecimiento }} · {{ $bloques[$cupo->bloque] }}"
                                               data-cobertura-opciones="{{ route('admin.dotacion-establecimiento.disposicion.vacantes.cobertura.opciones', ['cupo' => $cupo->id]) }}"
                                               data-cobertura-guardar="{{ route('admin.dotacion-establecimiento.disposicion.vacantes.cobertura.store', ['cupo' => $cupo->id] + $filtrosCobertura) }}">Asignar docente</a>
                                        @endif
                                        @if ($ensenanzaDisponible)
                                            <a class="slep-listing__button slep-listing__button--secondary slep-listing__button--compact"
                                               href="{{ route($ruta, $filtrosVacantes + ['editar' => $cupo->id]) }}#ensenanza-vacante"
                                               aria-label="Editar enseñanza del cupo {{ $cupo->id }}">Editar enseñanza</a>
                                        @endif
                                        @foreach ($cobertura['destinaciones'] ?? [] as $destinacion)
                                            @include('admin.dotacion-establecimiento.partials._vacante-destinacion-acciones-2027', [
                                                'referenciaLiberar' => 'el cupo #'.$cupo->id,
                                                'urlAjustar' => route($ruta, $filtrosVacantes + ['ajustar' => $destinacion->id]).'#ajuste-vacante',
                                                'urlLiberar' => route('admin.dotacion-establecimiento.disposicion.vacantes.cobertura.destroy', ['cupo' => $cupo->id] + $filtrosCobertura),
                                            ])
                                        @endforeach
                                        @foreach ($cobertura['planes'] ?? [] as $plan)
                                            <div class="pt-2 border-top">
                                                <div class="small slep-listing__muted mb-1">{{ $plan['nombre'] }}</div>
                                                @include('admin.dotacion-establecimiento.partials._vacante-liberar-cobertura-2027', [
                                                    'idCobertura' => $plan['id'], 'nombreCobertura' => $plan['nombre'],
                                                    'horasCobertura' => $plan['horas'], 'esDestinacion' => false,
                                                ])
                                            </div>
                                        @endforeach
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
    @endif
    @if (($coberturaDisponible && $coberturas->contains(fn ($cobertura) => $cobertura['saldo'] > 0))
        || ($contrataDisponible && $cuposContrata->contains(fn ($cupo) => $cupo['saldo'] > 0)))
        @include('admin.dotacion-establecimiento.partials._vacante-cobertura-2027')
    @endif

    @if ($matriculaDisponible && ! in_array($vista, ['variacion-aula', 'informe-dotacion'], true))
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
