@extends('layouts.app')

@push('scripts')
    @vite('resources/js/slep-listados.js')
@endpush

@section('content')
<div class="container py-4 slep-listing">
    <header class="slep-listing__header">
        <div class="slep-listing__heading">
            <span class="slep-listing__icon" aria-hidden="true"><i class="bi bi-folder2-open"></i></span>
            <div>
                <h1 class="mb-1">Carpeta funcionaria</h1>
                <p class="slep-listing__muted mb-0">RUN {{ \App\Support\RutChile::format($carpeta->rut_normalizado) }}</p>
            </div>
        </div>
        <a class="slep-listing__button slep-listing__button--secondary" href="{{ route('carpetas-funcionarias.index') }}">Volver a expedientes</a>
    </header>

    @if (session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif

    @if ($central)
        <section class="slep-listing__panel" aria-labelledby="carpeta-vinculos">
            <div class="slep-listing__panel-header"><h2 id="carpeta-vinculos">Vínculos históricos</h2></div>
            <ul class="list-group list-group-flush">
                @foreach ($carpeta->vinculos as $vinculo)
                    <li class="list-group-item px-4 py-3">
                        <strong>{{ $vinculo->establecimiento->nombre_establecimiento }}</strong>
                        <div class="slep-listing__muted">RBD {{ $vinculo->rbd }} · {{ sprintf('%02d/%d', $vinculo->mes, $vinculo->anio) }}</div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="slep-listing__panel" aria-labelledby="carpeta-documentos">
        <div class="slep-listing__panel-header"><h2 id="carpeta-documentos">Documentos</h2></div>
        <p class="slep-listing__muted p-4 mb-0">La carpeta todavía no contiene documentos.</p>
    </section>
</div>
@endsection
