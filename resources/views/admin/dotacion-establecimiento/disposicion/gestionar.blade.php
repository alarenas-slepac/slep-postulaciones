@extends('layouts.app')
@push('styles')
    @vite('resources/js/dotacion-disposicion.js')
@endpush
@section('content')
@php
    $fmt = fn ($v) => \App\Support\DotacionEstablecimientoCalculator::formatHoras($v);
    $origen = array_intersect_key($fila, array_flip(['anio', 'origen_id', 'rut', 'bloque', 'tipo_horas']));
    $contexto = $origen + ($desdeSupresiones ? ['desde_supresiones' => 1] : []);
    $urlGestion = route('admin.dotacion-establecimiento.disposicion.gestionar', $contexto);
    $urlVolver = $volverSupresiones ?? route('admin.dotacion-establecimiento.disposicion.index', ['anio' => $anio, 'bloque' => $fila['bloque']]);
    $usuario = fn ($u) => $u ? trim(implode(' ', [$u->nombres, $u->apellido_paterno, $u->apellido_materno])) : 'Usuario no disponible';
@endphp
<div class="slep-listing" data-slep-listing data-disposicion>
    <header class="slep-listing__header"><div class="slep-listing__heading"><span class="slep-listing__icon"><i class="bi bi-signpost-split" aria-hidden="true"></i></span><div><p class="slep-listing__eyebrow">{{ $bloques[$fila['bloque']] }} · {{ $anio }}</p><h1>{{ $corregir ? 'Corregir distribución' : ($desdeSupresiones ? 'Destinar docente' : 'Asignar establecimiento') }}</h1><p class="mb-0">{{ $fila['nombre'] }} · {{ $fila['rut'] }}</p></div></div><a class="slep-listing__button slep-listing__button--secondary" href="{{ $urlVolver }}">{{ $desdeSupresiones ? 'Volver a Docentes a Suprimir' : 'Volver a la nómina' }}</a></header>
    @if(session('success'))<div class="alert alert-success rounded-4" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="slep-listing__notice slep-listing__notice--danger" data-slep-errors tabindex="-1" role="alert"><strong>Revise los datos.</strong><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @if(! $fila['finalizado'])<div class="alert alert-warning rounded-4" role="alert">El establecimiento de origen no está revisado y finalizado para {{ $anio }}. Puede consultar y anular el historial; vuelva a finalizar la revisión para distribuir o corregir horas.</div>@endif
    @if($fila['exceso'] > 0)<div class="alert alert-warning rounded-4" role="alert">El saldo de origen cambió. Hay {{ $fmt($fila['exceso']) }} h distribuidas de más. Corrija o anule las distribuciones antes de incorporar nuevas horas.</div>@endif
    <section class="slep-listing__panel p-4" aria-labelledby="dis-antecedente"><h2 id="dis-antecedente" class="mb-3">Antecedentes de origen</h2><div class="row g-3"><div class="col-md-6"><strong>RBD {{ $fila['rbd'] }} · {{ $fila['establecimiento'] }}</strong><div>{{ $fila['funcion'] }} · {{ $fila['titulo'] }}</div><div>{{ $fila['tipo'] }} · {{ $fila['situacion'] }}</div></div><div class="col-md-6"><div>Horas a justificar: <strong>{{ $fmt($fila['horas']) }} h</strong></div><div>Distribuidas: {{ $fmt($fila['distribuidas']) }} h · Disponibles: <strong>{{ $fmt($fila['saldo']) }} h</strong></div></div></div><h3 class="mt-4">Justificación</h3><span class="slep-status-pill slep-status-pill--{{ $fila['estado_justificacion'] === 'Vigente' ? 'success' : 'warning' }}">{{ $fila['estado_justificacion'] }}</span><p class="mt-2 mb-0 text-break" style="white-space: pre-line">{{ $fila['justificacion'] }}</p></section>
    @if($desdeSupresiones && ! $justificacionVigente)
        <div class="alert alert-warning rounded-4" role="alert">Para destinar o corregir horas se requiere una justificación de origen vigente.</div>
    @elseif($maximo > 0 && (! $fila['exceso'] || $corregir))
        <section class="slep-listing__panel" aria-labelledby="dis-filtros-destino">
            <div class="slep-listing__panel-header"><div><h2 id="dis-filtros-destino">Buscar establecimientos de destino</h2><p class="mb-0 slep-listing__muted">Filtre las horas asignadas y las contratas que se muestran como referencia.</p></div></div>
            <form method="GET" class="slep-listing__filters" data-slep-filter-form>
                @foreach($contexto as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
                @if($corregir)<input type="hidden" name="corregir" value="{{ $corregir->id }}">@endif
                <div class="row g-3">
                    <div class="col-lg-4"><label class="form-label" for="dis-destino-titulo">Título</label><select class="form-select" id="dis-destino-titulo" name="destino_titulo" data-slep-select="search"><option value="">Todos los títulos</option>@foreach($titulosDestino as $titulo)<option value="{{ $titulo }}" @selected(($filtrosDestino['destino_titulo'] ?? '') === $titulo)>{{ $titulo }}</option>@endforeach</select></div>
                    <div class="col-lg-4"><label class="form-label" for="dis-destino-nivel">Nivel de enseñanza</label><select class="form-select" id="dis-destino-nivel" name="destino_nivel" data-slep-select="search"><option value="">Todos los niveles</option>@foreach($niveles as $key => $label)<option value="{{ $key }}" @selected(($filtrosDestino['destino_nivel'] ?? '') === $key)>{{ $label }}</option>@endforeach<option value="sin_informar" @selected(($filtrosDestino['destino_nivel'] ?? '') === 'sin_informar')>Sin nivel informado</option></select></div>
                    <div class="col-lg-4"><label class="form-label" for="dis-destino-area">Área de enseñanza</label><select class="form-select" id="dis-destino-area" name="destino_area" data-slep-select="search"><option value="">Todas las áreas</option>@foreach($areasDestino as $area)<option value="{{ $area }}" @selected(($filtrosDestino['destino_area'] ?? '') === $area)>{{ $area }}</option>@endforeach<option value="sin_informar" @selected(($filtrosDestino['destino_area'] ?? '') === 'sin_informar')>Sin área informada</option></select></div>
                </div>
                <div class="slep-listing__filter-actions"><p class="mb-0 slep-listing__muted">Nivel según el curso de la asignación o su declaración; área según la asignatura registrada. Los antecedentes no informados permanecen identificados.</p><div class="slep-listing__actions"><a class="slep-listing__button slep-listing__button--secondary" href="{{ $corregir ? route('admin.dotacion-establecimiento.disposicion.gestionar', $contexto + ['corregir' => $corregir->id]) : $urlGestion }}">Limpiar</a><button class="slep-listing__button slep-listing__button--primary" data-slep-submit type="submit"><span data-slep-submit-label>Buscar</span></button></div></div>
            </form>
        </section>
        <section class="slep-listing__panel" aria-labelledby="dis-formulario"><div class="slep-listing__panel-header"><h2 id="dis-formulario">{{ $corregir ? 'Nueva versión de la distribución #'.$corregir->id : 'Registrar destino' }}</h2></div>
            <form method="POST" action="{{ $corregir ? route('admin.dotacion-establecimiento.disposicion.update', $corregir->id) : route('admin.dotacion-establecimiento.disposicion.store') }}" class="slep-listing__filters">
                @csrf @if($corregir) @method('PUT') @endif
                @foreach($contexto as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
                <input type="hidden" name="solicitud_uuid" value="{{ old('solicitud_uuid', (string) \Illuminate\Support\Str::uuid()) }}">
                @foreach($filtrosDestino as $key => $value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label" for="dis-destino">Establecimiento de destino *</label>
                        <select class="form-select @error('destino_id') is-invalid @enderror" id="dis-destino" name="destino_id" data-slep-select="search" data-disposicion-destino aria-describedby="dis-destino-ayuda" required>
                            <option value="">Seleccione un establecimiento</option>
                            @foreach($destinos as $destino)
                                @php
                                    $resumenDestino = collect($destino['bloques'])->map(fn ($b) => array_intersect_key($b, array_flip(['cupos', 'contrata', 'personas_cupos', 'personas_contrata'])))->all();
                                    $detalleDestino = collect($destino['bloques'])->flatMap(fn ($b) => $b['detalles'] ?? []);
                                @endphp
                                <option value="{{ $destino['id'] }}" data-nombre="{{ $destino['rbd'].' · '.$destino['nombre'] }}" data-resumen="{{ json_encode($resumenDestino) }}" data-cupos="{{ json_encode($destino['cupos_destino']) }}" @selected(old('destino_id', $corregir?->destino_id ?? $fila['destino_propuesto_id'] ?? null) == $destino['id'])>
                                    {{ $destino['rbd'] }} · {{ $destino['nombre'] }}
                                    · Por contratar: {{ $fmt(collect($destino['bloques'])->sum('cupos')) }} h asignadas
                                    · Contratas: {{ $detalleDestino->where('tipo', 'contrata')->unique('persona')->count() }}
                                    · Horas renovables: {{ $fmt(collect($destino['bloques'])->sum('contrata')) }} h
                                </option>
                            @endforeach
                        </select>
                        @if($destinos->isEmpty())<p class="small text-warning-emphasis mt-2">{{ array_filter($filtrosDestino) ? 'No hay destinos que coincidan con estos filtros. Limpie o cambie la selección.' : 'No hay otros establecimientos revisados y finalizados para '.$anio.'. Registre su revisión en la vista general de dotación.' }}</p>@endif
                        <p class="form-text" id="dis-destino-ayuda">
                            @if($desdeSupresiones)
                                Puede elegir cualquier establecimiento con revisión finalizada y distinto del origen, incluso si carece de cupos disponibles.
                            @else
                                Seleccione un establecimiento y luego su cupo de destino en Planes de Estudio, PIE o Educación Parvularia. Se incluyen sólo horas asignadas a cupos y contratas renovables de {{ $anio }}. Se excluyen Director, Inspector, UTP, Coordinación PIE, Convivencia Educativa y docentes con fuero maternal o gremial.
                            @endif
                        </p>
                        @error('destino_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4"><label class="form-label" for="dis-horas">Horas a distribuir *</label><input class="form-control @error('horas') is-invalid @enderror" id="dis-horas" name="horas" type="number" min="0.01" max="{{ $maximo }}" step="0.01" value="{{ old('horas', $corregir?->horas) }}" aria-describedby="dis-horas-ayuda" required><p class="form-text" id="dis-horas-ayuda">Máximo de origen: {{ $fmt($maximo) }} h. Admite hasta 2 decimales.@if($corregir) Incluye las horas de esta distribución que se reemplazará.@endif</p>@error('horas')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>
                    <div class="col-12">
                        <label class="form-label" for="dis-cupo">{{ $desdeSupresiones ? 'Cupo de destino (opcional)' : 'Cupo de destino *' }}</label>
                        <select class="form-select @error('destino_cupo') is-invalid @enderror" id="dis-cupo" name="destino_cupo" data-slep-select="search" data-disposicion-cupo aria-describedby="dis-cupo-ayuda" @required(!$desdeSupresiones && (!$corregir || !empty($corregir->antecedente['destino_cupo'])))>
                            <option value="">{{ $desdeSupresiones ? 'Sin cupo vinculado' : ($corregir && empty($corregir->antecedente['destino_cupo']) ? 'Sin cupo vinculado (registro histórico)' : 'Seleccione un cupo disponible') }}</option>
                            @foreach($destinos as $destino)
                                <optgroup label="{{ $destino['rbd'].' · '.$destino['nombre'] }}" data-destino-id="{{ $destino['id'] }}">
                                    @foreach($destino['cupos_destino'] as $cupo)
                                        <option value="{{ $cupo['clave'] }}" @disabled($cupo['disponibles'] <= 0) @selected(old('destino_cupo', $corregir?->antecedente['destino_cupo']['clave'] ?? '') === $cupo['clave'])>{{ $cupo['label'] }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <p class="form-text" id="dis-cupo-ayuda">
                            @if($desdeSupresiones) Seleccione un cupo si desea vincularlo a la destinación. @endif
                            Puede destinar más horas que las disponibles en el cupo, hasta el saldo del docente de origen. Las horas vinculadas se descuentan para otras destinaciones. Los cupos cubiertos aparecen como «Ya destinado».
                            @if($corregir) Para corregir, la disponibilidad incluye las horas de la versión que se reemplazará. @endif
                        </p>
                        @error('destino_cupo')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <p class="slep-record-state slep-record-state--info mt-3 mb-0" data-disposicion-excedente role="status" hidden></p>
                    </div>
                    <div class="col-12">@include('admin.dotacion-establecimiento.disposicion._destino-resumen')</div>
                    <div class="col-12">
                        <label class="form-label" for="dis-observacion">{{ $desdeSupresiones ? 'Observaciones *' : 'Observación' }}</label>
                        <textarea class="form-control @error('observacion') is-invalid @enderror" id="dis-observacion" name="observacion" rows="3" maxlength="3000" @required($desdeSupresiones) @if($desdeSupresiones) aria-describedby="dis-observacion-ayuda" @endif>{{ old('observacion', $corregir?->observacion) }}</textarea>
                        @if($desdeSupresiones)<p class="form-text" id="dis-observacion-ayuda">Indique el motivo de la destinación.</p>@endif
                        @error('observacion')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @if($corregir)<div class="col-12"><label class="form-label" for="dis-motivo-correccion">Motivo de la corrección *</label><textarea class="form-control @error('motivo_correccion') is-invalid @enderror" id="dis-motivo-correccion" name="motivo_correccion" rows="2" minlength="10" maxlength="1000" required>{{ old('motivo_correccion') }}</textarea><p class="form-text">La versión anterior quedará anulada y ambas se conservarán en el historial.</p>@error('motivo_correccion')<div class="invalid-feedback">{{ $message }}</div>@enderror</div>@endif
                </div>
                <div class="slep-listing__filter-actions"><p class="mb-0 slep-listing__muted">Se conservarán el contrato, las horas y el establecimiento del registro de origen.</p><div class="slep-listing__actions"><a class="slep-listing__button slep-listing__button--secondary" href="{{ $volverSupresiones ?? $urlGestion }}">Cancelar</a><button class="slep-listing__button slep-listing__button--primary" type="submit" @disabled($destinos->isEmpty())>{{ $corregir ? 'Guardar corrección' : ($desdeSupresiones ? 'Guardar destinación' : 'Guardar distribución') }}</button></div></div>
            </form>
        </section>
    @else<div class="alert alert-info rounded-4">{{ $fila['finalizado'] ? 'No hay saldo disponible para nuevas distribuciones.' : 'La distribución está suspendida hasta finalizar la revisión anual del origen.' }} Puede revisar el historial y anular registros activos.</div>@endif
    <section class="slep-listing__panel p-4" aria-labelledby="dis-historial"><h2 id="dis-historial" class="mb-3">Destinos e historial</h2>
        @forelse($fila['historial'] as $registro)
            <article class="border rounded-4 p-3 mb-3">
                <div class="d-flex justify-content-between flex-wrap gap-2"><h3>#{{ $registro->id }} · {{ $registro->destino?->rbd }} · {{ $registro->destino?->nombre_establecimiento ?? 'Establecimiento no disponible' }}</h3><span class="slep-status-pill slep-status-pill--{{ $registro->anulada_at ? 'neutral' : 'success' }}">{{ $registro->anulada_at ? 'Anulada' : 'Activa' }} · {{ $fmt($registro->horas) }} h</span></div>
                <p class="small mb-2">Registrada por {{ $usuario($registro->creador) }} · {{ $registro->created_at?->format('d-m-Y H:i') }}@if($registro->reemplaza_id) · Reemplaza #{{ $registro->reemplaza_id }}@endif</p>
                @if($cupoRegistrado = $registro->antecedente['destino_cupo'] ?? null)
                    <p class="mb-2"><strong>Cupo vinculado:</strong> {{ $bloques[$cupoRegistrado['bloque']] ?? $cupoRegistrado['bloque'] }} · {{ $cupoRegistrado['nombre'] }} · {{ $cupoRegistrado['titulo'] }}<br>
                        <span class="small">Requerimiento: {{ $fmt($cupoRegistrado['horas']) }} h · Disponibles al vincular: {{ $fmt($cupoRegistrado['disponibles']) }} h · Horas destinadas sobre disponibilidad: {{ $fmt(max(0, (float) $registro->horas - $cupoRegistrado['disponibles'])) }} h.</span>
                    </p>
                @elseif(! empty($registro->antecedente['desde_supresiones']))
                    <p class="small slep-listing__muted">Destinación sin cupo vinculado.</p>
                @else<p class="small slep-listing__muted">Registro histórico sin cupo vinculado.</p>@endif
                @if($registro->observacion)<p class="text-break" style="white-space: pre-line">{{ $registro->observacion }}</p>@endif
                <details class="mb-2"><summary>Ver antecedente al distribuir</summary><p class="mt-2 mb-0 text-break" style="white-space: pre-line">{{ $registro->antecedente['tipo'] ?? '' }} · {{ $fmt($registro->antecedente['horas'] ?? 0) }} h de origen · {{ $registro->antecedente['situacion'] ?? '' }}<br>{{ $registro->antecedente['justificacion'] ?? 'Sin justificación' }}</p></details>
                @if($registro->anulada_at)<p class="small mb-0 text-break">Anulada por {{ $usuario($registro->anulador) }} · {{ $registro->anulada_at->format('d-m-Y H:i') }} · {{ $registro->motivo_anulacion }}</p>
                @else
                    <div class="slep-listing__actions mt-3">@if(empty($fila['sin_origen']) && $fila['finalizado'] && (! $desdeSupresiones || $justificacionVigente))<a class="slep-listing__button slep-listing__button--secondary" href="{{ route('admin.dotacion-establecimiento.disposicion.gestionar', $contexto + ['corregir' => $registro->id]) }}">Corregir distribución</a>@endif</div>
                    <details class="mt-3" @if((int) old('registro_anular') === (int) $registro->id) open @endif><summary>Anular esta distribución</summary><form class="mt-3" method="POST" action="{{ route('admin.dotacion-establecimiento.disposicion.anular', $registro->id) }}">@csrf<input type="hidden" name="anio" value="{{ $anio }}"><input type="hidden" name="registro_anular" value="{{ $registro->id }}"><label class="form-label" for="dis-anular-{{ $registro->id }}">Motivo de anulación *</label><textarea class="form-control" id="dis-anular-{{ $registro->id }}" name="motivo" rows="2" minlength="10" maxlength="1000" required>{{ (int) old('registro_anular') === (int) $registro->id ? old('motivo') : '' }}</textarea><p class="form-text mb-3">Liberará {{ $fmt($registro->horas) }} h distribuidas. El registro permanecerá en el historial.</p><button class="btn btn-outline-danger rounded-3" type="submit">Confirmar anulación</button></form></details>
                @endif
            </article>
        @empty<p class="mb-0 slep-listing__muted">Este docente aún no tiene distribuciones registradas para este año, bloque y tipo de horas.</p>@endforelse
    </section>
</div>
@endsection
