// Aplica el tema (claro/oscuro) ANTES de pintar la página para evitar el parpadeo. Se carga en el <head>.
(function () {
  var t = null;
  try { t = localStorage.getItem('mesa_tema'); } catch (e) {}
  if (t !== 'dark' && t !== 'light') t = (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
  document.documentElement.setAttribute('data-tema', t);
})();
