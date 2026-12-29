@extends('layouts.app', ['title' => 'Labores esenciales'])

@section('content')
<div class="slep-listing" data-slep-listing>
    @php($diario = ! isset($filtros['verano']))
    @include('labores-esenciales._encabezado', [
        'descripcion' => $diario ? 'Reportes del 1 al 15 de enero de 2027. Cada envío corresponde a un día y un establecimiento.' : 'Estas nóminas se registraron antes de habilitar el reporte diario.',
    ])

    @if ($gestionaCupos)
        @include('labores-esenciales._cupos')
    @endif

    <section class="slep-listing__panel" aria-labelledby="filtros-titulo">
        <div class="slep-listing__panel-header">
            <h2 id="filtros-titulo"><i class="bi bi-funnel me-2" aria-hidden="true"></i>Filtrar nómina</h2>
        </div>
        <form class="slep-listing__filters" method="get" action="{{ route('labores-esenciales.index') }}" data-slep-filter-form>
            <div class="row g-3">
                @if ($veranos->isNotEmpty())
                <div class="col-12 col-md-6 col-xl-4">
                    <label for="verano" class="form-label">Proceso</label>
                    <select id="verano" name="verano" class="form-select @error('verano') is-invalid @enderror"
                            @error('verano') aria-invalid="true" aria-describedby="verano-error" @enderror>
                        <option value="">{{ \App\Models\ReporteLaborEsencial::PROCESO }}</option>
                        @foreach ($veranos as $anio)
                            <option value="{{ $anio }}" @selected((int) ($filtros['verano'] ?? 0) === (int) $anio)>Verano {{ $anio }} · Sin fecha</option>
                        @endforeach
                    </select>
                    @error('verano')<div id="verano-error" class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                @endif
                @if ($diario)
                <div class="col-12 col-md-6 {{ $veranos->isEmpty() ? 'col-xl-2' : 'col-xl-4' }}">
                    <label for="fecha" class="form-label">Fecha del reporte</label>
                    <select id="fecha" name="fecha" class="form-select @error('fecha') is-invalid @enderror">
                        <option value="">Todas</option>
                        @foreach ($dias as $clave => $dia)
                            <option value="{{ $clave }}" @selected(($filtros['fecha'] ?? null) === $clave)>{{ $dia->format('d/m/Y') }}</option>
                        @endforeach
                    </select>
                    @error('fecha')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                @endif
                <div class="col-12 col-md-6 {{ $veranos->isEmpty() ? 'col-xl-2' : 'col-xl-4' }}">
                    <label for="comuna" class="form-label">Comuna</label>
                    <select id="comuna" name="comuna" class="form-select @error('comuna') is-invalid @enderror"
                            @error('comuna') aria-invalid="true" aria-describedby="comuna-error" @enderror>
                        <option value="">Todas</option>
                        @foreach ($comunas as $comuna)
                            <option value="{{ $comuna }}" @selected(($filtros['comuna'] ?? null) === $comuna)>{{ $comuna }}</option>
                        @endforeach
                    </select>
                    @error('comuna')<div id="comuna-error" class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12 col-md-6 col-xl-4">
                    <label for="establecimiento" class="form-label">Establecimiento</label>
                    <select id="establecimiento" name="establecimiento_id" class="form-select @error('establecimiento_id') is-invalid @enderror" data-slep-select="search"
                            @error('establecimiento_id') aria-invalid="true" aria-describedby="establecimiento-error" @enderror>
                        <option value="">Todos los establecimientos</option>
                        @foreach ($establecimientos as $ee)
                            <option value="{{ $ee->id }}" @selected((int) ($filtros['establecimiento_id'] ?? 0) === $ee->id)>{{ $ee->nombre_establecimiento }} · RBD {{ $ee->rbd }}</option>
                        @endforeach
                    </select>
                    @error('establecimiento_id')<div id="establecimiento-error" class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12 col-md-6 col-xl-4">
                    <label for="labor" class="form-label">Labor esencial</label>
                    <select id="labor" name="labor" class="form-select @error('labor') is-invalid @enderror" data-slep-select="search"
                            @error('labor') aria-invalid="true" aria-describedby="labor-error" @enderror>
                        <option value="">Todas las labores</option>
                        @foreach ($labores as $clave => $texto)
                            <option value="{{ $clave }}" @selected(($filtros['labor'] ?? null) === $clave)>{{ $texto }}</option>
                        @endforeach
                    </select>
                    @error('labor')<div id="labor-error" class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="slep-listing__filter-actions">
                <p class="mb-0 slep-listing__muted">El Excel incluye todas las páginas de la búsqueda aplicada.</p>
                <div class="slep-listing__actions">
                    <a href="{{ route('labores-esenciales.index') }}" class="slep-listing__button slep-listing__button--secondary">Limpiar filtros</a>
                    <button type="submit" class="slep-listing__button slep-listing__button--primary" data-slep-submit>
                        <i class="bi bi-search" aria-hidden="true"></i> <span data-slep-submit-label>Buscar</span>
                    </button>
                </div>
            </div>
        </form>
    </section>

    <section class="slep-listing__panel" aria-labelledby="resultados-titulo">
        <div class="slep-listing__panel-header">
            <h2 id="resultados-titulo">{{ $diario ? 'Reportes enviados' : 'Nómina de asistentes' }}</h2>
            <span class="slep-listing__chip">{{ $nomina->total() }} {{ $nomina->total() === 1 ? 'registro' : 'registros' }}</span>
        </div>
        @if ($diario)
            <div class="slep-listing__legend small">
                @if (isset($filtros['labor']))
                    Se muestran los asistentes de la labor elegida. La cantidad del día incluye todas las labores del establecimiento.
                @else
                    Los días sin envío aparecen como pendientes en la hoja «Resumen diario» del Excel. Los envíos sin personal registran cero personas.
                @endif
            </div>
        @endif
        @if ($nomina->count())
            <div class="slep-listing__table-wrap">
                <table class="slep-listing__table" role="table" aria-labelledby="resultados-titulo">
                    <thead role="rowgroup">
                        <tr role="row">
                            @foreach (['Establecimiento', $diario ? 'Fecha y total del día' : 'Comuna', 'Asistente', 'Labor esencial', 'Categoría'] as $columna)
                                <th scope="col" role="columnheader">{{ $columna }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($nomina as $registro)
                            @foreach ($diario && $registro->cantidad ? $registro->asignaciones : [$registro] as $persona)
                                <tr role="row">
                                    <td role="cell" data-label="Establecimiento">
                                        <strong>{{ $registro->nombre_establecimiento }}</strong>
                                        <div class="slep-listing__muted">RBD {{ $registro->rbd }} @if ($diario) · {{ $registro->comuna ?: 'Sin comuna' }} @endif</div>
                                    </td>
                                    @if ($diario)
                                        <td role="cell" data-label="Fecha y total del día">
                                            <strong>{{ $dias[$registro->fecha]->format('d/m/Y') }}</strong>
                                            <div class="slep-listing__muted">{{ $registro->cantidad }} {{ $registro->cantidad === 1 ? 'persona' : 'personas' }}</div>
                                        </td>
                                    @else
                                        <td role="cell" data-label="Comuna">{{ $registro->comuna ?: 'Sin informar' }}</td>
                                    @endif
                                    @if ($diario && ! $registro->cantidad)
                                        <td role="cell" colspan="3" data-label="Estado">
                                            <span class="slep-status-pill slep-status-pill--neutral">Enviado sin personal</span>
                                        </td>
                                    @else
                                        <td role="cell" data-label="Asistente">
                                            <strong>{{ $persona->nombre }}</strong>
                                            <div class="slep-listing__muted">{{ \App\Support\Rut::format($persona->rut) }}</div>
                                        </td>
                                        <td role="cell" data-label="Labor esencial">{{ $labores[$persona->labor] }}</td>
                                        <td role="cell" data-label="Categoría" class="text-nowrap">{{ $persona->categoria }}</td>
                                    @endif
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="slep-listing__empty">
                <i class="bi bi-inbox" aria-hidden="true"></i>
                <h3>No hay registros para esta selección</h3>
                <p class="mb-0 slep-listing__muted">Prueba otros filtros o vuelve a consultar cuando los establecimientos hayan informado sus nóminas.</p>
            </div>
        @endif
        @include('partials.ui.paginacion', ['paginador' => $nomina, 'etiqueta' => 'Páginas de la nómina de labores esenciales', 'unidad' => $diario ? 'reportes' : 'registros'])
    </section>
</div>
@endsection
