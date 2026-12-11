import { destroySelects, enhanceSelects, selectQuery } from './slep-listados';

function initDestinos(fieldset) {
    const decision = fieldset.closest('form').querySelector('[name="decision"]');
    const rows = fieldset.querySelector('[data-destino-filas]');
    const add = fieldset.querySelector('[data-destino-agregar]');
    const template = fieldset.querySelector('[data-destino-plantilla]');
    let sequence = 0;

    const updateDecision = () => {
        const enabled = decision.value === 'destinacion';
        fieldset.hidden = !enabled;
        fieldset.disabled = !enabled;
        if (enabled) enhanceSelects(fieldset);
    };
    const updateRemoveButtons = () => {
        rows.querySelectorAll('[data-destino-quitar]').forEach(button => {
            button.classList.toggle('d-none', rows.children.length === 1);
        });
    };

    add.addEventListener('click', () => {
        const fragment = template.content.cloneNode(true);
        const row = fragment.querySelector('[data-destino-fila]');
        const select = row.querySelector('[data-destino-select]');
        while (document.getElementById(select.id.replace('__INDICE__', String(sequence)))) sequence++;
        row.querySelectorAll('[id], label[for], [name]').forEach(control => {
            ['id', 'for', 'name'].forEach(attribute => {
                const value = control.getAttribute(attribute);
                if (value !== null) control.setAttribute(attribute, value.replace('__INDICE__', String(sequence)));
            });
        });
        sequence++;
        rows.append(fragment);
        enhanceSelects(row);
        updateRemoveButtons();
        const widget = selectQuery(select);
        if (widget.data('select2')) widget.select2('open');
        else select.focus();
    });

    rows.addEventListener('click', event => {
        const button = event.target.closest('[data-destino-quitar]');
        if (!button || rows.children.length <= 1) return;
        const row = button.closest('[data-destino-fila]');
        destroySelects(row);
        row.remove();
        updateRemoveButtons();
        add.focus();
    });

    decision.addEventListener('change', updateDecision);
    updateDecision();
    updateRemoveButtons();
    add.classList.remove('d-none');
}

function start() {
    document.querySelectorAll('[data-justificacion-destinos]').forEach(initDestinos);
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
else start();
