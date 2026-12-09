@php
    $errors = $errors ?? new \Illuminate\Support\ViewErrorBag;
    $fmt = fn ($value) => \App\Support\DotacionEstablecimientoCalculator::formatHoras($value);
    $cuposNomina = collect($docentesVirtualesPorCupo ?? data_get($asignacion ?? [], 'docentes', []))
        ->filter(fn (array $docente) => isset($docente['cupo_contrata_id']))->unique('cupo_contrata_id');
    $docentes = $docentes->concat($cuposNomina)->unique(fn (array $docente) =>
        \App\Support\DotacionEstablecimientoCalculator::normalizeRut($docente['rut_normalizado'] ?? $docente['rut']))->values();
    $totalCuposNomina = $docentes->filter(fn (array $docente) => isset($docente['cupo_contrata_id']))->count();
    $totalContratoBase = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_contrato_base'] ?? $docente['horas_contrato'] ?? 0));
    $totalExcluidas = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_excluidas'] ?? 0));
    $totalContrato = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_contrato'] ?? 0));
    $totalAula = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_aula'] ?? 0));
    $totalAula6535 = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_aula_65_35'] ?? 0));
    $totalAula6040 = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_aula_60_40'] ?? 0));
    $totalContrato6535 = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_contrato_65_35'] ?? 0));
    $totalContrato6040 = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_contrato_60_40'] ?? 0));
    $totalContratoEspecial = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_contrato_especial'] ?? 0));
    $totalFunciones = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_funciones_total'] ?? 0));
    $totalAsignadas = (float) $docentes->sum(fn ($docente) => (float) ($docente['horas_asignadas_total'] ?? 0));
    $totalRedondeoParvularia = round((float) $docentes->sum(fn ($docente) => (float) ($docente['redondeo_parvularia'] ?? 0)), 2);
    $totalAsignadasVisibles = round($totalAsignadas + $totalRedondeoParvularia, 2);
    $totalReservadas = (float) $docentes->sum('horas_reservadas_no_normativas');
    $totalDiferencia = round($totalContrato - $totalAsignadasVisibles, 2);
    $mostrarEspecial = $totalContratoEspecial > 0.01;
    $proceso2027Docentes = $proceso2027 ?? ['aplica' => false];
    $tableColspan = 9 + (($proceso2027Docentes['aplica'] ?? false) ? 1 : 0);
    $cuadraPorRedondeo = fn ($docente) => (float) ($docente['redondeo_parvularia'] ?? 0) > 0.01
        && ($docente['diferencia'] ?? null) !== null
        && abs((float) $docente['diferencia'] - (float) $docente['redondeo_parvularia']) <= 0.01;
    $countCuadra = $docentes->filter(fn ($docente) => ($docente['estado_cuadratura']['key'] ?? null) === 'cuadra'
        || $cuadraPorRedondeo($docente))->count();
    $countPendiente = $docentes->filter(fn ($docente) => ($docente['estado_cuadratura']['key'] ?? null) === 'pendiente_asignacion'
        && ! $cuadraPorRedondeo($docente))->count();
    $countFaltan = $docentes->filter(fn ($docente) => ($docente['estado_cuadratura']['key'] ?? null) === 'faltan_horas'
        && ((float) ($docente['diferencia'] ?? 0) - (float) ($docente['redondeo_parvularia'] ?? 0)) > 0.01)->count();
    $countSobrecarga = $docentes->filter(fn ($docente) => ($docente['estado_cuadratura']['key'] ?? null) === 'sobrecarga')->count();
    $countSinInfo = $docentes->filter(fn ($docente) => in_array(($docente['estado_cuadratura']['key'] ?? null), ['sin_declaracion', 'sin_horas_contrato'], true))->count();
    $vacanciasPorNoContinuidad = $vacanciasPorNoContinuidad ?? null;
    $horasVacantesPorNoContinuidad = (float) data_get($vacanciasPorNoContinuidad, 'horas_vacantes_por_cubrir', 0);
    $necesidadesAsignadas = collect(data_get($asignacion ?? [], 'necesidades', []))->flatMap(fn ($items) => collect($items))->keyBy('key');
@endphp

@include('admin.dotacion-establecimiento.partials._resumen_contractual_bloques')

@if ($vacanciasPorNoContinuidad && $horasVacantesPorNoContinuidad > 0.01)
    <div class="alert alert-warning border-warning-subtle mb-4" role="status">
        <div class="d-flex align-items-start gap-2">
            <i class="bi bi-person-dash fs-5"></i>
            <div>
                <div class="fw-bold">Vacancias por cubrir {{ $vacanciasPorNoContinuidad['anio_proyeccion'] }}</div>
                <div>{{ $fmt($horasVacantesPorNoContinuidad) }} horas necesarias corresponden a docentes que no continúan desde {{ $vacanciasPorNoContinuidad['anio_base'] }}. No se incluyen en la nómina de {{ $vacanciasPorNoContinuidad['anio_proyeccion'] }}.</div>
                @if (count($vacanciasPorNoContinuidad['reservas'] ?? []) > 0)
                    <div class="small mt-1">{{ collect($vacanciasPorNoContinuidad['reservas'])->map(fn ($reserva) => ($reserva['nombre'] ?? 'Docente').' · '.$fmt($reserva['horas_necesarias'] ?? 0).' h')->implode(' | ') }}</div>
                @endif
            </div>
        </div>
    </div>
@endif

