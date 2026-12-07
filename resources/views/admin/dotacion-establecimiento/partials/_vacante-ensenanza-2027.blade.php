@php
    $reintento = session()->hasOldInput('_method') && old('_method') === 'PATCH';
    $nivelesSeleccionados = $reintento ? (array) old('niveles') : $perfil['niveles'];
    $areasSeleccionadas = $reintento ? (array) old('areas') : array_column($perfil['areas'], 'id');
    $errorNiveles = $errors->first('niveles') ?: $errors->first('niveles.*');
    $errorAreas = $errors->first('areas') ?: $errors->first('areas.*');
    $volver = route($ruta, $filtrosVacantes).'#vacante-'.$cupoEditar->id;
@endphp
<section class="slep-listing__panel" aria-labelledby="ensenanza-vacante-titulo" id="ensenanza-vacante" tabindex="-1">
    <div class="slep-listing__panel-header">
        <div>
            <h2 id="ensenanza-vacante-titulo">Editar enseñanza del cupo #{{ $cupoEditar->id }}</h2>
            <p class="mb-0 slep-listing__muted">RBD {{ $ee->rbd }} · {{ $ee->nombre_establecimiento }}</p>
        </div>
    </div>
    <form class="slep-listing__filters" method="POST" data-slep-saving="Guardando…"
          action="{{ route('admin.dotacion-establecimiento.disposicion.vacantes.ensenanza.update', ['cupo' => $cupoEditar->id] + array_intersect_key($filtrosVacantes, array_flip(['comuna', 'establecimiento_id', 'page']))) }}">
        @csrf
        @method('PATCH')
        <div class="row g-4">
            <fieldset class="col-lg-6" aria-describedby="vacante-niveles-ayuda{{ $errorNiveles ? ' vacante-niveles-error' : '' }}">
                <legend class="form-label fs-6">Nivel de enseñanza</legend>
                <div class="form-text mb-2" id="vacante-niveles-ayuda">
                    @if ($perfil['niveles_asignados'])
                        <div>Detectado por las horas asignadas: {{ $nombresNiveles($perfil['niveles_asignados']) }}.</div>
                    @endif
                    {{ $perfil['cursos'] ? 'Cursos asignados: '.implode(', ', $perfil['cursos']) : 'Sin cursos asignados.' }}
                </div>
                @foreach ($nivelesEnsenanza as $clave => $nombre)
                    <div class="form-check">
                        <input class="form-check-input @if ($errorNiveles) is-invalid @endif" type="checkbox" name="niveles[]" id="vacante-nivel-{{ $clave }}"
                               value="{{ $clave }}" @checked(in_array($clave, $nivelesSeleccionados, true))>
                        <label class="form-check-label" for="vacante-nivel-{{ $clave }}">{{ $nombre }}</label>
                    </div>
                @endforeach
                @if ($errorNiveles)<div class="invalid-feedback d-block" id="vacante-niveles-error">{{ $errorNiveles }}</div>@endif
            </fieldset>
            <div class="col-lg-6">
                <label class="form-label" for="vacante-areas">Área de enseñanza</label>
                <select class="form-select @if ($errorAreas) is-invalid @endif" id="vacante-areas" name="areas[]" multiple size="4"
                        data-slep-select="search" data-slep-dropdown-parent="body" aria-describedby="vacante-areas-ayuda{{ $errorAreas ? ' vacante-areas-error' : '' }}"
                        @if ($errorAreas) aria-invalid="true" @endif>
                    @foreach ($opcionesAreas as $id => $nombre)
                        <option value="{{ $id }}" @selected(in_array($id, $areasSeleccionadas))>{{ $nombre }}</option>
                    @endforeach
                </select>
                <div class="form-text" id="vacante-areas-ayuda">
                    @if ($opcionesAreas->isEmpty())
                        <div>El catálogo docente no tiene áreas disponibles.</div>
                    @else
                        <div>Puedes seleccionar varias áreas del catálogo docente.</div>
                    @endif
                    {{ $perfil['asignaturas'] ? 'Asignaturas: '.implode(', ', $perfil['asignaturas']) : 'Sin asignaturas registradas.' }}
                </div>
                @if ($errorAreas)<div class="invalid-feedback d-block" id="vacante-areas-error">{{ $errorAreas }}</div>@endif
            </div>
        </div>
        <div class="slep-listing__filter-actions justify-content-end">
            <a class="slep-listing__button slep-listing__button--secondary" href="{{ $volver }}">Cancelar</a>
            <button class="slep-listing__button slep-listing__button--primary" type="submit"><span data-slep-save-label>Guardar enseñanza</span></button>
        </div>
    </form>
</section>
