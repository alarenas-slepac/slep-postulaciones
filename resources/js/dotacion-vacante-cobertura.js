import { selectQuery } from './slep-listados.js';

document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('vacante-cobertura');
    if (!modal || !window.bootstrap?.Modal) return;

    const dialogo = window.bootstrap.Modal.getOrCreateInstance(modal);
    const form = modal.querySelector('form');
    const titulo = modal.querySelector('#vacante-cobertura-titulo');
    const resumen = modal.querySelector('#vacante-cobertura-resumen');
    const filtros = modal.querySelector('#vacante-cobertura-filtros');
    const comunas = modal.querySelector('#vacante-cobertura-comunas');
    const nivel = modal.querySelector('#vacante-cobertura-nivel');
    const area = modal.querySelector('#vacante-cobertura-area');
    const grupo = form.elements.grupo;
    const candidato = form.elements.opcion;
    const horas = form.elements.horas_pendientes;
    const candidatos = modal.querySelector('#vacante-cobertura-candidatos');
    const cargando = modal.querySelector('#vacante-cobertura-cargando');
    const mensaje = modal.querySelector('#vacante-cobertura-mensaje');
    const reintentar = modal.querySelector('#vacante-cobertura-reintentar');
    const guardar = form.querySelector('button[type="submit"]');
    const error = modal.querySelector('#vacante-cobertura-error');
    const avances = {
        extension: 'Consultando docentes y jornadas en el SLEP…',
        destinacion: 'Consultando justificaciones y horas disponibles…',
        baja: 'Consultando justificaciones y horas disponibles…',
        nueva: 'Verificando si existe un docente que pueda cubrir la vacante…',
    };
    let origen;
    let consulta;

    const actualizarGuardar = () => {
        guardar.disabled = candidato.disabled || !candidato.value || form.hasAttribute('aria-busy');
    };

    function mostrarSaldo(saldo) {
        resumen.textContent = `${origen.dataset.coberturaReferencia} · ${saldo} h pendientes`;
    }

    function limpiarResultados() {
        candidatos.hidden = true;
        candidato.disabled = true;
        candidato.replaceChildren(new Option('Seleccione un docente', ''));
        selectQuery(candidato).trigger('change.select2');
        reintentar.hidden = true;
        cargando.hidden = true;
        actualizarGuardar();
    }

    async function cargar() {
        consulta?.abort();
        limpiarResultados();
        const tipo = grupo.value;
        const nueva = tipo === 'nueva';
        filtros.hidden = nueva;
        filtros.disabled = nueva;
        mensaje.textContent = '';
        if (!tipo || !origen) return;
        if (error) error.hidden = true;

        const actual = new AbortController();
        consulta = actual;
        const url = new URL(origen.dataset.coberturaOpciones, document.baseURI);
        url.searchParams.set('grupo', tipo);
        if (!nueva) {
            Array.from(comunas.selectedOptions).forEach(opcion => url.searchParams.append('comunas[]', opcion.value));
            if (nivel.value) url.searchParams.set('nivel', nivel.value);
            if (area.value) url.searchParams.set('area', area.value);
        }
        cargando.hidden = false;
        mensaje.textContent = avances[tipo];

        try {
            const respuesta = await fetch(url, { headers: { Accept: 'application/json' }, signal: actual.signal });
            if (!respuesta.ok) throw new Error('Error de consulta');
            const datos = await respuesta.json();
            if (actual.signal.aborted) return;
            mostrarSaldo(datos.saldo_formateado);
            horas.value = datos.horas_pendientes;
            if (datos.horas_pendientes <= 0) {
                mensaje.textContent = 'La vacante ya está cubierta. Actualiza el listado para ver su estado.';
            } else if (!datos.opciones.length) {
                mensaje.textContent = nueva
                    ? 'Hay docentes elegibles para cubrir las horas pendientes. Revisa las otras formas de cobertura.'
                    : 'No se encontraron docentes con los filtros seleccionados. Puedes ajustar los filtros o elegir otra forma de cobertura.';
            } else {
                datos.opciones.forEach(opcion => candidato.add(new Option(
                    [opcion.nombre, opcion.detalle].filter(Boolean).join(' · '), opcion.opcion,
                )));
                candidato.disabled = false;
                candidatos.hidden = nueva;
                if (nueva) candidato.value = 'nueva';
                selectQuery(candidato).trigger('change.select2');
                mensaje.textContent = nueva ? 'Puedes registrar la vacante como nueva contratación 2027.'
                    : `${datos.opciones.length} ${datos.opciones.length === 1 ? 'opción disponible' : 'opciones disponibles'}.`;
                actualizarGuardar();
            }
        } catch {
            if (actual.signal.aborted) return;
            mensaje.textContent = 'No se pudo completar la consulta.';
            reintentar.hidden = false;
        } finally {
            if (consulta === actual && !actual.signal.aborted) cargando.hidden = true;
        }
    }

    function abrir(enlace) {
        origen = enlace;
        const datos = enlace.dataset;
        form.action = datos.coberturaGuardar;
        titulo.textContent = `Asignar docente al cupo #${datos.coberturaCupo}`;
        mostrarSaldo(datos.coberturaSaldo);
        grupo.value = nivel.value = area.value = horas.value = '';
        selectQuery(area).trigger('change.select2');
        selectQuery(comunas).val(datos.coberturaComuna ? [datos.coberturaComuna] : []).trigger('change.select2');
        if (error) error.hidden = datos.coberturaCupo !== modal.dataset.cupoInicial;
        cargar();
        dialogo.show();
    }

    document.querySelectorAll('[data-cobertura-cupo]').forEach(enlace => enlace.addEventListener('click', evento => {
        if (evento.metaKey || evento.ctrlKey || evento.shiftKey || evento.altKey) return;
        evento.preventDefault();
        abrir(enlace);
    }));
    grupo.addEventListener('change', cargar);
    nivel.addEventListener('change', cargar);
    selectQuery(comunas).add(area).on('change', cargar);
    selectQuery(candidato).on('change', actualizarGuardar);
    reintentar.addEventListener('click', cargar);
    modal.addEventListener('shown.bs.modal', () => grupo.focus());
    modal.addEventListener('hide.bs.modal', () => consulta?.abort());
    modal.addEventListener('hidden.bs.modal', () => {
        const url = new URL(window.location.href);
        if (url.searchParams.has('asignar')) {
            url.searchParams.delete('asignar');
            history.replaceState(history.state, '', url);
        }
        if (error) error.hidden = true;
        origen?.focus();
        origen = null;
    });
    window.addEventListener('pageshow', actualizarGuardar);

    const inicial = document.getElementById(`asignar-vacante-${modal.dataset.cupoInicial}`);
    if (inicial) abrir(inicial);
});
