// ============================================================
// Panel del analista: lista de tickets con filtros, búsqueda, SLA, cambio de estado, "razonamiento de la IA",
// exportar CSV y actualización automática. Todo el contenido de los tickets se inserta como TEXTO (nunca como HTML).
// ============================================================
(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var TODOS = [];           // tickets traídos del servidor (ya con filtro de estado)
  var abiertos = {};        // códigos con el detalle desplegado: se conservan al actualizar
  var timer = null;
  var PESO = { Alta: 0, Media: 1, Baja: 2 };

  function consulta(extra) {
    var e = $('fEstado').value;
    var q = e === '__todos' ? 'todos=1' : 'estado=' + encodeURIComponent(e);
    return '/api/tickets_analista.php?' + q + '&limite=200' + (extra || '');
  }

  function cargar(silencioso) {
    if (!silencioso) $('lista').innerHTML = '<p class="hint">Cargando…</p>';
    return MA.api(consulta()).then(function (r) { TODOS = r; pintar(); })
      .catch(function (e) { $('lista').innerHTML = ''; $('lista').appendChild(MA.el('p', { class: 'hint', text: 'No se pudieron cargar los tickets: ' + e.message })); });
  }

  function cargarResumen() {
    return MA.api('/api/estadisticas.php').then(function (e) {
      var box = $('resumen'); box.innerHTML = '';
      var a = e.analista; if (!a) return;
      Object.keys(a.por_estado).forEach(function (k) {
        var s = MA.el('div', { class: 'stat' }, [MA.el('b', { text: String(a.por_estado[k]) }), MA.el('span', { text: k })]); box.appendChild(s);
      });
      box.appendChild(MA.el('div', { class: 'stat' + (a.sla_vencidos ? ' alerta' : '') }, [MA.el('b', { text: String(a.sla_vencidos) }), MA.el('span', { text: 'con SLA vencido' })]));
      box.appendChild(MA.el('div', { class: 'stat' }, [MA.el('b', { text: e.mes.pct_sin_analista == null ? '—' : e.mes.pct_sin_analista + '%' }), MA.el('span', { text: 'cerrados sin analista este mes' })]));
    }).catch(function () {});
  }

  function filtrados() {
    var p = $('fPrioridad').value, n = $('fNivel').value, b = $('fBuscar').value.trim().toLowerCase(), v = $('fVencidos').checked;
    var l = TODOS.filter(function (t) {
      if (p && t.prioridad !== p) return false;
      if (n === '__sin' ? t.nivel : (n && t.nivel !== n)) return false;
      if (v && !(t.sla && t.sla.vencido)) return false;
      if (b && (t.codigo + ' ' + t.usuario + ' ' + t.categoria + ' ' + t.detalle).toLowerCase().indexOf(b) < 0) return false;
      return true;
    });
    var o = $('fOrden').value;
    if (o === 'prioridad') l.sort(function (a, c) { return (PESO[a.prioridad] - PESO[c.prioridad]) || (a.creado_en < c.creado_en ? 1 : -1); });
    else if (o === 'sla') l.sort(function (a, c) { return (a.sla.restante_min == null ? 1e9 : a.sla.restante_min) - (c.sla.restante_min == null ? 1e9 : c.sla.restante_min); });
    return l;
  }

  function pintar() {
    var cont = $('lista'), l = filtrados();
    cont.innerHTML = '';
    $('infoLista').textContent = l.length + ' de ' + TODOS.length + ' tickets';
    if (!l.length) { cont.appendChild(MA.el('p', { class: 'hint', text: 'No hay tickets con esos filtros.' })); return; }
    l.forEach(function (t) { cont.appendChild(item(t)); });
  }

  function item(t) {
    var d = MA.el('details', { class: 't-item' + (t.sla && t.sla.vencido ? ' vencido' : '') });
    if (abiertos[t.codigo]) d.open = true;
    d.addEventListener('toggle', function () { if (d.open) abiertos[t.codigo] = true; else delete abiertos[t.codigo]; });
    d.appendChild(MA.el('summary', {}, [
      MA.el('span', { class: 'cod', text: t.codigo }),
      MA.badgePrioridad(t.prioridad), MA.badgeEstado(t.estado),
      t.nivel ? MA.el('span', { class: 'badge nivel', text: t.nivel }) : null,
      MA.el('span', { class: 'cat', text: t.categoria || '—' }),
      MA.textoSla(t.sla, t.estado),
      MA.el('span', { class: 'hint', text: t.usuario + ' · ' + MA.fechaCorta(t.creado_en) }),
    ]));

    var body = MA.el('div', { class: 't-body' });
    var sel = MA.el('select', { 'aria-label': 'Nuevo estado' }, ['Abierto', 'Asignado', 'En progreso', 'Resuelto', 'Derivado'].map(function (e) { var o = MA.el('option', { value: e, text: e }); if (e === t.estado) o.selected = true; return o; }));
    var ia = MA.el('div', { class: 'ia-panel hidden' });
    body.appendChild(MA.el('div', { class: 't-acciones' }, [
      MA.el('label', { class: 'hint', text: 'Estado:' }), sel,
      MA.el('button', { class: 'btn primario', type: 'button', text: 'Guardar estado', onclick: function () { cambiarEstado(t, sel.value, this); } }),
      MA.el('button', { class: 'btn', type: 'button', text: '📋 Copiar ficha', onclick: function () { MA.copiar(t.detalle || '').then(function (ok) { MA.toast(ok ? 'Ficha copiada' : 'No se pudo copiar', ok ? '' : 'error'); }); } }),
      MA.el('button', { class: 'btn', type: 'button', text: '🧠 Razonamiento de la IA', onclick: function () { verIa(t.codigo, ia, this); } }),
      MA.el('span', { class: 'sp' }),
      MA.el('button', { class: 'btn peligro', type: 'button', text: 'Eliminar', onclick: function () { eliminar(t, this); } }),
    ]));
    body.appendChild(MA.el('pre', { class: 'ficha', text: t.detalle || '(sin detalle)' }));
    body.appendChild(ia);
    d.appendChild(body);
    return d;
  }

  function cambiarEstado(t, estado, btn) {
    if (estado === t.estado) { MA.toast('El ticket ya está en ese estado'); return; }
    var nota = estado === 'Resuelto' ? (window.prompt('Nota de cierre (opcional):', '') || '') : '';
    btn.disabled = true;
    MA.api('/api/actualizar_ticket.php', { cuerpo: { codigo: t.codigo, estado: estado, nota: nota } })
      .then(function () { MA.toast(t.codigo + ' → ' + estado); return Promise.all([cargar(true), cargarResumen()]); })
      .catch(function (e) { MA.toast(e.message, 'error'); btn.disabled = false; });
  }

  function eliminar(t, btn) {
    if (!window.confirm('¿Eliminar el ticket ' + t.codigo + '? Esta acción no se puede deshacer.')) return;
    btn.disabled = true;
    MA.api('/api/eliminar_ticket.php', { cuerpo: { codigo: t.codigo } })
      .then(function () { MA.toast(t.codigo + ' eliminado'); delete abiertos[t.codigo]; return Promise.all([cargar(true), cargarResumen()]); })
      .catch(function (e) { MA.toast(e.message, 'error'); btn.disabled = false; });
  }

  // Qué decidió cada agente de IA en este ticket y la línea de tiempo
  function verIa(codigo, panel, btn) {
    if (!panel.classList.contains('hidden')) { panel.classList.add('hidden'); return; }
    panel.classList.remove('hidden'); panel.textContent = 'Cargando…'; btn.disabled = true;
    MA.api('/api/ticket_ia.php?codigo=' + encodeURIComponent(codigo)).then(function (r) {
      panel.innerHTML = '';
      panel.appendChild(MA.el('h4', { text: 'Agentes de IA que participaron' }));
      if (!r.agentes.length) panel.appendChild(MA.el('p', { class: 'hint', text: r.aviso || 'No hay registro de agentes para este ticket (se creó sin IA o antes de activar el registro).' }));
      r.agentes.forEach(function (a) {
        var s = typeof a.salida === 'object' && a.salida ? a.salida : null;
        var det = [];
        if (s) {
          if (s.analisis) det.push('Análisis: ' + s.analisis);
          if (s.causas_descartadas && s.causas_descartadas.length) det.push('Causas descartadas: ' + s.causas_descartadas.join(' · '));
          if (s.causa_probable) det.push('Causa probable (hipótesis): ' + s.causa_probable);
          if (s.siguiente_para_analista) det.push('Sugerencia: ' + s.siguiente_para_analista);
          if (s.problemas && s.problemas.length) det.push('Observaciones del revisor: ' + s.problemas.map(function (p) { return p.tipo + ' (' + p.detalle + ')'; }).join('; '));
          if (s.descripcion) det.push('Descripción redactada: ' + s.descripcion);
        } else det.push(String(a.salida || ''));
        panel.appendChild(MA.el('div', { class: 'ia-agente' }, [
          MA.el('div', {}, [MA.el('span', { class: 'nom', text: a.agente }), MA.el('span', { class: a.ok ? 'ok' : 'mal', text: a.ok ? ' ✔' : ' ✘' }), MA.el('span', { class: 'hint', text: '  ' + (a.modelo || '') + ' · ' + a.ms + ' ms' })]),
          MA.el('div', { class: 'hint', text: det.join('\n'), }),
        ]));
      });
      if (r.eventos.length) {
        panel.appendChild(MA.el('h4', { text: 'Línea de tiempo' }));
        panel.appendChild(MA.el('ul', { class: 'linea-tiempo' }, r.eventos.map(function (e) {
          var t = e.tipo === 'creado' ? 'Creado (' + e.estado_nuevo + ')' : e.tipo === 'estado' ? e.estado_anterior + ' → ' + e.estado_nuevo : e.tipo;
          return MA.el('li', { text: MA.fechaCorta(e.creado_en) + ' · ' + t + (e.usuario ? ' · ' + e.usuario : '') + (e.nota ? ' · “' + e.nota + '”' : '') });
        })));
      }
    }).catch(function (e) { panel.textContent = e.message; }).then(function () { btn.disabled = false; });
  }

  function programarAuto() {
    clearInterval(timer);
    if ($('fAuto').checked) timer = setInterval(function () { if (!document.hidden) { cargar(true); cargarResumen(); } }, 30000);
  }

  function init() {
    MA.initTema($('btnTema'));
    $('btnSalir').addEventListener('click', MA.salir);
    ['fPrioridad', 'fNivel', 'fOrden', 'fVencidos'].forEach(function (id) { $(id).addEventListener('change', pintar); });
    $('fBuscar').addEventListener('input', pintar);
    $('fEstado').addEventListener('change', function () { cargar(); });
    $('btnActualizar').addEventListener('click', function () { cargar(); cargarResumen(); });
    $('btnCsv').addEventListener('click', function () { location.href = consulta('&formato=csv'); });
    $('fAuto').addEventListener('change', programarAuto);
    MA.cargarPerfil().then(function (p) {
      if (p.rol !== 'analista') { document.querySelector('main').innerHTML = ''; document.querySelector('main').appendChild(MA.el('p', { class: 'hint', text: 'Esta página es solo para analistas.' })); return; }
      cargar(); cargarResumen(); programarAuto();
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