<div class="card dotacion-section mb-4">
    <div class="dotacion-section-header">
        <div class="d-flex align-items-start gap-3">
            <span class="dotacion-icon" style="width:40px;height:40px;background:#0d6efd;"><i class="bi bi-person-workspace"></i></span>
            <div>
                <div class="dotacion-eyebrow">Base docente contractual</div>
                <h2 class="h5 fw-bold mb-1">Nómina de docentes y cupos por contratar</h2>
                <div class="text-muted small">La nómina considera los docentes vigentes del último mes y los cupos creados para el año consultado. Cada cupo suma sus horas de contrato al bloque definido desde su creación, aunque aún no tenga asignaciones. Las situaciones docentes distribuyen el contrato original entre horas necesarias y no necesarias; sólo las necesarias suman al bloque contractual correspondiente. Proceso BIR conserva siempre el contrato completo durante el año seleccionado.</div>
            </div>
        </div>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Registros de la nómina</div><div class="h4 fw-bold mb-0">{{ $docentes->count() }}</div><div class="small text-muted">{{ $docentes->count() - $totalCuposNomina }} {{ $docentes->count() - $totalCuposNomina === 1 ? 'docente' : 'docentes' }} · {{ $totalCuposNomina }} {{ $totalCuposNomina === 1 ? 'cupo' : 'cupos' }}</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Contrato original</div><div class="h4 fw-bold mb-0">{{ $fmt($totalContratoBase) }}</div><div class="small text-muted">Horas registradas</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Horas no consideradas</div><div class="h4 fw-bold text-warning mb-0">{{ $fmt($totalExcluidas) }}</div><div class="small text-muted">Situaciones docentes</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Contrato considerado</div><div class="h4 fw-bold text-success mb-0">{{ $fmt($totalContrato) }}</div><div class="small text-muted">Base para el cálculo</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Aula asignada</div><div class="h4 fw-bold text-primary mb-0">{{ $fmt($totalAula) }}</div><div class="small text-muted">Valor real</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Contrato 65/35</div><div class="h4 fw-bold text-info mb-0">{{ $fmt($totalContrato6535) }}</div><div class="small text-muted">Calculado</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Contrato 60/40</div><div class="h4 fw-bold text-info mb-0">{{ $fmt($totalContrato6040) }}</div><div class="small text-muted">Calculado</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Diferencia</div>@if ($totalDiferencia > 0.01)<div class="h4 fw-bold text-warning mb-0">{{ $fmt($totalDiferencia) }}</div><div class="small text-muted">Pendiente asignación</div>@elseif ($totalDiferencia < -0.01)<div class="h4 fw-bold text-danger mb-0">{{ $fmt(abs($totalDiferencia)) }}</div><div class="small text-muted">Sobrecarga</div>@else<div class="h4 fw-bold text-success mb-0">0</div><div class="small text-muted">Cuadrado</div>@endif</div></div>
        </div>
        <div class="d-flex flex-wrap gap-1 mt-3">
            <span class="badge text-bg-success">Cuadra: {{ $countCuadra }}</span>
            <span class="badge text-bg-secondary">Pendiente: {{ $countPendiente }}</span>
            <span class="badge text-bg-info">Faltan: {{ $countFaltan }}</span>
            <span class="badge text-bg-danger">Sobrecarga: {{ $countSobrecarga }}</span>
            <span class="badge text-bg-warning">Sin info: {{ $countSinInfo }}</span>
        </div>
        @if ($proceso2027Docentes['aplica'] ?? false)
            <div class="alert alert-info small mt-3 mb-0"><i class="bi bi-sort-numeric-down" aria-hidden="true"></i> La nómina conserva la prelación 2027: fuero maternal u horas gremiales; No Regido Ley 20903, tanto titulares como a contrata; titulares Avanzado, Experto 1 y Experto 2; Titular Acceso, Inicial, Temprano; y las demás horas a contrata. Las horas de lactancia por sí solas no otorgan prioridad. El grupo No Regido y los grupos titulares se ordenan por antigüedad, con las fechas no informadas al final. Los filtros conservan ese orden.</div>
        @endif
    </div>
</div>

@once
    <script>
        (() => {
            const syncProcesoBir = (select) => {
                const form = select.closest('form');
                const fuero = form?.querySelector('[data-lactancia-fuero]');
                if (fuero) {
                    const esLactancia = select.value === 'horas_lactancia';
                    fuero.classList.toggle('d-none', !esLactancia);
                    const checkbox = fuero.querySelector('input[type="checkbox"]');
                    checkbox.disabled = !esLactancia;
                    if (!esLactancia) checkbox.checked = false;
                }
                const necesarias = form?.querySelector('[data-proceso-bir-necesarias]');
                const noNecesarias = form?.querySelector('[data-proceso-bir-no-necesarias]');

                if (!necesarias || !noNecesarias) {
                    return;
                }

                const esProcesoBir = select.value === 'proceso_bir';
                const traspaso = form?.querySelector('[data-proceso-bir-traspaso]');
                if (traspaso) {
                    traspaso.classList.toggle('d-none', !esProcesoBir);
                    const input = traspaso.querySelector('input[name="horas_traspaso_bir"]');
                    if (input) {
                        input.disabled = !esProcesoBir;
                        input.required = esProcesoBir;
                    }
                }
                if (esProcesoBir) {
                    necesarias.value = noNecesarias.max;
                    noNecesarias.value = '0';
                }

                necesarias.readOnly = esProcesoBir;
                noNecesarias.readOnly = esProcesoBir;
            };

            document.addEventListener('change', (event) => {
                if (event.target.matches('[data-proceso-bir-select]')) {
                    syncProcesoBir(event.target);
                }
            });

            document.querySelectorAll('[data-proceso-bir-select]').forEach(syncProcesoBir);
        })();
    </script>
@endonce

<div class="card dotacion-section mb-4">
    <div class="dotacion-section-header d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
            <div class="dotacion-eyebrow">Conversión consolidada</div>
            <h2 class="h5 fw-bold mb-1">Horas aula y contrato calculado</h2>
            <div class="text-muted small">Cada proporción se calcula sobre la suma de horas aula del docente, evitando redondear asignaturas individualmente. Las funciones se agregan como horas contrato directas.</div>
        </div>
        <span class="badge rounded-pill text-bg-primary">Asignación activa</span>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md"><div class="p-3 rounded-4 border h-100"><div class="small text-muted">Aula 65/35</div><div class="h5 fw-bold text-primary mb-0">{{ $fmt($totalAula6535) }}</div></div></div>
            <div class="col-md"><div class="p-3 rounded-4 border h-100"><div class="small text-muted">Contrato 65/35</div><div class="h5 fw-bold text-info mb-0">{{ $fmt($totalContrato6535) }}</div></div></div>
            <div class="col-md"><div class="p-3 rounded-4 border h-100"><div class="small text-muted">Aula 60/40</div><div class="h5 fw-bold text-primary mb-0">{{ $fmt($totalAula6040) }}</div></div></div>
            <div class="col-md"><div class="p-3 rounded-4 border h-100"><div class="small text-muted">Contrato 60/40</div><div class="h5 fw-bold text-info mb-0">{{ $fmt($totalContrato6040) }}</div></div></div>
            @if ($mostrarEspecial)
                <div class="col-md"><div class="p-3 rounded-4 border h-100"><div class="small text-muted">Contrato regla especial</div><div class="h5 fw-bold mb-0">{{ $fmt($totalContratoEspecial) }}</div></div></div>
            @endif
            <div class="col-md"><div class="p-3 rounded-4 border h-100"><div class="small text-muted">Funciones contrato</div><div class="h5 fw-bold mb-0">{{ $fmt($totalFunciones) }}</div></div></div>
            <div class="col-md"><div class="p-3 rounded-4 border h-100"><div class="small text-muted">Contrato asignado</div><div class="h5 fw-bold text-success mb-0">{{ $fmt($totalAsignadasVisibles - $totalReservadas) }} h</div>@if ($totalRedondeoParvularia > 0.01)<div class="small text-muted">Incluye +{{ $fmt($totalRedondeoParvularia) }} h de redondeo NT</div>@endif</div></div>
            <div class="col-md"><div class="p-3 rounded-4 border h-100"><div class="small text-muted">Reservado sin función</div><div class="h5 fw-bold mb-0">{{ $fmt($totalReservadas) }} h</div><div class="small text-muted">Ya descontado del saldo</div></div></div>
        </div>
    </div>
