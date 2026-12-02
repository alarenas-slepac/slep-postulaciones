@php($mostrarHoras = static fn ($valor) => $valor === null ? '—' : number_format($valor, 2, ',', '.'))
<td role="cell" data-label="Promedio titular" class="text-md-end">
    {{ $mostrarHoras($horas['titular']['promedio']) }}
    @if ($horas['titular']['casos'])
        <small class="d-block slep-listing__muted">{{ number_format($horas['titular']['casos'], 0, ',', '.') }} solicitudes</small>
    @endif
</td>
@foreach (['solicitadas' => 'Horas solicitadas', 'reemplazadas' => 'Horas reemplazadas'] as $medida => $etiqueta)
    <td role="cell" data-label="{{ $etiqueta }}" class="text-md-end">
        {{ $mostrarHoras($horas[$medida]['total']) }}
        @if ($horas[$medida]['casos'])
            <small class="d-block slep-listing__muted">
                Promedio {{ $mostrarHoras($horas[$medida]['promedio']) }}<br>
                {{ number_format($horas[$medida]['casos'], 0, ',', '.') }} solicitudes
            </small>
        @endif
    </td>
@endforeach
