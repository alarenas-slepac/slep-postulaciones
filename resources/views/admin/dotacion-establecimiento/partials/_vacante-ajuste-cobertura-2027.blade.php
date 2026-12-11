@php
    $registro = $ajuste['registro'];
    $contrataAjustar = $ajuste['contrata'] ?? null;
    $referencia = $contrataAjustar ? 'contrata de '.$contrataAjustar['nombre'] : 'cupo #'.$ajuste['cupo'];
    $parametros = $contrataAjustar
        ? ['establecimiento' => $contrataAjustar['establecimiento_id'], 'clave' => $contrataAjustar['clave'], 'bloque' => $contrataAjustar['bloque']]
        : ['cupo' => $ajuste['cupo']];
    $accion = $contrataAjustar ? 'contratas' : 'vacantes';
    $volver = route($ruta, $filtrosVista).'#'.($contrataAjustar ? 'contrata-'.$contrataAjustar['id_modal'] : 'vacante-'.$ajuste['cupo']);
    $valorAnterior = fn ($campo, $normal = '') => is_scalar(old($campo)) ? old($campo) : $normal;
@endphp
<section class="slep-listing__panel" id="ajuste-vacante" aria-labelledby="ajuste-vacante-titulo">
    <div class="slep-listing__panel-header">
        <div>
            <h2 id="ajuste-vacante-titulo">{{ $contrataAjustar ? 'Modificar horas del reemplazo de '.$referencia : 'Modificar horas destinadas al '.$referencia }}</h2>
            <p class="mb-0 slep-listing__muted">{{ $registro->antecedente['nombre'] ?? 'Docente a disposición' }} · {{ $fmt($registro->horas) }} h destinadas</p>
        </div>
    </div>
    @if ($ajuste['maximo'] > 0)
        <form class="slep-listing__filters" method="POST" data-slep-saving="Guardando…"
              action="{{ route('admin.dotacion-establecimiento.disposicion.'.$accion.'.cobertura.update', $parametros + ['distribucion' => $registro->id] + $filtrosCobertura) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="solicitud_uuid" value="{{ $valorAnterior('solicitud_uuid', $ajuste['uuid']) }}">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="ajuste-vacante-horas">Total de horas a destinar *</label>
                    <input class="form-control @error('horas') is-invalid @enderror" id="ajuste-vacante-horas" name="horas" type="number"
                           min="0.01" step="0.01" max="{{ $ajuste['maximo'] }}" value="{{ $valorAnterior('horas', $registro->horas) }}" required
                           aria-describedby="ajuste-vacante-horas-ayuda @error('horas') ajuste-vacante-horas-error @enderror">
                    <p class="form-text" id="ajuste-vacante-horas-ayuda">Máximo para esta destinación: {{ $fmt($ajuste['maximo']) }} h, incluidas las ya registradas.</p>
                    @error('horas')<div class="invalid-feedback" id="ajuste-vacante-horas-error">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-8">
                    <label class="form-label" for="ajuste-vacante-motivo">Motivo del ajuste *</label>
                    <textarea class="form-control @error('motivo_correccion') is-invalid @enderror" name="motivo_correccion" id="ajuste-vacante-motivo"
                              required rows="2" minlength="10" maxlength="1000"
                              aria-describedby="ajuste-vacante-motivo-ayuda @error('motivo_correccion') ajuste-vacante-motivo-error @enderror">{{ $valorAnterior('motivo_correccion') }}</textarea>
                    <p class="form-text" id="ajuste-vacante-motivo-ayuda">El ajuste reemplazará esta destinación y conservará la versión anterior en el historial.</p>
                    @error('motivo_correccion')<div class="invalid-feedback" id="ajuste-vacante-motivo-error">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="slep-listing__filter-actions justify-content-end">
                <a class="slep-listing__button slep-listing__button--secondary" href="{{ $volver }}">Cancelar</a>
                <button class="slep-listing__button slep-listing__button--primary" type="submit"><span data-slep-save-label>Guardar ajuste</span></button>
            </div>
        </form>
    @else
        <div class="slep-listing__filters">
            <p class="slep-listing__muted">Esta destinación no puede ajustarse con el saldo, la justificación y la revisión anual actuales.</p>
            <a class="slep-listing__button slep-listing__button--secondary" href="{{ $volver }}">Volver al listado</a>
        </div>
    @endif
</section>
