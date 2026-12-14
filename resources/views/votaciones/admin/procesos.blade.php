@extends('layouts.app')

@section('content')
<div class="cv-shell" data-votaciones-admin>
    <header class="cv-panel cv-page-header mb-4">
        <div>
            <span class="cv-eyebrow"><i class="bi bi-gear" aria-hidden="true"></i> Votaciones · Configuración</span>
            <h1>Procesos de votación</h1>
            <p class="mb-0">Crea los procesos que asociarás a cada jornada y revisa sus papeletas antes de registrar votos.</p>
        </div>
        <button class="btn cv-primary flex-shrink-0" data-bs-toggle="modal" data-bs-target="#crear-proceso"><i class="bi bi-plus-circle" aria-hidden="true"></i> Nuevo proceso</button>
    </header>
    @include('votaciones.partials.admin-nav')
    @include('votaciones.partials.alertas')

    <section class="cv-panel" aria-labelledby="catalogo-titulo">
        <h2 id="catalogo-titulo">Catálogo de procesos</h2>
        <p class="text-secondary">Los procesos inactivos conservan su historial. Cada papeleta incluye nulos y blancos.</p>
        <div class="table-responsive">
            <table class="table va-table va-table-responsive-cards">
                <thead><tr><th scope="col">Proceso y código</th><th scope="col">Jornadas</th><th scope="col">Estado</th><th scope="col">Papeletas</th><th scope="col" class="text-end">Acciones</th></tr></thead>
                <tbody>
                @forelse($procesos as $proceso)
                    @php($catalogo = \App\Support\Votaciones\PapeletasVotacion::catalogo([$proceso->codigo]))
                    <tr>
                        <td><strong class="d-block text-break">{{ $proceso->nombre }}</strong><code class="text-break text-secondary">{{ $proceso->codigo }}</code></td>
                        <td data-label="Jornadas">{{ $proceso->jornadas_count }}</td>
                        <td data-label="Estado"><span class="va-status va-status--{{ $proceso->activo ? 'en_curso' : 'finalizada' }}">{{ $proceso->activo ? 'Activo' : 'Inactivo' }}</span></td>
                        <td data-label="Papeletas">
                            <div class="text-break">
                                @foreach($proceso->jornadas as $especial)
                                    @php($exclusiva = \App\Support\Votaciones\PapeletasVotacion::exclusiva($especial))
                                    <strong class="d-block">{{ \Illuminate\Support\Arr::first($exclusiva)['titulo'] }}</strong>
                                    @role('admin')
                                        <a class="d-block" href="{{ route('votaciones.admin.resultados.index', ['jornada' => $especial->slug]) }}">Abrir resultados diarios</a>
                                    @endrole
                                @endforeach
                                @if($catalogo && ($proceso->jornadas->isEmpty() || $proceso->jornadas_count > $proceso->jornadas->count()))
                                    <small>{{ implode(' · ', array_column($catalogo, 'titulo')) }}</small>
                                @elseif($proceso->papeleta)
                                    {{ $proceso->papeleta['titulo'] }}
                                @elseif($proceso->jornadas->isEmpty())
                                    <span class="va-status va-status--abierta">Sin configurar</span>
                                @endif
                            </div>
                        </td>
                        <td data-label="Acciones">
                            <div class="d-flex justify-content-end flex-wrap gap-2">
                                @role('admin')
                                    <a class="btn cv-secondary" href="{{ route('votaciones.admin.procesos.papeleta.edit', $proceso) }}">
                                        <i class="bi bi-ui-checks" aria-hidden="true"></i> {{ $catalogo ? 'Ver papeletas' : 'Configurar papeletas' }}<span class="visually-hidden"> de {{ $proceso->nombre }}</span>
                                    </a>
                                @endrole
                                <button class="btn cv-secondary" data-bs-toggle="modal" data-bs-target="#editar-proceso-{{ $proceso->id }}">Editar<span class="visually-hidden"> {{ $proceso->nombre }}</span></button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center">Aún no hay procesos. Pulsa «Nuevo proceso» para crear el primero.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="modal fade va-modal" id="crear-proceso" tabindex="-1" aria-labelledby="titulo-crear-proceso" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="titulo-crear-proceso">Nuevo proceso</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><form method="POST" action="{{ route('votaciones.admin.procesos.store') }}" data-disable-on-submit>@csrf<div class="modal-body"><div class="mb-3"><label class="form-label" for="nuevo-codigo">Código *</label><input id="nuevo-codigo" class="form-control" name="codigo" required maxlength="50" placeholder="EJEMPLO_PROCESO"></div><div><label class="form-label" for="nuevo-nombre">Nombre *</label><input id="nuevo-nombre" class="form-control" name="nombre" required maxlength="255"></div></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Crear proceso</button></div></form></div></div></div>

    @foreach($procesos as $proceso)
        <div class="modal fade va-modal" id="editar-proceso-{{ $proceso->id }}" tabindex="-1" aria-labelledby="titulo-proceso-{{ $proceso->id }}" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h2 class="modal-title h5" id="titulo-proceso-{{ $proceso->id }}">Editar proceso</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><form method="POST" action="{{ route('votaciones.admin.procesos.update', $proceso) }}" data-disable-on-submit>@csrf @method('PUT')<div class="modal-body"><div class="mb-3"><label class="form-label" for="codigo-{{ $proceso->id }}">Código *</label><input id="codigo-{{ $proceso->id }}" class="form-control" name="codigo" value="{{ $proceso->codigo }}" required maxlength="50"></div><div class="mb-3"><label class="form-label" for="nombre-{{ $proceso->id }}">Nombre *</label><input id="nombre-{{ $proceso->id }}" class="form-control" name="nombre" value="{{ $proceso->nombre }}" required maxlength="255"></div><label class="d-flex align-items-center gap-2"><input class="form-check-input" type="checkbox" name="activo" value="1" @checked($proceso->activo)><span>Proceso disponible para nuevas jornadas</span></label></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary">Guardar cambios</button></div></form></div></div></div>
    @endforeach
</div>
@endsection

@push('styles')
    @vite(['resources/css/votaciones-admin.css', 'resources/css/consulta-votacion.css'])
@endpush
@push('scripts')
    @vite('resources/js/votaciones-admin.js')
@endpush
