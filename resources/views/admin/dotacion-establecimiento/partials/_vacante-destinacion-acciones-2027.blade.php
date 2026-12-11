@php($nombreCobertura = $destinacion->antecedente['nombre'] ?? 'Docente a disposición')
<div class="pt-2 border-top">
    <div class="small slep-listing__muted mb-1">{{ $nombreCobertura }}</div>
    <div class="d-flex flex-wrap gap-2 justify-content-md-end">
        @if ($vista === 'vacantes' || $destinacion->tipo_horas === 'titular')
            <a class="slep-listing__button slep-listing__button--secondary slep-listing__button--compact"
               href="{{ $urlAjustar }}" aria-label="Modificar horas de {{ $nombreCobertura }} en {{ $referenciaLiberar }}">Modificar horas</a>
        @endif
        @include('admin.dotacion-establecimiento.partials._vacante-liberar-cobertura-2027', [
            'idCobertura' => $destinacion->solicitud_uuid, 'horasCobertura' => $destinacion->horas, 'esDestinacion' => true,
        ])
    </div>
</div>
