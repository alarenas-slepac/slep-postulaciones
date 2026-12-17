import { selectQuery } from './slep-listados';

const sinPersonal = document.querySelector('#nomina-verano #sin-personal');
const filas = [...document.querySelectorAll('#nomina-verano [data-asignacion]')].map(fila => ({
    fila,
    labor: fila.querySelector('[data-labor]'),
    persona: fila.querySelector('[data-persona]'),
    limpiar: fila.querySelector('[data-limpiar]'),
}));

function actualizar() {
    if (!filas.length) return;
    const sinAsistentes = sinPersonal.checked;
    document.getElementById('nomina-ayuda').hidden = sinAsistentes;
    const elegidos = new Set(filas.map(f => f.persona.value).filter(Boolean));
    for (const { fila, labor, persona, limpiar } of filas) {
        // Al desmarcar la opción se recuperan las selecciones antes de enviar.
        fila.hidden = sinAsistentes;
        fila.disabled = sinAsistentes;
        persona.disabled = !labor.value;
        for (const opcion of persona.options) {
            opcion.disabled = !opcion.selected && elegidos.has(opcion.value);
        }
        limpiar.hidden = !labor.value && !persona.value;
    }
    const cantidad = document.querySelector('#nomina-verano [data-cantidad]');
    cantidad.hidden = false;
    cantidad.textContent = sinAsistentes ? '0 personas' : elegidos.size + ' de ' + filas.length + ' seleccionados';
}

for (const { labor, persona, limpiar } of filas) {
    const opciones = [...persona.options];
    const filtrarPorLabor = () => {
        const actual = persona.value;
        const visibles = opciones.filter(opcion => !opcion.dataset.soloLabor || opcion.dataset.soloLabor === labor.value);
        persona.replaceChildren(...visibles);
        persona.value = labor.value && visibles.some(opcion => opcion.value === actual) ? actual : '';
        selectQuery(persona).trigger('change.select2');
    };
    filtrarPorLabor();
    window.addEventListener('pageshow', filtrarPorLabor);
    selectQuery(labor).on('change', () => {
        filtrarPorLabor();
        actualizar();
    });
    selectQuery(persona).on('change', actualizar);
    limpiar.addEventListener('click', () => {
        selectQuery(labor).val('').trigger('change');
        (labor.nextElementSibling?.querySelector('.select2-selection') || labor).focus();
    });
}
sinPersonal?.addEventListener('change', actualizar);
actualizar();
window.addEventListener('pageshow', actualizar);
