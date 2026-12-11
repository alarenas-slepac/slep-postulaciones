@php
    $fmt = fn ($value) => \App\Support\DotacionEstablecimientoCalculator::formatHoras($value);
    $asignacion = $asignacion ?? [];
    $resumenAsignacion = $asignacion['resumen'] ?? [];
    $necesidades = $asignacion['necesidades'] ?? [];
    $cursosDelPlan = collect($necesidades['plan_estudio'] ?? [])->filter(fn ($item) => isset($item['curso']))
        ->pluck('curso', 'establecimiento_curso_id');
    $asignaciones = $asignacion['asignaciones'] ?? collect();
    $asignacionesHuerfanas = collect($asignacion['asignaciones_huerfanas'] ?? []);
    $subvenciones = $asignacion['subvenciones'] ?? collect();
    $docentesAsignacion = $asignacion['docentes'] ?? $docentes;
    $docentesAsignacion = collect($docentesAsignacion)->reject(fn ($persona) => !empty($persona['no_renovacion_activa']));
    $proceso2027Asignacion = $proceso2027 ?? ['aplica' => false];
    if ($proceso2027Asignacion['aplica'] ?? false) {
        $docentesAsignacion = \App\Support\DotacionAsignacionElegibilidad2027::candidatosParaPrelacion(
            collect($proceso2027Asignacion['docentes'] ?? $docentesAsignacion), ['tipo_asignacion' => 'plan_estudio']
        );
    }
    $asignacionesSoloConsulta = \App\Support\DotacionAsignacionSuspension::bloqueada((int) $anio, $activeRole ?? auth()->user()?->activeRoleName());
    $subsectoresAsignacion = collect(($anio === 2026 ? ($subsectoresEpja2026 ?? []) : ($proceso2027Asignacion['docentes_subsector'] ?? []))['asignaturas'] ?? [])->keyBy('key');
    $asignacion2027Habilitada = !($proceso2027Asignacion['aplica'] ?? false) || ($proceso2027Asignacion['asignacion_habilitada'] ?? false);
    $asistentesAsignacion = collect($asignacion['asistentes'] ?? []);
    $subvencionesOptions = ['General', 'SEP', 'PIE', 'Libre disposición', 'Otra', 'Sin clasificar'];
    $buildPersonalOptions = function ($personal, string $estamento) use ($fmt) {
        return collect($personal)->map(function ($persona) use ($fmt, $estamento) {
            $contrato = (float) ($persona['horas_contrato'] ?? 0);
            $asignadas = (float) ($persona['horas_asignadas_total'] ?? 0);
            $saldo = round($contrato - $asignadas, 2);
            $detalleContrato = trim((string) ($persona['horas_contrato_detalle'] ?? ''));
            $origenContrato = $detalleContrato !== '' ? ' · '.$detalleContrato : '';
            $titulo = trim((string) ($persona['titulo'] ?? ''));
            $detalleTitulo = $titulo !== '' ? ' · Título: '.$titulo : ' · Sin título declarado';
            $prioridad = $estamento === 'docente' ? (int) ($persona['prioridad_2027'] ?? 99) : 99;
            $prioridadLabel = $estamento === 'docente' ? trim((string) ($persona['prioridad_2027_label'] ?? '')) : '';
            $antiguedad = $prioridadLabel !== '' ? (string) ($persona['fecha_antiguedad'] ?? '') : '';
            $titularDisponible = (float) ($persona['horas_titulares_disponibles'] ?? 0);
            $contrataDisponible = (float) ($persona['horas_contrata_disponibles'] ?? max(0, $saldo));
            $detallePrioridad = $prioridadLabel !== '' ? ' · '.$prioridadLabel : '';
            $detalleAntiguedad = $prioridadLabel !== ''
                ? ($antiguedad !== '' ? ' · Antigüedad: '.$antiguedad : ' · Sin antigüedad')
                : '';
            $virtual = (bool) ($persona['cupo_contrata_id'] ?? false);

            return [
                'rut' => $persona['rut'],
                'rut_normalizado' => $persona['rut_normalizado'] ?? $persona['rut'],
                'nombre' => $persona['nombre'],
                'funcion' => $persona['funcion'] ?? 'Sin función',
                'estamento' => $estamento,
                'label' => $persona['nombre'].' · '.$persona['rut'].($virtual ? ' · Cupo provisional' : $detallePrioridad.$detalleAntiguedad).$detalleTitulo
                    .($estamento === 'asistente' ? ' · Asistente de la Educación · Contrato AAEE disponible: '.$fmt(max(0, $saldo)).' h' : ' · Disponible: '.$fmt($titularDisponible).' titular + '.$fmt($contrataDisponible).' contrata'),
                'virtual' => $virtual,
                'cupo_contrata_id' => $persona['cupo_contrata_id'] ?? null,
                'cupo_bloque' => $persona['cupo_bloque'] ?? null,
                'titulo' => $titulo,
                'es_parvularia' => \App\Support\DotacionProfesionDocenteResolver::perfilTitulo($persona)['es_educacion_parvulos'],
                'elegible_bolsa_diferencial' => \App\Support\DotacionAsignacionElegibilidad2027::puedeRecibirBolsaDiferencial($persona),
                'saldo' => $saldo,
                'horas_aula' => (float) ($persona['horas_aula'] ?? 0),
                'prioridad' => $prioridad,
                'prioridad_label' => $prioridadLabel,
                'antiguedad' => $antiguedad,
                'titular_disponible' => $titularDisponible,
                'contrata_disponible' => $contrataDisponible,
                'sobredotacion_justificada' => (bool) ($persona['sobredotacion_justificada'] ?? false),
            ];
        })->values();
    };
    // Un mismo nombre de campo se repite por necesidad. Restaurar solo el formulario fallido.
    $esFormularioFallido = fn (array $item, ?string $tipo = null): bool => $errors->any()
        && (int) old('anio') === (int) $anio
        && old('necesidad_key') === ($item['key'] ?? null)
        && old('tipo_asignacion') === ($tipo ?? $item['tipo_asignacion'] ?? null);
    $valorFormulario = fn (array $item, string $campo, $defecto = null, ?string $tipo = null) =>
        $esFormularioFallido($item, $tipo) ? old($campo, $defecto) : $defecto;
    $docentesCatalogo = $buildPersonalOptions($docentesAsignacion, 'docente');
    $docenteOptions = $docentesCatalogo->where('saldo', '>', 0.01)->values();
    $cuposPlanConSaldoMinimo = $docentesCatalogo->where('cupo_bloque', 'plan_estudio')->whereBetween('saldo', [0, 0.01]);
    $asistenteOptions = $buildPersonalOptions($asistentesAsignacion, 'asistente');
    // Cada conjunto autorizado se emite una vez, sin repetir el padrón por formulario.
    $catalogosPersonal = [];
    $registrarCatalogoPersonal = function ($opciones, string $grupo, ?string $fase = null) use (&$catalogosPersonal): string {
        $opciones = collect($opciones)->values();
        $id = 'dotacion-personal-'.sha1(json_encode([$grupo, $fase, $opciones->pluck('rut')->all()]));
        $catalogosPersonal[$id] ??= ['opciones' => $opciones, 'grupo' => $grupo, 'fase' => $fase];
        return $id;
    };
@endphp

@include('admin.dotacion-establecimiento.partials._personal_select_assets')

