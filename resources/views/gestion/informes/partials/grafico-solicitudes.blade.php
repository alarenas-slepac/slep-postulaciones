@if ($total > 0)
    <table class="grafico-solicitudes" aria-label="Gráfico de solicitudes por mes">
        <tbody>
            @foreach ($grafico['meses'] as $mes)
                <tr>
                    <th scope="row">{{ ucfirst($mes['etiqueta']) }}</th>
                    <td>
                        <table class="grafico-solicitudes__barra" role="presentation">
                            <tr>
                                @foreach ($grafico['series'] as $nombre => $color)
                                    @if ($cantidad = $mes['series']->get($nombre, 0))
                                        <td title="{{ $nombre }} · {{ $cantidad }}"
                                            style="width: {{ $cantidad * 100 / $grafico['maximo'] }}%; background-color: {{ $color }}"></td>
                                    @endif
                                @endforeach
                                @if ($mes['total'] < $grafico['maximo'])
                                    <td style="width: {{ ($grafico['maximo'] - $mes['total']) * 100 / $grafico['maximo'] }}%"></td>
                                @endif
                            </tr>
                        </table>
                    </td>
                    <td class="grafico-solicitudes__total">{{ number_format($mes['total'], 0, ',', '.') }} ({{ $mes['reales'] }})</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <ul class="grafico-solicitudes__leyenda" aria-label="Series del gráfico">
        @foreach ($grafico['series'] as $nombre => $color)
            <li><span class="grafico-solicitudes__muestra" style="background-color: {{ $color }}" aria-hidden="true"></span>{{ $nombre }}</li>
        @endforeach
    </ul>
@else
    <p class="mb-0">No hay solicitudes para los filtros seleccionados.</p>
@endif
