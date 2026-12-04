@extends('layouts.app')

@push('scripts')
    @vite('resources/js/slep-listados.js')
@endpush

@section('content')
<div class="container py-4 slep-listing" data-slep-listing>
    <header class="slep-listing__header">
        <div class="slep-listing__heading">
            <span class="slep-listing__icon" aria-hidden="true"><i class="bi bi-folder2-open"></i></span>
            <div>
                <h1 class="mb-1">Carpetas funcionarias</h1>
                <p class="slep-listing__muted mb-0">{{ $central ? 'Consulta por RUN en el padrón de agosto de 2026 y en las autorizaciones vigentes de Administración Central.' : 'Expedientes del personal vigente en tu establecimiento.' }}</p>
            </div>
        </div>
    </header>

    @if ($central)
        <section class="slep-listing__panel" aria-labelledby="carpeta-crear">
            <div class="slep-listing__panel-header"><h2 id="carpeta-crear">Crear o abrir carpeta</h2></div>
            <form method="post" action="{{ route('carpetas-funcionarias.store') }}" class="slep-listing__filters" autocomplete="off">
                @csrf
                <div class="row g-3 align-items-start">
                    <div class="col-12 col-md-5">
                        <label for="carpeta-rut" class="form-label">RUN del funcionario</label>
                        <input id="carpeta-rut" name="rut" type="text" maxlength="12" required
                            class="form-control @error('rut') is-invalid @enderror"
                            aria-describedby="carpeta-rut-ayuda @error('rut') carpeta-rut-error @enderror"
                            @error('rut') aria-invalid="true" @enderror>
                        <div id="carpeta-rut-ayuda" class="form-text">Incluye el dígito verificador.</div>
                        @error('rut')<div id="carpeta-rut-error" class="invalid-feedback" role="alert">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 col-md-auto">
                        <button type="submit" class="slep-listing__button slep-listing__button--primary mt-md-4">Crear o abrir carpeta</button>
                    </div>
                </div>
            </form>
        </section>
    @endif

    <section class="slep-listing__panel" aria-labelledby="carpetas-listado">
        <div class="slep-listing__panel-header"><h2 id="carpetas-listado">Expedientes</h2></div>
        @if ($carpetas->count())
            <div class="slep-listing__table-wrap">
                <table class="slep-listing__table" role="table" aria-labelledby="carpetas-listado">
                    <thead role="rowgroup"><tr role="row">
                        <th scope="col" role="columnheader">RUN</th>
                        <th scope="col" role="columnheader">Fecha de creación</th>
                        <th scope="col" role="columnheader">Acción</th>
                    </tr></thead>
                    <tbody role="rowgroup">
                        @foreach ($carpetas as $carpeta)
                            <tr role="row">
                                <td role="cell" data-label="RUN"><strong>{{ \App\Support\RutChile::format($carpeta->rut_normalizado) }}</strong></td>
                                <td role="cell" data-label="Fecha de creación">{{ $carpeta->created_at->format('d/m/Y') }}</td>
                                <td role="cell" data-label="Acción">
                                    <a class="slep-listing__button slep-listing__button--secondary slep-listing__button--compact" href="{{ route('carpetas-funcionarias.show', $carpeta) }}">Ver carpeta</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="slep-listing__muted p-4 mb-0">No hay expedientes disponibles.</p>
        @endif
        @include('partials.ui.paginacion', ['paginador' => $carpetas, 'etiqueta' => 'Páginas de expedientes'])
    </section>
</div>
@endsection
