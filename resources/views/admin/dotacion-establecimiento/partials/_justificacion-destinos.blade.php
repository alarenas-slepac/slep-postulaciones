@php
    $filasDestino = $esFormularioActivo ? old('destinos') : $registro?->destinosPropuestos();
    $filasDestino = is_array($filasDestino)
        ? array_filter($filasDestino, fn ($indice) => is_int($indice) && $indice >= 0, ARRAY_FILTER_USE_KEY)
        : [];
    $filasDestino = $filasDestino ?: [[]];
    $errorDestinos = $esFormularioActivo ? $errors->first('destinos') : null;
@endphp

<fieldset class="mt-3" data-justificacion-destinos aria-describedby="{{ $idCampo }}-destinos-ayuda{{ $errorDestinos ? ' '.$idCampo.'-destinos-error' : '' }}">
    <legend class="fs-6 fw-semibold mb-1">Destinos propuestos</legend>
    <p class="form-text mt-0 mb-2" id="{{ $idCampo }}-destinos-ayuda">Indique cuántas horas propone para cada establecimiento. Puede repartir hasta {{ $fmt($tipo['horas']) }} h. La asignación efectiva se registra en Docentes a disposición.</p>
    @if ($errorDestinos)
        <div class="invalid-feedback d-block mb-2" id="{{ $idCampo }}-destinos-error">{{ $errorDestinos }}</div>
    @endif
    <div class="d-grid gap-2" data-destino-filas>
        @foreach ($filasDestino as $indice => $propuesta)
            @include('admin.dotacion-establecimiento.partials._justificacion-destino-fila')
        @endforeach
    </div>
    <template data-destino-plantilla>
        @include('admin.dotacion-establecimiento.partials._justificacion-destino-fila', [
            'indice' => '__INDICE__', 'propuesta' => [], 'esFormularioActivo' => false,
        ])
    </template>
    <button class="slep-listing__button slep-listing__button--secondary slep-listing__button--compact mt-2 d-none" type="button" data-destino-agregar>
        <i class="bi bi-plus-lg" aria-hidden="true"></i> Añadir establecimiento
    </button>
</fieldset>
