@extends('layouts.app')

@push('styles')
    @vite('resources/js/slep-listados.js')
    @include('gestion.informes.partials.grafico-solicitudes-estilos', ['pantalla' => true])
@endpush

@section('content')
    @php($ruta = 'gestion.informes.solicitudes-reemplazo')
    <div class="slep-listing" data-slep-listing>
        <header class="slep-listing__header">
            <div class="slep-listing__heading">
                <span class="slep-listing__icon"><i class="bi bi-bar-chart-line" aria-hidden="true"></i></span>
                <div>
                    <p class="slep-listing__eyebrow">Informes</p>
                    <h1>Estadística de solicitudes de reemplazo</h1>
                    <p class="mb-0 slep-listing__muted">Cuenta las solicitudes registradas en cada mes de ingreso, en todos sus estados.</p>
                </div>
            </div>
            <a class="slep-listing__button slep-listing__button--secondary" href="{{ route('gestion.informes.index') }}">Volver a Informes</a>
        </header>

        @if (session('mae_encolado'))
            <div class="alert alert-success" role="status">{{ session('mae_encolado') }}</div>
        @endif
        @if ($errors->any())
            <div class="slep-listing__notice slep-listing__notice--danger" role="alert" tabindex="-1" data-slep-errors>
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif

        <section class="slep-listing__panel" aria-labelledby="filtros-informe-reemplazos">
            <div class="slep-listing__panel-header"><h2 id="filtros-informe-reemplazos">Filtros</h2></div>
            <form method="GET" action="{{ route($ruta) }}" class="slep-listing__filters" data-slep-filter-form>
                <div class="row g-3">
                    <div class="col-md-4 col-xl-2">
                        <label for="anio" class="form-label">Año del informe</label>
                        <input id="anio" type="number" name="anio" class="form-control" value="{{ $anio }}" min="1000" max="9998" required>
                    </div>
                    @foreach (['desde' => 'Mes inicial', 'hasta' => 'Mes final'] as $campo => $etiqueta)
                        <div class="col-md-4 col-xl-2">
                            <label for="{{ $campo }}" class="form-label">{{ $etiqueta }}</label>
                            <select id="{{ $campo }}" name="{{ $campo }}" class="form-select" aria-describedby="ayuda-meses">
                                @for ($n = 1; $n <= 12; $n++)
                                    <option value="{{ $n }}" @selected($filtros[$campo] == $n)>{{ ucfirst(\Carbon\CarbonImmutable::create(2000, $n, 1)->locale('es')->isoFormat('MMMM')) }}</option>
                                @endfor
                            </select>
                        </div>
                    @endforeach
                    <div class="col-md-4 col-xl-3">
                        <label for="tipo" class="form-label">Tipo de reemplazo</label>
                        <select id="tipo" name="tipo" class="form-select">
                            <option value="">Todos los tipos</option>
                            @foreach ($tipos as $tipo)
                                <option value="{{ $tipo }}" @selected(($filtros['tipo'] ?? null) === $tipo)>{{ $tipo }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-xl-3">
                        <label for="comuna" class="form-label">Comuna</label>
                        <select id="comuna" name="comuna" class="form-select">
                            <option value="">Todas las comunas</option>
                            @foreach ($comunas as $comuna)
                                <option value="{{ $comuna }}" @selected(($filtros['comuna'] ?? null) === $comuna)>{{ $comuna }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-xl-2">
                        <label for="estamento" class="form-label">Estamento</label>
                        <select id="estamento" name="estamento" class="form-select">
                            <option value="">Todos los estamentos</option>
                            @foreach ($estamentos as $clave => $etiqueta)
                                <option value="{{ $clave }}" @selected(($filtros['estamento'] ?? null) === $clave)>{{ $etiqueta }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4 col-xl-2">
                        <label for="ambito" class="form-label">Ámbito</label>
                        <select id="ambito" name="ambito" class="form-select">
                            <option value="">Todos los ámbitos</option>
                            @foreach ($ambitos as $clave => $etiqueta)
                                <option value="{{ $clave }}" @selected(($filtros['ambito'] ?? null) === $clave)>{{ $etiqueta }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="desglose" class="form-label">Agrupar gráfico por</label>
                        <select id="desglose" name="desglose" class="form-select">
                            @foreach ($desgloses as $clave => $etiqueta)
                                <option value="{{ $clave }}" @selected($desglose === $clave)>{{ $etiqueta }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <p class="small slep-listing__muted mt-2 mb-0" id="ayuda-meses">Para consultar un solo mes, selecciónalo como inicial y final.</p>
                <div class="slep-listing__filter-actions justify-content-end">
                    <div class="slep-listing__actions">
                        <a href="{{ route($ruta) }}" class="slep-listing__button slep-listing__button--secondary">Limpiar</a>
                        <button type="submit" class="slep-listing__button slep-listing__button--primary" data-slep-submit>
                            <i class="bi bi-funnel" aria-hidden="true"></i><span data-slep-submit-label>Aplicar filtros</span>
                        </button>
                    </div>
                </div>
            </form>
        </section>

        <section class="slep-listing__panel" aria-labelledby="resumen-costos">
            <div class="slep-listing__panel-header"><h2 id="resumen-costos">Solicitudes, días y costos del período</h2></div>
            <div class="slep-listing__filters">@include('gestion.informes.partials.costos-mensuales')</div>
        </section>

        <section class="slep-listing__panel" aria-labelledby="horas-contrato">
            <div class="slep-listing__panel-header"><h2 id="horas-contrato">Horas de contrato</h2></div>
            <div class="slep-listing__filters">@include('gestion.informes.partials.horas-contrato-mensuales')</div>
        </section>

        <section class="slep-listing__panel" aria-labelledby="titulo-grafico">
            <div class="slep-listing__panel-header">
                <div>
                    <h2 id="titulo-grafico">Solicitudes por mes</h2>
                    <p class="mb-0 slep-listing__muted">{{ $anio }} · {{ number_format($total, 0, ',', '.') }} solicitudes ({{ $reales }} reales) · {{ $desgloses[$desglose] }}</p>
                </div>
                <a href="{{ route($ruta, $filtros + ['formato' => 'pdf']) }}" class="slep-listing__button slep-listing__button--secondary">
                    <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Descargar gráfico PDF
                </a>
            </div>
            <div class="slep-listing__filters">@include('gestion.informes.partials.grafico-solicitudes')</div>
        </section>

        <section class="slep-listing__panel" aria-labelledby="titulo-detalle">
            <div class="slep-listing__panel-header">
                <h2 id="titulo-detalle">Detalle por mes, tipo y comuna</h2>
                <a href="{{ route($ruta, $filtros + ['formato' => 'excel']) }}" class="slep-listing__button slep-listing__button--secondary">
                    <i class="bi bi-file-earmark-excel" aria-hidden="true"></i> Descargar tabla Excel
                </a>
            </div>
            @if ($total)
                <div class="slep-listing__table-wrap">
                    <table class="slep-listing__table detalle-solicitudes" role="table" aria-labelledby="titulo-detalle">
                        <thead role="rowgroup">
                            <tr role="row">
                                <th scope="col" role="columnheader" style="width: 9%">Mes</th>
                                <th scope="col" role="columnheader" style="width: 19%">Tipo de reemplazo</th>
                                <th scope="col" role="columnheader" style="width: 13%">Comuna</th>
                                <th scope="col" role="columnheader" style="width: 14%">Estamento</th>
                                <th scope="col" role="columnheader">Ámbito</th>
                                <th scope="col" role="columnheader" class="text-md-end">Solicitudes (reales)</th>
                                <th scope="col" role="columnheader" class="text-md-end">Días solicitados</th>
                                <th scope="col" role="columnheader" class="text-md-end">Días autorizados</th>
                                <th scope="col" role="columnheader" class="text-md-end">Promedio titular</th>
                                <th scope="col" role="columnheader" class="text-md-end">Horas solicitadas</th>
                                <th scope="col" role="columnheader" class="text-md-end">Horas reemplazadas</th>
                                <th scope="col" role="columnheader">Costo vinculado</th>
                            </tr>
                        </thead>
                        <tbody role="rowgroup">
                            @foreach ($paginador as $fila)
                                <tr role="row">
                                    <td role="cell" data-label="Mes">{{ ucfirst($grafico['meses'][$fila['mes'] - $desde]['etiqueta']) }}</td>
                                    <td role="cell" data-label="Tipo de reemplazo">{{ $fila['tipo'] }}</td>
                                    <td role="cell" data-label="Comuna">{{ $fila['comuna'] }}</td>
                                    <td role="cell" data-label="Estamento">{{ $estamentos[$fila['estamento']] }}</td>
                                    <td role="cell" data-label="Ámbito">{{ $ambitos[$fila['ambito']] }}</td>
                                    <td role="cell" data-label="Solicitudes" class="text-md-end fw-bold">{{ $fila['total'] }} ({{ $fila['reales'] }})</td>
                                    <td role="cell" data-label="Días solicitados" class="text-md-end">{{ number_format($fila['dias_solicitados'], 0, ',', '.') }}</td>
                                    <td role="cell" data-label="Días autorizados" class="text-md-end">{{ number_format($fila['dias_autorizados'], 0, ',', '.') }}</td>
                                    @include('gestion.informes.partials.horas-contrato-celdas', ['horas' => $fila['horas_contrato']])
                                    <td role="cell" data-label="Costo vinculado">
                                        @if ($fila['costo'])
                                            <div>Haberes {{ '$'.number_format($fila['costo']['haberes'], 0, ',', '.') }}</div>
                                            <div>Empleador {{ $fila['costo']['faltantes'] ? 'incompleto' : '$'.number_format($fila['costo']['empleador'], 0, ',', '.') }}</div>
                                        @else
                                            <span class="slep-listing__muted">Sin pagos vinculados</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @include('partials.ui.paginacion', ['paginador' => $paginador, 'etiqueta' => 'Páginas del detalle de solicitudes'])
            @else
                <p class="slep-listing__empty mb-0">Sin resultados para mostrar.</p>
            @endif
        </section>
        @if ($administra) @include('gestion.informes.partials.carga-mae') @endif
    </div>
@endsection
