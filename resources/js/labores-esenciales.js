import { selectQuery } from './slep-listados';

const filas = [...document.querySelectorAll('#nomina-verano [data-asignacion]')].map(fila => ({
    labor: fila.querySelector('[data-labor]'),
    persona: fila.querySelector('[data-persona]'),
    limpiar: fila.querySelector('[data-limpiar]'),
}));

function actualizar() {
    if (!filas.length) return;
    const elegidos = new Set(filas.map(f => f.persona.value).filter(Boolean));
    for (const { labor, persona, limpiar } of filas) {
        persona.disabled = !labor.value;
        for (const opcion of persona.options) {
            opcion.disabled = !opcion.selected && elegidos.has(opcion.value);
        }
        limpiar.hidden = !labor.value && !persona.value;
    }
    const cantidad = document.querySelector('#nomina-verano [data-cantidad]');
    cantidad.hidden = false;
    cantidad.textContent = elegidos.size + ' de ' + filas.length + ' seleccionados';
}

for (const { labor, persona, limpiar } of filas) {
    selectQuery(labor).on('change', () => {
        if (!labor.value) selectQuery(persona).val('').trigger('change.select2');
        actualizar();
    });
    selectQuery(persona).on('change', actualizar);
    limpiar.addEventListener('click', () => {
        selectQuery(labor).val('').trigger('change');
        (labor.nextElementSibling?.querySelector('.select2-selection') || labor).focus();
    });
}
actualizar();
window.addEventListener('pageshow', actualizar);
