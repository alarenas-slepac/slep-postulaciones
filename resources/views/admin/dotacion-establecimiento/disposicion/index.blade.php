@extends('layouts.app')
@push('styles')
    @vite('resources/js/slep-listados.js')
@endpush
@section('content')
@php($fmt = fn ($v) => \App\Support\DotacionEstablecimientoCalculator::formatHoras($v))
<div class="slep-listing" data-slep-listing>
    <header class="slep-listing__header">
        <div class="slep-listing__heading"><span class="slep-listing__icon"><i class="bi bi-person-workspace" aria-hidden="true"></i></span><div><p class="slep-listing__eyebrow">Dotación establecimiento · {{ $anio }}</p><h1>Docentes a disposición</h1><p class="mb-0 slep-listing__muted">Distribuya las horas disponibles y consulte las decisiones de sobredotación y sus destinos.</p></div></div>
        <a class="slep-listing__button slep-listing__button--secondary" href="{{ route('admin.dotacion-establecimiento.index', ['anio' => $anio]) }}">Volver a dotación</a>
    </header>
    @if (session('matricula_importada'))
        <div class="alert alert-success" role="status">Se actualizó la clasificación de matrícula de {{ session('matricula_importada') }} RBD.</div>
    @endif
    <div class="slep-record-state slep-record-state--info mb-4" role="note">Se consideran sólo establecimientos revisados y finalizados para {{ $anio }}. La distribución conserva el contrato y el establecimiento de origen, sin modificar el padrón ni asignar cursos automáticamente.</div>
    @if($errors->any())<div class="slep-listing__notice slep-listing__notice--danger" data-slep-errors tabindex="-1" role="alert"><strong>Revise los filtros.</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <section class="slep-listing__panel" aria-labelledby="disposicion-filtros">
        <div class="slep-listing__panel-header"><h2 id="disposicion-filtros">Buscar docentes</h2></div>
        <form class="slep-listing__filters" method="GET" data-slep-filter-form>
            <input type="hidden" name="bloque" value="{{ $bloque }}">
            <div class="row g-3">
                <div class="col-md-2"><label class="form-label" for="dis-anio">Año</label><input class="form-control" id="dis-anio" name="anio" type="number" min="2020" max="2100" value="{{ $anio }}" required></div>
                <div class="col-md-5"><label class="form-label" for="dis-q">Docente, RUT, título o RBD</label><input class="form-control" id="dis-q" name="q" maxlength="150" value="{{ $filtros['q'] ?? '' }}"></div>
                <div class="col-md-5"><label class="form-label" for="dis-origen">Establecimiento de origen</label><select class="form-select" id="dis-origen" name="origen_id" data-slep-select="search"><option value="">Todos los establecimientos</option>@foreach($establecimientos as $ee)<option value="{{ $ee->id }}" @selected(($filtros['origen_id'] ?? '') == $ee->id)>{{ $ee->rbd }} · {{ $ee->nombre_establecimiento }}</option>@endforeach</select></div>
                <div class="col-md-6 col-xl-3"><label class="form-label" for="dis-tipo">Tipo de horas</label><select class="form-select" id="dis-tipo" name="tipo" data-slep-select="compact"><option value="">Todos los tipos</option>@foreach($tipos as $key => $label)<option value="{{ $key }}" @selected(($filtros['tipo'] ?? '') === $key)>{{ $label }}</option>@endforeach @if(($filtros['tipo'] ?? '') === 'titular')<option value="titular" selected>Todas las supresiones</option>@endif</select></div>
                <div class="col-md-6 col-xl-3"><label class="form-label" for="dis-estado">Estado de distribución</label><select class="form-select" id="dis-estado" name="estado" data-slep-select="compact"><option value="">Todos los estados</option>@foreach($estados as $key => $label)<option value="{{ $key }}" @selected(($filtros['estado'] ?? '') === $key)>{{ $label }}</option>@endforeach</select></div>
                <div class="col-md-6"><label class="form-label" for="dis-titulo">Título</label><select class="form-select" id="dis-titulo" name="titulo" data-slep-select="search"><option value="">Todos los títulos</option>@foreach($titulos as $titulo)<option value="{{ $titulo }}" @selected(($filtros['titulo'] ?? '') === $titulo)>{{ $titulo }}</option>@endforeach</select></div>
                <div class="col-md-6"><label class="form-label" for="dis-nivel">Nivel de enseñanza</label><select class="form-select" id="dis-nivel" name="nivel" data-slep-select="search"><option value="">Todos los niveles</option>@foreach($niveles as $key => $label)<option value="{{ $key }}" @selected(($filtros['nivel'] ?? '') === $key)>{{ $label }}</option>@endforeach<option value="sin_informar" @selected(($filtros['nivel'] ?? '') === 'sin_informar')>Sin nivel informado</option></select></div>
                <div class="col-md-6"><label class="form-label" for="dis-area">Área de enseñanza</label><select class="form-select" id="dis-area" name="area" data-slep-select="search"><option value="">Todas las áreas</option>@foreach($areas as $area)<option value="{{ $area['id'] }}" @selected(($filtros['area'] ?? '') == $area['id'])>{{ $area['nombre'] }}</option>@endforeach<option value="sin_informar" @selected(($filtros['area'] ?? '') === 'sin_informar')>Sin área informada</option></select></div>
                @if ($anio === 2027)
                    <div class="col-md-6"><label class="form-label" for="dis-comuna">Comuna</label><select id="dis-comuna" class="form-select" name="comuna"><option value="">Todas</option>
                        @foreach ($comunas2027 as $comuna)<option value="{{ $comuna }}" @selected(($filtros['comuna'] ?? null) === $comuna)>{{ $comuna }}</option>@endforeach
                    </select></div>
                    <div class="col-md-6"><label class="form-label" for="dis-matricula">Matrícula</label><select id="dis-matricula" class="form-select" name="matricula"><option value="">Todas</option>
                        <option value="destinacion" @selected(($filtros['matricula'] ?? null) === 'destinacion')>Sube o se mantiene · Destinación</option>
                        @foreach ($estadosMatricula2027 as $clave => $etiqueta)<option value="{{ $clave }}" @selected(($filtros['matricula'] ?? null) === $clave)>{{ $etiqueta }}</option>@endforeach
                    </select></div>
                @endif
            </div>
            <div class="slep-listing__filter-actions"><p class="mb-0 slep-listing__muted">Los saldos se consultan por año, bloque y tipo de contrato.</p><div class="slep-listing__actions"><a class="slep-listing__button slep-listing__button--secondary" href="{{ route('admin.dotacion-establecimiento.disposicion.index', ['anio' => $anio, 'bloque' => $bloque]) }}">Limpiar</a><button class="slep-listing__button slep-listing__button--primary" data-slep-submit type="submit"><span data-slep-submit-label>Buscar</span></button></div></div>
        </form>
    </section>
    <nav class="slep-listing__actions mb-4" aria-label="Bloques de docentes a disposición">@foreach($bloques as $key => $label)<a class="slep-listing__button slep-listing__button--{{ $bloque === $key ? 'primary' : 'secondary' }}" href="{{ route('admin.dotacion-establecimiento.disposicion.index', array_merge($filtros, ['anio' => $anio, 'bloque' => $key, 'page' => 1])) }}" @if($bloque === $key) aria-current="page" @endif>{{ $label }} · {{ $conteos[$key] ?? 0 }}</a>@endforeach</nav>
    <section class="slep-listing__panel" aria-labelledby="disposicion-nomina">
        <div class="slep-listing__panel-header"><div><h2 id="disposicion-nomina">{{ $bloques[$bloque] }}</h2><p class="mb-0 slep-listing__muted">{{ $fmt($resumen['horas']) }} h de origen · {{ $fmt($resumen['distribuidas']) }} h distribuidas · {{ $fmt($resumen['saldo']) }} h disponibles en los resultados filtrados.</p></div></div>
        <div class="slep-listing__table-wrap"><table class="slep-listing__table" role="table"><thead><tr><th scope="col" style="width:20%">Docente</th><th scope="col" style="width:16%">Origen</th><th scope="col" style="width:22%">Tipo y justificación</th><th scope="col" style="width:14%">Horas</th><th scope="col" style="width:14%">Distribución</th><th scope="col" style="width:14%">Acciones</th></tr></thead><tbody>
            @forelse($items as $fila)
                <tr role="row"><td data-label="Docente"><strong class="slep-listing__person">{{ $fila['nombre'] }}</strong><div>{{ $fila['rut'] }}</div><div>{{ $fila['funcion'] }}</div><div class="small slep-listing__muted">{{ $fila['titulo'] }}</div>@if($fila['prelacion'] ?? '')<div class="small mt-2">{{ $fila['prelacion'] }} · {{ $fila['tramo'] ?: 'Sin tramo' }} · {{ $fila['fecha_antiguedad'] ?: 'Sin antigüedad' }}</div>@endif</td>
                <td data-label="Origen"><strong>RBD {{ $fila['rbd'] }}</strong><div>{{ $fila['establecimiento'] }}</div>
                    @if ($anio === 2027)
                        @php($tendencia = $fila['matricula'] ?? 'sin_informar')
                        <div class="small">{{ $fila['comuna'] ?: 'Sin comuna informada' }} @if ($fila['equipo']) · {{ $fila['equipo'] }} @endif</div>
                        <div class="small mt-1">{{ match ($tendencia) { 'baja' => 'Para revisión de ajuste', 'sube', 'mantiene' => 'Para revisión de destinación', default => 'Por clasificar' } }} · {{ $estadosMatricula2027[$tendencia] }}</div>
                    @else
                        <div class="small">Año {{ $anio }}</div>
                    @endif
                </td>
                <td data-label="Tipo y justificación"><strong>{{ $fila['tipo'] }}</strong><div class="small mb-2">{{ $fila['situacion'] }}</div>
                    @if (! empty($fila['destino_propuesto']))<div class="small mb-2">Destino propuesto · {{ $fila['destino_propuesto'] }}</div>@endif
                    @if ($anio === 2027)<div class="small mb-2">{{ $niveles[$fila['nivel_ensenanza'] ?? ''] ?? 'Sin nivel informado' }} · {{ collect($fila['areas_ensenanza'] ?? [])->pluck('nombre')->filter()->implode(', ') ?: 'Sin área informada' }}</div>@endif
                    <span class="slep-status-pill slep-status-pill--{{ $fila['estado_justificacion'] === 'Vigente' ? 'success' : 'warning' }}">{{ $fila['estado_justificacion'] }}</span><details class="mt-2"><summary>Ver justificación</summary><p class="mt-2 text-break" style="white-space: pre-line">{{ $fila['justificacion'] }}</p></details></td>
                <td data-label="Horas"><div>Contrato: {{ $fila['contrato'] === null ? 'Sin información' : $fmt($fila['contrato']).' h' }}</div><div>A justificar: <strong>{{ $fmt($fila['horas']) }} h</strong></div><div>Distribuidas: {{ $fmt($fila['distribuidas']) }} h</div><div>Disponible: <strong>{{ $fmt($fila['saldo']) }} h</strong></div>@if($fila['exceso'] > 0)<div class="text-danger">Exceso: {{ $fmt($fila['exceso']) }} h</div>@endif</td>
                <td data-label="Distribución"><span class="slep-status-pill slep-status-pill--{{ $fila['exceso'] > 0 ? 'danger' : ($fila['estado'] === 'asignado' ? 'success' : 'info') }}">{{ $estados[$fila['estado']] }}</span><div class="small mt-2">{{ $fila['historial']->count() }} registro(s) en historial</div></td>
                <td data-label="Acciones" style="width:14%"><a class="slep-listing__button slep-listing__button--secondary" href="{{ route('admin.dotacion-establecimiento.disposicion.gestionar', array_intersect_key($fila, array_flip(['anio', 'origen_id', 'rut', 'bloque', 'tipo_horas']))) }}">{{ $fila['saldo'] > 0 && ! $fila['exceso'] ? 'Asignar establecimiento' : 'Ver distribuciones' }}</a></td></tr>
            @empty<tr><td colspan="6"><div class="text-center p-4"><h3>No hay docentes para esta selección</h3><p class="mb-0">Revise el año, el bloque y los filtros. Marque primero los establecimientos revisados y finalizados en la vista general de dotación.</p></div></td></tr>@endforelse
        </tbody></table></div>
        @include('partials.ui.paginacion', ['paginador' => $items, 'etiqueta' => 'Páginas de docentes a disposición'])
    </section>
</div>
@endsection
