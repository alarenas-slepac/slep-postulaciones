@php
    $etiquetasMatricula = [
        'sube' => 'Matrícula al alza',
        'baja' => 'Matrícula a la baja',
        'mantiene' => 'Matrícula estable',
        'sin_informar' => 'Matrícula sin clasificación',
    ];
@endphp
<option value="">Todos</option>
@foreach ($etiquetasMatricula as $matricula => $etiqueta)
    @php
        $opciones = $establecimientosPorMatricula->get($matricula, collect())
            ->filter(fn ($ee) => $comunaOpciones === '' || $ee->comuna === $comunaOpciones);
    @endphp
    @if ($opciones->isNotEmpty())
        <optgroup label="{{ $etiqueta }}">
            @foreach ($opciones as $ee)
                <option value="{{ $ee->id }}" data-comuna="{{ $ee->comuna }}" @selected(($filtros['establecimiento_id'] ?? null) == $ee->id)>
                    {{ $ee->rbd }} · {{ $ee->nombre_establecimiento }}
                </option>
            @endforeach
        </optgroup>
    @endif
@endforeach
