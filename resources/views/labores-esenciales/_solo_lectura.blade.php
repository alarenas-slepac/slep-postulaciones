<section class="slep-listing__panel" id="reporte" aria-labelledby="nomina-titulo">
    <div class="slep-listing__panel-header">
        <div>
            <h2 id="nomina-titulo">{{ ucfirst($dias[$fecha]->isoFormat('dddd D [de] MMMM [de] YYYY')) }}</h2>
            @if ($envio = $reporte?->updated_at ?? $reporte?->created_at)
                <p class="slep-listing__muted mb-0">Último envío el {{ $envio->timezone(config('app.display_timezone'))->format('d/m/Y H:i') }}</p>
            @endif
        </div>
        <span class="slep-status-pill slep-status-pill--neutral">
            <i class="bi bi-lock" aria-hidden="true"></i> Solo lectura
        </span>
    </div>
    @if ($nomina->isNotEmpty())
        <div class="slep-listing__table-wrap">
            <table class="slep-listing__table" role="table" aria-labelledby="nomina-titulo">
                <thead>
                    <tr>
                        <th scope="col">Asistente</th>
                        <th scope="col">Categoría</th>
                        <th scope="col">Labor esencial</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($nomina as $persona)
                        <tr>
                            <td data-label="Asistente">
                                <strong>{{ $persona->nombre }}</strong>
                                <div class="slep-listing__muted">{{ \App\Support\Rut::format($persona->rut) }}</div>
                            </td>
                            <td data-label="Categoría">{{ $persona->categoria }}</td>
                            <td data-label="Labor esencial">{{ $labores[$persona->labor] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="slep-listing__empty">
            <p class="mb-0">{{ $reporte ? 'Reporte enviado sin personal (0 personas).' : 'No se envió un reporte para este día.' }}</p>
        </div>
    @endif
</section>
