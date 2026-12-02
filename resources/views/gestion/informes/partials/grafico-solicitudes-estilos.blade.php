<style>
    .grafico-solicitudes { width: 100%; border-collapse: collapse; color: #0f172a; }
    .grafico-solicitudes th, .grafico-solicitudes td { padding: .35rem .45rem; }
    .grafico-solicitudes th { text-align: left; width: 1%; white-space: nowrap; font-weight: 600; }
    .grafico-solicitudes__total { text-align: right; white-space: nowrap; width: 1%; font-variant-numeric: tabular-nums; font-weight: 700; }
    .grafico-solicitudes__barra { width: 100%; border-collapse: collapse; table-layout: fixed; background: #edf2f7; }
    .grafico-solicitudes__barra td { height: .75rem; padding: 0; }
    .grafico-solicitudes__leyenda { margin: .75rem 0 0; padding: 0; list-style: none; font-size: .85em; }
    .grafico-solicitudes__leyenda li { display: inline-block; margin: .24rem .85rem .24rem 0; }
    .grafico-solicitudes__muestra { display: inline-block; width: .72rem; height: .72rem; margin-right: .25rem; border-radius: 2px; }
    .costos-mensuales small { display: block; font-size: .8em; }
    @isset($pantalla)
    @media screen and (min-width: 768px) {
        .slep-listing .costos-mensuales th, .slep-listing .costos-mensuales td { width: auto; }
        .costos-mensuales td { text-align: right; font-variant-numeric: tabular-nums; }
        .detalle-solicitudes { min-width: 74rem; }
        .detalle-solicitudes small { font-size: .78rem; }
    }
    @media screen and (max-width: 767px) {
        .costos-mensuales tfoot, .costos-mensuales tfoot tr, .costos-mensuales th[scope="row"] { display: block; width: 100%; }
    }
    @endisset
</style>