</div>

<div data-dotacion-revision="docentes">
@include('admin.dotacion-establecimiento.partials._revision_filtros', ['revisionId' => 'revision-docentes', 'revisionTitulo' => 'Revisar contrato por docente'])
<div class="card dotacion-section">
    <div class="dotacion-section-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <div class="dotacion-eyebrow">Listado docente</div>
            <h2 class="h5 fw-bold mb-1">Base contractual y cálculo por proporción</h2>
            <div class="text-muted small">Asignadas y reservadas están separadas. Abra «Ver detalle» para consultar la conversión, las funciones y la situación docente.</div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge rounded-pill text-bg-light border">{{ $docentes->count() }} registro(s)</span>
            @if(\App\Exports\DotacionNominaDocentesExport::canExport($activeRole ?? auth()->user()?->activeRoleName()))
                <a class="btn btn-outline-primary rounded-pill d-inline-flex align-items-center gap-2" href="{{ route('admin.dotacion-establecimiento.docentes.export', [$establecimiento, 'anio' => $anio]) }}" aria-label="Exportar nómina completa de docentes en orden de prelación, año {{ $anio }}, RBD {{ $establecimiento->rbd }}"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i>Exportar docentes (Excel)</a>
                <a class="btn btn-outline-primary rounded-pill d-inline-flex align-items-center gap-2" href="{{ route('admin.dotacion-establecimiento.docentes.pdf', [$establecimiento, 'anio' => $anio]) }}" aria-label="Exportar nómina docente por bloques en PDF México Oficio horizontal, año {{ $anio }}, RBD {{ $establecimiento->rbd }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>Exportar docentes (PDF)</a>
                <a class="btn btn-outline-primary rounded-pill d-inline-flex align-items-center gap-2" href="{{ route('admin.dotacion-establecimiento.docentes.asignaturas.pdf', [$establecimiento, 'anio' => $anio]) }}" aria-label="Exportar docentes por asignatura en PDF, ordenados por prelación con horas aula asignadas, año {{ $anio }}, RBD {{ $establecimiento->rbd }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>PDF por asignatura</a>
            @endif
        </div>
    </div>
    <div class="table-responsive">
        <table class="table dotacion-docentes-table align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Detalle</th>
                    <th>Docente</th>
                    @if ($proceso2027Docentes['aplica'] ?? false)<th>Prelación 2027</th>@endif
                    <th>Título / función</th>
                    <th class="text-end">Contrato considerado</th>
                    <th class="text-end">Aula asignada</th>
                    <th class="text-end">Contrato asignado</th>
                    <th class="text-end">Reservado</th>
                    <th class="text-end">Saldo contrato</th>
                    <th>Estado</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($docentes as $docente)
                    @php
                        $esCupo = isset($docente['cupo_contrata_id']);
                        $comparacion = $comparacionDocentes2027[$docente['rut_normalizado'] ?? ''] ?? null;
                        $collapseId = 'docente-detalle-'.$loop->iteration;
                        $redondeoParvularia = (float) ($docente['redondeo_parvularia'] ?? 0);
                        $redondeoTitular = min($redondeoParvularia, (float) ($docente['horas_titulares_disponibles'] ?? 0));
                        $redondeoContrata = min($redondeoParvularia - $redondeoTitular, (float) ($docente['horas_contrata_disponibles'] ?? 0));
                        $diferencia = $docente['diferencia'] === null ? null : round((float) $docente['diferencia'] - $redondeoParvularia, 2);
                        $horasAsignadasVisibles = round((float) $docente['horas_asignadas_total'] + $redondeoParvularia, 2);
                        $estado = $docente['estado_cuadratura'] ?? ['label' => 'Sin estado', 'class' => 'text-bg-secondary', 'detalle' => ''];
                        if ($redondeoParvularia > 0.01 && $diferencia !== null && abs($diferencia) <= 0.01) {
                            $estado = ['label' => 'Cuadra por redondeo NT', 'class' => 'text-bg-success'];
                        }
                        $funcionesDocente = (float) ($docente['horas_funciones_total'] ?? 0);
                        $horasPlanta = (float) ($docente['horas_planta'] ?? 0);
                        $horasContrata = (float) ($docente['horas_contrata'] ?? 0);
                        $horasContratoBaseDocente = (float) ($docente['horas_contrato_base'] ?? $docente['horas_contrato'] ?? 0);
                        $exclusionDocente = $docente['exclusion_docente'] ?? null;
                        $jornadaPorCalidad = $docente['jornada_por_calidad'] ?? \App\Support\DotacionHorasPorCalidad::jornada($docente);
                        $consideradasPorCalidad = $jornadaPorCalidad['consideradas'];
                        $formConErrores = $errors->any() && (int) old('anio') === (int) ($anio ?? $docente['anio'])
                            && old('docente_rut') === ($docente['rut'] ?? null) && old('motivo') !== null;
                        $errorAsignacionesDocente = $errors->any() && (string) old('detalle_asignaciones') === '1'
                            && (int) old('anio') === (int) ($anio ?? $docente['anio'])
                            && old('docente_rut') === ($docente['rut'] ?? null);
                        $detalleAbierto = $formConErrores || $errorAsignacionesDocente;
                        $motivoSeleccionado = $formConErrores ? old('motivo') : ($exclusionDocente['motivo'] ?? '');
                        $fueroMaternalSeleccionado = $formConErrores ? old('posee_fuero_maternal', false) : ($exclusionDocente['posee_fuero_maternal'] ?? false);
                        $horasSeleccionadas = $formConErrores ? old('horas') : ($exclusionDocente['horas'] ?? 0);
                        $horasNecesariasSeleccionadas = $formConErrores ? old('horas_necesarias') : ($docente['horas_contrato'] ?? $horasContratoBaseDocente);
                        $esProcesoBir = $motivoSeleccionado === 'proceso_bir';
                        $horasTraspasoBirSeleccionadas = $formConErrores
                            ? old('horas_traspaso_bir', $exclusionDocente['horas_traspaso_bir'] ?? $horasContratoBaseDocente)
                            : ($exclusionDocente['horas_traspaso_bir'] ?? $horasContratoBaseDocente);
                        $continuaDotacion = ($continuidadPorRut ?? [])[$docente['rut_normalizado'] ?? \App\Support\DotacionEstablecimientoCalculator::normalizeRut($docente['rut'] ?? '')] ?? true;
                        $continuidadSeleccionada = $formConErrores ? old('considerar_dotacion_siguiente', $continuaDotacion) : $continuaDotacion;
                        $conservarHoras = ($conservacionHorasPorRut ?? [])[$docente['rut_normalizado'] ?? \App\Support\DotacionEstablecimientoCalculator::normalizeRut($docente['rut'] ?? '')] ?? true;
                        $conservacionSeleccionada = $formConErrores ? old('conservar_horas_necesarias', $conservarHoras) : $conservarHoras;
                        $funcionesTecnicoPedagogicasDetalle = collect($docente['funciones_tecnico_pedagogicas_detalle'] ?? []);
                        $otrasFuncionesDetalle = collect($docente['otras_funciones_detalle'] ?? []);
                        $reservadasDocente = (float) ($docente['horas_reservadas_no_normativas'] ?? 0);
                        $perfilRevision = \App\Support\DotacionProfesionDocenteResolver::perfilTitulo($docente);
                        $contratoPieRevision = ($resumen['establecimiento_especial'] ?? false) ? 0 : (float) ($docente['horas_contrato_pie'] ?? \App\Support\DotacionAsignacionCalculator::contratoPiePorDocente($docente));
                        $bloquesRevision = [];
                        if ((float) ($docente['horas_contrato'] ?? 0) - $contratoPieRevision > 0.01) $bloquesRevision[] = $perfilRevision['es_educacion_parvulos'] ? 'parvularia' : 'plan_estudio';
                        if ($contratoPieRevision > 0.01) $bloquesRevision[] = 'pie';
                        if ($esCupo) $bloquesRevision = [$docente['cupo_bloque']];
                        $estadosRevision = [];
                        if ($diferencia > 0.01) $estadosRevision[] = 'saldo';
                        if ($diferencia < -0.01) $estadosRevision[] = 'sobrecarga';
                        if ($diferencia !== null && abs($diferencia) <= 0.01) $estadosRevision[] = 'cuadra';
                        if ($reservadasDocente > 0.01) $estadosRevision[] = 'reserva';
                        if (!empty($comparacion['filtro'])) $estadosRevision[] = $comparacion['filtro'];
                        $revisionKey = sha1((string) $docente['rut']);
                    @endphp
                    <tr data-revision-row="{{ $revisionKey }}" data-revision-search="{{ $docente['nombre'] }} {{ $docente['rut'] }} {{ $docente['titulo'] }} {{ $docente['funcion'] }}" data-revision-block="{{ implode(' ', $bloquesRevision) }}" data-revision-state="{{ implode(' ', $estadosRevision) }}" data-revision-error="{{ $detalleAbierto ? '1' : '0' }}">
                        <td data-label="Detalle"><button class="btn btn-sm btn-outline-primary rounded-pill text-nowrap" type="button" data-bs-toggle="collapse" data-bs-target="#{{ $collapseId }}" aria-expanded="{{ $detalleAbierto ? 'true' : 'false' }}" aria-controls="{{ $collapseId }}"><i class="bi bi-chevron-down" aria-hidden="true"></i> Ver detalle<span class="visually-hidden"> de {{ $docente['nombre'] }}</span></button></td>
                        <td data-label="Docente"><div class="fw-bold">{{ $docente['nombre'] }}</div><div class="text-muted small">{{ $docente['rut'] }} · {{ $docente['niveles_declarados'] }}</div>@if ($docente['no_renovacion_activa'] ?? false)<span class="badge rounded-pill text-bg-warning mt-1">No renovación registrada</span><div class="small text-muted mt-1">Su contrato sigue considerado. Justifique las horas sin asignación en Sobredotación.</div>@endif</td>
                        @if ($proceso2027Docentes['aplica'] ?? false)
                            <td data-label="Prelación 2027">@if($esCupo)<span class="badge rounded-pill text-bg-light border">Cupo por contratar</span><div class="small text-muted mt-1">Disponible: {{ $fmt(max(0, (float) $diferencia)) }} h</div>@else<span class="badge rounded-pill text-bg-primary">{{ $docente['prioridad_2027_label'] ?? 'Sin prioridad' }}</span><div class="small text-muted mt-1">{{ $docente['tramo'] ?: 'Sin tramo' }} · {{ $docente['fecha_antiguedad'] ?: 'Sin antigüedad' }}</div><div class="small text-success">Disp.: {{ $fmt(max(0, (float) ($docente['horas_titulares_disponibles'] ?? 0) - $redondeoTitular)) }} titular + {{ $fmt(max(0, (float) ($docente['horas_contrata_disponibles'] ?? 0) - $redondeoContrata)) }} contrata</div>@if ($redondeoParvularia > 0.01)<div class="small text-muted">Neteo Parvularia: {{ $fmt($redondeoParvularia) }} h</div>@endif @endif</td>
                        @endif
                        <td data-label="Título / función"><div class="fw-semibold">{{ $docente['funcion'] }}</div><div class="text-muted small">{{ $docente['titulo'] }}</div></td>
                        <td class="text-end" data-label="Contrato considerado">
                            <div class="fw-bold">{{ $fmt($docente['horas_contrato']) }}</div>
                            @if ($exclusionDocente)
                                <div class="small text-warning text-nowrap">Original {{ $fmt($horasContratoBaseDocente) }} h · excluye {{ $fmt($exclusionDocente['horas']) }} h</div>
                            @endif
                            @if (($docente['registros_contrato'] ?? 1) > 1)
                                <div class="small text-muted text-nowrap">{{ $docente['registros_contrato'] ?? 1 }} registros</div>
                            @endif
                            @if ($consideradasPorCalidad['titular'] > 0 || $consideradasPorCalidad['contrata'] > 0)
                                <div class="d-flex flex-wrap justify-content-end gap-1 mt-1">
                                    @if ($consideradasPorCalidad['titular'] > 0)
                                        <span class="badge text-bg-primary">Planta {{ $fmt($consideradasPorCalidad['titular']) }} h</span>
                                    @endif
                                    @if ($consideradasPorCalidad['contrata'] > 0)
                                        <span class="badge text-bg-info">{{ $esCupo ? 'Por contratar' : 'Contrata' }} {{ $fmt($consideradasPorCalidad['contrata']) }} h</span>
                                    @endif
                                </div>
                            @endif
                        </td>
                        <td class="text-end text-primary fw-semibold" data-label="Aula asignada">{{ $fmt($docente['horas_aula']) }}</td>
                        <td class="text-end fw-bold text-success" data-docente-value="asignadas" data-label="Contrato asignado">{{ $fmt($horasAsignadasVisibles - $reservadasDocente) }}@if ($redondeoParvularia > 0.01)<div class="small text-muted fw-normal">Incluye +{{ $fmt($redondeoParvularia) }} h de redondeo NT</div>@endif</td>
                        <td class="text-end" data-docente-value="reservadas" data-label="Reservado">{{ $fmt($reservadasDocente) }}</td>
                        <td class="text-end" data-label="Saldo contrato">@if ($diferencia === null)—@elseif ($diferencia < -0.01)<span class="text-danger fw-semibold">-{{ $fmt(abs($diferencia)) }}</span>@elseif ($diferencia > 0.01)<span class="text-warning fw-semibold">{{ $fmt($diferencia) }}</span>@else<span class="text-success fw-semibold">0</span>@endif</td>
                        <td data-label="Estado">
                            <span class="badge rounded-pill {{ $estado['class'] ?? 'text-bg-secondary' }}">{{ $estado['label'] ?? 'Sin estado' }}</span>
                            @if ($comparacion)
                                <div class="small fw-semibold mt-1">{{ $comparacion['estado'] }}</div>
                            @endif
                            @if ($exclusionDocente)
                                @if (($exclusionDocente['motivo'] ?? '') === 'proceso_bir')
                                    <div class="small text-primary mt-1">Proceso BIR · contrato completo considerado este año</div>
                                @else
                                    <div class="small text-warning mt-1">{{ $exclusionDocente['motivo_label'] }} · {{ $fmt($exclusionDocente['horas']) }} h</div>
                                @endif
                                @if (($exclusionDocente['motivo'] ?? '') === 'horas_lactancia' && ($exclusionDocente['posee_fuero_maternal'] ?? false))
                                    <div class="badge text-bg-primary mt-1">Fuero maternal</div>
                                @endif
                            @endif
                            @if (!$continuaDotacion)
                                <div class="badge text-bg-danger mt-1">No continúa en {{ ($anio ?? $docente['anio']) + 1 }}</div>
                            @endif
                        </td>
                    </tr>
                    <tr class="collapse{{ $detalleAbierto ? ' show' : '' }}" id="{{ $collapseId }}" data-revision-related="{{ $revisionKey }}">
                        <td colspan="{{ $tableColspan }}" class="bg-light">
                            <div class="p-3">
                                @if (isset($establecimiento, $anio))
                                <div class="d-flex flex-wrap gap-2 mb-3">
                                    <a class="btn btn-sm btn-outline-primary rounded-pill" data-dotacion-contexto-salida href="{{ route('admin.dotacion-establecimiento.show', [$establecimiento, 'anio' => $anio, 'tab' => 'asignacion', 'asig_buscar' => $docente['rut']]) }}">Revisar asignaciones</a>
                                    @if (!$esCupo && ($canViewSobredotacion ?? false) && $diferencia > 0.01)
                                        <a class="btn btn-sm btn-outline-secondary rounded-pill" data-dotacion-contexto-salida href="{{ route('admin.dotacion-establecimiento.show', [$establecimiento, 'anio' => $anio, 'tab' => 'sobredotacion', 'revision_sobredotacion_q' => $docente['rut'], 'revision_sobredotacion_state' => 'saldo']) }}">Revisar y justificar saldo</a>
                                    @endif
                                </div>
                                @endif
                                @if ($comparacion)
                                    @include('admin.dotacion-establecimiento.partials._comparacion_docente_2027')
                                @endif
                                <div class="row g-3">
                                    <div class="col-lg-4">
                                        <div class="card border-0 shadow-sm h-100">
                                            <div class="card-body">
                                                <div class="fw-semibold mb-2">Datos contractuales</div>
                                                <div class="small text-muted">Horas contrato originales</div><div class="fw-bold">{{ $fmt($horasContratoBaseDocente) }}</div>
                                                @if ($exclusionDocente && ($exclusionDocente['motivo'] ?? '') === 'proceso_bir')
                                                    <div class="d-flex justify-content-between text-primary mt-2"><span>Contrato considerado</span><strong>{{ $fmt($docente['horas_contrato']) }}</strong></div>
                                                    <div class="small text-muted mb-2">Proceso BIR conserva el contrato completo durante el año seleccionado.</div>
                                                @elseif ($exclusionDocente)
                                                    <div class="d-flex justify-content-between text-warning mt-2"><span>Horas no necesarias</span><strong>{{ $fmt($exclusionDocente['horas']) }}</strong></div>
                                                    <div class="d-flex justify-content-between"><span>Horas necesarias / contrato considerado</span><strong class="text-success">{{ $fmt($docente['horas_contrato']) }}</strong></div>
                                                    <div class="small text-muted mb-2">{{ $exclusionDocente['motivo_label'] }}</div>
                                                @endif
                                                @if (!empty($docente['horas_contrato_detalle']))
                                                    <div class="small text-primary mb-2">{{ $docente['horas_contrato_detalle'] }}</div>
                                                @else
                                                    <div class="mb-2"></div>
                                                @endif
                                                @if ($horasPlanta > 0.01 || $horasContrata > 0.01)
                                                    <div class="small text-muted">Horas originales por calidad jurídica</div>
                                                    <div class="d-flex flex-wrap gap-1 mb-2">
                                                        @if ($horasPlanta > 0.01)
                                                            <span class="badge text-bg-primary">Planta: {{ $fmt($horasPlanta) }} h</span>
                                                        @endif
                                                        @if ($horasContrata > 0.01)
                                                            <span class="badge text-bg-info">{{ $esCupo ? 'Por contratar' : 'Contrata' }}: {{ $fmt($horasContrata) }} h</span>
                                                        @endif
                                                    </div>
                                                @endif
                                                <div class="small text-muted">Tipo contrato</div><div class="mb-2">{{ $docente['tipo_contrato'] }}</div>
                                                <div class="small text-muted">Financiamiento</div><div class="mb-2">{{ $docente['financiamiento'] }}</div>
                                                <div class="small text-muted">Fuente contractual</div>
                                                <div>{{ $esCupo ? 'Cupo por contratar · '.\App\Services\Dotacion\NoRenovacionService::BLOQUES[$docente['cupo_bloque']] : (($docente['fuente_contrato'] ?? null) === 'declaracion_sostenedor' ? 'Declaración sostenedor' : 'Reemplazos personal') }}</div>
                                                <div class="small text-muted mt-2">Período considerado</div>
                                                <div>@if($esCupo) Dotación {{ $docente['anio'] }} @else {{ str_pad((string) $docente['mes'], 2, '0', STR_PAD_LEFT) }}/{{ $docente['anio'] }}@if (($docente['registros_contrato'] ?? 1) > 1) · {{ $docente['registros_contrato'] }} líneas vigentes @endif @endif</div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-lg-4">
                                        <div class="card border-0 shadow-sm h-100">
                                            <div class="card-body">
                                                <div class="fw-semibold mb-2">Cálculo de asignación</div>
                                                @if ($exclusionDocente)
                                                    <div class="small text-muted mb-2">Estas asignaciones se conservan como referencia de cobertura. Su cantidad de horas no modifica el aporte contractual definido en Situación docente.</div>
                                                @endif
                                                <div class="d-flex justify-content-between"><span>Aula asignada real</span><strong class="text-primary">{{ $fmt($docente['horas_aula']) }}</strong></div>
                                                <div class="d-flex justify-content-between"><span>Aula 65/35</span><strong>{{ $fmt($docente['horas_aula_65_35'] ?? 0) }}</strong></div>
                                                <div class="d-flex justify-content-between"><span>Contrato 65/35</span><strong class="text-info">{{ $fmt($docente['horas_contrato_65_35'] ?? 0) }}</strong></div>
                                                <div class="d-flex justify-content-between"><span>Aula 60/40</span><strong>{{ $fmt($docente['horas_aula_60_40'] ?? 0) }}</strong></div>
                                                <div class="d-flex justify-content-between"><span>Contrato 60/40</span><strong class="text-info">{{ $fmt($docente['horas_contrato_60_40'] ?? 0) }}</strong></div>
                                                @if (($docente['horas_contrato_especial'] ?? 0) > 0.01)
                                                    <div class="d-flex justify-content-between"><span>Contrato regla especial</span><strong>{{ $fmt($docente['horas_contrato_especial']) }}</strong></div>
                                                @endif
                                                <div class="d-flex justify-content-between"><span>Funciones asignadas</span><strong>{{ $fmt($funcionesDocente) }}</strong></div>
                                                <div class="d-flex justify-content-between"><span>Contrato asignado sin reservas</span><strong>{{ $fmt($horasAsignadasVisibles - $reservadasDocente) }}</strong></div>
                                                <div class="d-flex justify-content-between"><span>Reservado sin función</span><strong>{{ $fmt($reservadasDocente) }}</strong></div>
                                                <div class="small text-muted mt-1">Las reservas ya consumen contrato y se descuentan una sola vez del saldo. Al vincularlas a una función no se duplican.</div>
                                                <hr class="my-2">
                                                <div class="d-flex justify-content-between"><span>Contrato ocupado, incluye reservas</span><strong class="text-success">{{ $fmt($horasAsignadasVisibles) }}</strong></div>
                                                @if ($redondeoParvularia > 0.01)<div class="small text-muted">Registrado: {{ $fmt($docente['horas_asignadas_total']) }} h · redondeo individual NT: +{{ $fmt($redondeoParvularia) }} h</div>@endif
                                                <div class="d-flex justify-content-between"><span>Diferencia</span><strong>{{ $diferencia === null ? '—' : $fmt($diferencia) }}</strong></div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-lg-4">
                                        <div class="card border-0 shadow-sm h-100">
                                            <div class="card-body">
                                                <div class="fw-semibold mb-2">Función declarada</div>
                                                <div class="small text-muted">Estamento</div><div class="mb-2">{{ $docente['estamento'] }}</div>
                                                <div class="small text-muted">Función / cargo</div><div class="mb-2">{{ $docente['funcion'] }}</div>
                                                <div class="small text-muted">Título</div><div>{{ $docente['titulo'] }}</div>
                                                <hr class="my-2">
                                                <div class="small text-muted">Desglose de funciones asignadas</div>
                                                <div class="small">Directivas: {{ $fmt($docente['horas_directivas'] ?? 0) }} · Téc. ped.: {{ $fmt($docente['horas_tecnico_pedagogicas'] ?? 0) }} · PIE: {{ $fmt($docente['horas_pie'] ?? 0) }} · Planes: {{ $fmt($docente['horas_planes'] ?? 0) }} · Otras: {{ $fmt($docente['horas_otras_funciones'] ?? 0) }}</div>
                                                @if ($funcionesTecnicoPedagogicasDetalle->isNotEmpty())
                                                    <div class="small text-muted mt-3">Detalle de funciones técnico-pedagógicas</div>
                                                    <div class="vstack gap-1 mt-1">
                                                        @foreach ($funcionesTecnicoPedagogicasDetalle as $funcionTecnicoPedagogica)
                                                            <div class="d-flex justify-content-between gap-3 small border-bottom pb-1">
                                                                <span>{{ $funcionTecnicoPedagogica['nombre'] }}</span>
                                                                <strong class="text-success text-nowrap">{{ $fmt($funcionTecnicoPedagogica['horas']) }} h</strong>
                                                            </div>
                                                        @endforeach
                                                    </div>
                                                @endif
                                                @if ($otrasFuncionesDetalle->isNotEmpty())
                                                    <div class="small text-muted mt-3">Detalle de otras horas</div>
                                                    <div class="vstack gap-1 mt-1">
                                                        @foreach ($otrasFuncionesDetalle as $otraFuncion)
                                                            <div class="d-flex justify-content-between gap-3 small border-bottom pb-1">
                                                                <span>{{ $otraFuncion['nombre'] }}</span>
                                                                <strong class="text-nowrap">{{ $fmt($otraFuncion['horas']) }} h</strong>
                                                            </div>
                                                        @endforeach
                                                    </div>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                @include('admin.dotacion-establecimiento.partials._docente_asignaciones')
                                @if(!$esCupo)
                                    @include('admin.dotacion-establecimiento.partials._situaciones_docentes_consulta')
                                @endif
                                @if (!$esCupo && ($activeRole ?? null) !== 'funcionario_directivo_estab' && ($canManageDocenteExclusiones ?? false) && Route::has('admin.dotacion-establecimiento.docentes.exclusiones.store'))
                                    <div class="card border-warning-subtle shadow-sm mt-3">
                                        <div class="card-body">
                                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                                                <div>
                                                    <div class="fw-semibold"><i class="bi bi-person-dash text-warning"></i> Situación docente</div>
                                                    <div class="small text-muted">Distribuya el contrato original entre horas necesarias y no necesarias. Las necesarias suman a Horas contrato aula, Educación Parvularia o Docente PIE según corresponda; las no necesarias quedan fuera de esos totales.</div>
                                                    <div class="small text-primary">Proceso BIR conserva el contrato completo en {{ $anio }}. Puede definir por separado cuántas horas de contrato se mantienen en {{ $anio + 1 }}.</div>
                                                    <div class="small text-muted">Las horas de la situación se imputan primero al saldo titular disponible y después a contrata. Las asignaciones registradas se conservan.</div>
                                                </div>
                                                @if ($exclusionDocente)
                                                    <span class="badge text-bg-warning">Situación vigente</span>
                                                @else
                                                    <span class="badge text-bg-light border">Contrato original: {{ $fmt($horasContratoBaseDocente) }} h</span>
                                                @endif
                                            </div>

                                            @if (!($docenteExclusionesTableReady ?? false))
                                                <div class="alert alert-warning mb-0 py-2">La función estará disponible después de ejecutar la migración del parche.</div>
                                            @elseif ($horasContratoBaseDocente > 0)
                                                <form method="POST" action="{{ route('admin.dotacion-establecimiento.docentes.exclusiones.store', $establecimiento) }}" class="row g-2 align-items-end">
                                                    @csrf
                                                    <input type="hidden" name="anio" value="{{ $anio }}">
                                                    <input type="hidden" name="docente_rut" value="{{ $docente['rut'] }}">
                                                    <div class="col-lg-6">
                                                        <label for="{{ $collapseId }}-motivo" class="form-label small fw-semibold">Motivo</label>
                                                        <select id="{{ $collapseId }}-motivo" name="motivo" class="form-select @if($formConErrores && $errors->has('motivo')) is-invalid @endif" data-proceso-bir-select required>
                                                            <option value="">Seleccione una situación</option>
                                                            @foreach (($motivosExclusionDocente ?? []) as $motivoValue => $motivoLabel)
                                                                <option value="{{ $motivoValue }}" @selected($motivoSeleccionado === $motivoValue)>{{ $motivoLabel }}</option>
                                                            @endforeach
                                                        </select>
                                                        @if ($formConErrores) @error('motivo')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                                                    </div>
                                                    <div class="col-lg-3">
                                                        <label for="{{ $collapseId }}-necesarias" class="form-label small fw-semibold">Horas necesarias</label>
                                                        <input id="{{ $collapseId }}-necesarias" type="number" name="horas_necesarias" class="form-control @if($formConErrores && $errors->has('horas_necesarias')) is-invalid @endif" min="0" max="{{ $horasContratoBaseDocente }}" step="0.01" value="{{ $horasNecesariasSeleccionadas }}" aria-describedby="{{ $collapseId }}-suma" data-proceso-bir-necesarias @readonly($esProcesoBir) required>
                                                        @if ($formConErrores) @error('horas_necesarias')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                                                    </div>
                                                    <div class="col-lg-3">
                                                        <label for="{{ $collapseId }}-no-necesarias" class="form-label small fw-semibold">Horas no necesarias</label>
                                                        <input id="{{ $collapseId }}-no-necesarias" type="number" name="horas" class="form-control @if($formConErrores && $errors->has('horas')) is-invalid @endif" min="0" max="{{ $horasContratoBaseDocente }}" step="0.01" value="{{ $horasSeleccionadas }}" aria-describedby="{{ $collapseId }}-suma" data-proceso-bir-no-necesarias @readonly($esProcesoBir) required>
                                                        @if ($formConErrores) @error('horas')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                                                    </div>
                                                    <div class="col-12 small text-muted" id="{{ $collapseId }}-suma">Horas necesarias + horas no necesarias = {{ $fmt($horasContratoBaseDocente) }} h de contrato original. Cada valor puede ser cero, siempre que la suma coincida con el contrato.</div>
                                                    <div class="col-12 mt-3 {{ $esProcesoBir ? '' : 'd-none' }}" data-proceso-bir-traspaso>
                                                        @if ($traspasoBirDisponible ?? false)
                                                            <div class="bg-light border rounded-3 p-3">
                                                                <label for="{{ $collapseId }}-traspaso-bir" class="form-label fw-semibold">Horas de contrato a mantener en dotación {{ $anio + 1 }} <span class="text-danger">*</span></label>
                                                                <input id="{{ $collapseId }}-traspaso-bir" type="number" name="horas_traspaso_bir" class="form-control @if($formConErrores && $errors->has('horas_traspaso_bir')) is-invalid @endif" min="0" max="{{ $horasContratoBaseDocente }}" step="0.01" value="{{ $horasTraspasoBirSeleccionadas }}" aria-describedby="{{ $collapseId }}-traspaso-bir-ayuda" @disabled(!$esProcesoBir) @required($esProcesoBir)>
                                                                @if ($formConErrores) @error('horas_traspaso_bir')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                                                                <div class="form-text" id="{{ $collapseId }}-traspaso-bir-ayuda">Ingrese entre 0 y {{ $fmt($horasContratoBaseDocente) }} h. El contrato de {{ $anio }} se mantiene completo. Si el docente no continúa, estas horas se conservan como vacantes sólo cuando marque «Contemplar horas necesarias en dotación {{ $anio + 1 }}».</div>
                                                            </div>
                                                        @else
                                                            <div class="alert alert-warning py-2 mb-0">La selección de horas BIR para el año siguiente estará disponible después de instalar su migración.</div>
                                                        @endif
                                                    </div>
                                                    @if ($fueroMaternalDisponible ?? false)
                                                        <input type="hidden" name="posee_fuero_maternal" value="0">
                                                        <div class="col-12 mt-3 {{ $motivoSeleccionado === 'horas_lactancia' ? '' : 'd-none' }}" data-lactancia-fuero>
                                                            <div class="form-check">
                                                                <input class="form-check-input @if($formConErrores && $errors->has('posee_fuero_maternal')) is-invalid @endif" type="checkbox" id="{{ $collapseId }}-fuero-maternal" name="posee_fuero_maternal" value="1" @checked($fueroMaternalSeleccionado) @disabled($motivoSeleccionado !== 'horas_lactancia') aria-describedby="{{ $collapseId }}-fuero-maternal-ayuda">
                                                                <label class="form-check-label fw-semibold" for="{{ $collapseId }}-fuero-maternal">Posee fuero maternal</label>
                                                                @if ($formConErrores) @error('posee_fuero_maternal')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                                                            </div>
                                                            <div class="form-text" id="{{ $collapseId }}-fuero-maternal-ayuda">La primera prioridad se aplica por el fuero maternal. Las horas de lactancia por sí solas no otorgan prioridad.</div>
                                                        </div>
                                                    @endif
                                                    <div class="col-12 mt-3">
                                                        @if ($continuidadDisponible ?? false)
                                                            <input type="hidden" name="considerar_dotacion_siguiente" value="0">
                                                            <div class="form-check">
                                                                <input class="form-check-input @if($formConErrores && $errors->has('considerar_dotacion_siguiente')) is-invalid @endif" type="checkbox" id="{{ $collapseId }}-continuidad" name="considerar_dotacion_siguiente" value="1" @checked($continuidadSeleccionada) aria-describedby="{{ $collapseId }}-continuidad-ayuda">
                                                                <label class="form-check-label fw-semibold" for="{{ $collapseId }}-continuidad">El docente continúa en dotación {{ $anio + 1 }}</label>
                                                                @if ($formConErrores) @error('considerar_dotacion_siguiente')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                                                            </div>
                                                            <div class="form-text" id="{{ $collapseId }}-continuidad-ayuda">Desmarque si la persona no continúa: sus asignaciones dejan de cubrir la proyección {{ $anio + 1 }}. Puede conservar sus horas necesarias dentro del contrato proyectado como vacantes, sin reincorporar al docente.</div>
                                                        @else
                                                            <div class="alert alert-warning py-2 mb-0">La continuidad para dotación {{ $anio + 1 }} estará disponible después de instalar la migración de continuidad docente.</div>
                                                        @endif
                                                    </div>
                                                    <div class="col-12 mt-3">
                                                        @if ($conservacionHorasDisponible ?? false)
                                                            <input type="hidden" name="conservar_horas_necesarias" value="0">
                                                            <div class="form-check">
                                                                <input class="form-check-input @if($formConErrores && $errors->has('conservar_horas_necesarias')) is-invalid @endif" type="checkbox" id="{{ $collapseId }}-conservar-horas" name="conservar_horas_necesarias" value="1" @checked($conservacionSeleccionada) aria-describedby="{{ $collapseId }}-conservar-horas-ayuda">
                                                                <label class="form-check-label fw-semibold" for="{{ $collapseId }}-conservar-horas">Contemplar horas necesarias en dotación {{ $anio + 1 }}</label>
                                                                @if ($formConErrores) @error('conservar_horas_necesarias')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                                                            </div>
                                                            <div class="form-text" id="{{ $collapseId }}-conservar-horas-ayuda">Si el docente no continúa, mantiene sus horas necesarias en Horas de contrato {{ $anio + 1 }} y las identifica como vacantes por cubrir. En Proceso BIR se conserva la cantidad indicada en «Horas de contrato a mantener». Para los demás motivos, del contrato original se descuentan las horas no necesarias. Las necesidades de plan o funciones se cuentan una sola vez. Al desmarcar, no se conserva este contrato vacante; los planes y funciones configurados conservan sus propias necesidades.</div>
                                                        @else
                                                            <div class="alert alert-warning py-2 mb-0">La conservación independiente de horas estará disponible después de instalar su migración.</div>
                                                        @endif
                                                    </div>
                                                    <div class="col-12 d-flex flex-wrap gap-2">
                                                        <button type="submit" class="btn btn-primary rounded-pill"><i class="bi bi-check2-circle" aria-hidden="true"></i> {{ $exclusionDocente ? 'Actualizar situación' : 'Guardar situación' }}</button>
                                                    </div>
                                                </form>
                                            @else
                                                <div class="alert alert-light border mb-0 py-2">Este docente no tiene horas de contrato original para distribuir.</div>
                                            @endif

                                            @if ($exclusionDocente && ($docenteExclusionesTableReady ?? false) && Route::has('admin.dotacion-establecimiento.docentes.exclusiones.destroy'))
                                                <form method="POST" action="{{ route('admin.dotacion-establecimiento.docentes.exclusiones.destroy', [$establecimiento, $exclusionDocente['id']]) }}" class="mt-2" onsubmit="return confirm('¿Eliminar esta situación y volver a considerar sus horas contractuales?');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i> Eliminar situación</button>
                                                </form>
                                            @endif
                                        </div>
                                    </div>
                                @endif
                                <div class="alert alert-light border mt-3 mb-0 small"><strong>Estado:</strong> {{ $estado['detalle'] ?? 'Sin detalle de estado.' }}</div>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $tableColspan }}" class="text-center text-muted py-4">No se encontraron docentes vigentes para este establecimiento y año.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
</div>
