<section class="slep-listing__panel" aria-labelledby="calendario-titulo">
    <div class="slep-listing__panel-header">
        <div>
            <h2 id="calendario-titulo"><i class="bi bi-calendar3 me-2" aria-hidden="true"></i>1 al 15 de enero de 2027</h2>
            @if ($registroHabilitado)
                <p class="slep-listing__muted mb-0">Elige un día y envía su reporte, incluso si no habrá personal. Puedes informar las fechas por adelantado.</p>
            @else
                <p class="slep-listing__muted mb-0"><strong>Registro cerrado.</strong> Selecciona un día para consultar la nómina enviada. Ya no se pueden agregar ni modificar reportes.</p>
            @endif
        </div>
        <span class="slep-listing__chip">{{ $reportes->count() }} de {{ count($dias) }} días enviados</span>
    </div>
    <nav class="slep-listing__filters" aria-label="Reportes de enero de 2027">
        <div class="row row-cols-3 row-cols-md-5 g-2">
            @foreach ($dias as $clave => $dia)
                @php
                    $enviado = $reportes->get($clave);
                    $activo = $clave === $fecha;
                    $estado = $enviado ? ($enviado->cantidad === 1 ? '1 persona' : $enviado->cantidad.' personas') : ($registroHabilitado ? 'Pendiente' : 'Sin envío');
                @endphp
                <div class="col">
                    <a href="{{ route('labores-esenciales.index', ['fecha' => $clave]) }}#reporte"
                       class="slep-listing__button slep-listing__button--{{ $activo ? 'primary' : 'secondary' }} w-100 flex-column gap-0 px-1 py-2"
                       aria-label="{{ $dia->isoFormat('dddd D [de] MMMM') }}, {{ $enviado ? 'enviado con ' : '' }}{{ $estado }}"
                       @if ($activo) aria-current="date" @endif>
                        <span>{{ ucfirst($dia->isoFormat('ddd D')) }}</span>
                        <small class="fw-normal {{ $activo ? '' : ($enviado ? 'text-success' : 'slep-listing__muted') }}">
                            @if ($enviado)<i class="bi bi-check-circle" aria-hidden="true"></i>@endif
                            {{ $estado }}
                        </small>
                    </a>
                </div>
            @endforeach
        </div>
    </nav>
    @if ($anterior->isNotEmpty())
        <details class="slep-listing__filters border-top">
            <summary class="fw-bold">Nómina anterior sin fecha</summary>
            <p class="small mt-2">La nómina anterior se conserva como referencia. No cuenta como envío diario.</p>
            <ul class="mb-0">
                @foreach ($anterior as $persona)
                    <li>{{ $persona->nombre }} · {{ $labores[$persona->labor] }}</li>
                @endforeach
            </ul>
        </details>
    @endif
</section>
