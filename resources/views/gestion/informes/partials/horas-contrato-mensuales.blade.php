<p class="mb-2">Jornadas en horas semanales por mes de ingreso. Cada promedio se calcula con las solicitudes que tienen la jornada correspondiente registrada.</p>
<p class="mb-2">Las horas reemplazadas corresponden a solicitudes aceptadas o cerradas. Las horas solicitadas de registros históricos ajustados se incluyen cuando se conserva el valor original.</p>
<div class="slep-listing__table-wrap">
    <table class="slep-listing__table costos-mensuales" aria-label="Horas de contrato por mes de ingreso">
        <thead>
            <tr>
                <th scope="col">Mes</th>
                <th scope="col" class="text-md-end">Promedio titular</th>
                <th scope="col" class="text-md-end">Horas solicitadas</th>
                <th scope="col" class="text-md-end">Horas reemplazadas</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($grafico['meses'] as $mes)
                <tr>
                    <th scope="row">{{ ucfirst($mes['etiqueta']) }}</th>
                    @include('gestion.informes.partials.horas-contrato-celdas', ['horas' => $mes['horas_contrato']])
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <th scope="row">Total del período</th>
                @include('gestion.informes.partials.horas-contrato-celdas', ['horas' => $horasContrato])
            </tr>
        </tfoot>
    </table>
</div>