@once
    @push('styles')
        <style>
            .select2-container { width: 100% !important; }
            .dotacion-assignment-form {
                padding: .75rem;
                border: 1px solid #dce7f5;
                border-radius: .85rem;
                background: linear-gradient(135deg, #fbfdff 0%, #f4f8ff 100%);
                box-shadow: inset 0 1px 0 rgba(255, 255, 255, .9);
            }
            .dotacion-selector-guide {
                display: flex;
                align-items: flex-start;
                gap: .45rem;
                padding: .5rem .625rem;
                border-radius: .6rem;
                background: #eaf2ff;
                color: #174b91;
                font-size: .75rem;
                line-height: 1.35;
            }
            .dotacion-selector-guide .bi { margin-top: .05rem; }
            .select2-container--default .select2-selection--single {
                min-height: 2.65rem;
                border-color: #dbe4f0;
                border-radius: .75rem;
                background: #fff;
                box-shadow: 0 1px 2px rgba(15, 23, 42, .04);
            }
            .select2-container--default .select2-selection--single .select2-selection__rendered {
                padding: .25rem 2rem .25rem .65rem;
                line-height: 1.5;
                color: #1e293b;
            }
            .select2-container--default .select2-selection--single .select2-selection__arrow {
                height: 100%;
                right: .45rem;
            }
            .select2-container--default.select2-container--focus .select2-selection--single,
            .select2-container--default.select2-container--open .select2-selection--single {
                border-color: #0d6efd;
                box-shadow: 0 0 0 .2rem rgba(13, 110, 253, .15);
            }
            .dotacion-personal-dropdown { z-index: 1080; }
            .dotacion-personal-dropdown .select2-search--dropdown { padding: .6rem; background: #f7faff; border-bottom: 1px solid #dce7f5; }
            .dotacion-personal-dropdown .select2-search__field { min-height: 2.1rem; border: 1px solid #9db7dc; border-radius: .5rem; padding: .35rem .55rem; }
            .dotacion-personal-dropdown .select2-results__option { padding: .45rem .65rem; }
            .dotacion-personal-dropdown .select2-results__option--highlighted.select2-results__option--selectable { background: #eaf2ff; color: #122e58; }
            .dotacion-personal-option { display: grid; gap: .25rem; }
            .dotacion-personal-option__name { font-weight: 700; color: #172554; }
            .dotacion-personal-option__meta { display: flex; gap: .35rem; flex-wrap: wrap; color: #475569; font-size: .78rem; }
            .dotacion-personal-option__priority { color: #0b4aa2; font-weight: 700; }
            .dotacion-personal-option__availability { color: #0f766e; }
            .dotacion-personal-selection { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            @media (max-width: 767.98px) {
                .dotacion-assignment-form { padding: .65rem; }
            }
        </style>
    @endpush
@endonce

@if ($anio === 2026 && ($subsectoresEpja2026['total'] ?? 0) > 0)
    @include('admin.dotacion-establecimiento.partials._docentes_subsector', ['proceso' => ['pasos' => ['planes' => ['completo' => true]], 'docentes_subsector' => $subsectoresEpja2026]])
@endif

<div id="dotacion-asignacion" data-dotacion-asignacion data-process-blocked="{{ $asignacion2027Habilitada ? '0' : '1' }}">
@if ($asignacionesSoloConsulta)
    <div class="alert alert-info rounded-4 d-flex gap-2 align-items-start" role="status" data-asignaciones-solo-consulta>
        <i class="bi bi-lock mt-1" aria-hidden="true"></i>
        <div>{{ \App\Support\DotacionAsignacionSuspension::mensaje() }}</div>
    </div>
@endif
<div class="card dotacion-section mb-4">
    <div class="dotacion-section-header">
        <div class="d-flex align-items-start gap-3">
            <span class="dotacion-icon" style="width:40px;height:40px;background:#0d6efd;"><i class="bi bi-clipboard-plus"></i></span>
            <div>
                <div class="dotacion-eyebrow">Asignación de carga horaria</div>
                <h2 class="h5 fw-bold mb-1">Asignar horas a docentes, cupos por contratar o asistentes</h2>
                <div class="text-muted small">Asocia docentes vigentes o cupos por contratar a las horas de cada bloque. Las horas de los cupos se incluyen en el contrato del bloque y en el total del establecimiento para {{ $anio }}, aunque aún no tengan asignaciones.</div>
            </div>
        </div>
    </div>
    <div class="card-body">
        @if ($errors->any())
            <div class="alert alert-danger rounded-4">
                <div class="fw-semibold mb-1">No fue posible completar la acción</div>
                <ul class="mb-0 small">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if (session('success'))
            <div class="alert alert-success rounded-4">{{ session('success') }}</div>
        @endif
        @if (session('info'))
            <div class="alert alert-info rounded-4">{{ session('info') }}</div>
        @endif
        @if (($proceso2027Asignacion['aplica'] ?? false) && !$asignacion2027Habilitada)
            <div class="alert alert-warning rounded-4"><i class="bi bi-lock"></i> La asignación 2027 está bloqueada hasta completar planes, asociar docentes a cada asignatura, declarar combinación de cursos, definir las funciones normativas y configurar máximos suficientes. Revise el proceso guiado superior.</div>
        @endif
        <details class="border rounded-4 p-3 mb-3">
            <summary class="fw-semibold text-primary">Reglas de cálculo y antecedentes NT1/NT2</summary>
            <div class="small text-muted mt-2">
            <strong>Regla NT1/NT2:</strong> la necesidad contractual del plan se distribuye proporcionalmente por asignatura. Con JEC: 55 h por curso o grupo; sin JEC: NT1 35 h, NT2 31 h y NT1 + NT2 combinados 35 h. PIE se asigna aparte (3 h cuando corresponda). Sin JEC solo se admite cobertura por Educadoras de Párvulos. La libre disposición impartida por otro docente con JEC se contabiliza en Plan General, una vez por grupo combinado.
            @if (\App\Support\DotacionProceso2027Calculator::aplica((int) $anio))
                <span class="d-block mt-1">En 2027, una Educadora de Párvulos puede destinar hasta 44 h de contrato al aula si dispone de esa jornada. El contrato individual usa la base especial del curso y el redondeo acumulado por educadora. El trabajo colaborativo PIE descuenta horas sólo cuando está asignado; el saldo completo puede cubrir aula, respetando el plan pendiente y el máximo autorizado del bloque.</span>
            @else
                <span class="d-block mt-1">Para asignaciones nuevas de una Educadora en NT1/NT2 con JEC se aplica la tabla CPEIP 65/35: como máximo 35 h pedagógicas de aula (26 h 15 min cronológicas) equivalen a 41 h de contrato de aula. En una jornada de 44 h, las otras 3 h corresponden a trabajo colaborativo PIE. La necesidad contractual del curso o grupo permanece en 55 h más 3 h PIE cuando corresponda.</span>
            @endif
            <span class="d-block mt-1">Las asignaciones históricas conservan sus valores guardados hasta que se revisen y actualicen o se ejecute un recálculo explícito. La nueva necesidad no modifica contratos del padrón.</span>
            </div>
        </details>
        <div class="row g-3">
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Horas aula plan</div><div class="h4 fw-bold mb-0">{{ $fmt($resumenAsignacion['horas_aula_requeridas'] ?? 0) }}</div><div class="small text-muted">Asignaturas</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Aula asignada</div><div class="h4 fw-bold text-primary mb-0">{{ $fmt($resumenAsignacion['horas_aula_asignadas'] ?? 0) }}</div><div class="small text-muted">Valor real asignado</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Saldo aula</div><div class="h4 fw-bold text-warning mb-0">{{ $fmt($resumenAsignacion['horas_aula_pendientes'] ?? 0) }}</div><div class="small text-muted">Por asignar</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Aula excedida</div><div class="h4 fw-bold text-danger mb-0">{{ $fmt($resumenAsignacion['horas_aula_excedidas'] ?? 0) }}</div><div class="small text-muted">Sobre horas del plan</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Docentes sobrecarga</div><div class="h4 fw-bold text-danger mb-0">{{ $resumenAsignacion['docentes_sobrecarga'] ?? 0 }}</div><div class="small text-muted">Asignación &gt; contrato</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Docentes disponibles</div><div class="h4 fw-bold text-success mb-0">{{ $resumenAsignacion['docentes_disponibles'] ?? 0 }}</div><div class="small text-muted">Con saldo</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Asistentes asignados</div><div class="h4 fw-bold text-info mb-0">{{ $resumenAsignacion['asistentes_asignados'] ?? 0 }}</div><div class="small text-muted">Cobertura AAEE</div></div></div>
            <div class="col-xl-2 col-md-4 col-sm-6"><div class="p-3 rounded-4 bg-light h-100"><div class="small text-muted">Contrato AAEE</div><div class="h4 fw-bold text-info mb-0">{{ $fmt($resumenAsignacion['horas_contrato_asistentes'] ?? 0) }}</div><div class="small text-muted">Horas asignadas</div></div></div>
        </div>
    </div>
</div>

@include('admin.dotacion-establecimiento.partials._asignaciones_huerfanas', [
    'asignacionesHuerfanas' => $asignacionesHuerfanas,
    'resumenAsignacion' => $resumenAsignacion,
    'fmt' => $fmt,
])

<div class="card dotacion-section mb-4">
    <div class="dotacion-section-header d-flex justify-content-between align-items-start flex-wrap gap-2">
        <div>
            <div class="dotacion-eyebrow">Resumen por subvención</div>
            <h2 class="h5 fw-bold mb-1">Horas registradas por subvención</h2>
            <div class="text-muted small">Se muestran separadas las horas aula de asignaturas y las horas contrato de funciones, sin mezclar ambas unidades.</div>
        </div>
        <span class="badge rounded-pill text-bg-light border">{{ $asignaciones->count() }} asignación(es)</span>
    </div>
    <div class="card-body">
        <div class="row g-3">
            @forelse ($subvenciones as $row)
                <div class="col-lg-3 col-md-4 col-sm-6">
                    <div class="p-3 rounded-4 border h-100">
                        <div class="small text-muted mb-1">{{ $row['subvencion'] }}</div>
                        <div class="d-flex justify-content-between"><span class="small">Horas aula</span><strong class="text-primary">{{ $fmt($row['horas_aula'] ?? 0) }}</strong></div>
                        @if (($row['horas_aula_acompanamiento'] ?? 0) > 0)
                            <div class="d-flex justify-content-between"><span class="small">Aula acompañamiento</span><strong class="text-primary">{{ $fmt($row['horas_aula_acompanamiento']) }}</strong></div>
                            <div class="d-flex justify-content-between"><span class="small">Contrato acompañamiento</span><strong>{{ $fmt($row['horas_contrato_acompanamiento'] ?? 0) }}</strong></div>
                        @endif
                        <div class="d-flex justify-content-between"><span class="small">Contrato funciones</span><strong>{{ $fmt($row['horas_contrato_funciones'] ?? 0) }}</strong></div>
                    </div>
                </div>
            @empty
                <div class="col-12 text-muted small">Aún no existen horas asignadas por subvención.</div>
            @endforelse
        </div>
    </div>
</div>

@php
    $groups = [
        'plan_estudio' => ['title' => 'Plan de estudios y libre disposición', 'help' => 'Asignación individual por asignatura, agrupada por curso y por bloque del plan. Permite dividir una misma asignatura entre varios docentes.', 'icon' => 'bi-journal-text'],
        'pie_colaborativo' => ['title' => 'Trabajo colaborativo PIE por curso o grupo combinado', 'help' => '3 horas por curso independiente o por grupo combinado con estudiantes NEE. En NT1 y NT2 se pueden usar cupos de Educación Parvularia con saldo. Los cupos de Educación Diferencial se ofrecen según las reglas del curso.', 'icon' => 'bi-people'],
        'pie_educadora_diferencial' => ['title' => 'Bolsa Educadoras Diferenciales PIE', 'help' => 'Horas de contrato calculadas desde PROF EDUC. DIF según la proporción 65/35 o 60/40 de cada curso; el total exacto se redondea una sola vez hacia arriba.', 'icon' => 'bi-universal-access'],
        'funciones' => ['title' => 'Funciones directivas, técnico-pedagógicas, planes y otras funciones', 'help' => 'Horas de contrato provenientes de Dotación funciones y planes.', 'icon' => 'bi-diagram-3'],
    ];
@endphp

@if ($proceso2027Asignacion['aplica'] ?? false)
    @include('admin.dotacion-establecimiento.partials._reserva_no_normativa')
@endif

@include('admin.dotacion-establecimiento.partials._asignacion_filtros')

@foreach ($groups as $groupKey => $meta)
    @php
        $items = collect($necesidades[$groupKey] ?? []);
        $isPlanGroup = $groupKey === 'plan_estudio';
        $totalReq = $items->sum(fn ($item) => (float) ($isPlanGroup ? ($item['horas_plan_requeridas'] ?? 0) : ($item['horas_contrato_requeridas'] ?? 0)));
        $totalAsig = $items->sum(fn ($item) => (float) ($isPlanGroup ? ($item['horas_plan_asignadas'] ?? 0) : ($item['horas_contrato_asignadas'] ?? 0)));
        $groupUnit = $isPlanGroup ? ' aula' : ' contrato';
        $groupCollapseId = 'dotacion-asignacion-bloque-'.$groupKey;
    @endphp
    <div class="card dotacion-section mb-4" data-dotacion-group="{{ $groupKey }}">
        <div class="dotacion-section-header d-flex justify-content-between align-items-start flex-wrap gap-2">
            <div class="d-flex align-items-start gap-3">
                <span class="dotacion-icon" style="width:38px;height:38px;background:#0d6efd;"><i class="bi {{ $meta['icon'] }}"></i></span>
                <div>
                    <div class="dotacion-eyebrow">Bloque de asignación</div>
                    <h2 class="h5 fw-bold mb-1">{{ $meta['title'] }}</h2>
                    <div class="text-muted small">{{ $meta['help'] }}</div>
                </div>
            </div>
            <div class="d-flex align-items-end gap-2 flex-wrap">
                <div class="text-end small">
                    <div><span class="text-muted">Requeridas{{ $groupUnit }}:</span> <strong>{{ $fmt($totalReq) }}</strong></div>
                    <div><span class="text-muted">Asignadas{{ $groupUnit }}:</span> <strong>{{ $fmt($totalAsig) }}</strong></div>
                </div>
                <button class="btn btn-sm btn-outline-primary rounded-pill" type="button" data-bs-toggle="collapse" data-bs-target="#{{ $groupCollapseId }}" aria-expanded="true" aria-controls="{{ $groupCollapseId }}">
                    <i class="bi bi-chevron-down"></i> Mostrar / ocultar
                </button>
            </div>
        </div>

        <div class="collapse show" id="{{ $groupCollapseId }}">
        @if ($groupKey === 'plan_estudio')
            <div class="card-body pt-3">
                @forelse ($items->groupBy(fn ($item) => $item['curso_label'] ?? 'Curso sin identificar') as $cursoLabel => $cursoItems)
                    @php
                        $cursoAula = $cursoItems->sum(fn ($item) => (float) ($item['horas_plan_requeridas'] ?? 0));
                        $cursoAsig = $cursoItems->sum(fn ($item) => (float) ($item['horas_plan_asignadas'] ?? 0));
                        $cursoSaldo = max(0, round($cursoAula - $cursoAsig, 2));
                        $cursoPendientes = $cursoItems->filter(fn ($fila) => (float) ($fila['horas_plan_pendientes'] ?? $fila['horas_plan_requeridas'] ?? 0) > 0.01)->count();
                        // La sobreasignación de una asignatura no cubre el pendiente de otra.
                        $cursoCubierto = $cursoItems->sum(fn ($fila) => min(max(0, (float) ($fila['horas_plan_requeridas'] ?? 0)), max(0, (float) ($fila['horas_plan_asignadas'] ?? 0))));
                        $cursoAvance = $cursoAula > 0 ? min(100, round($cursoCubierto / $cursoAula * 100, 1)) : 0;
                        $cursoTieneErrores = $cursoItems->contains(fn ($fila) => $esFormularioFallido($fila) || $esFormularioFallido($fila, 'acompanamiento_parvularia'));
                        $cursoCollapseId = $groupCollapseId.'-curso-'.$loop->iteration;
                        $asignacionesCurso = \App\Support\DotacionAsignacionPorCursoBloque::asignaciones($cursoItems);
                    @endphp
                    <div class="border rounded-4 mb-3 overflow-hidden" data-dotacion-course>
                        <div class="bg-light px-3 py-3 d-flex justify-content-between align-items-start flex-wrap gap-2">
                            <div class="dotacion-course-heading">
                                <div class="dotacion-eyebrow">Curso / sección</div>
                                <div class="fw-bold fs-6">{{ $cursoLabel }}</div>
                                <div class="small text-muted">Asignaturas del tiempo mínimo obligatorio y libre disposición configurada del curso.</div>
                                <div class="d-flex justify-content-between gap-2 small mt-2">
                                    <span>{{ $cursoPendientes }} de {{ $cursoItems->count() }} asignatura(s) pendientes</span>
                                    <strong>{{ $fmt($cursoAvance) }}% cubierto</strong>
                                </div>
                                <div class="progress dotacion-course-progress mt-1" role="progressbar" aria-label="Cobertura aula de {{ $cursoLabel }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $cursoAvance }}">
                                    <div class="progress-bar" style="width: {{ $cursoAvance }}%"></div>
                                </div>
                            </div>
                            <div class="d-flex gap-2 flex-wrap small align-items-center">
                                <span class="badge rounded-pill text-bg-light border">Horas aula: {{ $fmt($cursoAula) }}</span>
                                <span class="badge rounded-pill text-bg-primary">Aula asignada: {{ $fmt($cursoAsig) }}</span>
                                <span class="badge rounded-pill {{ $cursoSaldo > 0.01 ? 'text-bg-warning' : 'text-bg-success' }}">Saldo aula: {{ $fmt($cursoSaldo) }}</span>
                                @if ($asignacionesCurso->isNotEmpty())
                                    @unless ($asignacionesSoloConsulta)
                                    <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.curso-bloque.destroy', $establecimiento) }}" data-confirm="¿Eliminar todas las {{ $asignacionesCurso->count() }} asignaciones del plan de estudio en {{ $cursoLabel }}? Esta acción no se puede deshacer." onsubmit="return confirm(this.dataset.confirm);">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="anio" value="{{ $anio }}">
                                        <input type="hidden" name="grupo" value="plan_estudio">
                                        <input type="hidden" name="curso_label" value="{{ $cursoLabel }}">
                                        <button class="btn btn-sm btn-outline-danger rounded-pill" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Eliminar todas del curso ({{ $asignacionesCurso->count() }})</button>
                                    </form>
                                    @endunless
                                @endif
                                <button class="btn btn-sm btn-outline-primary rounded-pill" type="button" data-bs-toggle="collapse" data-bs-target="#{{ $cursoCollapseId }}" aria-expanded="{{ $cursoTieneErrores ? 'true' : 'false' }}" aria-controls="{{ $cursoCollapseId }}">
                                    <i class="bi bi-chevron-down"></i> Ver asignaturas
                                </button>
                            </div>
                        </div>
                        <div class="collapse{{ $cursoTieneErrores ? ' show' : '' }}" id="{{ $cursoCollapseId }}">
                        <div class="table-responsive">
                            <table class="table align-middle mb-0 dotacion-needs-table" role="table">
                                <thead class="table-light">
                                    <tr>
                                        <th>Asignatura</th>
                                        <th>Bloque / origen</th>
                                        <th class="text-end">Horas aula</th>
                                        <th class="text-end">Aula asignada</th>
                                        <th class="text-end">Saldo aula</th>
                                        <th>Estado</th>
                                        <th class="dotacion-actions-heading" scope="col">Acción</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @php $lastBloque = null; @endphp
                                    @foreach ($cursoItems as $item)
                                        @php
                                            $estado = $item['estado'] ?? ['class' => 'text-bg-secondary', 'label' => 'Pendiente'];
                                            $pendingPlan = $item['horas_plan_pendientes'] ?? $item['horas_plan_requeridas'] ?? null;
                                            $bloqueActual = $item['bloque'] ?? 'Sin bloque';
                                            $cursoNt = $item['curso'] ?? null;
                                            $seleccionLibreParvularia = \App\Support\DotacionPlanTitularPrimero::permiteSeleccionLibre($item);
                                            $seleccionLibreReligion = $anio === 2027 && \App\Support\DotacionAsignacionElegibilidad2027::esReligion($item);
                                            $seleccionLibrePlan = $seleccionLibreParvularia || $seleccionLibreReligion;
                                            $esLibreDisposicion = \App\Support\DotacionAsignacionElegibilidad2027::esLibreDisposicion($item);
                                            $opcionesDocentesPlan = $esLibreDisposicion
                                                ? $docenteOptions->concat($cuposPlanConSaldoMinimo->filter(fn ($doc) =>
                                                    \App\Support\DotacionAsignacionElegibilidad2027::cupoGeneralAdmiteSaldoFraccionario($doc, $item, $doc['saldo'])
                                                ))
                                                : $docenteOptions;
                                            $soloParvularia = $cursoNt instanceof \App\Models\EstablecimientoCurso
                                                && \App\Support\DotacionProfesionDocenteResolver::esCursoNt($cursoNt)
                                                && ! \App\Support\DotacionParvulariaCalculator::conJec($cursoNt, $item['proporcion_key'] ?? null);
                                            $subsectorKey = \App\Support\DotacionDocentesSubsector::keyParaNecesidad($item);
                                            $esEpja = \App\Support\DotacionDocentesSubsector::admiteAsistentes((int) $anio, $item);
                                            $docentesPermitidosSubsector = $anio === 2027 || $esEpja
                                                ? ($subsectoresAsignacion->get($subsectorKey)['docentes'] ?? [])
                                                : null;
                                            $asistentesPlan = $esEpja
                                                ? $asistenteOptions->filter(fn ($persona) => in_array($persona['rut_normalizado'], $docentesPermitidosSubsector, true))
                                                : $asistenteOptions;
                                            $docentesPlanElegibles = $anio === 2027 && !$seleccionLibrePlan
                                                ? \App\Support\DotacionPlanTitularPrimero::elegibles(
                                                    collect($proceso2027Asignacion['docentes'] ?? []), $docentesPermitidosSubsector ?? [], $item
                                                )
                                                : collect();
                                            $fasePlan = $anio === 2027 && !$seleccionLibrePlan
                                                ? \App\Support\DotacionPlanTitularPrimero::fase($docentesPlanElegibles)
                                                : null;
                                            $rutsFasePlan = $fasePlan !== null
                                                ? \App\Support\DotacionPlanTitularPrimero::opciones($docentesPlanElegibles)->pluck('rut_normalizado')->all()
                                                : [];
                                        @endphp
                                        @if ($lastBloque !== $bloqueActual)
                                            @php
                                                $asignacionesCursoBloque = \App\Support\DotacionAsignacionPorCursoBloque::asignaciones(
                                                    $cursoItems->filter(fn ($fila) => ($fila['bloque'] ?? 'Sin bloque') === $bloqueActual)
                                                );
                                            @endphp
                                            <tr class="table-secondary" data-dotacion-block-heading>
                                                <td colspan="7">
                                                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                                        <span class="fw-semibold small text-uppercase">{{ $bloqueActual }}</span>
                                                        @if ($asignacionesCursoBloque->isNotEmpty())
                                                            @unless ($asignacionesSoloConsulta)
                                                            <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.curso-bloque.destroy', $establecimiento) }}" data-confirm="¿Eliminar las {{ $asignacionesCursoBloque->count() }} asignaciones del bloque {{ $bloqueActual }} en {{ $cursoLabel }}? Esta acción no se puede deshacer." onsubmit="return confirm(this.dataset.confirm);">
                                                                @csrf
                                                                @method('DELETE')
                                                                <input type="hidden" name="anio" value="{{ $anio }}">
                                                                <input type="hidden" name="grupo" value="plan_estudio">
                                                                <input type="hidden" name="curso_label" value="{{ $cursoLabel }}">
                                                                <input type="hidden" name="bloque" value="{{ $bloqueActual }}">
                                                                <button class="btn btn-sm btn-outline-danger rounded-pill" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Eliminar asignaciones del bloque ({{ $asignacionesCursoBloque->count() }})</button>
                                                            </form>
                                                            @endunless
                                                        @endif
                                                    </div>
                                                </td>
                                            </tr>
                                            @php $lastBloque = $bloqueActual; @endphp
                                        @endif
                                        <tr role="row" data-dotacion-need="{{ sha1($item['key']) }}" data-section="{{ $groupKey }}" data-course="{{ $cursoLabel }}" data-search="{{ $cursoLabel }} {{ $item['titulo'] ?? '' }} {{ $bloqueActual }} {{ collect($item['asignaciones'] ?? [])->concat($item['acompanamientos'] ?? [])->map(fn ($fila) => data_get($fila, 'docente_nombre').' '.data_get($fila, 'docente_rut'))->implode(' ') }}" data-pending="{{ (float) $pendingPlan > 0.01 ? '1' : '0' }}">
                                            <td role="cell" data-label="Asignatura">
                                                <div class="fw-semibold">{{ $item['titulo'] ?? 'Asignatura' }}</div>
                                                @if (!empty($item['curso_combinado']))
                                                    <span class="badge rounded-pill text-bg-primary">Curso combinado</span>
                                                    <div class="small text-muted mt-1">Cubre: {{ collect($item['curso_combinado_cursos'] ?? [])->implode(' + ') }} · Modalidad {{ ucfirst($item['curso_combinado_modalidad'] ?? 'conjunta') }}</div>
                                                @endif
                                                @if (($item['subtipo_asignacion'] ?? null) === 'libre_disposicion')
                                                    <div class="small text-muted">Libre disposición asignable</div>
                                                @endif
                                                @if (!empty($item['nombre_personalizado']))
                                                    <span class="badge rounded-pill text-bg-info">Nombre personalizado</span>
                                                @endif
                                                @if (!empty($item['plan_comun_asociado']))
                                                    <div class="small text-muted">Plan común asociado: {{ $item['plan_comun_asociado'] }}</div>
                                                @endif
                                                @if (!empty($item['asignatura_oficial']) && ($item['asignatura_oficial'] !== ($item['titulo'] ?? null)))
                                                    <div class="small text-muted">Asignatura oficial: {{ $item['asignatura_oficial'] }}</div>
                                                @endif
                                            </td>
                                            <td role="cell" data-label="Bloque / origen">
                                                <div class="small text-muted">{{ $item['fuente'] ?? '' }}</div>
                                                @if (!empty($item['proporcion']))<span class="badge rounded-pill text-bg-light border">{{ $item['proporcion'] }}</span>@endif
                                                @if (!empty($item['origen_proporcion_label']))<div class="small text-muted mt-1">{{ $item['origen_proporcion_label'] }}</div>@endif
                                                @if ($cursoNt instanceof \App\Models\EstablecimientoCurso && \App\Support\DotacionProfesionDocenteResolver::esCursoNt($cursoNt))
                                                    <div class="small text-muted">Contrato de referencia: {{ $fmt($item['horas_contrato_requeridas'] ?? 0) }} h para cubrir esta parte del plan.</div>
                                                @endif
                                            </td>
                                            <td role="cell" data-label="Horas aula" class="text-end fw-bold">{{ $item['horas_plan_requeridas'] !== null ? $fmt($item['horas_plan_requeridas']) : '—' }}</td>
                                            <td role="cell" data-label="Aula asignada" class="text-end text-primary fw-semibold">{{ $fmt($item['horas_plan_asignadas'] ?? 0) }}</td>
                                            <td role="cell" data-label="Saldo aula" class="text-end {{ ($pendingPlan ?? 0) > 0.01 ? 'text-warning' : 'text-success' }} fw-semibold">{{ $fmt($pendingPlan) }}</td>
                                            <td role="cell" data-label="Estado"><span class="badge rounded-pill {{ $estado['class'] ?? 'text-bg-secondary' }}">{{ $estado['label'] ?? 'Pendiente' }}</span></td>
                                            <td role="cell" data-label="Acción">
                                                @component('admin.dotacion-establecimiento.partials._asignacion_editor', ['soloConsulta' => $asignacionesSoloConsulta, 'editorId' => 'dotacion-editor-'.sha1($item['key'].$item['tipo_asignacion']), 'abierto' => $esFormularioFallido($item, $item['tipo_asignacion']), 'accion' => 'Asignar horas', 'contexto' => ($item['titulo'] ?? 'Necesidad').' · '.($item['curso_label'] ?? 'Establecimiento')])
                                                @unless ($asignacionesSoloConsulta)
                                                <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.store', $establecimiento) }}" class="vstack gap-2 dotacion-assignment-form" data-dotacion-asignacion-form>
                                                    @csrf
                                                    @include('admin.dotacion-establecimiento.partials._asignacion_errores', ['tipoFormulario' => null])
                                                    <input type="hidden" name="anio" value="{{ $anio }}">
                                                    <input type="hidden" name="tipo_asignacion" value="{{ $item['tipo_asignacion'] }}">
                                                    <input type="hidden" name="subtipo_asignacion" value="{{ $item['subtipo_asignacion'] }}">
                                                    <input type="hidden" name="necesidad_key" value="{{ $item['key'] }}">
                                                    <input type="hidden" name="establecimiento_curso_id" value="{{ $item['establecimiento_curso_id'] ?? '' }}">
                                                    <input type="hidden" name="dotacion_curso_combinado_id" value="{{ $item['dotacion_curso_combinado_id'] ?? '' }}">
                                                    <input type="hidden" name="dotacion_curso_combinado_asignatura_id" value="{{ $item['dotacion_curso_combinado_asignatura_id'] ?? '' }}">
                                                    <input type="hidden" name="plan_estudio_id" value="{{ $item['plan_estudio_id'] ?? '' }}">
                                                    <input type="hidden" name="plan_bloque_id" value="{{ $item['plan_bloque_id'] ?? '' }}">
                                                    <input type="hidden" name="asignatura_id" value="{{ $item['asignatura_id'] ?? '' }}">
                                                    <input type="hidden" name="asignatura_nombre" value="{{ $item['asignatura_nombre'] ?? $item['titulo'] }}">
                                                    <input type="hidden" name="dotacion_funcion_id" value="{{ $item['dotacion_funcion_id'] ?? '' }}">
                                                    <input type="hidden" name="dotacion_funcion_regla_id" value="{{ $item['dotacion_funcion_regla_id'] ?? '' }}">
                                                    @if ($seleccionLibrePlan)
                                                        <div class="dotacion-selector-guide"><i class="bi bi-person-check"></i><span><strong>Selección sin prelación.</strong> Elija un docente asociado a esta asignatura, incluido uno de especialidad, con al menos 1 h de contrato disponible. No se exige prelación ni justificación. @if ($esLibreDisposicion)Los cupos de Planes de Estudio también pueden cubrir fracciones si su contrato las permite.@endif El orden se muestra como referencia. Se mantienen los límites del contrato y del bloque autorizado.</span></div>
                                                    @elseif ($fasePlan === 'preferente')
                                                        <div class="dotacion-selector-guide"><i class="bi bi-sort-numeric-down" aria-hidden="true"></i><span><strong>Prioridad No Regido Ley 20903.</strong> Este grupo se asigna antes que titulares Avanzado/Experto, tanto con horas titulares como a contrata. Fuero maternal y horas gremiales mantienen el primer lugar. Los demás docentes requieren al menos 1 h titular disponible y pueden completar la misma asignación con su saldo a contrata. Se conserva la prelación.</span></div>
                                                    @elseif ($proceso2027Asignacion['aplica'] ?? false)
                                                        <div class="dotacion-selector-guide"><i class="bi bi-sort-numeric-down" aria-hidden="true"></i><span><strong>{{ $fasePlan === 'titular' ? 'Primero, horas titulares.' : 'Sin saldo titular asignable: sigue contrata.' }}</strong> Se muestran docentes asociados con al menos 1 h {{ $fasePlan === 'titular' ? 'titular' : 'a contrata' }} disponible, en orden de prelación. @if ($fasePlan === 'titular')La asignación consume primero el saldo titular del docente y puede completar lo que falta con su saldo a contrata.@elseif ($esLibreDisposicion)Los cupos de Planes de Estudio también pueden cubrir fracciones si su contrato las permite.@elseSi el saldo a contrata no cubre todas las horas pendientes, asigne una fracción del aula.@endif Se mantienen los límites del contrato y del bloque autorizado.</span></div>
                                                    @endif
                                                    @if ($esEpja)
                                                        <div class="form-text">En EPJA, seleccione el tipo de cobertura para ver sus docentes o asistentes asociados. Los asistentes pueden asignarse sin prelación docente; indique sus horas aula y de contrato AAEE.</div>
                                                    @endif
                                                    <label class="form-label small mb-0" for="estamento-plan-{{ $cursoCollapseId }}-{{ $loop->iteration }}">Tipo de cobertura</label>
                                                    <select id="estamento-plan-{{ $cursoCollapseId }}-{{ $loop->iteration }}" name="estamento_cobertura" class="form-select form-select-sm js-estamento-cobertura" required>
                                                        <option value="docente" @selected($valorFormulario($item, 'estamento_cobertura', 'docente') === 'docente')>Cubierto por docente</option>
                                                        @unless ($soloParvularia || (in_array($fasePlan, ['titular', 'preferente'], true) && !$esEpja))<option value="asistente" @selected($valorFormulario($item, 'estamento_cobertura', 'docente') === 'asistente')>Cubierto por Asistente de la Educación</option>@endunless
                                                    </select>
                                                    <label class="form-label small mb-0" for="docente-plan-{{ $cursoCollapseId }}-{{ $loop->iteration }}">Docente asociado o asistente</label>
                                                    <select id="docente-plan-{{ $cursoCollapseId }}-{{ $loop->iteration }}" name="docente_rut" class="form-select form-select-sm js-personal-cobertura js-dotacion-docente-select" data-placeholder="Buscar por nombre, RUT o título..." data-fase-plan="{{ $fasePlan }}" required>
                                                        <option value="">Seleccione persona...</option>
                                                        @include('admin.dotacion-establecimiento.partials._personal_select_referencia', [
                                                            'opcionesPersonal' => $opcionesDocentesPlan->filter(fn ($doc) =>
                                                                ($docentesPermitidosSubsector === null || in_array($doc['rut_normalizado'], $docentesPermitidosSubsector, true))
                                                                && (!$seleccionLibrePlan || $doc['saldo'] >= 1
                                                                    || \App\Support\DotacionAsignacionElegibilidad2027::cupoGeneralAdmiteSaldoFraccionario($doc, $item, $doc['saldo']))
                                                                && ($fasePlan === null || in_array($doc['rut_normalizado'], $rutsFasePlan, true))
                                                                && (!$doc['virtual'] || $doc['cupo_bloque'] === \App\Services\Dotacion\NoRenovacionService::bloqueAsignacion([...$item, 'tipo_asignacion' => 'plan_estudio', 'establecimientoCurso' => $cursoNt], $doc)
                                                                    || \App\Support\DotacionAsignacionElegibilidad2027::cupoDiferencialPuedeImpartirOrientacion($doc, $item)
                                                                    || \App\Support\DotacionAsignacionElegibilidad2027::cupoGeneralPuedeImpartirParvularia($doc, $item, (int) $anio))
                                                                && (!$soloParvularia || $doc['es_parvularia'])
                                                            ),
                                                            'grupoPersonal' => match ($fasePlan) {
                                                                'preferente' => 'Docentes con saldo según prelación',
                                                                'titular' => 'Docentes con horas titulares disponibles',
                                                                'contrata' => 'Docentes con horas a contrata disponibles',
                                                                default => 'Docentes vigentes y por contratar',
                                                            },
                                                            'fasePersonal' => $fasePlan,
                                                            'seleccionPersonal' => $valorFormulario($item, 'docente_rut', ''),
                                                        ])
                                                        @unless (in_array($fasePlan, ['titular', 'preferente'], true) && !$esEpja)
                                                            @include('admin.dotacion-establecimiento.partials._personal_select_referencia', ['opcionesPersonal' => $soloParvularia ? collect() : $asistentesPlan, 'grupoPersonal' => 'Asistentes de la Educación', 'fasePersonal' => null, 'seleccionPersonal' => $valorFormulario($item, 'docente_rut', '')])
                                                        @endunless
                                                    </select>
                                                    @if ($fasePlan !== null && $rutsFasePlan === [])
                                                        <div class="form-text text-warning-emphasis">No hay docentes asociados con saldo {{ $fasePlan === 'titular' ? 'titular' : 'a contrata' }} para esta asignatura.</div>
                                                    @endif
                                                    <div class="row g-2">
                                                        <div class="col-md-4">
                                                            <label class="form-label small mb-1" for="aula-plan-{{ $cursoCollapseId }}-{{ $loop->iteration }}">Horas aula</label>
                                                            <input id="aula-plan-{{ $cursoCollapseId }}-{{ $loop->iteration }}" type="number" name="horas_plan_pedagogicas" step="{{ $fasePlan !== null ? '0.01' : '0.25' }}" min="{{ $fasePlan !== null ? '0.01' : '0.25' }}" class="form-control form-control-sm js-horas-aula" value="{{ $valorFormulario($item, 'horas_plan_pedagogicas', $pendingPlan !== null && $pendingPlan > 0 ? $pendingPlan : ($item['horas_plan_requeridas'] ?? 0)) }}" placeholder="Horas aula">
                                                        </div>
                                                        <div class="col-md-4" data-aaee-field>
                                                            <label class="form-label small mb-1" for="contrato-aaee-{{ $cursoCollapseId }}-{{ $loop->iteration }}">Contrato AAEE</label>
                                                            <input id="contrato-aaee-{{ $cursoCollapseId }}-{{ $loop->iteration }}" type="number" name="horas_contrato" step="0.25" min="0.25" value="{{ $valorFormulario($item, 'horas_contrato', '') }}" class="form-control form-control-sm js-horas-contrato-aaee" placeholder="Contrato AAEE" @disabled($valorFormulario($item, 'estamento_cobertura', 'docente') !== 'asistente')>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <div class="form-label small mb-1">Subvención fija</div>
                                                            <span class="badge rounded-pill text-bg-light border p-2">General</span>
                                                            <input type="hidden" name="subvencion" value="General">
                                                        </div>
                                                    </div>
                                                    <div class="form-text js-ayuda-aaee d-none">Para asistentes, ingrese las horas aula cubiertas y las horas de contrato AAEE. No se aplica conversión 65/35 ni 60/40.</div>
                                                    <label class="form-label small mb-0" for="observacion-{{ sha1($item['key'].null) }}">Observación opcional</label>
                                                    <input id="observacion-{{ sha1($item['key'].null) }}" type="text" name="observacion" class="form-control form-control-sm" placeholder="Observación opcional" value="{{ $valorFormulario($item, 'observacion', '', null) }}">
                                                    <button class="btn btn-sm btn-primary rounded-pill" type="submit" @disabled(!$asignacion2027Habilitada)><i class="bi bi-plus-circle"></i> Asignar</button>
                                                </form>
                                                @endunless
                                                @endcomponent
                                            </td>
                                        </tr>
                                        @php
                                            $acompanamientoDisponible = \App\Support\DotacionAcompanamientoParvularia::disponibles($item);
                                        @endphp
                                        @if (\App\Support\DotacionAcompanamientoParvularia::aplica($item)
                                            && ($item['horas_externas_libre_disposicion'] ?? 0) > 0)
                                            <tr data-dotacion-related="{{ sha1($item['key']) }}">
                                                <td colspan="7" class="bg-light">
                                                    <div class="fw-semibold small mb-1">Acompañamiento de Educadora de Párvulos</div>
                                                    @if (!empty($item['curso_combinado_libre_disposicion_nombres']))
                                                        <div class="small text-primary mb-1">Libre disposición: {{ implode(', ', $item['curso_combinado_libre_disposicion_nombres']) }} · {{ $fmt(\App\Support\DotacionAcompanamientoParvularia::horasLibreDisposicion($item)) }} h aula en el grupo.</div>
                                                    @endif
                                                    <div class="small text-muted mb-2">Otro docente imparte {{ $fmt($item['horas_externas_libre_disposicion']) }} h aula en esta asignatura. Puede asignar hasta {{ $fmt($acompanamientoDisponible) }} h de acompañamiento a la Educadora que permanece en aula, dentro de la libre disposición configurada. Estas horas cuentan en su contrato, sin duplicar la cobertura del plan.</div>
                                                    @if ($acompanamientoDisponible > 0.01)
                                                        @component('admin.dotacion-establecimiento.partials._asignacion_editor', ['soloConsulta' => $asignacionesSoloConsulta, 'editorId' => 'dotacion-editor-'.sha1($item['key'].'acompanamiento_parvularia'), 'abierto' => $esFormularioFallido($item, 'acompanamiento_parvularia'), 'accion' => 'Asignar acompañamiento', 'contexto' => ($item['titulo'] ?? 'Necesidad').' · '.($item['curso_label'] ?? 'Establecimiento')])
                                                        @unless ($asignacionesSoloConsulta)
                                                        <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.store', $establecimiento) }}" class="vstack gap-2 dotacion-assignment-form">
                                                            @csrf
                                                            @include('admin.dotacion-establecimiento.partials._asignacion_errores', ['tipoFormulario' => 'acompanamiento_parvularia'])
                                                            <input type="hidden" name="anio" value="{{ $anio }}">
                                                            <input type="hidden" name="tipo_asignacion" value="acompanamiento_parvularia">
                                                            <input type="hidden" name="estamento_cobertura" value="docente">
                                                            <input type="hidden" name="necesidad_key" value="{{ $item['key'] }}">
                                                            <label class="form-label small mb-1" for="acompanamiento-docente-{{ $cursoCollapseId }}-{{ $loop->iteration }}">Educadora de Párvulos</label>
                                                            <select id="acompanamiento-docente-{{ $cursoCollapseId }}-{{ $loop->iteration }}" name="docente_rut" class="form-select form-select-sm js-dotacion-docente-select" data-placeholder="Buscar Educadora de Párvulos..." required>
                                                                <option value="">Seleccione Educadora de Párvulos...</option>
                                                                @foreach ($docenteOptions as $doc)
                                                                    @continue($docentesPermitidosSubsector !== null && !in_array($doc['rut_normalizado'], $docentesPermitidosSubsector, true))
                                                                    @continue(! $doc['es_parvularia'] || ($doc['virtual'] && $doc['cupo_bloque'] !== 'parvularia'))
                                                                    <option value="{{ $doc['rut'] }}" @selected($valorFormulario($item, 'docente_rut', '', 'acompanamiento_parvularia') === $doc['rut']) data-estamento="docente" data-nombre="{{ $doc['nombre'] }}" data-rut="{{ $doc['rut'] }}" data-titulo="{{ $doc['titulo'] }}" data-prioridad="{{ $doc['prioridad'] }}" data-prioridad-label="{{ $doc['prioridad_label'] }}" data-antiguedad="{{ $doc['antiguedad'] }}" data-titular-disponible="{{ $fmt($doc['titular_disponible']) }}" data-contrata-disponible="{{ $fmt($doc['contrata_disponible']) }}">{{ $doc['label'] }}</option>
                                                                @endforeach
                                                            </select>
                                                            <div class="row g-2 align-items-end">
                                                                <div class="col-md-4">
                                                                    <label class="form-label small mb-1" for="acompanamiento-horas-{{ $cursoCollapseId }}-{{ $loop->iteration }}">Horas aula de acompañamiento</label>
                                                                    <input id="acompanamiento-horas-{{ $cursoCollapseId }}-{{ $loop->iteration }}" type="number" name="horas_plan_pedagogicas" step="0.25" min="0.25" max="{{ $acompanamientoDisponible }}" value="{{ $valorFormulario($item, 'horas_plan_pedagogicas', $acompanamientoDisponible, 'acompanamiento_parvularia') }}" class="form-control form-control-sm" required>
                                                                </div>
                                                                <div class="col-md-8">
                                                                    <button class="btn btn-sm btn-outline-primary rounded-pill" type="submit" @disabled(!$asignacion2027Habilitada)><i class="bi bi-plus-circle"></i> Asignar acompañamiento</button>
                                                                </div>
                                                            </div>
                                                            <label class="form-label small mb-0" for="observacion-{{ sha1($item['key'].'acompanamiento_parvularia') }}">Observación opcional</label>
                                                            <input id="observacion-{{ sha1($item['key'].'acompanamiento_parvularia') }}" type="text" name="observacion" class="form-control form-control-sm" placeholder="Observación opcional" value="{{ $valorFormulario($item, 'observacion', '', 'acompanamiento_parvularia') }}">
                                                        </form>
                                                        @endunless
                                                        @endcomponent
                                                    @endif
                                                </td>
                                            </tr>
                                        @endif
                                        @if (count($item['asignaciones'] ?? []) + count($item['acompanamientos'] ?? []) > 0)
                                            <tr data-dotacion-related="{{ sha1($item['key']) }}">
                                                <td colspan="7" class="bg-light">
                                                    <div class="small fw-semibold mb-2">Asignaciones registradas para esta asignatura</div>
                                                    <div class="table-responsive">
                                                        <table class="table table-sm mb-0">
                                                            <thead><tr><th>Personal</th><th>Estamento</th><th>Subvención</th><th class="text-end">Horas aula asignadas</th><th class="text-end">Contrato asignado</th><th>Obs.</th><th></th></tr></thead>
                                                            <tbody>
                                                                @foreach (collect($item['asignaciones'] ?? [])->concat($item['acompanamientos'] ?? []) as $asig)
                                                                    <tr>
                                                                        <td>{{ $asig->docente_nombre }}<div class="text-muted small">{{ $asig->docente_rut }}</div>@if($asig->tipo_asignacion === 'acompanamiento_parvularia')<span class="badge rounded-pill text-bg-info">Acompañamiento en aula</span>@elseif($asig->tipo_asignacion === 'plan_estudio')<div class="small text-primary">{{ $asig->proporcion_aplicada ?: 'Regla no informada' }}</div>@endif</td>
                                                                        <td><span class="badge rounded-pill {{ ($asig->estamento_cobertura ?? 'docente') === 'asistente' ? 'text-bg-info' : 'text-bg-primary' }}">{{ ($asig->estamento_cobertura ?? 'docente') === 'asistente' ? 'Asistente' : 'Docente' }}</span></td>
                                                                        <td>{{ $asig->subvencion }}</td>
                                                                        <td class="text-end fw-semibold text-primary">{{ $asig->horas_plan_pedagogicas !== null ? $fmt($asig->horas_plan_pedagogicas) : '—' }}</td>
                                                                        <td class="text-end">{{ $fmt($asig->horas_contrato) }}</td>
                                                                        <td>{{ $asig->observacion }}</td>
                                                                        <td class="text-end">
                                                                            @unless ($asignacionesSoloConsulta)
                                                                            <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.destroy', [$establecimiento, $asig]) }}" data-confirm="¿Eliminar la asignación de {{ $asig->docente_nombre }}: {{ $asig->asignatura_nombre }} ({{ $fmt($asig->horas_contrato) }} h de contrato)?" onsubmit="return confirm(this.dataset.confirm);">
                                                                                @csrf
                                                                                @method('DELETE')
                                                                                <button class="btn btn-sm btn-outline-danger rounded-pill" type="submit" aria-label="Eliminar asignación de {{ $asig->docente_nombre }}"><i class="bi bi-trash" aria-hidden="true"></i></button>
                                                                            </form>
                                                                            @endunless
                                                                        </td>
                                                                    </tr>
                                                                @endforeach
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </td>
                                            </tr>
                                        @endif
                                    @endforeach
                                    <tr class="table-primary" data-dotacion-course-total>
                                        <td colspan="2" class="fw-bold">Total curso asignable</td>
                                        <td data-label="Horas aula" class="text-end fw-bold">{{ $fmt($cursoAula) }}</td>
                                        <td data-label="Aula asignada" class="text-end fw-bold text-primary">{{ $fmt($cursoAsig) }}</td>
                                        <td data-label="Saldo aula" class="text-end fw-bold {{ $cursoSaldo > 0.01 ? 'text-warning' : 'text-success' }}">{{ $fmt($cursoSaldo) }}</td>
                                        <td colspan="2" class="small text-muted">Las horas de contrato se calculan consolidadas por docente y proporción en la pestaña Docentes.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        </div>
                    </div>
                @empty
                    <div class="text-center text-muted py-4">No existen necesidades calculadas para plan de estudios.</div>
                @endforelse
            </div>
        @else
            <div class="table-responsive">
                <table class="table align-middle mb-0 dotacion-needs-table" role="table">
                    <thead class="table-light">
                        <tr>
                            <th>Necesidad</th>
                            <th>Curso / bloque</th>
                            <th class="text-end">Horas plan</th>
                            <th class="text-end">Contrato req.</th>
                            <th class="text-end">Asignado</th>
                            <th class="text-end">Saldo</th>
                            <th>Estado</th>
                            <th class="dotacion-actions-heading" scope="col">Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $item)
                            @php
                                $estado = $item['estado'] ?? ['class' => 'text-bg-secondary', 'label' => 'Pendiente'];
                                $pendingContrato = $item['horas_contrato_pendientes'] ?? $item['horas_contrato_requeridas'] ?? 0;
                                $asignadoContrato = $item['horas_contrato_asignadas_calculo'] ?? $item['horas_contrato_asignadas'] ?? 0;
                                $asignacionAutomatica = (bool) ($item['asignacion_automatica'] ?? false);
                                $esNormativa2027 = ($proceso2027Asignacion['aplica'] ?? false)
                                    && ($item['necesidad_condicionada_por_asignacion_docente'] ?? false);
                                $cursoItem = $item['curso'] ?? ($groupKey === 'pie_colaborativo'
                                    ? ($cursosDelPlan[$item['establecimiento_curso_id'] ?? 0] ?? null) : null);
                                $soloParvulariaColaborativo = $groupKey === 'pie_colaborativo' && $cursoItem instanceof \App\Models\EstablecimientoCurso
                                    && \App\Support\DotacionProfesionDocenteResolver::esCursoNt($cursoItem)
                                    && ! \App\Support\DotacionParvulariaCalculator::conJec($cursoItem);
                            @endphp
                            <tr role="row" data-dotacion-need="{{ sha1($item['key']) }}" data-section="{{ $groupKey }}" data-course="{{ $item['curso_label'] ?? 'Establecimiento' }}" data-search="{{ $item['curso_label'] ?? 'Establecimiento' }} {{ $item['titulo'] ?? '' }} {{ collect($item['asignaciones'] ?? [])->map(fn ($fila) => data_get($fila, 'docente_nombre').' '.data_get($fila, 'docente_rut'))->implode(' ') }}" data-pending="{{ (float) $pendingContrato > 0.01 || $asignacionAutomatica ? '1' : '0' }}">
                                <td role="cell" data-label="Necesidad">
                                    <div class="fw-semibold">{{ $item['titulo'] ?? 'Necesidad' }}</div>
                                    <div class="small text-muted">{{ $item['fuente'] ?? '' }}</div>
                                    @if (($item['necesidad_condicionada_por_asignacion_docente'] ?? false) && ! ($item['necesidad_activada_por_docente'] ?? false))
                                        <div class="small text-warning-emphasis mt-1">No se contabiliza como necesidad hasta asignar un docente.</div>
                                    @endif
                                </td>
                                <td role="cell" data-label="Curso / bloque">
                                    <div>{{ $item['curso_label'] ?? 'Establecimiento' }}</div>
                                    @if (!empty($item['bloque']))<div class="small text-muted">{{ $item['bloque'] }}</div>@endif
                                    @if (!empty($item['proporcion']))<span class="badge rounded-pill text-bg-light border">{{ $item['proporcion'] }}</span>@endif
                                                @if (!empty($item['origen_proporcion_label']))<div class="small text-muted mt-1">{{ $item['origen_proporcion_label'] }}</div>@endif
                                    @if ($groupKey === 'pie_colaborativo' && count($item['asignaciones'] ?? []) > 0)
                                        @php
                                            $asignacionesCursoPie = \App\Support\DotacionAsignacionPorCursoBloque::asignaciones(
                                                $items->filter(fn ($fila) => ($fila['curso_label'] ?? 'Curso sin identificar') === ($item['curso_label'] ?? 'Curso sin identificar'))
                                            );
                                        @endphp
                                        @if ($asignacionesCursoPie->isNotEmpty())
                                            @unless ($asignacionesSoloConsulta)
                                            <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.curso-bloque.destroy', $establecimiento) }}" class="mt-2" data-confirm="¿Eliminar las {{ $asignacionesCursoPie->count() }} asignaciones de trabajo colaborativo PIE en {{ $item['curso_label'] ?? 'este curso' }}? Esta acción no se puede deshacer." onsubmit="return confirm(this.dataset.confirm);">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="anio" value="{{ $anio }}">
                                                <input type="hidden" name="grupo" value="pie_colaborativo">
                                                <input type="hidden" name="curso_label" value="{{ $item['curso_label'] ?? 'Curso sin identificar' }}">
                                                <button class="btn btn-sm btn-outline-danger rounded-pill" type="submit"><i class="bi bi-trash" aria-hidden="true"></i> Eliminar asignaciones del curso ({{ $asignacionesCursoPie->count() }})</button>
                                            </form>
                                            @endunless
                                        @endif
                                    @endif
                                </td>
                                <td role="cell" data-label="Horas plan" class="text-end">{{ $item['horas_plan_requeridas'] !== null ? $fmt($item['horas_plan_requeridas']) : '—' }}</td>
                                <td role="cell" data-label="Contrato requerido" class="text-end fw-bold">{{ $fmt($item['horas_contrato_requeridas'] ?? 0) }}</td>
                                <td role="cell" data-label="Contrato asignado" class="text-end text-primary fw-semibold">{{ $fmt($asignadoContrato) }}</td>
                                <td role="cell" data-label="Saldo contrato" class="text-end {{ ($pendingContrato ?? 0) > 0.01 ? 'text-warning' : 'text-success' }} fw-semibold">{{ $fmt($pendingContrato) }}</td>
                                <td role="cell" data-label="Estado"><span class="badge rounded-pill {{ $estado['class'] ?? 'text-bg-secondary' }}">{{ $estado['label'] ?? 'Pendiente' }}</span></td>
                                <td role="cell" data-label="Acción">
                                    @if ($asignacionAutomatica)
                                        <div class="alert alert-info rounded-4 small mb-0" role="note">
                                            <div class="fw-semibold">Plaza cubierta provisionalmente</div>
                                            <div>Docente Directivo por asumir · {{ $fmt($item['horas_contrato_asignadas'] ?? 0) }} hrs contrato.</div>
                                            <div class="mt-1">Estas {{ $fmt($item['horas_contrato_requeridas'] ?? 44) }} horas cuentan como asignadas y contratadas por el establecimiento. Al asignar a una persona se retira automáticamente la plaza provisional, sin duplicar horas.</div>
                                        </div>
                                        @component('admin.dotacion-establecimiento.partials._asignacion_editor', ['soloConsulta' => $asignacionesSoloConsulta, 'editorId' => 'dotacion-editor-'.sha1($item['key'].'funcion_directiva'), 'abierto' => $esFormularioFallido($item, 'funcion_directiva'), 'accion' => 'Asignar docente directivo', 'contexto' => ($item['titulo'] ?? 'Necesidad').' · '.($item['curso_label'] ?? 'Establecimiento')])
                                        @unless ($asignacionesSoloConsulta)
                                        <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.store', $establecimiento) }}" class="vstack gap-2 mt-2 dotacion-assignment-form">
                                            @csrf
                                            @include('admin.dotacion-establecimiento.partials._asignacion_errores', ['tipoFormulario' => 'funcion_directiva'])
                                            <input type="hidden" name="anio" value="{{ $anio }}">
                                            <input type="hidden" name="tipo_asignacion" value="funcion_directiva">
                                            <input type="hidden" name="subtipo_asignacion" value="directiva">
                                            <input type="hidden" name="necesidad_key" value="{{ $item['key'] }}">
                                            <input type="hidden" name="asignatura_nombre" value="Director(a) ADP">
                                            <input type="hidden" name="dotacion_funcion_regla_id" value="{{ $item['dotacion_funcion_regla_id'] }}">
                                            <input type="hidden" name="estamento_cobertura" value="docente">
                                            <input type="hidden" name="subvencion" value="General">
                                            <input type="hidden" name="horas_contrato" value="{{ $item['horas_contrato_requeridas'] ?? 44 }}">
                                            <label class="form-label small mb-0" for="director_adp_docente_{{ $item['dotacion_funcion_regla_id'] }}">Docente directivo</label>
                                            <div class="dotacion-selector-guide"><i class="bi bi-search"></i><span><strong>Orden informativo.</strong> Busque por nombre o RUT. La lista muestra la prelación 2027 y las horas disponibles; la prioridad no bloquea la elección del docente directivo.</span></div>
                                            <select id="director_adp_docente_{{ $item['dotacion_funcion_regla_id'] }}" name="docente_rut" class="form-select form-select-sm js-dotacion-docente-select" data-placeholder="Buscar docente por nombre o RUT..." required>
                                                <option value="">Seleccione docente...</option>
                                                @include('admin.dotacion-establecimiento.partials._personal_select_referencia', ['opcionesPersonal' => \App\Support\DotacionAsignacionElegibilidad2027::candidatosParaPrelacion($docenteOptions, ['tipo_asignacion' => 'funcion_directiva'])->reject(fn ($doc) => $doc['virtual']), 'grupoPersonal' => 'Docentes vigentes', 'fasePersonal' => null, 'seleccionPersonal' => $valorFormulario($item, 'docente_rut', '', 'funcion_directiva')])
                                            </select>
                                            <div class="small text-muted">Contrato definido: {{ $fmt($item['horas_contrato_requeridas'] ?? 44) }} horas.</div>
                                            <button class="btn btn-sm btn-primary rounded-pill" type="submit" @disabled(!$asignacion2027Habilitada)><i class="bi bi-person-check"></i> Asignar docente directivo</button>
                                        </form>
                                        @endunless
                                        @endcomponent
                                    @else
                                        @component('admin.dotacion-establecimiento.partials._asignacion_editor', ['soloConsulta' => $asignacionesSoloConsulta, 'editorId' => 'dotacion-editor-'.sha1($item['key'].$item['tipo_asignacion']), 'abierto' => $esFormularioFallido($item, $item['tipo_asignacion']), 'accion' => 'Asignar horas', 'contexto' => ($item['titulo'] ?? 'Necesidad').' · '.($item['curso_label'] ?? 'Establecimiento')])
                                        @unless ($asignacionesSoloConsulta)
                                        <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.store', $establecimiento) }}" class="vstack gap-2 dotacion-assignment-form" data-dotacion-asignacion-form>
                                        @csrf
                                        @include('admin.dotacion-establecimiento.partials._asignacion_errores', ['tipoFormulario' => null])
                                        <input type="hidden" name="anio" value="{{ $anio }}">
                                        <input type="hidden" name="tipo_asignacion" value="{{ $item['tipo_asignacion'] }}">
                                        <input type="hidden" name="subtipo_asignacion" value="{{ $item['subtipo_asignacion'] }}">
                                        <input type="hidden" name="necesidad_key" value="{{ $item['key'] }}">
                                        <input type="hidden" name="establecimiento_curso_id" value="{{ $item['establecimiento_curso_id'] ?? '' }}">
                                        <input type="hidden" name="dotacion_curso_combinado_id" value="{{ $item['dotacion_curso_combinado_id'] ?? '' }}">
                                        <input type="hidden" name="dotacion_curso_combinado_asignatura_id" value="{{ $item['dotacion_curso_combinado_asignatura_id'] ?? '' }}">
                                        <input type="hidden" name="plan_estudio_id" value="{{ $item['plan_estudio_id'] ?? '' }}">
                                        <input type="hidden" name="plan_bloque_id" value="{{ $item['plan_bloque_id'] ?? '' }}">
                                        <input type="hidden" name="asignatura_id" value="{{ $item['asignatura_id'] ?? '' }}">
                                        <input type="hidden" name="asignatura_nombre" value="{{ $item['asignatura_nombre'] ?? $item['titulo'] }}">
                                        <input type="hidden" name="dotacion_funcion_id" value="{{ $item['dotacion_funcion_id'] ?? '' }}">
                                        <input type="hidden" name="dotacion_funcion_regla_id" value="{{ $item['dotacion_funcion_regla_id'] ?? '' }}">
                                        @if ($proceso2027Asignacion['aplica'] ?? false)
                                            @if (\App\Support\DotacionAsignacionElegibilidad2027::esFuncionSinPrelacion($item))
                                                <div class="dotacion-selector-guide"><i class="bi bi-sort-numeric-down"></i><span><strong>Orden informativo.</strong> La lista conserva la prelación y la antigüedad, pero la prioridad no bloquea la elección. Se validan el saldo individual, las horas de la función y el máximo del bloque.</span></div>
                                            @elseif (\App\Support\DotacionAsignacionElegibilidad2027::esTrabajoColaborativoSinPrelacion($item))
                                                <div class="dotacion-selector-guide"><i class="bi bi-person-check"></i><span><strong>Trabajo colaborativo PIE sin prelación.</strong> Puede elegir un docente habilitado con saldo contractual suficiente, sin justificación. El orden es informativo; se conservan las restricciones de perfil y el máximo del bloque.</span></div>
                                            @elseif ($groupKey === 'pie_educadora_diferencial')
                                                <div class="dotacion-selector-guide"><i class="bi bi-person-check"></i><span><strong>Bolsa de Educación Diferencial.</strong> Para cobertura docente se muestran sólo Educación Diferencial y personas sin título declarado. La prelación se aplica entre estos candidatos con saldo disponible.</span></div>
                                            @else
                                                <div class="dotacion-selector-guide"><i class="bi bi-sort-numeric-down"></i><span><strong>Selección priorizada.</strong> Busque por nombre o RUT; cada grupo titular se ordena por antigüedad y muestra el saldo contractual disponible.</span></div>
                                            @endif
                                        @endif
                                        @if (\App\Support\DotacionAsignacionElegibilidad2027::esFuncionSinPrelacion($item) && ($proceso2027Asignacion['aplica'] ?? false))
                                            <div class="form-text"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Los docentes con justificación registrada en Sobredotación para este año y establecimiento quedan excluidos de otras funciones.</div>
                                        @endif
                                        <label class="form-label small mb-0" for="estamento-necesidad-{{ $groupKey }}-{{ $loop->iteration }}">Tipo de cobertura</label>
                                        <select id="estamento-necesidad-{{ $groupKey }}-{{ $loop->iteration }}" name="estamento_cobertura" class="form-select form-select-sm js-estamento-cobertura" required>
                                            <option value="docente" @selected($valorFormulario($item, 'estamento_cobertura', 'docente') === 'docente')>Cubierto por docente</option>
                                            <option value="asistente" @selected($valorFormulario($item, 'estamento_cobertura', 'docente') === 'asistente')>Cubierto por Asistente de la Educación</option>
                                        </select>
                                        <label class="form-label small mb-0" for="personal-necesidad-{{ $groupKey }}-{{ $loop->iteration }}">Docente o asistente</label>
                                        <select id="personal-necesidad-{{ $groupKey }}-{{ $loop->iteration }}" name="docente_rut" class="form-select form-select-sm js-personal-cobertura js-dotacion-docente-select" data-placeholder="Buscar por nombre o RUT..." required>
                                            <option value="">Seleccione persona...</option>
                                            @include('admin.dotacion-establecimiento.partials._personal_select_referencia', [
                                                'opcionesPersonal' => $docenteOptions->reject(fn ($doc) => \App\Support\DotacionAsignacionElegibilidad2027::excluidoDeOtrasFunciones($doc, $item))->filter(fn ($doc) =>
                                                    (!$doc['virtual'] || $doc['cupo_bloque'] === \App\Services\Dotacion\NoRenovacionService::bloqueAsignacion([...$item, 'establecimientoCurso' => $cursoItem, 'asignatura_nombre' => $item['asignatura_nombre'] ?? $item['titulo'] ?? ''], $doc)
                                                        || (!$soloParvulariaColaborativo && \App\Support\DotacionAsignacionElegibilidad2027::cupoDiferencialPuedeCubrirTrabajoColaborativo($doc, $item)))
                                                    && (!(($proceso2027Asignacion['aplica'] ?? false) && $groupKey === 'pie_educadora_diferencial') || $doc['elegible_bolsa_diferencial'])
                                                ),
                                                'grupoPersonal' => 'Docentes vigentes y por contratar', 'fasePersonal' => null, 'seleccionPersonal' => $valorFormulario($item, 'docente_rut', ''),
                                            ])
                                            @include('admin.dotacion-establecimiento.partials._personal_select_referencia', ['opcionesPersonal' => $asistenteOptions, 'grupoPersonal' => 'Asistentes de la Educación', 'fasePersonal' => null, 'seleccionPersonal' => $valorFormulario($item, 'docente_rut', '')])
                                        </select>
                                        <div class="row g-2">
                                            <div class="col">
                                                <label class="form-label small mb-1" for="contrato-necesidad-{{ $groupKey }}-{{ $loop->iteration }}">Horas de contrato</label>
                                                <input id="contrato-necesidad-{{ $groupKey }}-{{ $loop->iteration }}" type="number" name="horas_contrato" step="{{ $esNormativa2027 ? '0.01' : '0.25' }}" min="{{ $esNormativa2027 ? '0.01' : '0.25' }}" @if ($esNormativa2027) max="{{ $pendingContrato }}" @endif class="form-control form-control-sm" value="{{ $valorFormulario($item, 'horas_contrato', $pendingContrato > 0 || $esNormativa2027 ? $pendingContrato : ($item['horas_contrato_requeridas'] ?? 0)) }}" placeholder="Horas contrato" @disabled($esNormativa2027 && $pendingContrato <= 0)>
                                            </div>
                                            <div class="col">
                                                <label class="form-label small mb-1" for="subvencion-necesidad-{{ $groupKey }}-{{ $loop->iteration }}">Subvención</label>
                                                <select id="subvencion-necesidad-{{ $groupKey }}-{{ $loop->iteration }}" name="subvencion" class="form-select form-select-sm">
                                                    @foreach ($subvencionesOptions as $subvencion)
                                                        <option value="{{ $subvencion }}" @selected($valorFormulario($item, 'subvencion', $item['subvencion'] ?? 'General') === $subvencion)>{{ $subvencion }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>
                                        <label class="form-label small mb-0" for="observacion-{{ sha1($item['key'].null) }}">Observación opcional</label>
                                        <input id="observacion-{{ sha1($item['key'].null) }}" type="text" name="observacion" class="form-control form-control-sm" placeholder="Observación opcional" value="{{ $valorFormulario($item, 'observacion', '', null) }}">
                                        @if ($esNormativa2027 && $pendingContrato <= 0)
                                            <div class="form-text">No quedan horas de la definición por asignar. Revise las asignaciones registradas para realizar cambios.</div>
                                        @endif
                                        <button class="btn btn-sm btn-primary rounded-pill" type="submit" @disabled(!$asignacion2027Habilitada || ($esNormativa2027 && $pendingContrato <= 0))><i class="bi bi-plus-circle"></i> Asignar</button>
                                        </form>
                                        @endunless
                                        @endcomponent
                                    @endif
                                </td>
                            </tr>
                            @if (count($item['asignaciones'] ?? []) > 0)
                                <tr data-dotacion-related="{{ sha1($item['key']) }}">
                                    <td colspan="8" class="bg-light">
                                        <div class="small fw-semibold mb-2">Asignaciones registradas</div>
                                        <div class="table-responsive">
                                            <table class="table table-sm mb-0">
                                                <thead><tr><th>Personal</th><th>Estamento</th><th>Subvención</th><th class="text-end">Horas plan</th><th class="text-end">Horas contrato</th><th>Obs.</th><th></th></tr></thead>
                                                <tbody>
                                                    @foreach ($item['asignaciones'] as $asig)
                                                        <tr>
                                                            <td>{{ $asig->docente_nombre }}<div class="text-muted small">{{ $asig->docente_rut }}</div>@if($asig->tipo_asignacion === 'plan_estudio')<div class="small text-primary">{{ $asig->proporcion_aplicada ?: 'Regla no informada' }}</div>@endif</td>
                                                            <td><span class="badge rounded-pill {{ ($asig->estamento_cobertura ?? 'docente') === 'asistente' ? 'text-bg-info' : 'text-bg-primary' }}">{{ ($asig->estamento_cobertura ?? 'docente') === 'asistente' ? 'Asistente' : 'Docente' }}</span></td>
                                                            <td>{{ $asig->subvencion }}</td>
                                                            <td class="text-end">{{ $asig->horas_plan_pedagogicas !== null ? $fmt($asig->horas_plan_pedagogicas) : '—' }}</td>
                                                            <td class="text-end fw-semibold">{{ $fmt($asig->horas_contrato) }}</td>
                                                            <td>{{ $asig->observacion }}</td>
                                                            <td class="text-end">
                                                                @if (data_get($asig, 'asignacion_automatica', false))
                                                                    <span class="badge rounded-pill text-bg-primary">Automática</span>
                                                                @else
                                                                    @unless ($asignacionesSoloConsulta)
                                                                    <form method="POST" action="{{ route('admin.dotacion-establecimiento.asignaciones.destroy', [$establecimiento, $asig]) }}" data-confirm="¿Eliminar la asignación de {{ $asig->docente_nombre }}: {{ $asig->asignatura_nombre }} ({{ $fmt($asig->horas_contrato) }} h de contrato)?" onsubmit="return confirm(this.dataset.confirm);">
                                                                        @csrf
                                                                        @method('DELETE')
                                                                        <button class="btn btn-sm btn-outline-danger rounded-pill" type="submit" aria-label="Eliminar asignación de {{ $asig->docente_nombre }}"><i class="bi bi-trash" aria-hidden="true"></i></button>
                                                                    </form>
                                                                    @endunless
                                                                @endif
                                                            </td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr><td colspan="8" class="text-center text-muted py-4">No existen necesidades calculadas para este bloque.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
        </div>
    </div>
@endforeach

@foreach ($catalogosPersonal as $catalogoId => $catalogo)
    <template id="{{ $catalogoId }}" data-dotacion-personal-catalogo>
        <optgroup label="{{ $catalogo['grupo'] }}">
            @foreach ($catalogo['opciones'] as $doc)
                @include('admin.dotacion-establecimiento.partials._personal_select_opcion', ['opcionPersonal' => $doc, 'fasePersonal' => $catalogo['fase'], 'opcionSeleccionada' => false])
            @endforeach
        </optgroup>
    </template>
@endforeach

</div>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const visible = element => !element.closest('.collapse:not(.show), [hidden], details:not([open])');
    const prepararOpciones = element => element.dispatchEvent(new Event('dotacion:prepare-personal', { bubbles: true }));
    let initPersonalSelect = function (element) { if (visible(element)) prepararOpciones(element); };
    if (window.jQuery && window.jQuery.fn && window.jQuery.fn.select2) {
        const $ = window.jQuery;
        const optionData = function (item) {
            const option = $(item.element);

            return {
                nombre: option.data('nombre') || item.text,
                rut: option.data('rut') || '',
                estamento: option.data('estamento') || '',
                funcion: option.data('funcion') || '',
                titulo: option.data('titulo') || '',
                prioridad: option.data('prioridad-label') || '',
                antiguedad: option.data('antiguedad') || '',
                fase: option.data('fase-plan') || '',
                disponibleFase: option.data('fase-disponible'),
                titular: option.data('titular-disponible'),
                contrata: option.data('contrata-disponible'),
            };
        };
        const templateResult = function (item) {
            if (!item.id || !item.element) {
                return item.text;
            }

            const data = optionData(item);
            const result = $('<div>', { class: 'dotacion-personal-option' });
            const name = $('<div>', { class: 'dotacion-personal-option__name' })
                .text(data.nombre + (data.rut ? ' · ' + data.rut : ''));
            const meta = $('<div>', { class: 'dotacion-personal-option__meta' });

            if (data.prioridad) {
                meta.append($('<span>', { class: 'dotacion-personal-option__priority' }).text(data.prioridad));
                meta.append($('<span>').text(data.antiguedad ? 'Antigüedad: ' + data.antiguedad : 'Sin antigüedad'));
            } else if (data.estamento === 'asistente') {
                meta.append($('<span>').text('Asistente de la Educación'));
            }
            if (data.titulo) {
                meta.append($('<span>').text(data.titulo));
            } else if (data.funcion) {
                meta.append($('<span>').text(data.funcion));
            }
            const disponible = data.estamento === 'asistente'
                ? 'Contrato AAEE disponible: ' + (data.contrata || '0') + ' h'
                : data.fase === 'titular'
                ? 'Disponible para asignar: ' + (data.disponibleFase || '0') + ' h · ' + (data.titular || '0') + ' titular + ' + (data.contrata || '0') + ' contrata'
                : data.fase === 'preferente'
                ? 'Disponible para asignar: ' + (data.disponibleFase || '0') + ' h · ' + (data.titular || '0') + ' titular + ' + (data.contrata || '0') + ' contrata'
                : (data.fase === 'contrata'
                    ? 'Contrata disponible: ' + (data.contrata || '0') + ' h'
                    : 'Disponible: ' + (data.titular || '0') + ' titular + ' + (data.contrata || '0') + ' contrata');
            meta.append($('<span>', { class: 'dotacion-personal-option__availability' }).text(disponible));

            return result.append(name, meta);
        };
        const templateSelection = function (item) {
            if (!item.id || !item.element) {
                return item.text;
            }

            const data = optionData(item);
            return $('<span>', { class: 'dotacion-personal-selection' })
                .text(data.nombre + (data.rut ? ' · ' + data.rut : ''));
        };

        initPersonalSelect = function (element) {
            if (!visible(element) || $(element).hasClass('select2-hidden-accessible')) return;
            prepararOpciones(element);
            $(element).select2({
                theme: 'bootstrap-5',
                width: '100%',
                placeholder: element.dataset.placeholder || 'Buscar por nombre o RUT...',
                allowClear: true,
                minimumResultsForSearch: 0,
                dropdownCssClass: 'dotacion-personal-dropdown',
                language: {
                    noResults: function () { return 'No se encontraron personas con ese nombre o RUT.'; },
                    searching: function () { return 'Buscando personas…'; },
                },
                templateResult: templateResult,
                templateSelection: templateSelection,
            });
            const label = element.labels[0]?.textContent.trim() || 'Docente o asistente';
            $(element).next('.select2-container').find('.select2-selection').attr('aria-label', label);
            $(element).off('select2:open.dotacionLabels').on('select2:open.dotacionLabels', function () {
                $('.dotacion-personal-dropdown .select2-search__field').attr('aria-label', 'Buscar: ' + label);
            });
        };
    }
    const initCoverageForm = function (form) {
        if (!visible(form) || form.dataset.personalInitialized) return;
        const estamento = form.querySelector('.js-estamento-cobertura');
        const personal = form.querySelector('.js-personal-cobertura');
        const contratoAaee = form.querySelector('.js-horas-contrato-aaee');
        const ayudaAaee = form.querySelector('.js-ayuda-aaee');

        if (!estamento || !personal) {
            return;
        }
        prepararOpciones(personal);
        form.dataset.personalInitialized = '1';
        const personalOptions = Array.from(personal.querySelectorAll('option[data-estamento]'), function (option) {
            return option.cloneNode(true);
        });
        const sync = function () {
            const selectedEstamento = estamento.value || 'docente';
            const selectedOption = personal.options[personal.selectedIndex];
            const selectedValue = selectedOption && selectedOption.dataset.estamento === selectedEstamento
                ? selectedOption.value
                : '';
            if (window.jQuery && window.jQuery(personal).hasClass('select2-hidden-accessible')) {
                window.jQuery(personal).select2('destroy');
            }
            const placeholder = new Option('Seleccione persona...', '');
            const group = document.createElement('optgroup');
            group.label = selectedEstamento === 'asistente'
                ? 'Asistentes de la Educación'
                : (personal.dataset.fasePlan === 'preferente'
                    ? 'Docentes con saldo según prelación'
                    : (personal.dataset.fasePlan === 'titular'
                    ? 'Docentes con horas titulares disponibles'
                    : (personal.dataset.fasePlan === 'contrata'
                        ? 'Docentes con horas a contrata disponibles'
                        : 'Docentes vigentes y por contratar')));
            personal.replaceChildren(placeholder, group);
            personalOptions.forEach(function (option) {
                if (option.dataset.estamento === selectedEstamento) {
                    group.appendChild(option.cloneNode(true));
                }
            });
            personal.value = selectedValue;
            initPersonalSelect(personal);

            if (contratoAaee) {
                const isAaee = selectedEstamento === 'asistente';
                contratoAaee.disabled = !isAaee;
                contratoAaee.required = isAaee;
                if (!isAaee) {
                    contratoAaee.value = '';
                }
                if (ayudaAaee) {
                    ayudaAaee.classList.toggle('d-none', !isAaee);
                }
            }
            personal.dispatchEvent(new Event('change', { bubbles: true }));
        };

        estamento.addEventListener('change', sync);
        sync();
    };
    const initVisible = function (scope) {
        scope.querySelectorAll('[data-dotacion-asignacion-form]').forEach(initCoverageForm);
        scope.querySelectorAll('.js-dotacion-docente-select:not(.js-personal-cobertura)').forEach(initPersonalSelect);
    };
    const root = document.querySelector('[data-dotacion-asignacion]');
    if (!root) return;
    initVisible(root);
    root.addEventListener('shown.bs.collapse', event => initVisible(event.target));
    root.addEventListener('dotacion:visibility', event => initVisible(event.target));
    root.addEventListener('toggle', function (event) {
        if (event.target.matches('[data-dotacion-editor]') && event.target.open) initVisible(event.target);
    }, true);
});
</script>
@endpush
