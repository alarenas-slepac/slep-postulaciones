<section class="slep-listing__panel" aria-labelledby="titulo-cargar-mae">
    <div class="slep-listing__panel-header"><h2 id="titulo-cargar-mae">Cargas MAE de remuneraciones</h2></div>
    <div class="slep-listing__filters">
        <form method="POST" enctype="multipart/form-data" action="{{ route('gestion.informes.solicitudes-reemplazo.mae') }}">
            @csrf
            <div class="row g-3 align-items-end">
                <div class="col-md-3">
                    <label for="periodo-mae" class="form-label">Mes de remuneración</label>
                    <input type="month" class="form-control" id="periodo-mae" name="periodo" required value="{{ old('periodo') }}">
                </div>
                <div class="col-md-6">
                    <label for="archivo-mae" class="form-label">MAE consolidado mensual (.xlsx)</label>
                    <input type="file" class="form-control" id="archivo-mae" name="mae" accept=".xlsx" required aria-describedby="ayuda-mae">
                </div>
                <div class="col-md-3"><button class="slep-listing__button slep-listing__button--primary" type="submit"><i class="bi bi-upload" aria-hidden="true"></i> Encolar MAE</button></div>
            </div>
            <p id="ayuda-mae" class="slep-listing__muted small mt-2">Carga un archivo por mes. Al finalizar, cada hoja sustituye su versión anterior para ese mes.</p>
        </form>
        @if ($cargas->isNotEmpty())
            <div class="d-flex justify-content-between align-items-center"><h3 class="h6 mb-1">Últimas cargas del período</h3>
                <a class="slep-listing__button slep-listing__button--secondary" href="{{ route($ruta, $filtros) }}">Actualizar estado</a></div>
            <ul class="list-group list-group-flush">
                @foreach ($cargas as $carga)
                    <li class="list-group-item px-0"><strong>{{ $carga->periodo }}</strong> · {{ ucfirst($carga->estado) }} · {{ $carga->created_at }}
                        @if ($carga->estado === 'procesada') · {{ $carga->filas }} registros de pago @endif
                        @if ($carga->error) · {{ $carga->error }} @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
