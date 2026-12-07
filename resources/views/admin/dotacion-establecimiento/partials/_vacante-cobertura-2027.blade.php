@php
    $volverCobertura = route($ruta, $filtrosVacantes).'#vacante-'.$vacanteAsignar->id;
    $gruposCobertura = \App\Services\Dotacion\DotacionVacanteCobertura2027::GRUPOS;
@endphp
<div class="modal fade" id="vacante-cobertura" tabindex="-1" aria-labelledby="vacante-cobertura-titulo" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="POST" data-slep-saving="Guardando…"
              action="{{ route('admin.dotacion-establecimiento.disposicion.vacantes.cobertura.store', ['cupo' => $vacanteAsignar->id] + $filtrosCobertura) }}">
            @csrf
            <input type="hidden" name="horas_pendientes" value="{{ $saldo }}">
            <div class="modal-header bg-light">
                <div>
                    <h2 class="modal-title fs-5" id="vacante-cobertura-titulo">Asignar docente al cupo #{{ $vacanteAsignar->id }}</h2>
                    <p class="small slep-listing__muted mb-0">{{ $ee->nombre_establecimiento }} · {{ $bloques[$vacanteAsignar->bloque] }} · {{ $fmt($saldo / 100) }} h pendientes</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="vacante-cobertura-opcion">Forma de cobertura <span class="text-danger">*</span></label>
                <select class="form-select @error('opcion') is-invalid @enderror" id="vacante-cobertura-opcion" name="opcion" data-slep-select="search"
                        required aria-describedby="vacante-cobertura-ayuda @error('opcion') vacante-cobertura-error @enderror">
                    <option value="">Seleccione una opción</option>
                    @foreach ($gruposCobertura as $clave => $etiqueta)
                        @if ($opcionesCobertura->has($clave))
                            @if ($clave !== 'nueva')<optgroup label="{{ $etiqueta }}">@endif
                            @foreach ($opcionesCobertura[$clave] as $opcion)
                                <option value="{{ $opcion['opcion'] }}" @selected(old('opcion') === $opcion['opcion'])>{{ $opcion['nombre'] }}{{ $opcion['detalle'] ? ' · '.$opcion['detalle'] : '' }}</option>
                            @endforeach
                            @if ($clave !== 'nueva')</optgroup>@endif
                        @endif
                    @endforeach
                </select>
                @error('opcion')<div class="invalid-feedback d-block" id="vacante-cobertura-error">{{ $message }}</div>@enderror
                @error('horas_pendientes')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                <div class="form-text" id="vacante-cobertura-ayuda">
                    @if ($opcionesCobertura->has('nueva'))
                        Ningún docente elegible cubre todas las horas pendientes. Puedes registrar el cupo como nueva contratación 2027.
                    @else
                        Las opciones cubren todas las horas pendientes. La extensión considera un máximo de 44 horas. La destinación utiliza el saldo de horas justificadas entre establecimientos con revisión finalizada.
                    @endif
                </div>
            </div>
            <div class="modal-footer">
                <a class="slep-listing__button slep-listing__button--secondary" href="{{ $volverCobertura }}" id="cancelar-vacante-cobertura">Cancelar</a>
                <button type="submit" class="slep-listing__button slep-listing__button--primary"><span data-slep-save-label>Guardar cobertura</span></button>
            </div>
        </form>
    </div>
</div>
@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const modal = document.getElementById('vacante-cobertura');
            const volver = document.getElementById('cancelar-vacante-cobertura');
            modal.addEventListener('hidden.bs.modal', () => {
                history.replaceState(history.state, '', volver.href);
                document.getElementById('asignar-vacante-{{ $vacanteAsignar->id }}')?.focus();
            });
            window.bootstrap?.Modal.getOrCreateInstance(modal).show();
        });
    </script>
@endpush
