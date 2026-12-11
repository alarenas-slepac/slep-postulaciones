import { selectQuery } from './slep-listados.js';

function filtrarEstablecimientos() {
    const comuna = document.getElementById('revision-comuna');
    const establecimiento = document.getElementById('revision-ee');
    const opciones = document.getElementById('revision-ee-opciones');
    if (!comuna || !establecimiento || !opciones) return;

    const actualizar = () => {
        const actual = establecimiento.value;
        const fragmento = opciones.content.cloneNode(true);
        fragmento.querySelectorAll('optgroup').forEach(grupo => {
            if (comuna.value) {
                grupo.querySelectorAll('option').forEach(opcion => {
                    if (opcion.dataset.comuna !== comuna.value) opcion.remove();
                });
            }
            if (!grupo.children.length) grupo.remove();
        });
        establecimiento.replaceChildren(fragmento);
        establecimiento.value = Array.from(establecimiento.options).some(opcion => opcion.value === actual) ? actual : '';
        selectQuery(establecimiento).trigger('change.select2');
    };
    comuna.addEventListener('change', actualizar);
    window.addEventListener('pageshow', actualizar);
}

document.addEventListener('DOMContentLoaded', () => {
    filtrarEstablecimientos();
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
    const pendientes = form.elements.horas_pendientes;
    const horas = form.elements.horas;
    const candidatos = modal.querySelector('#vacante-cobertura-candidatos');
    const cantidad = modal.querySelector('#vacante-cobertura-cantidad');
    const ayudaHoras = modal.querySelector('#vacante-cobertura-horas-ayuda');
    const exceso = modal.querySelector('#vacante-cobertura-exceso');
    const cargando = modal.querySelector('#vacante-cobertura-cargando');
    const mensaje = modal.querySelector('#vacante-cobertura-mensaje');
    const reintentar = modal.querySelector('#vacante-cobertura-reintentar');
    const guardar = form.querySelector('button[type="submit"]');
    const error = modal.querySelector('#vacante-cobertura-error');
    const formatoHoras = new Intl.NumberFormat('es-CL', { maximumFractionDigits: 2 });
    const avances = {
        extension: 'Consultando docentes y jornadas en el SLEP…',
        destinacion: 'Consultando justificaciones y horas disponibles…',
        baja: 'Consultando justificaciones y horas disponibles…',
        destinacion_contrata: 'Consultando contratas con horas suficientes para cubrir el cupo…',
        confianza_adp: 'Consultando las horas pendientes del cupo…',
        nueva: 'Consultando las horas pendientes del cupo…',
    };
    const coberturasSinDocente = {
        confianza_adp: 'Indica las horas que cubrirá el cargo de confianza del director ADP.',
        nueva: 'La nueva contratación cubrirá todas las horas pendientes del cupo.',
    };
    let origen;
    let consulta;
    let comunaSugerida;

    const actualizarGuardar = () => {
        guardar.disabled = candidato.disabled || !candidato.value || (!horas.disabled && !horas.validity.valid)
            || form.hasAttribute('aria-busy');
        const adicionales = Math.round(horas.valueAsNumber * 100) - Number(pendientes.value);
        exceso.hidden = horas.disabled || !horas.validity.valid || !(adicionales > 0);
        exceso.textContent = exceso.hidden ? '' : `Se registrarán ${formatoHoras.format(adicionales / 100)} h por sobre lo requerido en el cupo.`;
    };

    function actualizarHoras(horasAnteriores = '') {
        const maximo = Number(candidato.selectedOptions[0]?.dataset.horasMaximas);
        cantidad.hidden = horas.disabled = !maximo || grupo.value === 'nueva';
        horas.max = maximo ? String(maximo / 100) : '';
        horas.value = horas.disabled ? '' : horasAnteriores || String(Math.min(Number(pendientes.value), maximo) / 100);
        const limite = formatoHoras.format(maximo / 100);
        const textoAyuda = grupo.value === 'confianza_adp' ? `Hasta ${limite} h pendientes del cupo.`
            : `Máximo para este docente: ${limite} h. Puedes asignar una parte y sumar más docentes al cupo.`;
        ayudaHoras.textContent = horas.disabled ? '' : textoAyuda;
        actualizarGuardar();
    }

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
        actualizarHoras();
    }

    async function cargar(restaurar = false) {
        consulta?.abort();
        limpiarResultados();
        const tipo = grupo.value;
        const mensajeCobertura = coberturasSinDocente[tipo];
        filtros.hidden = filtros.disabled = Boolean(mensajeCobertura);
        mensaje.textContent = '';
        if (!tipo || !origen) return;
        if (error && restaurar !== true) error.hidden = true;

        const actual = new AbortController();
        consulta = actual;
        const url = new URL(origen.dataset.coberturaOpciones, document.baseURI);
        url.searchParams.set('grupo', tipo);
        if (!mensajeCobertura) {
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
            pendientes.value = datos.horas_pendientes;
            if (datos.horas_pendientes <= 0) {
                mensaje.textContent = 'Las horas ya están cubiertas. Actualiza el listado para ver su estado.';
            } else if (!datos.opciones.length) {
                mensaje.textContent = mensajeCobertura
                    ? 'La forma de cobertura seleccionada no está disponible. Actualiza el listado para revisar el cupo.'
                    : 'No se encontraron docentes con los filtros seleccionados. Puedes ajustar los filtros o elegir otra forma de cobertura.';
            } else {
                datos.opciones.forEach(opcion => {
                    const item = new Option([opcion.nombre, opcion.detalle].filter(Boolean).join(' · '), opcion.opcion);
                    item.dataset.horasMaximas = opcion.horas_maximas;
                    candidato.add(item);
                });
                candidato.disabled = false;
                candidatos.hidden = Boolean(mensajeCobertura);
                if (mensajeCobertura) candidato.value = tipo;
                else if (restaurar === true && datos.opciones.some(opcion => opcion.opcion === modal.dataset.opcionAnterior)) {
                    candidato.value = modal.dataset.opcionAnterior;
                }
                selectQuery(candidato).trigger('change.select2');
                mensaje.textContent = mensajeCobertura
                    ?? `${datos.opciones.length} ${datos.opciones.length === 1 ? 'opción disponible' : 'opciones disponibles'}.`;
                actualizarHoras(restaurar === true && candidato.value ? modal.dataset.horasAnteriores : '');
            }
        } catch {
            if (actual.signal.aborted) return;
            mensaje.textContent = 'No se pudo completar la consulta.';
            reintentar.hidden = false;
        } finally {
            if (consulta === actual && !actual.signal.aborted) cargando.hidden = true;
        }
    }

    function abrir(enlace, restaurar = false) {
        origen = enlace;
        const datos = enlace.dataset;
        form.action = datos.coberturaGuardar;
        titulo.textContent = datos.coberturaTitulo || `Asignar docente al cupo #${datos.coberturaCupo}`;
        mostrarSaldo(datos.coberturaSaldo);
        grupo.value = restaurar ? modal.dataset.grupoAnterior : '';
        nivel.value = area.value = pendientes.value = '';
        selectQuery(area).trigger('change.select2');
        comunaSugerida = !restaurar && Boolean(datos.coberturaComuna);
        selectQuery(comunas).val(comunaSugerida ? [datos.coberturaComuna] : []).trigger('change.select2');
        if (error) error.hidden = !restaurar;
        cargar(restaurar);
        dialogo.show();
    }

    document.querySelectorAll('[data-cobertura-cupo]').forEach(enlace => enlace.addEventListener('click', evento => {
        if (evento.metaKey || evento.ctrlKey || evento.shiftKey || evento.altKey) return;
        evento.preventDefault();
        abrir(enlace);
    }));
    grupo.addEventListener('change', () => {
        if (comunaSugerida && ['extension', 'destinacion_contrata'].includes(grupo.value)) {
            comunaSugerida = false;
            selectQuery(comunas).val([]).trigger('change.select2');
        }
        cargar();
    });
    nivel.addEventListener('change', cargar);
    selectQuery(comunas).on('change', () => {
        comunaSugerida = false;
        cargar();
    });
    selectQuery(area).on('change', cargar);
    selectQuery(candidato).on('change', () => actualizarHoras());
    horas.addEventListener('input', actualizarGuardar);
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
    if (inicial) abrir(inicial, Boolean(error));
});
