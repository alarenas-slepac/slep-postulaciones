<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Solicitudes de reemplazo {{ $anio }}</title>
    @include('gestion.informes.partials.grafico-solicitudes-estilos')
    <style>
        @page { margin: 36pt; }
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 10pt; color: #0f172a; }
        header { border-bottom: 2pt solid #0b3d91; padding-bottom: 10pt; margin-bottom: 16pt; }
        h1 { color: #0b3d91; margin: 4pt 0 6pt; font-size: 18pt; }
        p { margin: 0 0 4pt; }
        .contexto, .filtros { color: #475569; font-size: 9pt; }
        .filtros { margin-bottom: 12pt; }
        .grafico-solicitudes th { font-family: "DejaVu Sans", sans-serif; font-weight: bold; }
        .costos-mensuales { width:100%; border-collapse: collapse; font-size: 8pt; }
        .costos-mensuales td, .costos-mensuales th { padding: 2.5pt 3pt; border-bottom: 1px solid #dbe4f0; text-align:right; }
        .costos-mensuales th:first-child { width: 19%; text-align:left; }
        .resumen-costos { page-break-before: always; }
    </style>
</head>
<body>
    <header>
        <p class="contexto">Plataforma SLEP Andalién Costa</p>
        <h1>Solicitudes de reemplazo por mes</h1>
        <p>{{ $anio }} · {{ number_format($total, 0, ',', '.') }} solicitudes ({{ $reales }} reales) · {{ $desgloses[$desglose] }}</p>
    </header>
    <div class="filtros">
        <p>{{ ucfirst($grafico['meses']->first()['etiqueta']) }} a {{ $grafico['meses']->last()['etiqueta'] }} de {{ $anio }}</p>
        <p>Período según el mes de ingreso de la solicitud. Incluye todos los estados.</p>
        @isset($filtros['tipo'])<p>Tipo de reemplazo · {{ $filtros['tipo'] }}</p>@endisset
        @isset($filtros['comuna'])<p>Comuna · {{ $filtros['comuna'] }}</p>@endisset
        @isset($filtros['estamento'])<p>Estamento · {{ $estamentos[$filtros['estamento']] }}</p>@endisset
        @isset($filtros['ambito'])<p>Ámbito · {{ $ambitos[$filtros['ambito']] }}</p>@endisset
    </div>
    @include('gestion.informes.partials.grafico-solicitudes')
    <section class="resumen-costos">
        <h2>Solicitudes, días y costos del período</h2>
        @include('gestion.informes.partials.costos-mensuales')
    </section>
    <section class="resumen-costos">
        <h2>Horas de contrato</h2>
        @include('gestion.informes.partials.horas-contrato-mensuales')
    </section>
</body>
</html>
