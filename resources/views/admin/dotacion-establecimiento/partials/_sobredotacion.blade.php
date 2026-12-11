@php
    $errors = $errors ?? new \Illuminate\Support\ViewErrorBag;
    $fmt = fn ($value) => \App\Support\DotacionEstablecimientoCalculator::formatHoras($value);
    $detalle = $sobredotacion['aula'] ?? [];
    $ajusteItems = collect($detalle['ajustes'] ?? []);
    $contratosProtegidos = collect($sobredotacion['protegidos'] ?? []);
    $sobredotacionResumen = $detalle['resumen'] ?? [];
    $vacantesPorBloque = $sobredotacion['vacantes_por_bloque'] ?? [];
    $justificacionesSobredotacion = $justificacionesSobredotacion ?? collect();
    $docentesRevisionPorRut = collect($docentes ?? [])->keyBy('rut');
    $antecedentesVacantesPorRut = \App\Support\DotacionProceso2027Calculator::docentesPriorizados(collect($docentes ?? []))
        ->keyBy(fn ($persona) => \App\Support\DotacionEstablecimientoCalculator::normalizeRut((string) ($persona['rut'] ?? '')));
    $fechaAntiguedadVacante = static function ($valor) {
        if (!$valor) { return 'Sin antigüedad'; }
        $fecha = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $valor);
        return $fecha && $fecha->format('Y-m-d') === (string) $valor ? $fecha->format('d-m-Y') : (string) $valor;
    };
    $declaradasAsignadas = $sobredotacionResumen['horas_declaradas_asignadas'] ?? $sobredotacionResumen['horas_declaradas_ajustables'] ?? 0;
    $formula = $detalle['formula'] ?? [];
    $brechaEstructural = (float) ($sobredotacionResumen['brecha_estructural'] ?? 0);
    $resultadoEstructural = $brechaEstructural < -0.01
        ? ['label' => 'Sobredotación estructural', 'value' => $fmt(abs($brechaEstructural)), 'class' => 'alert-danger']
        : ($brechaEstructural > 0.01
            ? ['label' => 'Horas estructuralmente necesarias', 'value' => '+'.$fmt($brechaEstructural), 'class' => 'alert-success']
            : ['label' => 'Dotación estructural cuadrada', 'value' => '0', 'class' => 'alert-primary']);
@endphp

@push('styles')
    @if (($variosDestinosJustificacion ?? false) && ($canManageJustificacionesSobredotacion ?? false))
        @vite('resources/js/dotacion-justificacion-destinos.js')
    @endif
    <noscript><style>.dotacion-workspace .dotacion-vacantes-table .collapse { display: block; } .dotacion-workspace .dotacion-vacantes-table button[data-bs-toggle="collapse"] { display: none; }</style></noscript>
@endpush

@include('admin.dotacion-establecimiento.partials._resumen_contractual_bloques')

