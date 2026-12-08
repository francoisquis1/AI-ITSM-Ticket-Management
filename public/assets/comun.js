// ============================================================
// Utilidades compartidas por login, chat y panel del analista.
//   MA.api(ruta, {método, cuerpo})  fetch con cookie + token CSRF (renovado solo si caduca) y errores legibles
//   MA.cargarPerfil()               GET /api/sesion.php (redirige al login si no hay sesión)
//   MA.formatear(texto)             **negrita**, *cursiva* y `código` sobre texto ESCAPADO (sin HTML del usuario)
//   MA.toast(msg, tipo)             avisos breves
//   MA.initTema(boton)              alterna modo claro/oscuro
// ============================================================
(function () {
  'use strict';
  var MA = { csrf: '', perfil: null };

  MA.esc = function (s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  };

  // Formato mínimo y seguro: primero se escapa TODO el texto y luego se aplican marcas conocidas.
  MA.formatear = function (t) {
    var h = MA.esc(t);
    h = h.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    h = h.replace(/(^|[\s(¡¿])\*([^*\n]+)\*(?=[\s).,;:!?]|$)/g, '$1<em>$2</em>');
    h = h.replace(/`([^`\n]+)`/g, '<code>$1</code>');
    return h;
  };

  MA.el = function (tag, attrs, hijos) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'class') n.className = attrs[k];
      else if (k === 'text') n.textContent = attrs[k];
      else if (k === 'html') n.innerHTML = attrs[k];   // solo con texto ya escapado (MA.formatear / MA.esc)
      else if (k.slice(0, 2) === 'on') n.addEventListener(k.slice(2), attrs[k]);
      else if (attrs[k] !== false && attrs[k] != null) n.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
    });
    (hijos || []).forEach(function (h) { if (h) n.appendChild(typeof h === 'string' ? document.createTextNode(h) : h); });
    return n;
  };

  MA.toast = function (msg, tipo) {
    var c = document.getElementById('toasts');
    if (!c) { c = MA.el('div', { id: 'toasts', 'aria-live': 'polite' }); document.body.appendChild(c); }
    var t = MA.el('div', { class: 'toast' + (tipo === 'error' ? ' error' : ''), text: msg });
    c.appendChild(t);
    setTimeout(function () { t.remove(); }, tipo === 'error' ? 5000 : 2600);
  };

  MA.irALogin = function () { location.replace('login.html'); };

  // Respuesta de error de la API: Error con .estado, .datos y (si es 429) .reintentar
  function errorApi(res, datos) {
    var e = new Error((datos && datos.error) || ('Error ' + res.status));
    e.estado = res.status; e.datos = datos || {};
    if (res.status === 429) e.reintentar = (datos && datos.reintentar_en) || parseInt(res.headers.get('Retry-After') || '0', 10);
    return e;
  }

  MA.refrescarToken = function () {
    return fetch('/api/sesion.php', { credentials: 'same-origin' }).then(function (r) {
      if (r.status === 401) { MA.irALogin(); throw new Error('Sesión vencida'); }
      return r.json();
    }).then(function (p) { MA.perfil = p; MA.csrf = p.csrf || ''; return p; });
  };

  // opciones: { metodo, cuerpo, sinRedirigir, cabeceras, raw (devuelve la Response) , _reintento }
  MA.api = function (ruta, op) {
    op = op || {};
    var h = Object.assign({}, op.cabeceras || {});
    var init = { method: op.metodo || (op.cuerpo !== undefined ? 'POST' : 'GET'), credentials: 'same-origin', headers: h };
    if (op.cuerpo !== undefined) { h['Content-Type'] = 'application/json'; init.body = JSON.stringify(op.cuerpo); }
    if (init.method !== 'GET' && MA.csrf) h['X-CSRF-Token'] = MA.csrf;
    return fetch(ruta, init).then(function (res) {
      if (op.raw && res.ok) return res;
      return res.text().then(function (txt) {
        var datos = null;
        try { datos = txt ? JSON.parse(txt) : null; } catch (e) { datos = null; }
        if (res.status === 401 && !op.sinRedirigir) { MA.irALogin(); throw errorApi(res, datos); }
        if (res.status === 403 && datos && datos.csrf && !op._reintento) {   // token vencido: se renueva y se reintenta una vez
          return MA.refrescarToken().then(function () { return MA.api(ruta, Object.assign({}, op, { _reintento: true })); });
        }
        if (!res.ok) throw errorApi(res, datos);
        return datos;
      });
    });
  };

  MA.cargarPerfil = function () {
    return MA.api('/api/sesion.php').then(function (p) {
      MA.perfil = p; MA.csrf = p.csrf || '';
      var n = document.getElementById('userName'); if (n) n.textContent = p.nombre;
      var r = document.getElementById('rolTag'); if (r) { r.textContent = p.rol === 'analista' ? 'Analista' : ''; r.classList.toggle('hidden', p.rol !== 'analista'); }
      document.querySelectorAll('[data-solo-analista]').forEach(function (x) { x.classList.toggle('hidden', p.rol !== 'analista'); });
      return p;
    });
  };

  MA.salir = function () {
    return MA.api('/api/sesion.php?accion=salir', { cuerpo: {}, sinRedirigir: true }).catch(function () { return {}; }).then(function (r) {
      try { sessionStorage.removeItem('mesa_chat_v21'); } catch (e) {}
      if (r && r.redirigir) location.replace(r.redirigir); else MA.irALogin();
    });
  };

  MA.initTema = function (btn) {
    if (!btn) return;
    var pintar = function () { var d = document.documentElement.getAttribute('data-tema') === 'dark'; btn.textContent = d ? '☀️' : '🌙'; btn.title = d ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro'; btn.setAttribute('aria-label', btn.title); };
    btn.addEventListener('click', function () {
      var nuevo = document.documentElement.getAttribute('data-tema') === 'dark' ? 'light' : 'dark';
      document.documentElement.setAttribute('data-tema', nuevo);
      try { localStorage.setItem('mesa_tema', nuevo); } catch (e) {}
      pintar();
    });
    pintar();
  };

  // ---- Presentación ----
  MA.fechaCorta = function (iso) {
    if (!iso) return '—';
    var d = new Date(String(iso).replace(' ', 'T'));
    if (isNaN(d)) return iso;
    return d.toLocaleDateString('es-PE', { day: '2-digit', month: 'short' }) + ' ' + d.toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' });
  };
  MA.hora = function (ts) { return new Date(ts || Date.now()).toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' }); };

  var CLASE_ESTADO = { 'Resuelto': 'resuelto', 'En progreso': 'progreso', 'Abierto': 'abierto', 'Derivado': 'derivado', 'Asignado': 'asignado' };
  MA.badgeEstado = function (e) { return MA.el('span', { class: 'badge ' + (CLASE_ESTADO[e] || ''), text: e }); };
  MA.badgePrioridad = function (p) { return MA.el('span', { class: 'badge ' + String(p || '').toLowerCase(), text: p }); };

  // "Vence en 3 h 20 min" / "Vencido hace 2 h" / "—"
  MA.textoSla = function (sla, estado) {
    if (estado === 'Resuelto' || !sla) return MA.el('span', { class: 'sla-ok', text: '—' });
    var m = Math.abs(sla.restante_min || 0), h = Math.floor(m / 60), r = m % 60;
    var t = (h ? h + ' h ' : '') + (r || !h ? r + ' min' : '');
    return sla.vencido ? MA.el('span', { class: 'sla-vencido', text: '⚠ Vencido hace ' + t }) : MA.el('span', { class: 'sla-ok', text: 'Responde en ~' + t });
  };

  MA.copiar = function (texto) {
    if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(texto).then(function () { return true; }, function () { return false; });
    return new Promise(function (ok) {
      var ta = MA.el('textarea', { class: 'sr-only', 'aria-hidden': 'true' }); ta.value = texto; document.body.appendChild(ta); ta.select();
      var r = false; try { r = document.execCommand('copy'); } catch (e) {} ta.remove(); ok(r);
    });
  };

  MA.descargar = function (nombre, texto, tipo) {
    var url = URL.createObjectURL(new Blob([texto], { type: tipo || 'text/plain;charset=utf-8' }));
    var a = MA.el('a', { href: url, download: nombre }); document.body.appendChild(a); a.click(); a.remove();
    setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
  };

  // Modal sencillo: devuelve { cuerpo, pie, cerrar }
  MA.modal = function (titulo) {
    var cerrar = function () { fondo.remove(); document.removeEventListener('keydown', esc); };
    var esc = function (e) { if (e.key === 'Escape') cerrar(); };
    var cuerpo = MA.el('div', { class: 'modal-body' });
    var pie = MA.el('div', { class: 'modal-foot' });
    var fondo = MA.el('div', { class: 'modal-fondo', role: 'dialog', 'aria-modal': 'true', 'aria-label': titulo, onclick: function (e) { if (e.target === fondo) cerrar(); } }, [
      MA.el('div', { class: 'modal' }, [
        MA.el('div', { class: 'modal-head' }, [MA.el('h3', { text: titulo }), MA.el('button', { class: 'cerrar', type: 'button', 'aria-label': 'Cerrar', text: '×', onclick: cerrar })]),
        cuerpo, pie,
      ]),
    ]);
    document.body.appendChild(fondo);
    document.addEventListener('keydown', esc);
    return { cuerpo: cuerpo, pie: pie, cerrar: cerrar };
  };

  window.MA = MA;
})();
