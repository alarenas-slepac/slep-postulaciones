@php
    [$ampliados, $disponibles] = $establecimientos->partition(fn ($ee) => $ee->labores_seis_cupos_2027);
@endphp
<details class="slep-listing__panel" @if (session('cupo_actualizado') || $errors->hasAny(['establecimiento_cupo', 'cupo'])) open @endif>
    <summary class="slep-listing__panel-header">
        <span class="fw-bold"><i class="bi bi-people me-2" aria-hidden="true"></i>Gestionar cupos diarios</span>
        <span class="slep-listing__chip">
            {{ $ampliados->count() }} {{ $ampliados->count() === 1 ? 'establecimiento' : 'establecimientos' }} con 6 cupos
            <i class="bi bi-chevron-expand" aria-hidden="true"></i>
        </span>
    </summary>
    <div class="slep-listing__filters">
        <p class="slep-listing__muted">El cupo habitual es de 4 personas por día. La ampliación se aplica del 1 al 15 de enero de 2027 y conserva los reportes enviados.</p>
        @if ($disponibles->isNotEmpty())
            <form method="post" action="{{ route('labores-esenciales.cupo') }}" data-slep-saving="Habilitando…">
                @csrf
                @method('PUT')
                <input type="hidden" name="cupo" value="6">
                <label for="establecimiento-cupo" class="form-label">Establecimiento con 4 cupos (obligatorio)</label>
                <div class="row g-3 align-items-start">
                    <div class="col-12 col-lg">
                        <select name="establecimiento_cupo" id="establecimiento-cupo" data-slep-select="search" required
                                class="form-select @error('establecimiento_cupo') is-invalid @enderror"
                                @error('establecimiento_cupo') aria-invalid="true" aria-describedby="cupo-error" @enderror>
                            <option value="">Busca por nombre, RBD o comuna</option>
                            @foreach ($disponibles as $ee)
                                <option value="{{ $ee->id }}">{{ $ee->nombre_establecimiento }} · RBD {{ $ee->rbd }} · {{ $ee->comuna }}</option>
                            @endforeach
                        </select>
                        @error('establecimiento_cupo')<div id="cupo-error" class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 col-lg-auto slep-listing__actions">
                        <button type="submit" class="slep-listing__button slep-listing__button--primary">
                            <i class="bi bi-person-plus" aria-hidden="true"></i> <span data-slep-save-label>Habilitar 6 cupos</span>
                        </button>
                    </div>
                </div>
            </form>
        @endif
        @if ($ampliados->isNotEmpty())
            <h2 class="mt-4">Establecimientos con 6 cupos diarios</h2>
            <ul class="list-unstyled mb-0">
                @foreach ($ampliados as $ee)
                    <li class="d-flex flex-wrap align-items-center justify-content-between gap-2 border-top py-3">
                        <div>
                            <strong>{{ $ee->nombre_establecimiento }}</strong>
                            <div class="slep-listing__muted">RBD {{ $ee->rbd }} · {{ $ee->comuna }}</div>
                        </div>
                        <form action="{{ route('labores-esenciales.cupo') }}" method="post" data-slep-saving="Actualizando…">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="establecimiento_cupo" value="{{ $ee->id }}">
                            <input type="hidden" name="cupo" value="4">
                            <button type="submit" class="slep-listing__button slep-listing__button--secondary slep-listing__button--compact"
                                    aria-label="Volver a 4 cupos en {{ $ee->nombre_establecimiento }}, RBD {{ $ee->rbd }}">
                                <span data-slep-save-label>Volver a 4 cupos</span>
                            </button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</details>
