@push('styles')
    @vite(isset($filtros) ? 'resources/js/slep-listados.js' : 'resources/js/labores-esenciales.js')
@endpush

<header class="slep-listing__header">
    <div class="slep-listing__heading">
        <span class="slep-listing__icon" aria-hidden="true"><i class="bi bi-sun"></i></span>
        <div>
            <p class="slep-listing__eyebrow">{{ isset($filtros['verano']) ? 'Verano '.$filtros['verano'].' · Nómina anterior sin fecha' : \App\Models\ReporteLaborEsencial::PROCESO }}</p>
            <h1 class="mb-1">Labores esenciales</h1>
            <p class="slep-listing__muted mb-0">{{ $descripcion }}</p>
        </div>
    </div>
    @isset($filtros)
        <a class="slep-listing__button slep-listing__button--secondary" href="{{ route('labores-esenciales.excel', $filtros) }}">
            <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Descargar Excel
        </a>
    @endisset
</header>

@if (session('success'))
    <div class="alert alert-success rounded-4" role="status">
        <i class="bi bi-check-circle me-1" aria-hidden="true"></i> {{ session('success') }}
    </div>
@endif
@if ($errors->any())
    <div class="slep-listing__notice slep-listing__notice--danger" role="alert" data-slep-errors tabindex="-1">
        <strong>Revisa los datos antes de continuar.</strong>
        <ul class="mb-0">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif
