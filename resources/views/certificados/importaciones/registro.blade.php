@extends('layouts.app')

@section('content')
<div class="cl-page py-4">
    <header class="cl-hero">
        <div class="cl-hero-main">
            <span class="cl-hero-icon" aria-hidden="true"><i class="bi bi-file-earmark-plus"></i></span>
            <div>
                <div class="cl-eyebrow">Certificados laborales · Bases históricas</div>
                <h1 class="cl-hero-title">Registrar contrato</h1>
                <p class="cl-hero-subtitle">El contrato se incorporará a la base vigente {{ $baseVigente->nombre_archivo }}.</p>
            </div>
        </div>
    </header>

    @if ($errors->any())
        <div class="alert alert-danger cl-alert" role="alert" tabindex="-1" data-slep-errors>
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="card cl-panel" aria-labelledby="datos-contrato">
        <div class="card-header">
            <h2 id="datos-contrato" class="cl-panel-title">Datos del contrato</h2>
            <p class="cl-panel-subtitle">Todos los campos son obligatorios.</p>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('certificados.importaciones.registro.store') }}">
                @csrf
                <input type="hidden" name="base_destino_id" value="{{ $baseVigente->id }}">

                <div class="row g-3">
                    @foreach ([
                        'rut' => ['RUT', 16, 'Incluye el dígito verificador.'],
                        'nombre' => ['Nombre completo', 255, null],
                        'establecimiento' => ['Establecimiento', 255, null],
                        'comuna' => ['Comuna', 160, null],
                        'fecha_ingreso' => ['Fecha de ingreso', 10, 'Usa el formato DD-MM-AAAA.'],
                        'fecha_finiquito' => ['Fecha de término', 10, 'Usa DD-MM-AAAA o escribe «Indefinido».'],
                        'calidad_juridica' => ['Calidad jurídica', 160, null],
                        'regimen_juridico' => ['Régimen jurídico', 500, null],
                    ] as $campo => [$etiqueta, $limite, $ayuda])
                        <div class="col-md-6">
                            <label class="form-label" for="{{ $campo }}">{{ $etiqueta }}</label>
                            <input type="text" id="{{ $campo }}" name="{{ $campo }}" value="{{ old($campo) }}"
                                   class="form-control @error($campo) is-invalid @enderror" required maxlength="{{ $limite }}"
                                   aria-describedby="{{ $ayuda ? $campo.'-ayuda ' : '' }}@error($campo){{ $campo }}-error @enderror"
                                   @error($campo) aria-invalid="true" @enderror>
                            @error($campo)
                                <div class="invalid-feedback" id="{{ $campo }}-error">{{ $message }}</div>
                            @enderror
                            @if ($ayuda)
                                <div class="form-text" id="{{ $campo }}-ayuda">{{ $ayuda }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>

                <div class="cl-actionbar mt-4">
                    <a href="{{ route('certificados.importaciones.index') }}" class="btn btn-outline-secondary">Cancelar</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-check-lg" aria-hidden="true"></i> Guardar contrato
                    </button>
                </div>
            </form>
        </div>
    </section>
</div>
@endsection
