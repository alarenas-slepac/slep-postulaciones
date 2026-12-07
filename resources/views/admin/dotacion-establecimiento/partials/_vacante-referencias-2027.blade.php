@if ($perfil['asignaturas'])
    Asignaturas: {{ implode(', ', $perfil['asignaturas']) }}
@elseif ($perfil['funciones'])
    <div>Funciones asignadas</div>
    <ul class="mb-0 ps-3">
        @foreach ($perfil['funciones'] as $funcion)
            <li>{{ $funcion }}</li>
        @endforeach
    </ul>
@else
    Sin asignaturas ni funciones asignadas.
@endif
