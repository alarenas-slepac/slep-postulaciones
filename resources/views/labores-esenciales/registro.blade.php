@extends('layouts.app', ['title' => 'Labores esenciales'])

@section('content')
<div class="slep-listing" data-slep-listing>
    @include('labores-esenciales._encabezado', [
        'descripcion' => $establecimiento->nombre_establecimiento.' · RBD '.$establecimiento->rbd.' · '.$establecimiento->comuna,
    ])

    @include('labores-esenciales._calendario')

    @if (! $registroHabilitado)
        @include('labores-esenciales._solo_lectura')
    @else
    @php
        $usarAnterior = ! $errors->has('revision') && old('fecha') === $fecha;
        $sinPersonal = $usarAnterior ? old('sin_personal') == 1 : $reporte?->cantidad === 0;
        $filasVisibles = max($maximo, $nomina->count());
    @endphp
    <section class="slep-listing__panel" id="reporte" aria-labelledby="nomina-titulo">
        <div class="slep-listing__panel-header">
            <div>
                <h2 id="nomina-titulo">{{ ucfirst($dias[$fecha]->isoFormat('dddd D [de] MMMM [de] YYYY')) }}</h2>
                <p class="slep-listing__muted mb-0">Puedes informar hasta {{ $maximo }} asistentes por día. Elige primero la labor y luego a la persona.</p>
            </div>
            @if ($reporte)
                <span class="slep-status-pill slep-status-pill--success">
                    <i class="bi bi-check-circle" aria-hidden="true"></i> Enviado el {{ $reporte->updated_at->format('d/m/Y H:i') }}
                </span>
            @else
                <span class="slep-status-pill slep-status-pill--neutral">Pendiente de envío</span>
            @endif
        </div>
        @if ($elegibles->isEmpty())
            <div class="slep-listing__empty">
                <i class="bi bi-person-x" aria-hidden="true"></i>
                <h3>No hay asistentes disponibles</h3>
                <p class="slep-listing__muted mb-0">El último padrón vigente del establecimiento no tiene asistentes habilitados para estas labores.</p>
                @if ($nomina->isNotEmpty())
                    <p class="mb-0 mt-2">Se conserva la nómina anterior con {{ $nomina->count() }} {{ $nomina->count() === 1 ? 'asistente' : 'asistentes' }}. Enviar sin personal reemplazará esa nómina.</p>
                @endif
            </div>
        @else
            <div class="slep-listing__legend align-items-center">
                <span class="slep-status-pill slep-status-pill--info">
                    <i class="bi bi-people" aria-hidden="true"></i>
                    {{ $elegibles->count() }} {{ $elegibles->count() === 1 ? 'asistente disponible' : 'asistentes disponibles' }}
                </span>
                <span class="small">Padrón {{ substr($elegibles->first()['periodo_padron'], -2) }}/{{ substr($elegibles->first()['periodo_padron'], 0, 4) }} · Los profesionales solo están disponibles para apoyo a matrícula escolar.</span>
            </div>
        @endif
        <form id="nomina-verano" class="slep-listing__filters" action="{{ route('labores-esenciales.guardar') }}"
              method="post" data-slep-saving="Enviando…" autocomplete="off">
            @csrf
            @method('PUT')
            <input type="hidden" name="fecha" value="{{ $fecha }}">
            <input type="hidden" name="revision" value="{{ $revision }}">
            <div class="form-check mb-3">
                <input type="checkbox" class="form-check-input @error('sin_personal') is-invalid @enderror"
                       id="sin-personal" name="sin_personal" value="1" @checked($sinPersonal) aria-describedby="ayuda-sin-personal">
                <label for="sin-personal" class="form-check-label fw-bold">Este día no habrá personal (0 personas)</label>
                <div id="ayuda-sin-personal" class="form-text">
                    Marca esta opción y envía el reporte para informar cero personas.
                    @if ($nomina->isNotEmpty()) El envío reemplazará la nómina de este día. @endif
                    <noscript>Deja las filas vacías para informar cero.</noscript>
                </div>
                @error('sin_personal')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
            @if ($elegibles->isNotEmpty())
                <p class="mb-3 small" id="nomina-ayuda">Asigna una labor por persona. Puedes repetir una labor entre personas y seleccionar al mismo asistente en otros días.</p>
                @if ($filasVisibles > $maximo)
                    <p class="alert alert-warning rounded-3" role="status">
                        El reporte conserva las {{ $nomina->count() }} personas informadas. Para actualizarlo, deja como máximo {{ $maximo }} personas.
                    </p>
                @endif
                @for ($i = 0; $i < $filasVisibles; $i++)
                    @php
                        $guardado = $nomina->get($i);
                        $rut = $usarAnterior ? old("asignaciones.$i.rut") : $guardado?->rut;
                        $labor = $usarAnterior ? old("asignaciones.$i.labor") : $guardado?->labor;
                        $inscrito = $guardado ? $elegibles->get($guardado->rut) : null;
                    @endphp
                    <fieldset class="border-top py-3" data-asignacion aria-describedby="nomina-ayuda">
                        <legend class="float-none w-auto fs-6 fw-bold mb-0 pe-3">Asistente {{ $i + 1 }}</legend>
                        @if ($guardado && ! $inscrito)
                            <p class="alert alert-warning rounded-3 small">La persona registrada ya no está habilitada en el padrón. Elige otra o limpia esta fila antes de guardar.</p>
                        @elseif (isset($inscrito['solo_labor']) && $inscrito['solo_labor'] !== $guardado->labor)
                            <p class="alert alert-warning rounded-3 small">La persona registrada ahora figura como profesional. Elige apoyo a matrícula escolar y vuelve a seleccionarla, o elige a otra persona.</p>
                        @endif
                        <div class="row g-3 align-items-start">
                            <div class="col-12 col-lg-5">
                                <label class="form-label" for="labor-{{ $i }}">Labor esencial</label>
                                <select name="asignaciones[{{ $i }}][labor]" id="labor-{{ $i }}" data-labor data-slep-select="search"
                                        class="form-select @error("asignaciones.$i.labor") is-invalid @enderror"
                                        @error("asignaciones.$i.labor") aria-invalid="true" aria-describedby="labor-error-{{ $i }}" @enderror>
                                    <option value="">Selecciona una labor</option>
                                    @foreach ($labores as $clave => $texto)
                                        <option value="{{ $clave }}" @selected($clave === $labor)>{{ $texto }}</option>
                                    @endforeach
                                </select>
                                @error("asignaciones.$i.labor")<div id="labor-error-{{ $i }}" class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-12 col-lg">
                                <label class="form-label" for="asistente-{{ $i }}">Asistente de la educación</label>
                                <select name="asignaciones[{{ $i }}][rut]" id="asistente-{{ $i }}" data-persona data-slep-select="search"
                                        class="form-select @error("asignaciones.$i.rut") is-invalid @enderror"
                                        @error("asignaciones.$i.rut") aria-invalid="true" aria-describedby="asistente-error-{{ $i }}" @enderror>
                                    <option value="">Selecciona un asistente</option>
                                    @foreach ($elegibles as $persona)
                                        <option value="{{ $persona['rut'] }}" @selected($rut === $persona['rut'] && (! $persona['solo_labor'] || $persona['solo_labor'] === $labor))
                                                @if ($persona['solo_labor']) data-solo-labor="{{ $persona['solo_labor'] }}" @endif>{{ $persona['nombre'] }} · {{ \App\Support\Rut::format($persona['rut']) }} · {{ $persona['categoria'] }}</option>
                                    @endforeach
                                </select>
                                @error("asignaciones.$i.rut")<div id="asistente-error-{{ $i }}" class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-12 col-lg-auto align-self-lg-end">
                                <button type="button" class="slep-listing__button slep-listing__button--secondary" data-limpiar hidden
                                        aria-label="Limpiar fila del asistente {{ $i + 1 }}">
                                    <i class="bi bi-x-lg" aria-hidden="true"></i> Limpiar
                                </button>
                            </div>
                        </div>
                    </fieldset>
                @endfor
            @endif
            <div class="slep-listing__filter-actions mt-0">
                <p class="mb-0 slep-listing__muted">
                    <span @if ($filasVisibles > $maximo) hidden @endif>
                        <span class="slep-listing__chip" aria-live="polite" data-cantidad hidden></span>
                    </span>
                    Este envío solo actualiza el {{ $dias[$fecha]->format('d/m/Y') }}.
                </p>
                <div class="slep-listing__actions">
                    <a href="{{ route('labores-esenciales.index', ['fecha' => $fecha]) }}#reporte" class="slep-listing__button slep-listing__button--secondary">Cancelar cambios</a>
                    <button type="submit" class="slep-listing__button slep-listing__button--primary">
                        <i class="bi bi-send" aria-hidden="true"></i> <span data-slep-save-label>{{ $reporte ? 'Actualizar reporte' : 'Enviar reporte' }}</span>
                    </button>
                </div>
            </div>
        </form>
    </section>
    @endif
</div>
@endsection
