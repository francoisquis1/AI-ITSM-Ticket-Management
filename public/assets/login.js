// Pantalla de acceso: modo "clave" (usuario + contraseña) o "easyauth" (Microsoft Entra ID).
(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var error = function (m) { var e = $('loginError'); e.textContent = m || ''; e.classList.toggle('hidden', !m); };

  function init() {
    MA.initTema($('btnTema')); $('btnTema').textContent = 'Cambiar tema';
    // ¿Ya hay sesión? Directo al asistente.
    MA.api('/api/sesion.php', { sinRedirigir: true }).then(function () { location.replace('index.html'); }).catch(function () {
      return MA.api('/api/sesion.php?info=1', { sinRedirigir: true }).then(function (i) {
        if (i && i.modo === 'easyauth') { $('formLogin').classList.add('hidden'); $('bloqueEasy').classList.remove('hidden'); }
      }).catch(function () {});
    });

    $('verClave').addEventListener('click', function () {
      var c = $('clave'), ver = c.type === 'password';
      c.type = ver ? 'text' : 'password';
      this.setAttribute('aria-label', ver ? 'Ocultar contraseña' : 'Mostrar contraseña');
    });

    $('formLogin').addEventListener('submit', function (e) {
      e.preventDefault(); error('');
      var u = $('usuario').value.trim(), c = $('clave').value;
      if (!u || !c) { error('Ingresa tu usuario y tu contraseña.'); return; }
      var b = $('btnIngresar'); b.disabled = true; b.textContent = 'Ingresando…';
      MA.api('/api/sesion.php', { cuerpo: { codigo: u, clave: c }, sinRedirigir: true })
        .then(function () { location.replace('index.html'); })
        .catch(function (err) {
          error(err.message || 'No se pudo ingresar. Inténtalo de nuevo.');
          $('clave').value = ''; $('clave').focus();
          b.disabled = false; b.textContent = 'Ingresar';
        });
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