<div class="card dotacion-section mb-4">
    <div class="dotacion-section-header d-flex flex-wrap justify-content-between align-items-start gap-3">
        <div class="d-flex align-items-start gap-3">
            <span class="dotacion-icon" style="width:40px;height:40px;background:#dc3545;"><i class="bi bi-person-exclamation"></i></span>
            <div>
                <div class="dotacion-eyebrow">Análisis contractual por docente</div>
                <h2 class="h5 fw-bold mb-1">Detalle sobredotación</h2>
                <div class="text-muted small">Distingue las horas contractuales realmente sin asignación de las horas declaradas que sí están asignadas, pero pueden revisarse o redistribuirse.</div>
            </div>
        </div>
        @if(\App\Exports\DotacionNominaDocentesExport::canExport($activeRole ?? auth()->user()?->activeRoleName()))
            <a class="btn btn-outline-primary rounded-pill d-inline-flex align-items-center gap-2" href="{{ route('admin.dotacion-establecimiento.sobredotacion.pdf', [$establecimiento, 'anio' => $anio]) }}" aria-label="Descargar detalle completo de sobredotación en PDF por bloques, año {{ $anio }}, RBD {{ $establecimiento->rbd }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>Descargar detalle PDF</a>
        @endif
    </div>
    <div class="card-body">
        <p class="small text-muted">Los contratos con Fuero maternal u Horas gremiales quedan protegidos en su totalidad y se excluyen de las nóminas de posible reducción y del universo sujeto a revisión. Las horas no necesarias siguen fuera del contrato contabilizado.</p>

        <div class="alert {{ $resultadoEstructural['class'] }} border-0 rounded-4">
            <div class="fw-bold mb-1">{{ $resultadoEstructural['label'] }}</div>
            <div class="fs-4 fw-bold">{{ $resultadoEstructural['value'] }}</div>
        </div>

            <div class="row g-3">
                <div class="col-xl-3 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Docentes analizados</div><div class="h4 fw-bold mb-0">{{ number_format((int) ($sobredotacionResumen['docentes_analizados'] ?? 0), 0, ',', '.') }}</div><div class="small text-muted">Con contrato Aula o asignación</div></div></div>
                <div class="col-xl-3 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Contrato Aula</div><div class="h4 fw-bold mb-0">{{ $fmt($sobredotacionResumen['horas_dotacion_total'] ?? 0) }}</div><div class="small text-muted">Contrato individualizado</div></div></div>
                <div class="col-xl-3 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-success-subtle h-100"><div class="small text-muted">Asignaciones protegidas</div><div class="h4 fw-bold text-success mb-0">{{ $fmt($sobredotacionResumen['horas_asignadas_protegidas'] ?? 0) }}</div><div class="small text-muted">Plan, colaboración y normativa</div></div></div>
                <div class="col-xl-3 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-warning-subtle h-100"><div class="small text-muted">Declaradas docentes / requeridas</div><div class="h4 fw-bold text-warning-emphasis mb-0">{{ $fmt($declaradasAsignadas) }} / {{ $fmt($sobredotacionResumen['horas_declaradas_requeridas'] ?? $formula['bloque_declarado'] ?? 0) }}</div><div class="small text-muted">Pendientes de cobertura docente: {{ $fmt($sobredotacionResumen['horas_declaradas_pendientes'] ?? 0) }}</div></div></div>
                <div class="col-xl-3 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-danger-subtle h-100"><div class="small text-muted">Contrato sin asignación registrada</div><div class="h4 fw-bold text-danger mb-0">{{ $fmt($sobredotacionResumen['horas_sobredotacion_total'] ?? 0) }}</div><div class="small text-muted">Horas contractuales vacantes</div></div></div>
                <div class="col-xl-3 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-primary-subtle h-100"><div class="small text-muted">Sin asignación Planta</div><div class="h4 fw-bold text-primary mb-0">{{ $fmt($sobredotacionResumen['horas_sobredotacion_planta'] ?? 0) }}</div><div class="small text-muted">Horas titulares</div></div></div>
                <div class="col-xl-3 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-info-subtle h-100"><div class="small text-muted">Sin asignación Contrata</div><div class="h4 fw-bold text-info mb-0">{{ $fmt($sobredotacionResumen['horas_sobredotacion_contrata'] ?? 0) }}</div><div class="small text-muted">Horas a contrata</div></div></div>
                <div class="col-xl-3 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-secondary-subtle h-100"><div class="small text-muted">Universo sujeto a revisión</div><div class="h4 fw-bold text-secondary mb-0">{{ $fmt($sobredotacionResumen['horas_universo_revision'] ?? $sobredotacionResumen['horas_potencial_ajuste'] ?? 0) }}</div><div class="small text-muted">Sin asignación + declaradas asignadas</div></div></div>
            </div>
    </div>
</div>

@include('admin.dotacion-establecimiento.partials._conciliacion_general')

