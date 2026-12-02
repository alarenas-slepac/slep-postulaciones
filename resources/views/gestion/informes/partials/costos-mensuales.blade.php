@php
    $monto = static fn ($valor) => $valor === null ? '—' : '$'.number_format($valor, 0, ',', '.');
    $conMae = $resumenCosto['meses'] > 0;
@endphp
<p class="mb-2"><strong>{{ number_format($total, 0, ',', '.') }} ({{ number_format($reales, 0, ',', '.') }} reales)</strong> · {{ ucfirst($grafico['meses']->first()['etiqueta']) }} a {{ $grafico['meses']->last()['etiqueta'] }} de {{ $anio }}.</p>
<p class="mb-2">Las solicitudes se cuentan por mes de ingreso. La cifra entre paréntesis incluye las aceptadas y cerradas. Los pagos se cuentan por mes de remuneración.</p>
<p class="mb-2">Los días se suman por mes de ingreso de la solicitud. Son días corridos e incluyen el inicio y el término. Los autorizados se cuentan desde la fecha de inicio de trabajo registrada.</p>
<p class="mb-2">Hay MAE para {{ $resumenCosto['meses'] }} de {{ $grafico['meses']->count() }} meses. Los importes del período suman las hojas cargadas. El costo empleador incluye los haberes brutos y los aportes patronales.</p>
@if ($conMae)
    <p class="mb-2"><strong>Pagos vinculados a solicitudes del período</strong> · {{ $monto($resumenCosto['haberes_periodo']) }} en haberes brutos y {{ $resumenCosto['faltantes_periodo'] ? 'costo empleador incompleto' : $monto($resumenCosto['empleador_periodo']).' de costo empleador' }}. Coinciden {{ $resumenCosto['vinculadas'] }} de {{ $resumenCosto['lineas'] }} registros de pago con una solicitud real ingresada en el período.</p>
@endif
<div class="slep-listing__table-wrap">
    <table class="slep-listing__table costos-mensuales" aria-label="Solicitudes, días y costos mensuales en pesos">
        <thead>
            <tr>
                <th scope="col">Mes</th>
                <th scope="col">Total (reales)</th>
                <th scope="col">Días solicitados</th>
                <th scope="col">Días autorizados</th>
                <th scope="col">Haberes brutos MAE</th>
                <th scope="col">Costo empleador MAE</th>
                <th scope="col">Haberes vinculados</th>
                <th scope="col">Costo empleador vinculado</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($grafico['meses'] as $mes)
                @php($costo = $costos['mensual'][$mes['mes']])
                <tr>
                    <th scope="row" data-label="Mes">
                        {{ ucfirst($mes['etiqueta']) }}
                        @if ($costo['hojas'])<small class="d-block fw-normal">{{ implode(' · ', $costo['hojas']) }}</small>@endif
                    </th>
                    <td data-label="Total (reales)">{{ $mes['total'] }} ({{ $mes['reales'] }})</td>
                    <td data-label="Días solicitados">{{ number_format($mes['dias_solicitados'], 0, ',', '.') }}</td>
                    <td data-label="Días autorizados">{{ number_format($mes['dias_autorizados'], 0, ',', '.') }}</td>
                    @if ($costo['hojas'])
                        <td data-label="Haberes brutos MAE">{{ $monto($costo['haberes']) }}</td>
                        <td data-label="Costo empleador MAE">{{ $costo['faltantes'] ? 'Incompleto' : $monto($costo['empleador']) }}</td>
                        <td data-label="Haberes vinculados">{{ $monto($costo['haberes_periodo']) }}</td>
                        <td data-label="Costo empleador vinculado">{{ $costo['faltantes_periodo'] ? 'Incompleto' : $monto($costo['empleador_periodo']) }}</td>
                    @else
                        <td data-label="Costo" colspan="4">Sin MAE</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
        <tfoot><tr>
            <th scope="row">Total del período</th><td data-label="Total (reales)">{{ $total }} ({{ $reales }})</td>
            <td data-label="Días solicitados">{{ number_format($grafico['meses']->sum('dias_solicitados'), 0, ',', '.') }}</td>
            <td data-label="Días autorizados">{{ number_format($grafico['meses']->sum('dias_autorizados'), 0, ',', '.') }}</td>
            <td data-label="Haberes brutos MAE">{{ $monto($conMae ? $resumenCosto['haberes'] : null) }}</td>
            <td data-label="Costo empleador MAE">{{ $resumenCosto['faltantes'] ? 'Incompleto' : $monto($conMae ? $resumenCosto['empleador'] : null) }}</td>
            <td data-label="Haberes vinculados">{{ $monto($conMae ? $resumenCosto['haberes_periodo'] : null) }}</td>
            <td data-label="Costo empleador vinculado">{{ $resumenCosto['faltantes_periodo'] ? 'Incompleto' : $monto($conMae ? $resumenCosto['empleador_periodo'] : null) }}</td>
        </tr></tfoot>
    </table>
</div>
@if ($conMae)
    <p class="small mt-2 mb-0">El costo vinculado está incluido en el MAE. Se atribuye un pago cuando coincide con una sola solicitud por RUT del reemplazante, fechas y antecedentes del establecimiento. Al filtrar por tipo se consideran los pagos con una solicitud identificada.</p>
@endif
