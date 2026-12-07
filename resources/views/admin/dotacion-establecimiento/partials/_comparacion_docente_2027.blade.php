<section class="card border-0 shadow-sm mb-3" aria-labelledby="{{ $collapseId }}-comparacion">
    <div class="card-header bg-body">
        <h3 class="h6 mb-1" id="{{ $collapseId }}-comparacion">Horas asignadas entre 2026 y 2027</h3>
        <p class="small text-muted mb-0">{{ $comparacion['estado'] }}. Los totales por bloque ya incluyen sus funciones. La reserva se informa por separado.</p>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr><th scope="col">Concepto</th><th scope="col" class="text-end">2026</th><th scope="col" class="text-end">2027</th><th scope="col" class="text-end">Diferencia</th></tr></thead>
            <tbody>
                @foreach ($comparacion['cambios'] as $filaComparacion)
                    <tr>
                        <th scope="row">{{ $filaComparacion['concepto'] }}</th>
                        <td class="text-end">{{ $filaComparacion['antes'] === null ? '—' : $fmt($filaComparacion['antes']) }}</td>
                        <td class="text-end">{{ $fmt($filaComparacion['ahora']) }}</td>
                        <td class="text-end fw-semibold">{{ $filaComparacion['diferencia'] === null ? '—' : (($filaComparacion['diferencia'] > 0 ? '+' : '') . $fmt($filaComparacion['diferencia'])) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
