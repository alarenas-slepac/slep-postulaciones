@php
    $idFila = $idCampo.'-destino-'.$indice;
    $campoFila = 'destinos.'.$indice;
    $destinoSeleccionado = is_scalar(data_get($propuesta, 'id')) ? data_get($propuesta, 'id') : '';
    $horasPropuestas = is_scalar(data_get($propuesta, 'horas')) ? data_get($propuesta, 'horas') : '';
    $errorEstablecimiento = $esFormularioActivo ? $errors->first($campoFila.'.id') : null;
    $errorHoras = $esFormularioActivo ? $errors->first($campoFila.'.horas') : null;
    $errorFila = $esFormularioActivo ? $errors->first($campoFila) : null;
@endphp

<div class="border rounded-3 p-2" data-destino-fila>
    @if ($errorFila)
        <div class="invalid-feedback d-block mb-2">{{ $errorFila }}</div>
    @endif
    <div class="row g-2">
        <div class="col-sm-8">
            <label class="form-label fw-semibold" for="{{ $idFila }}-establecimiento">Establecimiento de destino</label>
            <select class="form-select {{ $errorEstablecimiento ? 'is-invalid' : '' }}" id="{{ $idFila }}-establecimiento" name="destinos[{{ $indice }}][id]"
                    data-slep-select="search" data-slep-dropdown-parent="body" data-destino-select
                    @if($errorEstablecimiento) aria-invalid="true" aria-describedby="{{ $idFila }}-establecimiento-error" @endif>
                <option value="">Seleccione un establecimiento</option>
                @foreach ($destinosJustificacion ?? [] as $destino)
                    <option value="{{ $destino->id }}" @selected((string) $destino->id === (string) $destinoSeleccionado)>{{ $destino->rbd }} · {{ $destino->nombre_establecimiento }}@if ($destino->comuna) · {{ $destino->comuna }}@endif</option>
                @endforeach
            </select>
            @if ($errorEstablecimiento)
                <div class="invalid-feedback" id="{{ $idFila }}-establecimiento-error">{{ $errorEstablecimiento }}</div>
            @endif
        </div>
        <div class="col-sm-4">
            <label class="form-label fw-semibold" for="{{ $idFila }}-horas">Horas</label>
            <input class="form-control {{ $errorHoras ? 'is-invalid' : '' }}" id="{{ $idFila }}-horas" name="destinos[{{ $indice }}][horas]"
                   type="text" inputmode="decimal" value="{{ $horasPropuestas }}"
                   @if($errorHoras) aria-invalid="true" aria-describedby="{{ $idFila }}-horas-error" @endif>
            @if ($errorHoras)
                <div class="invalid-feedback" id="{{ $idFila }}-horas-error">{{ $errorHoras }}</div>
            @endif
        </div>
    </div>
    <button class="slep-listing__button slep-listing__button--danger slep-listing__button--compact mt-2 d-none" type="button" data-destino-quitar>Quitar establecimiento</button>
</div>