@if ($contratosProtegidos->isNotEmpty())
    <section class="card dotacion-section mb-4" aria-labelledby="contratos-protegidos-titulo">
        <div class="dotacion-section-header">
            <h2 id="contratos-protegidos-titulo" class="h5 fw-bold mb-1">Contratos protegidos por situación docente</h2>
            <p class="small text-muted mb-0">Nómina informativa del establecimiento, excluida de las propuestas de reducción. Incluye las horas originales completas, aunque parte o todas estén clasificadas como no necesarias.</p>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light"><tr><th scope="col">Docente</th><th scope="col">Situación</th><th scope="col" class="text-end">Contrato original protegido</th><th scope="col" class="text-end">Horas necesarias contabilizadas</th></tr></thead>
                <tbody>
                    @foreach ($contratosProtegidos as $protegido)
                        <tr><th scope="row" class="fw-normal"><div class="fw-semibold">{{ $protegido['nombre'] }}</div><div class="small text-muted">{{ $protegido['rut'] }}</div></th><td>{{ $protegido['motivo_proteccion'] }}</td><td class="text-end fw-bold">{{ $fmt($protegido['contrato_original']) }}</td><td class="text-end">{{ $fmt($protegido['contrato_considerado']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-body small text-muted">En la categoría consultada, {{ $fmt($sobredotacionResumen['horas_sobredotacion_protegida'] ?? 0) }} h de saldo protegido quedan fuera de revisión. También se excluyen {{ $fmt($sobredotacionResumen['horas_declaradas_protegidas'] ?? 0) }} h de funciones declaradas, manteniendo su cobertura registrada.</div>
    </section>
@endif

    <div class="alert alert-info border-0 rounded-4 small">
        <i class="bi bi-info-circle"></i>
        <strong>Cálculo individual:</strong> las funciones directivas, técnico-pedagógicas y planes normativos se imputan directamente al docente que los tiene asignados, junto con contrato plan y trabajo colaborativo PIE. Las horas declaradas también reducen el saldo sin asignación, pero se informan separadamente como posibles ajustes. En contratos mixtos, las asignaciones cubren primero Planta y luego Contrata.
    </div>

    @if ((float) ($sobredotacionResumen['horas_sobreasignadas'] ?? 0) > 0.01)
        <div class="alert alert-warning border-0 rounded-4 small">
            <i class="bi bi-exclamation-triangle"></i> Existen {{ $fmt($sobredotacionResumen['horas_sobreasignadas']) }} hora(s) asignadas por sobre el contrato Aula de sus docentes. Se informan en la tabla para revisión y no generan horas contractuales adicionales.
        </div>
    @endif

    <div data-dotacion-revision="sobredotacion">
    @include('admin.dotacion-establecimiento.partials._revision_filtros', ['revisionId' => 'revision-sobredotacion', 'revisionTitulo' => 'Revisar saldos y funciones declaradas'])
    @include('admin.dotacion-establecimiento.partials._sobredotacion_justificaciones_sin_saldo')
    @include('admin.dotacion-establecimiento.partials._revision_sobrecargas')
    <div class="card dotacion-section mb-4">
        <div class="dotacion-section-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="dotacion-eyebrow">Horas contractuales vacantes</div>
                <h2 class="h5 fw-bold mb-1">Contrato sin asignación registrada</h2>
                <div class="text-muted small">Saldos contractuales por bloque, descontando las asignaciones registradas y las horas reservadas para otras funciones. Los contratos protegidos quedan fuera de esta nómina.</div>
                <div class="text-muted small mt-1">En Parvularia, la fracción inferior a 1 h que completa el contrato al redondear hacia arriba se netea y no figura como vacante.</div>
            </div>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="badge rounded-pill text-bg-danger">{{ collect($vacantesPorBloque)->sum(fn ($bloque) => collect($bloque['items'] ?? [])->count()) }} saldo(s)</span>
                @if(\App\Exports\DotacionNominaDocentesExport::canExport($activeRole ?? auth()->user()?->activeRoleName()))
                    <a class="btn btn-outline-primary rounded-pill d-inline-flex align-items-center gap-2" href="{{ route('admin.dotacion-establecimiento.sobredotacion.export', [$establecimiento, 'anio' => $anio]) }}" aria-label="Exportar nómina de sobredotación por bloque y prelación, año {{ $anio }}, RBD {{ $establecimiento->rbd }}"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i>Exportar sobredotación (Excel)</a>
                    <a class="btn btn-outline-primary rounded-pill d-inline-flex align-items-center gap-2" href="{{ route('admin.dotacion-establecimiento.sobredotacion.nomina.pdf', [$establecimiento, 'anio' => $anio]) }}" aria-label="Exportar horas contractuales vacantes con justificaciones en PDF México Oficio vertical, año {{ $anio }}, RBD {{ $establecimiento->rbd }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>Exportar sobredotación (PDF)</a>
                @endif
            </div>
        </div>
        @if (session('success'))
            <div class="alert alert-success rounded-4 mx-3 mt-3 mb-0" role="status"><i class="bi bi-check-circle me-1"></i>{{ session('success') }}</div>
        @endif
        @if (! ($justificacionesSobredotacionTableReady ?? false))
            <div class="alert alert-warning rounded-4 mx-3 mt-3 mb-0" role="alert">El registro de justificaciones estará disponible después de ejecutar la migración de esta actualización.</div>
        @else
            <div class="px-3 py-2 small text-muted">Registre la decisión y el fundamento para el saldo de horas titulares o a contrata. Seleccione <strong>Destinación</strong> para proponer el traslado a otro establecimiento. Si el saldo cambia, actualice la justificación.</div>
            @if (! ($destinoJustificacionDisponible ?? false) && ($canManageJustificacionesSobredotacion ?? false))
                <div class="alert alert-warning rounded-4 mx-3 mt-2 mb-3" role="alert">La opción Destinación estará disponible al aplicar las migraciones de esta actualización.</div>
            @endif
            @if(! ($ensenanzaJustificacionDisponible ?? false))
                <div class="alert alert-warning rounded-4 mx-3 mt-2 mb-3" role="alert">Para guardar nivel y áreas de enseñanza, aplique la migración de esta actualización. Las justificaciones existentes permanecen disponibles para consulta.</div>
            @endif
        @endif
        @foreach (['plan_estudio' => 'Plan de estudio', 'parvularia' => 'Educación Parvularia', 'pie' => 'PIE'] as $claveBloque => $tituloBloque)
            @php
                $bloqueVacante = $vacantesPorBloque[$claveBloque] ?? [];
            @endphp
            <section class="border-top" aria-labelledby="vacantes-{{ $claveBloque }}" data-revision-group>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 px-3 py-3 bg-light">
                    <div><h3 id="vacantes-{{ $claveBloque }}" class="h6 fw-bold mb-0">{{ $tituloBloque }}</h3><div class="small text-muted">{{ collect($bloqueVacante['items'] ?? [])->count() }} docente(s) con saldo libre</div></div>
                    <span class="badge rounded-pill text-bg-danger">{{ $fmt($bloqueVacante['horas_total'] ?? 0) }} h sin asignación</span>
                </div>
                <div class="table-responsive">
                    <table class="table dotacion-vacantes-table align-middle mb-0">
                        <thead class="table-light"><tr><th scope="col">RUT</th><th scope="col">Docente</th><th scope="col">Grupo de prelación</th><th scope="col">Tramo</th><th scope="col">Fecha de antigüedad</th><th scope="col">Función</th><th scope="col" class="text-end">Contrato del bloque</th><th scope="col" class="text-end">Sin asignación</th><th scope="col" class="text-end">Planta</th><th scope="col" class="text-end">Contrata</th><th scope="col">Justificación</th></tr></thead>
                        <tbody>
                            @forelse (($bloqueVacante['items'] ?? collect()) as $docente)
                                @php
                                    $rutNormalizado = \App\Support\DotacionEstablecimientoCalculator::normalizeRut($docente['rut']);
                                    $antecedentesPrelacion = $antecedentesVacantesPorRut->get($rutNormalizado, []);
                                    $idJustificacion = 'justificacion-'.$claveBloque.'-'.$rutNormalizado;
                                    $tiposHoras = [
                                        'titular' => ['horas' => (float) $docente['horas_sobredotacion_planta'], 'titulo' => 'Horas titulares', 'ajuste' => 'Supresión de horas titulares'],
                                        'contrata' => ['horas' => (float) $docente['horas_sobredotacion_contrata'], 'titulo' => 'Horas a contrata', 'ajuste' => 'No renovación de horas a contrata'],
                                    ];
                                    $registrosCalidad = collect(array_keys($tiposHoras))->mapWithKeys(fn ($calidad) => [
                                        $calidad => $justificacionesSobredotacion->get(\App\Models\DotacionSobredotacionJustificacion::clave($claveBloque, $docente['rut'], $calidad)),
                                    ]);
                                    $pendientes = collect($tiposHoras)->filter(function ($tipo, $calidad) use ($registrosCalidad) {
                                        if ($tipo['horas'] <= 0.01) return false;
                                        $registro = $registrosCalidad->get($calidad);
                                        return ! $registro || ! $registro->vigentePara($tipo['horas']);
                                    })->count();
                                    $mostrarErrores = $errors->any() && (int) old('anio') === (int) $anio
                                        && old('bloque') === $claveBloque && \App\Support\DotacionEstablecimientoCalculator::normalizeRut(old('docente_rut')) === $rutNormalizado;
                                @endphp
                                <tr data-revision-row="{{ sha1($claveBloque.$rutNormalizado) }}" data-revision-search="{{ $docente['nombre'] }} {{ $docente['rut'] }} {{ $docente['funcion'] }} {{ $antecedentesPrelacion['titulo'] ?? '' }}" data-revision-block="{{ $claveBloque }}" data-revision-state="saldo {{ $pendientes && ($justificacionesSobredotacionTableReady ?? false) ? 'justificacion' : '' }}" data-revision-error="{{ $mostrarErrores && $errors->any() ? '1' : '0' }}">
                                    <td data-label="RUT" class="text-nowrap fw-semibold">{{ $docente['rut'] }}</td>
                                    <td data-label="Docente"><div class="fw-bold">{{ $docente['nombre'] }}</div><div class="small text-muted">{{ $docente['tipo_contrato'] }}</div>@if ($antecedentesPrelacion['no_renovacion_activa'] ?? false)<span class="badge rounded-pill text-bg-warning mt-1">No renovación registrada</span><div class="small text-muted mt-1">La justificación del reemplazo es independiente de la justificación de estas horas.</div>@endif</td>
                                    <td data-label="Grupo de prelación">{{ $antecedentesPrelacion['prioridad_2027_label'] ?? 'Sin información' }}</td>
                                    <td data-label="Tramo">{{ ($antecedentesPrelacion['tramo'] ?? null) ?: 'Sin tramo' }}</td>
                                    <td data-label="Fecha de antigüedad" class="text-nowrap">{{ $fechaAntiguedadVacante($antecedentesPrelacion['fecha_antiguedad'] ?? null) }}</td>
                                    <td data-label="Función"><div>{{ $docente['funcion'] }}</div><div class="small text-muted text-break">{{ ($antecedentesPrelacion['titulo'] ?? null) ?: 'Sin título declarado' }}</div></td>
                                    <td data-label="Contrato del bloque" class="text-end fw-semibold">{{ $fmt($docente['horas_contrato_categoria']) }}</td>
                                    <td data-label="Sin asignación" class="text-end text-danger fw-bold">{{ $fmt($docente['horas_sobredotacion_total']) }}</td>
                                    <td data-label="Planta" class="text-end text-primary fw-semibold">{{ $fmt($docente['horas_sobredotacion_planta']) }}</td>
                                    <td data-label="Contrata" class="text-end text-info fw-semibold">{{ $fmt($docente['horas_sobredotacion_contrata']) }}</td>
                                    <td data-label="Justificación" class="text-nowrap">
                                        <a class="btn btn-sm btn-outline-secondary rounded-pill mb-1" data-dotacion-contexto-salida href="{{ route('admin.dotacion-establecimiento.show', [$establecimiento, 'anio' => $anio, 'tab' => 'docentes', 'revision_docentes_q' => $docente['rut']]) }}" aria-label="Ver contrato de {{ $docente['nombre'] }}">Ver contrato</a>
                                        @if (($justificacionesSobredotacionTableReady ?? false))
                                            <span class="badge rounded-pill {{ $pendientes ? 'text-bg-warning' : 'text-bg-success' }}">{{ $pendientes ? $pendientes.' pendiente(s)' : 'Completa' }}</span>
                                            @if ($registrosCalidad->contains(fn ($registro) => $registro?->esDestinacion()))
                                                <span class="badge rounded-pill text-bg-info">Destinación</span>
                                            @endif
                                            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill ms-1" data-bs-toggle="collapse" data-bs-target="#{{ $idJustificacion }}" aria-expanded="{{ $mostrarErrores ? 'true' : 'false' }}" aria-controls="{{ $idJustificacion }}">{{ ($canManageJustificacionesSobredotacion ?? false) ? 'Justificar' : 'Ver motivos' }}</button>
                                        @else
                                            <span class="badge rounded-pill text-bg-secondary">No disponible</span>
                                        @endif
                                    </td>
                                </tr>
                                @if (($justificacionesSobredotacionTableReady ?? false))
                                    <tr data-revision-related="{{ sha1($claveBloque.$rutNormalizado) }}"><td colspan="11" class="p-0 border-0">
                                        <div id="{{ $idJustificacion }}" class="collapse {{ $mostrarErrores ? 'show' : '' }}">
                                            <div class="p-3 bg-light border-top border-bottom">
                                                <div class="row g-3">
                                                    @foreach ($tiposHoras as $calidad => $tipo)
                                                        @if ($tipo['horas'] > 0.01)
                                                            @php
                                                                $registro = $registrosCalidad->get($calidad);
                                                                $vigente = $registro?->vigentePara($tipo['horas']) ?? false;
                                                                $idCampo = $idJustificacion.'-'.$calidad;
                                                                $esFormularioActivo = $mostrarErrores && old('tipo_horas') === $calidad;
                                                            @endphp
                                                            <div class="col-lg-6">
                                                                <div class="card h-100 border rounded-4 shadow-sm">
                                                                    <div class="card-body">
                                                                        <div class="d-flex justify-content-between gap-2 align-items-start mb-2">
                                                                            <div><h4 class="h6 fw-bold mb-1">{{ $tipo['titulo'] }}</h4><div class="small text-muted">{{ $fmt($tipo['horas']) }} h sin asignación · {{ $tituloBloque }}</div></div>
                                                                            <span class="badge rounded-pill {{ $vigente ? 'text-bg-success' : 'text-bg-warning' }}">{{ $vigente ? 'Registrada' : ($registro ? 'Actualizar' : 'Pendiente') }}</span>
                                                                        </div>
                                                                        @if ($registro?->esDestinacion())
                                                                            <span class="badge rounded-pill text-bg-info mb-2">Destinación</span>
                                                                            @forelse ($registro->destinosPropuestos() as $propuesta)
                                                                                <div class="small text-break mb-1">{{ $propuesta['nombre'] }}@if ($propuesta['horas'] !== null) · {{ $fmt($propuesta['horas']) }} h @endif</div>
                                                                            @empty
                                                                                <p class="small mb-2">Destino por definir</p>
                                                                            @endforelse
                                                                        @elseif ($registro && ! ($canManageJustificacionesSobredotacion ?? false))
                                                                            <p class="small mb-2">{{ $tipo['ajuste'] }}</p>
                                                                        @endif
                                                                        @if ($registro && ! $vigente)
                                                                            <div class="small text-warning-emphasis mb-2">La justificación anterior correspondía a {{ $fmt($registro->horas_detectadas) }} h. Revísela para el saldo actual.</div>
                                                                        @endif
                                                                        @if (($canManageJustificacionesSobredotacion ?? false))
                                                                            <form method="POST" action="{{ route('admin.dotacion-establecimiento.sobredotacion.justificaciones.store', $establecimiento) }}">
                                                                                @csrf
                                                                                <input type="hidden" name="anio" value="{{ $anio }}">
                                                                                <input type="hidden" name="bloque" value="{{ $claveBloque }}">
                                                                                <input type="hidden" name="tipo_horas" value="{{ $calidad }}">
                                                                                <input type="hidden" name="docente_rut" value="{{ $docente['rut'] }}">
                                                                                @if ($decisionJustificacionDisponible ?? false)
                                                                                    @php
                                                                                        $decision = $registro?->getAttribute('decision') ?? \App\Models\DotacionSobredotacionJustificacion::AJUSTE;
                                                                                        $decision = $esFormularioActivo ? old('decision', $decision) : $decision;
                                                                                        $errorDecision = $esFormularioActivo && $errors->has('decision');
                                                                                        $destinoSeleccionado = $esFormularioActivo ? old('destino_id') : $registro?->getAttribute('destino_id');
                                                                                        $errorDestino = $esFormularioActivo && $errors->has('destino_id');
                                                                                    @endphp
                                                                                    <div class="slep-listing mb-3" data-slep-listing>
                                                                                        <div>
                                                                                            <label class="form-label fw-semibold" for="{{ $idCampo }}-decision">Decisión para estas horas <span class="text-danger" aria-hidden="true">*</span></label>
                                                                                            <select class="form-select {{ $errorDecision ? 'is-invalid' : '' }}" id="{{ $idCampo }}-decision" name="decision" @unless($variosDestinosJustificacion ?? false) data-slep-area @endunless required
                                                                                                    @if ($errorDecision) aria-invalid="true" aria-describedby="{{ $idCampo }}-decision-error" @endif>
                                                                                                <option value="{{ \App\Models\DotacionSobredotacionJustificacion::AJUSTE }}" @selected($decision === \App\Models\DotacionSobredotacionJustificacion::AJUSTE)>{{ $tipo['ajuste'] }}</option>
                                                                                                <option value="{{ \App\Models\DotacionSobredotacionJustificacion::DESTINACION }}" @selected($decision === \App\Models\DotacionSobredotacionJustificacion::DESTINACION) @disabled(! ($destinoJustificacionDisponible ?? false)) data-destino="1">Destinación</option>
                                                                                            </select>
                                                                                            @if ($errorDecision)
                                                                                                <div class="invalid-feedback" id="{{ $idCampo }}-decision-error">{{ $errors->first('decision') }}</div>
                                                                                            @endif
                                                                                        </div>
                                                                                        @if ($variosDestinosJustificacion ?? false)
                                                                                            @include('admin.dotacion-establecimiento.partials._justificacion-destinos')
                                                                                        @elseif ($destinoJustificacionDisponible ?? false)
                                                                                            <div class="mt-3" data-slep-conditional="destino">
                                                                                                <label class="form-label fw-semibold" for="{{ $idCampo }}-destino">Establecimiento de destino</label>
                                                                                                <select class="form-select {{ $errorDestino ? 'is-invalid' : '' }}" id="{{ $idCampo }}-destino" name="destino_id" data-slep-select="search" data-slep-dropdown-parent="body"
                                                                                                        aria-describedby="{{ $idCampo }}-destino-ayuda{{ $errorDestino ? ' '.$idCampo.'-destino-error' : '' }}" @if ($errorDestino) aria-invalid="true" @endif>
                                                                                                    <option value="">Seleccione un establecimiento</option>
                                                                                                    @foreach ($destinosJustificacion ?? [] as $destino)
                                                                                                        <option value="{{ $destino->id }}" @selected($destino->id == $destinoSeleccionado)>{{ $destino->rbd }} · {{ $destino->nombre_establecimiento }}@if ($destino->comuna) · {{ $destino->comuna }}@endif</option>
                                                                                                    @endforeach
                                                                                                </select>
                                                                                                <p class="form-text mb-0" id="{{ $idCampo }}-destino-ayuda">Obligatorio al elegir Destinación. El cupo se asigna en Docentes a disposición.</p>
                                                                                                @if ($errorDestino)
                                                                                                    <div class="invalid-feedback" id="{{ $idCampo }}-destino-error">{{ $errors->first('destino_id') }}</div>
                                                                                                @endif
                                                                                            </div>
                                                                                        @endif
                                                                                    </div>
                                                                                @endif
                                                                                @include('admin.dotacion-establecimiento.partials._sobredotacion_ensenanza_form')
                                                                                <label class="form-label fw-semibold" for="{{ $idCampo }}">Fundamento <span class="text-danger">*</span></label>
                                                                                <textarea class="form-control rounded-3 {{ $esFormularioActivo && $errors->any() ? 'is-invalid' : '' }}" id="{{ $idCampo }}" name="justificacion" rows="3" minlength="10" maxlength="3000" required>{{ $esFormularioActivo ? old('justificacion') : $registro?->justificacion }}</textarea>
                                                                                @if ($esFormularioActivo && $errors->any())
                                                                                    <div class="invalid-feedback d-block">{{ $errors->first() }}</div>
                                                                                @endif
                                                                                <div class="d-flex justify-content-between align-items-center gap-2 mt-2">
                                                                                    <span class="small text-muted">{{ $registro?->updated_at?->format('d-m-Y H:i') }}</span>
                                                                                    <button type="submit" class="btn btn-primary rounded-pill px-3" @disabled(! ($ensenanzaJustificacionDisponible ?? false) || collect($areasDocentesJustificacion ?? [])->isEmpty())><i class="bi bi-check-circle me-1"></i>Guardar</button>
                                                                                </div>
                                                                            </form>
                                                                            @include('admin.dotacion-establecimiento.partials._sobredotacion_eliminar_justificacion')
                                                                        @else
                                                                            <p class="mb-0 text-break">{{ $registro?->justificacion ?? 'El establecimiento aún no registra el fundamento.' }}</p>
                                                                            @include('admin.dotacion-establecimiento.partials._sobredotacion_ensenanza_detalle')
                                                                            @if ($registro)<div class="small text-muted mt-2">Actualizada: {{ $registro->updated_at?->format('d-m-Y H:i') }}</div>@endif
                                                                        @endif
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        @endif
                                                    @endforeach
                                                </div>
                                            </div>
                                        </div>
                                    </td></tr>
                                @endif
                            @empty
                                <tr><td colspan="11" class="text-center text-muted py-4">No hay horas contractuales sin asignación en este bloque.</td></tr>
                            @endforelse
                        </tbody>
                        @if (collect($bloqueVacante['items'] ?? [])->isNotEmpty())
                            <tfoot class="table-light fw-bold"><tr><td colspan="7">Total {{ $tituloBloque }}</td><td data-label="Sin asignación" class="text-end text-danger">{{ $fmt($bloqueVacante['horas_total']) }}</td><td data-label="Planta" class="text-end text-primary">{{ $fmt($bloqueVacante['horas_planta']) }}</td><td data-label="Contrata" class="text-end text-info">{{ $fmt($bloqueVacante['horas_contrata']) }}</td><td></td></tr></tfoot>
                        @endif
                    </table>
                </div>
            </section>
        @endforeach
    </div>

    <div class="card dotacion-section" data-revision-group>
        <div class="dotacion-section-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="dotacion-eyebrow">Funciones no normativas asignadas</div>
                <h2 class="h5 fw-bold mb-1">Funciones declaradas asignadas a docentes (revisables)</h2>
                <div class="text-muted small">Son horas del bloque declarado que actualmente tienen asignación. No forman parte de la sobredotación sin asignación, pero pueden revisarse. Abre cada docente para conocer las funciones que componen sus horas.</div>
            </div>
            <span class="badge rounded-pill text-bg-warning">{{ $ajusteItems->count() }} docente(s)</span>
        </div>
        <div class="card-body border-bottom">
            <div class="row g-3">
                <div class="col-xl-3 col-md-6"><div class="p-3 rounded-4 bg-warning-subtle h-100"><div class="small text-muted">Docentes asignadas / requeridas</div><div class="h4 fw-bold text-warning-emphasis mb-0">{{ $fmt($declaradasAsignadas) }} / {{ $fmt($sobredotacionResumen['horas_declaradas_requeridas'] ?? $formula['bloque_declarado'] ?? 0) }}</div><div class="small text-muted">Pendientes de cobertura docente: {{ $fmt($sobredotacionResumen['horas_declaradas_pendientes'] ?? 0) }}</div></div></div>
                <div class="col-xl-3 col-md-6"><div class="p-3 rounded-4 bg-primary-subtle h-100"><div class="small text-muted">Horas titulares</div><div class="h4 fw-bold text-primary mb-0">{{ $fmt($sobredotacionResumen['horas_declaradas_titulares'] ?? 0) }}</div><div class="small text-muted">Imputadas a contrato Planta</div></div></div>
                <div class="col-xl-3 col-md-6"><div class="p-3 rounded-4 bg-info-subtle h-100"><div class="small text-muted">Horas Contrata</div><div class="h4 fw-bold text-info mb-0">{{ $fmt($sobredotacionResumen['horas_declaradas_contrata'] ?? 0) }}</div><div class="small text-muted">Imputadas a contrato Contrata</div></div></div>
                <div class="col-xl-3 col-md-6"><div class="p-3 rounded-4 bg-danger-subtle h-100"><div class="small text-muted">Sin cobertura contractual</div><div class="h4 fw-bold text-danger mb-0">{{ $fmt($sobredotacionResumen['horas_declaradas_sin_cobertura'] ?? 0) }}</div><div class="small text-muted">Declaradas sobre el contrato disponible</div></div></div>
            </div>
            <div class="small text-muted mt-3"><i class="bi bi-info-circle"></i> Para clasificar las horas declaradas se imputan primero las asignaciones protegidas y se conserva primero el contrato Titular/Planta; luego se utiliza Contrata.</div>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light"><tr><th><span class="visually-hidden">Detalle</span></th><th>Docente</th><th>Función</th><th class="text-end">Contrato Aula</th><th class="text-end">Protegidas</th><th class="text-end">Declaradas asignadas</th><th class="text-end">Titulares</th><th class="text-end">Contrata</th><th class="text-end">Sin cobertura</th><th class="text-end">Sin asignación</th><th class="text-end">Sobreasignadas</th></tr></thead>
                <tbody>
                    @forelse ($ajusteItems as $docente)
                        @php($detalleId = 'detalle-ajuste-docente-'.$loop->index)
                        <tr data-revision-row="{{ sha1('ajuste'.$docente['rut']) }}" data-revision-search="{{ $docente['nombre'] }} {{ $docente['rut'] }} {{ $docente['funcion'] }} {{ data_get($docentesRevisionPorRut->get($docente['rut']), 'titulo', '') }}" data-revision-block="plan_estudio" data-revision-state="ajuste {{ $docente['horas_sobredotacion_total'] > 0.01 ? 'saldo' : '' }} {{ $docente['horas_sobreasignadas'] > 0.01 ? 'sobrecarga' : '' }}">
                            <td><button type="button" class="btn btn-sm btn-outline-secondary rounded-circle" data-bs-toggle="collapse" data-bs-target="#{{ $detalleId }}" aria-expanded="false" aria-controls="{{ $detalleId }}" title="Ver desglose de horas"><i class="bi bi-chevron-down"></i><span class="visually-hidden">Ver detalle de {{ $docente['nombre'] }}</span></button></td>
                            <td><div class="fw-bold">{{ $docente['nombre'] }}</div><div class="small text-muted">{{ $docente['rut'] }} · {{ $docente['tipo_contrato'] }}</div></td>
                            <td>{{ $docente['funcion'] }}</td>
                            <td class="text-end fw-semibold">{{ $fmt($docente['horas_contrato_categoria']) }}</td>
                            <td class="text-end text-success">{{ $fmt($docente['horas_asignadas_protegidas']) }}</td>
                            <td class="text-end text-warning-emphasis fw-bold">{{ $fmt($docente['horas_declaradas_ajustables']) }}</td>
                            <td class="text-end text-primary fw-semibold">{{ $fmt($docente['horas_declaradas_titulares']) }}</td>
                            <td class="text-end text-info fw-semibold">{{ $fmt($docente['horas_declaradas_contrata']) }}</td>
                            <td class="text-end {{ $docente['horas_declaradas_sin_cobertura'] > 0 ? 'text-danger fw-bold' : 'text-muted' }}">{{ $fmt($docente['horas_declaradas_sin_cobertura']) }}</td>
                            <td class="text-end text-danger">{{ $fmt($docente['horas_sobredotacion_total']) }}</td>
                            <td class="text-end {{ $docente['horas_sobreasignadas'] > 0 ? 'text-danger fw-bold' : 'text-muted' }}">{{ $fmt($docente['horas_sobreasignadas']) }}</td>
                        </tr>
                        <tr data-revision-related="{{ sha1('ajuste'.$docente['rut']) }}">
                            <td colspan="11" class="p-0 border-0">
                                <div class="collapse" id="{{ $detalleId }}">
                                    <div class="p-3 bg-light border-top border-bottom">
                                        <div class="fw-semibold mb-2"><i class="bi bi-list-ul"></i> Desglose de horas de posible ajuste</div>
                                        <div class="table-responsive rounded-3 border bg-white">
                                            <table class="table table-sm align-middle mb-0">
                                                <thead class="table-light"><tr><th>Tipo</th><th>Función o actividad</th><th>Subtipo</th><th>Subvención</th><th class="text-end">Horas</th></tr></thead>
                                                <tbody>
                                                    @forelse (($docente['horas_declaradas_detalle'] ?? []) as $detalle)
                                                        <tr><td><span class="badge text-bg-light border">{{ $detalle['tipo_label'] }}</span></td><td class="fw-semibold">{{ $detalle['nombre'] }}</td><td>{{ $detalle['subtipo_label'] ?: '—' }}</td><td>{{ $detalle['subvencion'] ?: '—' }}</td><td class="text-end fw-bold text-warning-emphasis">{{ $fmt($detalle['horas']) }}</td></tr>
                                                    @empty
                                                        <tr><td colspan="5" class="text-center text-muted py-3">No existe un desglose individual disponible para estas horas declaradas.</td></tr>
                                                    @endforelse
                                                </tbody>
                                                <tfoot class="table-light fw-bold"><tr><td colspan="4">Total docente</td><td class="text-end text-warning-emphasis">{{ $fmt($docente['horas_declaradas_ajustables']) }}</td></tr></tfoot>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="11" class="text-center text-muted py-5">No existen horas declaradas asignadas susceptibles de ajuste.</td></tr>
                    @endforelse
                </tbody>
                @if ($ajusteItems->isNotEmpty())
                    <tfoot class="table-light fw-bold"><tr><td colspan="5">Total horas declaradas de posible ajuste</td><td class="text-end text-warning-emphasis">{{ $fmt($sobredotacionResumen['horas_declaradas_ajustables'] ?? 0) }}</td><td class="text-end text-primary">{{ $fmt($sobredotacionResumen['horas_declaradas_titulares'] ?? 0) }}</td><td class="text-end text-info">{{ $fmt($sobredotacionResumen['horas_declaradas_contrata'] ?? 0) }}</td><td class="text-end text-danger">{{ $fmt($sobredotacionResumen['horas_declaradas_sin_cobertura'] ?? 0) }}</td><td colspan="2"></td></tr></tfoot>
                @endif
            </table>
        </div>
    </div>
    </div>
