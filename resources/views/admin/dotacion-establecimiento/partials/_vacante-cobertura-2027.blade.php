@php
    $gruposCobertura = \App\Services\Dotacion\DotacionVacanteCobertura2027::GRUPOS;
    $comunasCobertura = $establecimientos->pluck('comuna')->filter()->unique()->values();
    $areasCobertura = \App\Models\DotacionSobredotacionJustificacion::areasDocentesActivas();
@endphp
<div class="modal fade" id="vacante-cobertura" tabindex="-1" aria-labelledby="vacante-cobertura-titulo" aria-hidden="true"
     data-cupo-inicial="{{ $vacanteAsignar?->id }}">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="POST" data-slep-saving="Guardando…">
            @csrf
            <input type="hidden" name="horas_pendientes">
            <div class="modal-header bg-light">
                <div>
                    <h2 class="modal-title fs-5" id="vacante-cobertura-titulo">Asignar docente</h2>
                    <p class="small slep-listing__muted mb-0" id="vacante-cobertura-resumen"></p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                @if ($vacanteAsignar && ($errors->has('opcion') || $errors->has('horas_pendientes') || $errors->has('grupo')))
                    <div class="slep-listing__notice slep-listing__notice--danger mb-3" id="vacante-cobertura-error" role="alert">
                        {{ $errors->first('opcion') ?: ($errors->first('horas_pendientes') ?: $errors->first('grupo')) }}
                    </div>
                @endif
                <label class="form-label" for="vacante-cobertura-grupo">Forma de cobertura <span class="text-danger" aria-hidden="true">*</span></label>
                <select class="form-select" id="vacante-cobertura-grupo" name="grupo" required aria-describedby="vacante-cobertura-ayuda">
                    <option value="">Seleccione una opción</option>
                    @foreach ($gruposCobertura as $clave => $etiqueta)
                        <option value="{{ $clave }}">{{ $etiqueta }}</option>
                    @endforeach
                </select>
                <div class="form-text" id="vacante-cobertura-ayuda">La extensión considera hasta 44 horas en el SLEP. La destinación utiliza horas justificadas entre establecimientos con revisión finalizada.</div>

                <fieldset class="mt-3" id="vacante-cobertura-filtros">
                    <legend class="fs-6">Filtrar docentes</legend>
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label" for="vacante-cobertura-comunas">Comunas</label>
                            <select class="form-select" id="vacante-cobertura-comunas" multiple data-slep-select="search" aria-describedby="vacante-cobertura-comunas-ayuda">
                                @foreach ($comunasCobertura as $comuna)
                                    <option value="{{ $comuna }}">{{ $comuna }}</option>
                                @endforeach
                            </select>
                            <div class="form-text" id="vacante-cobertura-comunas-ayuda">Puedes escoger varias comunas. Si dejas el filtro vacío, se consultan todas.</div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label" for="vacante-cobertura-nivel">Nivel de enseñanza</label>
                            <select class="form-select" id="vacante-cobertura-nivel">
                                <option value="">Todos los niveles</option>
                                @foreach ($nivelesEnsenanza as $clave => $etiqueta)
                                    <option value="{{ $clave }}">{{ $etiqueta }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label" for="vacante-cobertura-area">Área de enseñanza</label>
                            <select class="form-select" id="vacante-cobertura-area" data-slep-select="search">
                                <option value="">Todas las áreas</option>
                                @foreach ($areasCobertura as $area)
                                    <option value="{{ $area->id }}">{{ $area->nombre }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <p class="form-text mb-0">Los filtros de enseñanza usan las asignaciones y el nivel declarado para extensiones, y la justificación vigente para destinaciones.</p>
                </fieldset>

                <div class="d-flex align-items-start gap-2 mt-3" role="status" aria-live="polite">
                    <span class="spinner-border spinner-border-sm text-primary mt-1" id="vacante-cobertura-cargando" aria-hidden="true" hidden></span>
                    <span id="vacante-cobertura-mensaje"></span>
                </div>
                <button type="button" id="vacante-cobertura-reintentar" class="slep-listing__button slep-listing__button--secondary slep-listing__button--compact mt-2" hidden>Reintentar consulta</button>
                <div class="mt-3" id="vacante-cobertura-candidatos" hidden>
                    <label class="form-label" for="vacante-cobertura-opcion">Docente <span class="text-danger" aria-hidden="true">*</span></label>
                    <select class="form-select" id="vacante-cobertura-opcion" name="opcion" data-slep-select="search" required disabled>
                        <option value="">Seleccione un docente</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="slep-listing__button slep-listing__button--secondary" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="slep-listing__button slep-listing__button--primary" disabled><span data-slep-save-label>Guardar cobertura</span></button>
            </div>
        </form>
    </div>
</div>
