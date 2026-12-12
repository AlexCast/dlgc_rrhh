document.addEventListener('DOMContentLoaded', () => {
    // Sidebar mobile
    const openSidebarBtn = document.getElementById('open-sidebar');
    const closeSidebarBtn = document.getElementById('close-sidebar');
    const sidebar = document.getElementById('sidebar');

    if (openSidebarBtn && closeSidebarBtn && sidebar) {
        openSidebarBtn.addEventListener('click', () => {
            sidebar.classList.add('active');
            openSidebarBtn.setAttribute('aria-expanded', 'true');
        });

        closeSidebarBtn.addEventListener('click', () => {
            sidebar.classList.remove('active');
            openSidebarBtn.setAttribute('aria-expanded', 'false');
        });

        document.addEventListener('click', (event) => {
            const isClickInsideSidebar = sidebar.contains(event.target);
            const isClickOnOpenBtn = openSidebarBtn.contains(event.target);

            if (!isClickInsideSidebar && !isClickOnOpenBtn && sidebar.classList.contains('active')) {
                sidebar.classList.remove('active');
                openSidebarBtn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // Pestañas
    const panels = document.querySelectorAll('.sst-tab-panel');
    const tabSwitcher = document.querySelector('.tab-switch');

    if (tabSwitcher) {
        initializeTabSwitch(tabSwitcher, (tab) => {
            const target = tab.dataset.tab;

            panels.forEach(p => {
                p.classList.remove('active');
                p.setAttribute('hidden', '');
            });

            const panel = document.getElementById('tab-' + target);
            if (panel) {
                panel.classList.add('active');
                panel.removeAttribute('hidden');
            }
        });
    }

    // Formulario de queja / sugerencia (FRCCL-SST)
    const form = document.getElementById('sst-queja-form');
    if (!form) {
        return;
    }

    const feedback = document.getElementById('sst-form-feedback');
    const btnEnviar = document.getElementById('btn-enviar-queja');
    const btnCancelarEdicion = document.getElementById('btn-cancelar-edicion');
    const inputIdQueja = document.getElementById('id_queja');
    const selectTipo = document.getElementById('tipo_peticion');
    const bloqueQueja = document.getElementById('bloque-queja');
    const bloqueSugerencia = document.getElementById('bloque-sugerencia');
    const bloqueDescripcion = document.getElementById('bloque-descripcion');
    const checkHasEvidence = document.getElementById('has_evidence');
    const grupoPruebasDesc = document.getElementById('grupo-pruebas-descripcion');
    const grupoEvidencias = document.getElementById('grupo-evidencias');
    const inputEvidencias = document.getElementById('evidencias');
    const evidenciasLista = document.getElementById('evidencias-lista');
    const checkFirma = document.getElementById('firma_electronica');
    const textoInvalido = /[<>]|[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F-\u009F]/;
    const mensajeCaracteres = 'No se permiten los caracteres <, > ni caracteres de control.';

    const csrfToken = form.dataset.csrfToken || '';
    const guardarUrl = '/app/sst_guardar_queja.php';
    const actualizarUrl = '/app/sst_actualizar_queja.php';
    const cancelarUrl = '/app/sst_cancelar_queja.php';
    const responderAmpliacionUrl = '/app/sst_responder_ampliacion.php';

    const MIME_EXT = {
        'image/jpeg': ['jpg', 'jpeg'],
        'image/png': ['png'],
        'image/webp': ['webp'],
        'application/pdf': ['pdf']
    };
    const MAX_BYTES = 10 * 1024 * 1024;
    const MAX_ARCHIVOS = 5;

    let editando = false;

    function validarCaracteresTexto(campo) {
        campo.setCustomValidity(textoInvalido.test(campo.value) ? mensajeCaracteres : '');
    }

    form.querySelectorAll('input[type="text"], textarea').forEach(campo => {
        campo.addEventListener('input', () => validarCaracteresTexto(campo));
        validarCaracteresTexto(campo);
    });

    function mostrarFeedback(mensaje, tipo) {
        feedback.textContent = mensaje;
        feedback.className = 'sst-feedback ' + tipo;
    }

    function finalizarEnvio(mensajeBoton) {
        btnEnviar.disabled = false;
        btnEnviar.removeAttribute('aria-busy');
        btnEnviar.innerHTML = '';
        btnEnviar.textContent = mensajeBoton;
        form.removeAttribute('aria-busy');
    }

    function iniciarEnvio(idQueja) {
        btnEnviar.disabled = true;
        btnEnviar.setAttribute('aria-busy', 'true');
        btnEnviar.innerHTML = '<span class="sst-btn-spinner" aria-hidden="true"></span><span>' +
            (idQueja ? 'Actualizando solicitud...' : 'Enviando solicitud...') +
            '</span>';
        form.setAttribute('aria-busy', 'true');
        mostrarFeedback(
            idQueja ? 'Actualizando la solicitud. No cierres ni recargues esta página.' : 'Enviando la solicitud. No cierres ni recargues esta página.',
            'info'
        );
    }

    function resetFormulario() {
        form.reset();
        inputIdQueja.value = '';
        editando = false;
        inputEvidencias.disabled = false;
        evidenciasLista.textContent = '';
        btnEnviar.textContent = 'Enviar';
        btnCancelarEdicion.style.display = 'none';
        actualizarBloques();
        mostrarFeedback('', 'info');
        feedback.className = 'sst-feedback';
    }

    function actualizarBloquePruebas() {
        const mostrar = selectTipo.value === 'QUEJA' && checkHasEvidence.checked;
        grupoPruebasDesc.hidden = !mostrar;
        grupoEvidencias.hidden = !mostrar || editando;
        if (!mostrar) {
            inputEvidencias.value = '';
            evidenciasLista.textContent = '';
        }
    }

    function actualizarBloques() {
        const tipo = selectTipo.value;
        bloqueQueja.hidden = tipo !== 'QUEJA';
        bloqueSugerencia.hidden = tipo !== 'SUGERENCIA';
        bloqueDescripcion.hidden = !(tipo === 'RECLAMO' || tipo === 'DENUNCIA');
        actualizarBloquePruebas();
    }

    selectTipo.addEventListener('change', actualizarBloques);
    checkHasEvidence.addEventListener('change', actualizarBloquePruebas);

    inputEvidencias.addEventListener('change', () => {
        const files = Array.from(inputEvidencias.files || []);
        if (files.length > MAX_ARCHIVOS) {
            mostrarFeedback('Máximo ' + MAX_ARCHIVOS + ' archivos.', 'error');
            inputEvidencias.value = '';
            evidenciasLista.textContent = '';
            return;
        }

        for (const f of files) {
            const ext = (f.name.split('.').pop() || '').toLowerCase();
            const extensionesValidas = Object.values(MIME_EXT).some(lista => lista.includes(ext));
            if (!extensionesValidas || f.size <= 0 || f.size > MAX_BYTES) {
                mostrarFeedback('Archivo no permitido: ' + f.name + ' (JPG/PNG/WebP/PDF, máx. 10 MB).', 'error');
                inputEvidencias.value = '';
                evidenciasLista.textContent = '';
                return;
            }
        }

        evidenciasLista.textContent = files.map(f => f.name + ' (' + Math.round(f.size / 1024) + ' KB)').join(' · ');
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!form.reportValidity()) {
            return;
        }
        if (btnEnviar.disabled) {
            return;
        }

        const tipo = selectTipo.value;
        if (!tipo) {
            mostrarFeedback('Selecciona el tipo de petición.', 'error');
            return;
        }

        if ((tipo === 'QUEJA' || tipo === 'SUGERENCIA') && !checkFirma.checked) {
            mostrarFeedback('Debes confirmar la firma/autoría del formato antes de enviarlo.', 'error');
            return;
        }

        if (tipo === 'QUEJA' && checkHasEvidence.checked && inputEvidencias.files.length === 0 && !document.getElementById('pruebas_descripcion').value.trim()) {
            mostrarFeedback('Relaciona las pruebas aportadas o adjunta al menos un archivo.', 'error');
            return;
        }

        const formData = new FormData(form);
        const idQueja = inputIdQueja.value.trim();
        const url = idQueja ? actualizarUrl : guardarUrl;

        iniciarEnvio(idQueja);

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            });

            const data = await response.json();

            if (data.success) {
                mostrarFeedback(data.message, 'success');
                finalizarEnvio(idQueja ? 'Actualizar' : 'Enviar');
                setTimeout(() => {
                    window.location.reload();
                }, 800);
            } else {
                mostrarFeedback(data.message || 'Error al procesar la solicitud.', 'error');
                finalizarEnvio(idQueja ? 'Actualizar' : 'Enviar');
            }
        } catch (error) {
            mostrarFeedback('Error de conexión. Intenta de nuevo.', 'error');
            finalizarEnvio(idQueja ? 'Actualizar' : 'Enviar');
        }
    });

    btnCancelarEdicion.addEventListener('click', resetFormulario);

    // Editar queja (solo campos de texto; los adjuntos son inmutables)
    document.querySelectorAll('.btn-edit-queja').forEach(boton => {
        boton.addEventListener('click', () => {
            const id = boton.dataset.id;
            const datos = (window.SST_QUEJAS_EDITABLES || {})[id];
            if (!datos) {
                return;
            }

            inputIdQueja.value = id;
            selectTipo.value = datos.tipo_peticion || '';
            document.getElementById('asunto').value = datos.asunto || '';
            document.getElementById('descripcion').value = datos.descripcion || '';
            document.getElementById('hechos_sujeto').value = datos.hechos_sujeto || '';
            document.getElementById('hechos_tiempo').value = datos.hechos_tiempo || '';
            document.getElementById('hechos_modo').value = datos.hechos_modo || '';
            document.getElementById('hechos_lugar').value = datos.hechos_lugar || '';
            document.getElementById('hechos_detalles').value = datos.hechos_detalles || '';
            checkHasEvidence.checked = !!datos.has_evidence;
            document.getElementById('pruebas_descripcion').value = datos.pruebas_descripcion || '';
            document.getElementById('sugerencia_prevencion').value = datos.sugerencia_prevencion || '';
            document.getElementById('sugerencia_correccion').value = datos.sugerencia_correccion || '';
            checkFirma.checked = true;

            editando = true;
            actualizarBloques();
            inputEvidencias.disabled = true;

            btnEnviar.textContent = 'Actualizar';
            btnCancelarEdicion.style.display = 'inline-block';

            const tabBuzon = document.querySelector('.tab-switch-btn[data-tab="buzon"]');
            if (tabBuzon) {
                tabBuzon.click();
            }
            form.scrollIntoView({ behavior: 'smooth' });
        });
    });

    // Cancelar queja
    document.querySelectorAll('.btn-cancel-queja').forEach(boton => {
        boton.addEventListener('click', async () => {
            if (!confirm('¿Estás seguro de cancelar esta solicitud?')) {
                return;
            }

            const idQueja = boton.dataset.id;
            boton.disabled = true;

            try {
                const response = await fetch(cancelarUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: 'csrf_token=' + encodeURIComponent(csrfToken) + '&id_queja=' + encodeURIComponent(idQueja)
                });

                const data = await response.json();

                if (data.success) {
                    window.location.reload();
                } else {
                    alert(data.message || 'No se pudo cancelar la solicitud.');
                    boton.disabled = false;
                }
            } catch (error) {
                alert('Error de conexión. Intenta de nuevo.');
                boton.disabled = false;
            }
        });
    });

    // Responder ampliación de información solicitada por el Comité
    document.querySelectorAll('.sst-ampliacion-form').forEach(formAmpliacion => {
        formAmpliacion.addEventListener('submit', async (event) => {
            event.preventDefault();

            const idQueja = formAmpliacion.dataset.id;
            const textarea = formAmpliacion.querySelector('textarea[name="ampliacion_respuesta"]');
            const boton = formAmpliacion.querySelector('button[type="submit"]');
            const valor = textarea ? textarea.value.trim() : '';

            if (textarea && textoInvalido.test(textarea.value)) {
                textarea.setCustomValidity(mensajeCaracteres);
            } else if (textarea) {
                textarea.setCustomValidity('');
            }
            if (!formAmpliacion.reportValidity()) {
                return;
            }

            if (!valor) {
                alert('Escribe tu respuesta a la ampliación.');
                return;
            }

            boton.disabled = true;

            try {
                const body = new URLSearchParams();
                body.set('csrf_token', csrfToken);
                body.set('id_queja', idQueja);
                body.set('ampliacion_respuesta', valor);

                const response = await fetch(responderAmpliacionUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                        'X-Requested-With': 'XMLHttpRequest'
                    },
                    body: body.toString()
                });

                const data = await response.json();

                if (data.success) {
                    window.location.reload();
                } else {
                    alert(data.message || 'No se pudo enviar la respuesta.');
                    boton.disabled = false;
                }
            } catch (error) {
                alert('Error de conexión. Intenta de nuevo.');
                boton.disabled = false;
            }
        });
    });

    // Estado inicial de los bloques según el selector
    actualizarBloques();
});