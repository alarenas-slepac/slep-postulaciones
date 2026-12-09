<form method="POST"
      action="{{ $urlLiberar ?? route('admin.dotacion-establecimiento.disposicion.vacantes.cobertura.destroy', ['cupo' => $cupo->id] + $filtrosCobertura) }}"
      onsubmit="return confirm(this.dataset.confirmacion);"
      data-confirmacion="¿Liberar {{ $fmt($horasCobertura) }} h de esta cobertura?{{ $esDestinacion ? ' Se restituirán en el saldo del docente y la destinación quedará en el historial.' : '' }}">
    @csrf
    @method('DELETE')
    <input type="hidden" name="cobertura" value="{{ $idCobertura }}">
    <button type="submit" class="slep-listing__button slep-listing__button--danger slep-listing__button--compact"
            aria-label="Liberar {{ $fmt($horasCobertura) }} h de {{ $nombreCobertura }} en {{ $referenciaLiberar ?? 'el cupo #'.$cupo->id }}">Liberar</button>
</form>
