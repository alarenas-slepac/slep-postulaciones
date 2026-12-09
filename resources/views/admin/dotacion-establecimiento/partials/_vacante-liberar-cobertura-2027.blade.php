<form method="POST"
      action="{{ route('admin.dotacion-establecimiento.disposicion.vacantes.cobertura.destroy', ['cupo' => $cupo->id] + $filtrosCobertura) }}"
      onsubmit="return confirm(this.dataset.confirmacion);"
      data-confirmacion="¿Liberar {{ $fmt($horasCobertura) }} h de esta cobertura del cupo #{{ $cupo->id }}?{{ $esDestinacion ? ' Se restituirán en el saldo del docente y la destinación quedará en el historial.' : '' }}">
    @csrf
    @method('DELETE')
    <input type="hidden" name="cobertura" value="{{ $idCobertura }}">
    <button type="submit" class="btn btn-outline-danger rounded-3 h-100"
            aria-label="Liberar {{ $fmt($horasCobertura) }} h de {{ $nombreCobertura }} del cupo {{ $cupo->id }}">Liberar</button>
</form>
