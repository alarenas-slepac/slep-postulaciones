@extends('layouts.app')

@push('styles')
    @vite(['resources/css/votaciones-admin.css', 'resources/css/consulta-votacion.css'])
@endpush
@push('scripts')
    @vite('resources/js/votaciones-admin.js')
@endpush

@section('content')
<div class="cv-shell" data-votaciones-admin>
    <header class="cv-panel cv-page-header mb-4">
        <div class="text-break">
            <span class="cv-eyebrow"><i class="bi bi-ui-checks" aria-hidden="true"></i> Votaciones · Configuración</span>
            <h1>{{ $catalogo || $enUso ? 'Papeletas del proceso' : 'Configurar papeletas' }}</h1>
            <p class="mb-0">{{ $proceso->nombre }} · {{ $proceso->codigo }}</p>
        </div>
        <a class="btn cv-secondary flex-shrink-0" href="{{ route('votaciones.admin.procesos.index') }}"><i class="bi bi-arrow-left" aria-hidden="true"></i> Volver a procesos</a>
    </header>
    @include('votaciones.partials.admin-nav')
    @include('votaciones.partials.alertas')

    @foreach($exclusivas as $especial)
        @php($exclusiva = \App\Support\Votaciones\PapeletasVotacion::exclusiva($especial))
        @php($ficha = \Illuminate\Support\Arr::first($exclusiva))
        <section class="cv-panel mb-4">
            <span class="cv-eyebrow">Papeleta exclusiva de {{ $especial->nombre }}</span>
            <h2>{{ $ficha['titulo'] }}</h2>
            <p>{{ $ficha['pregunta'] }}</p>
            <p class="fw-bold">{{ implode(' · ', $ficha['opciones']) }} · Nulos · Blancos</p>
            <p class="text-secondary">Esta jornada ya está configurada. Solo se utilizará esta papeleta para los nuevos escrutinios.</p>
            <a class="btn cv-primary" href="{{ route('votaciones.admin.resultados.index', ['jornada' => $especial->slug]) }}">Abrir resultados diarios <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
        </section>
    @endforeach

    @if($exclusivas->isNotEmpty())
        <details @if($errors->any()) open @endif>
            <summary class="btn cv-secondary mb-3">Papeletas para otras jornadas</summary>
    @endif
    @if($catalogo || $enUso)
        <section class="cv-panel">
            <h2><i class="bi bi-lock me-2" aria-hidden="true"></i>Papeletas del proceso</h2>
            <p class="text-secondary">{{ $enUso ? 'Ya hay escrutinios con esta papeleta.' : 'Este proceso usa papeletas predefinidas.' }} Para cambiar las alternativas, crea otro proceso.</p>
            @foreach($catalogo ?: [$proceso->papeleta] as $papeleta)
                <div class="border-top pt-3 text-break">
                    <h3>{{ $papeleta['titulo'] }}</h3>
                    <p>{{ $papeleta['pregunta'] }}</p>
                    <p class="fw-bold">{{ implode(' · ', $papeleta['opciones']) }} · Nulos · Blancos</p>
                </div>
            @endforeach
        </section>
    @else
        <form class="cv-panel" method="POST" action="{{ route('votaciones.admin.procesos.papeleta.update', $proceso) }}" data-disable-on-submit>
            @csrf
            @method('PUT')
            <input type="hidden" name="version" value="{{ old('version', $proceso->papeleta['clave'] ?? 'nueva') }}">
            <h2><i class="bi bi-card-checklist me-2" aria-hidden="true"></i>{{ $exclusivas->isEmpty() ? 'Papeleta del proceso' : 'Papeleta para otras jornadas' }}</h2>
            <p class="text-secondary mb-4">Puedes editar esta papeleta hasta que se guarde el primer escrutinio que la utilice.</p>
            <div class="row g-4">
                <div class="col-lg-6">
                    <label class="form-label" for="titulo">Título de la papeleta *</label>
                    <input class="form-control @error('titulo') is-invalid @enderror" id="titulo" name="titulo" value="{{ old('titulo', $proceso->papeleta['titulo'] ?? '') }}" maxlength="120" required>
                    @error('titulo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <label class="form-label mt-3" for="pregunta">Pregunta *</label>
                    <textarea class="form-control @error('pregunta') is-invalid @enderror" id="pregunta" name="pregunta" rows="3" maxlength="300" required>{{ old('pregunta', $proceso->papeleta['pregunta'] ?? '') }}</textarea>
                    @error('pregunta')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-lg-6">
                    <label class="form-label" for="opciones">Alternativas, una por línea *</label>
                    <textarea class="form-control @error('opciones') is-invalid @enderror" id="opciones" name="opciones" rows="6" maxlength="3000" aria-describedby="ayuda-opciones" required>{{ old('opciones', implode("\n", $proceso->papeleta['opciones'] ?? [])) }}</textarea>
                    @error('opciones')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text" id="ayuda-opciones">Ingresa de 2 a 20 alternativas de hasta 120 caracteres. El sistema agrega nulos y blancos por separado.</div>
                </div>
            </div>
            <div class="d-flex flex-wrap justify-content-end gap-2 border-top mt-4 pt-3">
                <a class="btn cv-secondary" href="{{ route('votaciones.admin.procesos.index') }}">Cancelar</a>
                <button class="btn cv-primary" type="submit"><i class="bi bi-save" aria-hidden="true"></i> Guardar papeleta</button>
            </div>
        </form>
    @endif
    @if($exclusivas->isNotEmpty())
        </details>
    @endif
</div>
@endsection
