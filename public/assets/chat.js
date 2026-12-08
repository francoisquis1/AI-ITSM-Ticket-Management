// ============================================================
// Mesa de Ayuda – chat del asistente + "Mis solicitudes".
// Funciones: respuesta en streaming con etapas, respuestas rápidas (chips), progreso del guion paso a paso, formulario de datos con
// validación (misma regla que el servidor), resumen para confirmar, tarjeta del ticket creado, "Mis solicitudes" con SLA,
// estadísticas reales, valoración de respuestas, copiar/exportar, conversación que sobrevive a recargar, voz, modo sin conexión.
// El SERVIDOR manda: todo lo que se muestra (etapa, chips, formulario) viene en el objeto "ui" de cada respuesta.
// ============================================================
(function () {
  'use strict';
  var KEY = 'mesa_chat_v21';
  var ST = { historial: [], caso: null, borrador: {}, ui: null, mensajes: [], enviando: false, ultimo: null, temas: [] };
  var $ = function (id) { return document.getElementById(id); };
  var cuerpo, input, btnEnviar, chipsEl, progresoEl = null, btnAbajo, bloqueadoHasta = 0;

  // ------------------------------------------------------------
  // Persistencia (sessionStorage: sobrevive a recargar la página, no a cerrar la pestaña)
  // ------------------------------------------------------------
  function guardar() {
    try {
      sessionStorage.setItem(KEY, JSON.stringify({ uid: MA.perfil && MA.perfil.codigo, historial: ST.historial.slice(-8), caso: ST.caso, borrador: ST.borrador,
        ui: ST.ui, mensajes: ST.mensajes.slice(-60) }));
    } catch (e) { /* almacenamiento lleno o bloqueado: la app sigue funcionando */ }
  }
  function restaurar() {
    try {
      var d = JSON.parse(sessionStorage.getItem(KEY) || 'null');
      if (!d || d.uid !== MA.perfil.codigo || !d.mensajes || !d.mensajes.length) return false;
      ST.historial = d.historial || []; ST.caso = d.caso || null; ST.borrador = d.borrador || {}; ST.ui = d.ui || null; ST.mensajes = [];
      d.mensajes.forEach(function (m) { ST.mensajes.push(m); pintarMensaje(m); });
      scrollAbajo(true);
      pintarUi(ST.ui, true);
      return true;
    } catch (e) { return false; }
  }

  // ------------------------------------------------------------
  // Mensajes
  // ------------------------------------------------------------
  function anadir(m) {
    m.ts = m.ts || Date.now();
    ST.mensajes.push(m);
    pintarMensaje(m);
    scrollAbajo(m.k === 'user');
    guardar();
  }

  function insertar(nodo) { cuerpo.insertBefore(nodo, progresoEl || btnAbajo || null); }

  function pintarMensaje(m) {
    var n;
    if (m.k === 'user') {
      n = MA.el('div', { class: 'msg user' }, [document.createTextNode(m.t), MA.el('div', { class: 'msg-meta' }, [MA.el('span', { text: MA.hora(m.ts) })])]);
    } else if (m.k === 'bot') {
      var copiar = MA.el('button', { class: 'mini', type: 'button', title: 'Copiar respuesta', 'aria-label': 'Copiar respuesta', text: '📋', onclick: function () { MA.copiar(m.t).then(function (ok) { MA.toast(ok ? 'Respuesta copiada' : 'No se pudo copiar', ok ? '' : 'error'); }); } });
      var up = MA.el('button', { class: 'mini', type: 'button', title: 'Respuesta útil', 'aria-label': 'Respuesta útil', text: '👍' });
      var down = MA.el('button', { class: 'mini', type: 'button', title: 'Respuesta no útil', 'aria-label': 'Respuesta no útil', text: '👎' });
      var valorar = function (v, btn) {
        MA.api('/api/feedback.php', { cuerpo: { valor: v, caso: ST.caso || '', mensaje: String(m.t).slice(0, 300) } }).then(function () {
          up.disabled = down.disabled = true; btn.classList.add('sel'); m.fb = v; guardar(); MA.toast('¡Gracias por tu valoración!');
        }).catch(function (e) { MA.toast(e.message || 'No se pudo enviar tu valoración', 'error'); });
      };
      up.addEventListener('click', function () { valorar(1, up); });
      down.addEventListener('click', function () { valorar(-1, down); });
      if (m.fb) { up.disabled = down.disabled = true; (m.fb === 1 ? up : down).classList.add('sel'); }
      n = MA.el('div', { class: 'msg bot' }, [MA.el('div', { html: MA.formatear(m.t) }),
        MA.el('div', { class: 'msg-meta' }, [MA.el('span', { text: MA.hora(m.ts) }), MA.el('span', { class: 'sp' }), copiar, up, down])]);
    } else if (m.k === 'sys') {
      n = MA.el('div', { class: 'msg sys', text: m.t });
    } else if (m.k === 'error') {
      n = MA.el('div', { class: 'msg error', role: 'alert', text: m.t });
    } else if (m.k === 'img') {
      n = MA.el('div', { class: 'msg bot' }, [MA.el('div', { text: 'Imagen de referencia:' }), MA.el('img', { class: 'msg-img', src: m.src, alt: 'Imagen de referencia del caso', loading: 'lazy' })]);
    } else if (m.k === 'ticket') {
      n = tarjetaTicket(m.d);
    }
    if (n) insertar(n);
  }

  function tarjetaTicket(t) {
    var calidad = t.calidad ? MA.el('div', { class: 'calidad ' + t.calidad.nivel }, [
      MA.el('span', { text: 'Calidad del registro: ' + t.calidad.puntaje + '%' }),
      MA.el('div', { class: 'barra' }, [(function () { var i = MA.el('i'); i.style.width = t.calidad.puntaje + '%'; return i; })()]),
    ]) : null;
    var titulo = t.derivado_por_falla ? '⚠️ Derivado a un analista' : (t.resuelto ? '📝 Caso registrado como resuelto' : '✅ Ticket creado');
    var card = MA.el('div', { class: 'card ticket' + (t.resuelto ? ' registro' : '') }, [
      MA.el('h4', { text: titulo }),
      MA.el('div', { class: 'codigo', text: t.codigo }),
      MA.el('div', { class: 'fila' }, [MA.badgePrioridad(t.prioridad), MA.badgeEstado(t.estado), t.nivel ? MA.el('span', { class: 'badge nivel', text: t.nivel }) : null,
        MA.el('span', { class: 'hint', text: (t.clase || '') + (t.area ? ' · ' + t.area : '') })]),
      t.resuelto ? null : MA.el('div', { class: 'hint', text: '⏱️ Primera respuesta estimada: ' + t.sla }),
      calidad,
      MA.el('div', { class: 'acciones' }, [
        MA.el('button', { class: 'btn', type: 'button', text: '📋 Copiar número', onclick: function () { MA.copiar(t.codigo).then(function (ok) { MA.toast(ok ? 'Número copiado' : 'No se pudo copiar', ok ? '' : 'error'); }); } }),
        MA.el('button', { class: 'btn', type: 'button', text: '📑 Ver mis solicitudes', onclick: function () { var s = $('secTickets'); if (s) { $('chatPanel').classList.remove('abierto'); s.scrollIntoView({ behavior: 'smooth' }); } } }),
      ]),
    ]);
    return card;
  }

  // Desplazamiento: solo baja solo si el usuario ya estaba abajo (o es un mensaje suyo)
  function cercaDelFondo() { return cuerpo.scrollHeight - cuerpo.scrollTop - cuerpo.clientHeight < 140; }
  function scrollAbajo(forzar) {
    if (forzar || cercaDelFondo()) { cuerpo.scrollTop = cuerpo.scrollHeight; btnAbajo.classList.add('hidden'); }
    else btnAbajo.classList.remove('hidden');
  }

  // ------------------------------------------------------------
  // Progreso mientras responde (etapas del pipeline de agentes)
  // ------------------------------------------------------------
  function crearProgreso() {
    var txt = MA.el('span', { text: 'Procesando…' });
    var el = MA.el('div', { class: 'progreso', role: 'status' }, [MA.el('span', { class: 'puntos' }, [MA.el('i'), MA.el('i'), MA.el('i')]), txt]);
    cuerpo.insertBefore(el, btnAbajo);
    progresoEl = el;
    scrollAbajo(true);
    return {
      etapa: function (t) { el.classList.remove('cambio'); txt.textContent = t || 'Procesando…'; },
      reintentando: function (n, max) { txt.textContent = 'Reintentando… (' + n + '/' + max + ')'; },
      cambiando: function () { el.classList.add('cambio'); txt.textContent = 'Cambiando de modelo para responderte…'; },
      quitar: function () { el.remove(); progresoEl = null; },
    };
  }

  // ------------------------------------------------------------
  // Envío y lectura de la respuesta en streaming (NDJSON)
  // ------------------------------------------------------------
  function estadoEnvio() {
    var off = !navigator.onLine, bloq = Date.now() < bloqueadoHasta;
    btnEnviar.disabled = ST.enviando || off || bloq;
    input.disabled = false;
    chipsEl.querySelectorAll('button').forEach(function (b) { b.disabled = ST.enviando || off || bloq; });
  }

  function leerStream(res, prog) {
    var fin = null;
    var manejar = function (linea) {
      linea = linea.trim(); if (!linea) return;
      var ev; try { ev = JSON.parse(linea); } catch (e) { return; }
      if (ev.evento === 'estado') {
        if (ev.fase === 'agente') prog.etapa(ev.texto);
        else if (ev.fase === 'cambiando_modelo') prog.cambiando();
        else if (ev.fase === 'reintentando') prog.reintentando(ev.intento, ev.max);
      } else if (ev.evento === 'fin') fin = ev;
    };
    if (!res.body || !res.body.getReader) return res.text().then(function (t) { t.split('\n').forEach(manejar); return fin; });
    var lector = res.body.getReader(), dec = new TextDecoder('utf-8'), buf = '';
    var paso = function () {
      return lector.read().then(function (r) {
        if (r.done) { manejar(buf); return fin; }
        buf += dec.decode(r.value, { stream: true });
        var partes = buf.split('\n'); buf = partes.pop();
        partes.forEach(manejar);
        return paso();
      });
    };
    return paso();
  }

  function enviar(texto, op) {
    op = op || {};
    if (ST.enviando) return;
    texto = (texto || '').trim();
    if (!texto && !op.formulario) return;
    if (!navigator.onLine) { MA.toast('Sin conexión a internet', 'error'); return; }
    if (Date.now() < bloqueadoHasta) { MA.toast('Espera unos segundos antes de enviar otro mensaje', 'error'); return; }
    var max = (MA.perfil && MA.perfil.limites && MA.perfil.limites.max_mensaje) || 2000;
    if (texto.length > max) { anadir({ k: 'error', t: 'Tu mensaje supera los ' + max + ' caracteres. Resúmelo o envíalo en partes.' }); return; }

    limpiarUi();
    if (!op.reintento) anadir({ k: 'user', t: op.etiqueta || texto });
    ST.enviando = true; ST.ultimo = { texto: texto, op: op }; estadoEnvio();
    var prog = crearProgreso();
    var cuerpoReq = { mensaje: texto || 'Envié los datos del formulario.', historial: ST.historial.slice(-6), caso_activo: ST.caso, borrador: ST.borrador };
    if (op.formulario) cuerpoReq.formulario = op.formulario;

    MA.api('/api/consultar_kb.php', { cuerpo: cuerpoReq, raw: true })
      .then(function (res) { return leerStream(res, prog); })
      .then(function (fin) {
        if (!fin) throw new Error('La respuesta llegó incompleta. Inténtalo de nuevo.');
        prog.quitar(); procesarFin(fin, cuerpoReq.mensaje);
      })
      .catch(function (err) {
        prog.quitar();
        if (err.estado === 429) {
          var s = Math.max(2, err.reintentar || 10); bloqueadoHasta = Date.now() + s * 1000; setTimeout(estadoEnvio, s * 1000 + 50);
          anadir({ k: 'error', t: err.message + (err.datos && err.datos.limite ? ' (puedes reintentar en ' + s + ' s)' : '') });
        } else if (err.estado === 400 && err.datos && err.datos.validacion) {
          anadir({ k: 'error', t: err.message });
          if (!op.formulario) { input.value = texto; autoajustar(); input.focus(); }
        } else if (err.estado === 409) {
          ST.caso = null; ST.borrador = {}; anadir({ k: 'error', t: err.message }); pintarUi(null);
        } else if (err.estado === 401) {
          return;   // MA.api ya redirige al login
        } else {
          anadir({ k: 'error', t: (err.estado ? err.message : 'No se pudo conectar con el servidor. Revisa tu conexión.') });
          mostrarReintento();
        }
      })
      .then(function () { ST.enviando = false; estadoEnvio(); guardar(); if (!input.disabled) input.focus(); });
  }

  function mostrarReintento() {
    chipsEl.innerHTML = '';
    chipsEl.appendChild(MA.el('button', { class: 'chip', type: 'button', text: '↻ Reintentar', onclick: function () {
      if (ST.ultimo) enviar(ST.ultimo.texto, Object.assign({}, ST.ultimo.op, { reintento: true }));
    } }));
  }

  function procesarFin(fin, textoEnviado) {
    if (fin.respuesta) anadir({ k: 'bot', t: fin.respuesta });
    if (fin.imagen) anadir({ k: 'img', src: fin.imagen });
    ST.historial.push({ rol: 'user', texto: textoEnviado });
    if (fin.respuesta) ST.historial.push({ rol: 'bot', texto: fin.respuesta });
    ST.historial = ST.historial.slice(-8);
    if (fin.ok) { ST.caso = fin.caso || null; ST.borrador = fin.borrador || {}; }
    if (fin.creado || fin.reiniciar) { ST.historial = []; ST.caso = null; ST.borrador = {}; }
    ST.ui = fin.ui || null;
    if (ST.ui && ST.ui.etapa === 'creado' && ST.ui.ticket) { anadir({ k: 'ticket', d: ST.ui.ticket }); cargarTickets(); cargarStats(); }
    if (fin.debug && window.console) console.debug('[asistente]', fin.debug);
    pintarUi(ST.ui);
    guardar();
  }

  // ------------------------------------------------------------
  // Interfaz dirigida por el servidor: progreso, alerta, chips y formulario
  // ------------------------------------------------------------
  function limpiarUi() {
    chipsEl.innerHTML = '';
    cuerpo.querySelectorAll('.widget').forEach(function (w) { w.remove(); });
    input.placeholder = 'Escribe tu consulta…';
  }

  function pintarUi(ui, restaurando) {
    limpiarUi();
    var tr = $('tracker'), al = $('alerta');
    if (ui && ui.guion) {
      tr.classList.remove('hidden');
      $('trackerPaso').textContent = 'Paso ' + ui.guion.paso + ' de ' + ui.guion.total + (ui.guion.reintento ? ' · reintento' : '');
      $('trackerTitulo').textContent = ui.guion.titulo || '';
      $('trackerFill').style.width = Math.round(((ui.guion.paso - 1) / Math.max(1, ui.guion.total)) * 100 + 4) + '%';
    } else tr.classList.add('hidden');

    var terminada = !ui || ['creado', 'cancelado', 'saludo'].indexOf(ui.etapa) >= 0;
    if (ui && !terminada && (ui.urgencia === 'critica' || ui.urgencia === 'alta')) {
      al.className = 'banner ' + (ui.urgencia === 'critica' ? 'red' : 'alta');
      al.textContent = ui.urgencia === 'critica' ? '🚨 Caso crítico: se atenderá con máxima prioridad.' : '⚠️ Detecté que te impide trabajar: lo priorizaremos.';
    } else al.className = 'banner hidden';

    if (ui && ui.formulario && (ui.etapa === 'datos' || ui.abrir_formulario)) mostrarFormulario(ui.formulario, ui.etapa === 'confirmar');
    if (ui && ui.chips && ui.chips.length) ui.chips.forEach(function (c) { chipsEl.appendChild(crearChip(c)); });
    else if (terminada || (!restaurando && !ST.mensajes.length)) mostrarTemas();
    estadoEnvio();
  }

  function crearChip(c) {
    return MA.el('button', { class: 'chip', type: 'button', text: c.texto, onclick: function () {
      if (c.tipo === 'formulario') { if (ST.ui && ST.ui.formulario) { cuerpo.querySelectorAll('.widget').forEach(function (w) { w.remove(); }); mostrarFormulario(ST.ui.formulario, true); } }
      else if (c.tipo === 'enfocar') { input.placeholder = 'Escribe el detalle que quieres agregar…'; input.focus(); }
      else enviar(c.valor, { etiqueta: c.texto });
    } });
  }

  function mostrarTemas() {
    chipsEl.innerHTML = '';
    ST.temas.slice(0, 8).forEach(function (t) { chipsEl.appendChild(crearChip({ texto: t.titulo, valor: t.mensaje, tipo: 'enviar' })); });
  }

  // ---- Formulario de datos ----
  function mostrarFormulario(esq, edicion) {
    var refs = {};
    var card = MA.el('div', { class: 'card widget' });
    card.appendChild(MA.el('h4', { text: edicion ? '✏️ Corrige tus datos' : '📋 Datos para tu ticket' }));
    var form = MA.el('form', { class: 'form-datos', novalidate: true, 'aria-label': 'Datos del ticket' });

    function campo(c) {
      var id = 'f_' + c.campo, ctl;
      var wrap = MA.el('div', { class: 'campo' + (c.error ? ' invalido' : '') });
      wrap.appendChild(MA.el('label', { for: id }, [c.etiqueta, c.requerido ? MA.el('span', { class: 'req', text: ' *' }) : null]));
      if (c.tipo === 'select') {
        ctl = MA.el('select', { id: id, name: c.campo }, [MA.el('option', { value: '', text: 'Selecciona…' })].concat((c.opciones || []).map(function (o) { return MA.el('option', { value: o, text: o }); })));
      } else if (c.tipo === 'textarea') {
        ctl = MA.el('textarea', { id: id, name: c.campo, maxlength: c.max || 300, placeholder: c.placeholder || '', rows: 2 });
      } else {
        ctl = MA.el('input', { id: id, name: c.campo, type: c.tipo || 'text', maxlength: c.max || 100, placeholder: c.placeholder || '', autocomplete: c.auto || 'off', inputmode: c.tipo === 'tel' ? 'tel' : false });
      }
      ctl.value = c.valor || '';
      wrap.appendChild(ctl);
      var err = MA.el('div', { class: 'error', role: 'alert' });
      if (c.error) err.textContent = c.error;
      wrap.appendChild(err);
      if (c.ayuda) wrap.appendChild(MA.el('div', { class: 'hint', text: c.ayuda }));
      if (c.campo === 'usuario_afectado') wrap.appendChild(MA.el('button', { class: 'link-btn ayuda-yo', type: 'button', text: 'Soy yo', onclick: function () { ctl.value = 'yo'; marcar(wrap, null); } }));
      ctl.addEventListener('input', function () { marcar(wrap, null); });
      refs[c.campo] = { ctl: ctl, wrap: wrap, def: c };
      return wrap;
    }
    function marcar(wrap, msg) {
      wrap.classList.toggle('invalido', !!msg);
      wrap.querySelector('.error').textContent = msg || '';
    }

    (esq.requeridos || []).forEach(function (c) { form.appendChild(campo(c)); });
    if ((esq.opcionales || []).length) {
      var det = MA.el('details', {}, [MA.el('summary', { text: 'Agregar más detalles (opcional: ayuda a resolver más rápido)' })]);
      esq.opcionales.forEach(function (c) { det.appendChild(campo(c)); if (c.valor || c.error) det.open = true; });
      form.appendChild(det);
    }
    form.appendChild(MA.el('div', { class: 'form-acciones' }, [MA.el('button', { class: 'btn primario', type: 'submit', text: edicion ? 'Actualizar resumen' : 'Continuar' })]));

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var valores = {}, primero = null;
      Object.keys(refs).forEach(function (k) {
        var r = refs[k], v = r.ctl.value.trim(), msg = '';
        // Si el afectado es "yo", el código lo completa el servidor con el del usuario: no se exige aquí.
        var soyYo = refs.usuario_afectado && /^(yo|soy yo|yo mismo|yo misma)$/i.test(refs.usuario_afectado.ctl.value.trim());
        if (!v && r.def.requerido && !(k === 'codigo_afectado' && soyYo)) msg = 'Este dato es obligatorio';
        else if (v && r.def.patron && !new RegExp(r.def.patron).test(v) && !(k === 'usuario_afectado')) msg = 'Revisa el formato (ej.: ' + (r.def.placeholder || '').replace(/^Ej:\s*/, '') + ')';
        else if (v && r.def.tipo === 'email' && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(v)) msg = 'Escribe un correo válido (nombre@empresa.com)';
        marcar(r.wrap, msg);
        if (msg && !primero) primero = r.ctl;
        if (v) valores[k] = v;
      });
      if (primero) { primero.focus(); return; }
      enviar('Datos del formulario', { formulario: valores, etiqueta: '📋 Envié los datos del formulario' });
    });

    card.appendChild(form);
    insertar(card);
    scrollAbajo(true);
    var foco = form.querySelector('.invalido input, .invalido select, .invalido textarea') || form.querySelector('input:not([value]), input[value=""], select');
    if (foco && window.innerWidth > 980) foco.focus();
  }

  // ------------------------------------------------------------
  // Bienvenida, nueva conversación y exportar
  // ------------------------------------------------------------
  function bienvenida() {
    var nombre = (MA.perfil.nombre || '').split(' ')[0];
    anadir({ k: 'bot', t: '¡Hola' + (nombre ? ', ' + nombre : '') + '! 👋 Soy el asistente de la mesa de ayuda.\n\nCuéntame qué problema tienes (qué falla y qué mensaje ves en pantalla) o elige un tema frecuente. Si hace falta, te guío **paso a paso** y, si no se resuelve, dejo el ticket listo para un analista.' });
    mostrarTemas();
    var ay = MA.el('div', { class: 'msg sys', text: 'Atajos: Enter envía · Shift+Enter nueva línea · "/" para escribir' });
    insertar(ay);
  }

  function nueva() {
    if (ST.mensajes.length > 2 && !window.confirm('¿Empezar una conversación nueva? Se perderá la actual.')) return;
    ST.historial = []; ST.caso = null; ST.borrador = {}; ST.ui = null; ST.mensajes = [];
    cuerpo.querySelectorAll('.msg, .card, .progreso').forEach(function (n) { n.remove(); });
    progresoEl = null;
    try { sessionStorage.removeItem(KEY); } catch (e) {}
    pintarUi(null); bienvenida(); input.value = ''; autoajustar(); actualizarContador();
  }

  function exportar() {
    var l = ['Conversación con el asistente de la mesa de ayuda', 'Usuario: ' + MA.perfil.nombre, 'Fecha: ' + new Date().toLocaleString('es-PE'), '='.repeat(50), ''];
    ST.mensajes.forEach(function (m) {
      if (m.k === 'user') l.push('[' + MA.hora(m.ts) + '] Tú: ' + m.t);
      else if (m.k === 'bot') l.push('[' + MA.hora(m.ts) + '] Asistente: ' + m.t);
      else if (m.k === 'ticket') l.push('[' + MA.hora(m.ts) + '] >>> Ticket ' + m.d.codigo + ' · prioridad ' + m.d.prioridad + ' · estado ' + m.d.estado);
      l.push('');
    });
    var d = new Date(), p = function (n) { return String(n).padStart(2, '0'); };
    MA.descargar('conversacion_mesa_ayuda_' + d.getFullYear() + p(d.getMonth() + 1) + p(d.getDate()) + '_' + p(d.getHours()) + p(d.getMinutes()) + '.txt', l.join('\n'));
  }

  // ------------------------------------------------------------
  // Entrada: autoajuste, contador, atajos, voz y conexión
  // ------------------------------------------------------------
  function autoajustar() { input.style.height = 'auto'; input.style.height = Math.min(input.scrollHeight, 140) + 'px'; }
  function actualizarContador() {
    var max = (MA.perfil && MA.perfil.limites && MA.perfil.limites.max_mensaje) || 2000, n = input.value.length, c = $('contador');
    c.textContent = n + ' / ' + max;
    c.className = 'cont' + (n > max ? ' lleno' : (n > max * 0.9 ? ' cerca' : ''));
  }

  function iniciarVoz() {
    var SR = window.SpeechRecognition || window.webkitSpeechRecognition, mic = $('btnMic');
    if (!SR || !mic) return;
    mic.classList.remove('hidden');
    var rec = null, base = '';
    mic.addEventListener('click', function () {
      if (rec) { rec.stop(); return; }
      rec = new SR(); rec.lang = 'es-PE'; rec.interimResults = true; rec.continuous = false;
      base = input.value ? input.value.trim() + ' ' : '';
      rec.onresult = function (e) { var t = ''; for (var i = 0; i < e.results.length; i++) t += e.results[i][0].transcript; input.value = base + t; autoajustar(); actualizarContador(); };
      rec.onend = function () { rec = null; mic.classList.remove('grabando'); mic.setAttribute('aria-pressed', 'false'); };
      rec.onerror = function () { MA.toast('No se pudo usar el micrófono', 'error'); };
      mic.classList.add('grabando'); mic.setAttribute('aria-pressed', 'true');
      try { rec.start(); } catch (e) { rec = null; mic.classList.remove('grabando'); }
    });
  }

  function actualizarRed() {
    var off = !navigator.onLine;
    $('offline').classList.toggle('hidden', !off);
    $('dotRed').classList.toggle('off', off);
    $('estadoTxt').textContent = off ? 'Sin conexión' : 'En línea';
    estadoEnvio();
  }

  // ------------------------------------------------------------
  // Panel: estadísticas, temas y "Mis solicitudes"
  // ------------------------------------------------------------
  function cargarTemas() {
    return MA.api('/api/temas.php').then(function (r) { ST.temas = r.temas || []; }).catch(function () { ST.temas = []; });
  }

  function stat(valor, texto, alerta) { return MA.el('div', { class: 'stat' + (alerta ? ' alerta' : '') }, [MA.el('b', { text: valor }), MA.el('span', { text: texto })]); }

  function cargarStats() {
    var box = $('stats');
    return MA.api('/api/estadisticas.php').then(function (e) {
      box.innerHTML = '';
      box.appendChild(stat(String(e.mes.tickets), 'tickets registrados este mes con el asistente'));
      box.appendChild(stat(e.mes.pct_sin_analista == null ? '—' : e.mes.pct_sin_analista + '%', 'cerrados sin analista (resueltos con la guía)'));
      box.appendChild(stat(String(e.mis.abiertos), 'mis solicitudes abiertas' + (e.mis.vencidos ? ' · ' + e.mis.vencidos + ' con respuesta vencida' : ''), e.mis.vencidos > 0));
      box.appendChild(stat(e.ayuda.pct_util == null ? '—' : e.ayuda.pct_util + '%', 'respuestas valoradas como útiles' + (e.ayuda.valoraciones ? ' (' + e.ayuda.valoraciones + ')' : '')));
    }).catch(function () { box.innerHTML = ''; });
  }

  function cargarTickets() {
    var tb = $('tbodyTickets');
    return MA.api('/api/mis_tickets.php').then(function (lista) {
      tb.innerHTML = '';
      if (!lista.length) { tb.appendChild(MA.el('tr', {}, [MA.el('td', { class: 'vacio', colspan: '6', text: 'Aún no tienes solicitudes. Cuéntale tu problema al asistente y aparecerán aquí.' })])); return; }
      lista.forEach(function (t) {
        var tr = MA.el('tr', { class: 'fila-click', tabindex: '0', title: 'Ver detalle', onclick: function () { verDetalle(t.codigo); } }, [
          MA.el('td', {}, [MA.el('b', { text: t.codigo }), MA.el('div', { class: 'hint', text: t.clase })]),
          MA.el('td', {}, [MA.el('div', { text: t.categoria || '—' }), MA.el('div', { class: 'td-resumen', text: t.resumen || '' })]),
          MA.el('td', {}, [MA.badgePrioridad(t.prioridad)]),
          MA.el('td', {}, [MA.badgeEstado(t.estado)]),
          MA.el('td', { text: MA.fechaCorta(t.creado_en) }),
          MA.el('td', {}, [MA.textoSla(t.sla, t.estado)]),
        ]);
        tr.addEventListener('keydown', function (e) { if (e.key === 'Enter') verDetalle(t.codigo); });
        tb.appendChild(tr);
      });
    }).catch(function (e) { tb.innerHTML = ''; tb.appendChild(MA.el('tr', {}, [MA.el('td', { class: 'vacio', colspan: '6', text: 'No se pudieron cargar tus solicitudes: ' + e.message })])); });
  }

  function verDetalle(codigo) {
    var m = MA.modal('Ticket ' + codigo);
    m.cuerpo.textContent = 'Cargando…';
    MA.api('/api/mis_tickets.php?codigo=' + encodeURIComponent(codigo)).then(function (t) {
      m.cuerpo.innerHTML = '';
      m.cuerpo.appendChild(MA.el('div', { class: 'fila' }, [MA.badgePrioridad(t.prioridad), MA.badgeEstado(t.estado), MA.el('span', { class: 'hint', text: ' ' + t.clase + ' · ' + (t.categoria || '') + ' · ' + MA.fechaCorta(t.creado_en) + ' · ' }), MA.textoSla(t.sla, t.estado)]));
      m.cuerpo.appendChild(MA.el('p', { text: t.resumen || '' }));
      m.cuerpo.appendChild(MA.el('pre', { class: 'ficha', text: t.detalle || '' }));
      m.pie.appendChild(MA.el('button', { class: 'btn', type: 'button', text: '📋 Copiar número', onclick: function () { MA.copiar(t.codigo).then(function () { MA.toast('Número copiado'); }); } }));
      m.pie.appendChild(MA.el('button', { class: 'btn primario', type: 'button', text: 'Cerrar', onclick: m.cerrar }));
    }).catch(function (e) { m.cuerpo.textContent = e.message; });
  }

  // ------------------------------------------------------------
  // Arranque
  // ------------------------------------------------------------
  function init() {
    cuerpo = $('chatBody'); input = $('chatInput'); btnEnviar = $('btnEnviar'); chipsEl = $('chips');
    btnAbajo = MA.el('button', { class: 'btn-abajo hidden', type: 'button', text: '↓ Mensajes nuevos', onclick: function () { scrollAbajo(true); } });
    cuerpo.appendChild(btnAbajo);
    MA.initTema($('btnTema'));
    $('btnSalir').addEventListener('click', MA.salir);
    $('btnNueva').addEventListener('click', nueva);
    $('btnExportar').addEventListener('click', exportar);
    $('btnRefrescar').addEventListener('click', function () { cargarTickets(); cargarStats(); MA.toast('Actualizado'); });
    $('fab').addEventListener('click', function () { $('chatPanel').classList.toggle('abierto'); });
    $('btnCerrarChat').addEventListener('click', function () { $('chatPanel').classList.remove('abierto'); });
    cuerpo.addEventListener('scroll', function () { if (cercaDelFondo()) btnAbajo.classList.add('hidden'); });
    document.querySelectorAll('[data-msg]').forEach(function (b) {
      b.addEventListener('click', function () { $('chatPanel').classList.add('abierto'); enviar(b.getAttribute('data-msg'), { etiqueta: b.querySelector('h3').textContent }); });
    });

    $('chatForm').addEventListener('submit', function (e) { e.preventDefault(); var t = input.value; if (!t.trim()) return; input.value = ''; autoajustar(); actualizarContador(); enviar(t); });
    input.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); $('chatForm').requestSubmit ? $('chatForm').requestSubmit() : btnEnviar.click(); } });
    input.addEventListener('input', function () { autoajustar(); actualizarContador(); });
    document.addEventListener('keydown', function (e) {
      var t = e.target && e.target.tagName;
      if (e.key === '/' && t !== 'INPUT' && t !== 'TEXTAREA' && t !== 'SELECT') { e.preventDefault(); $('chatPanel').classList.add('abierto'); input.focus(); }
    });
    window.addEventListener('online', actualizarRed);
    window.addEventListener('offline', actualizarRed);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { cargarTickets(); cargarStats(); } });
    setInterval(function () { if (!document.hidden) cargarTickets(); }, 60000);
    iniciarVoz();

    MA.cargarPerfil().then(function () {
      var max = (MA.perfil.limites && MA.perfil.limites.max_mensaje) || 2000;
      input.maxLength = max + 100;   // deja escribir un poco más para mostrar el contador en rojo en vez de cortar en seco
      actualizarContador(); actualizarRed();
      cargarStats(); cargarTickets();
      return cargarTemas();
    }).then(function () {
      if (!restaurar()) bienvenida();
      input.focus();
    }).catch(function (e) { if (e && e.estado !== 401) MA.toast('No se pudo iniciar: ' + e.message, 'error'); });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
