<?php
// ============================================================
// Sesión del usuario.
//   GET  /api/sesion.php?info=1          -> modo de acceso (público; lo usa la pantalla de login)
//   GET  /api/sesion.php                 -> perfil, rol, token CSRF y límites (401 si no hay sesión)
//   POST /api/sesion.php {codigo,clave}  -> inicia sesión (modo "clave")
//   POST /api/sesion.php?accion=salir    -> cierra sesión
// Modo "clave":    el usuario es el nombre escrito; con CLAVE_ANALISTA entra como analista, con CLAVE_USUARIO como usuario.
//                  Hay bloqueo temporal tras varios intentos fallidos (por usuario y por IP).
// Modo "easyauth": el acceso lo resuelve Microsoft Entra ID (App Service Authentication); aquí solo se lee la identidad.
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/seguridad.php';
require_once __DIR__ . '/validaciones.php';

$metodo = $_SERVER['REQUEST_METHOD'];

if ($metodo === 'GET') {
    if (isset($_GET['info'])) responderJson(['modo' => AUTH_MODO, 'entorno' => APP_ENTORNO, 'version' => APP_VERSION]);
    $u = usuarioLogueado();
    responderJson([
        'nombre' => $u['nombre'], 'codigo' => $u['codigo'], 'area' => $u['area'] ?? '', 'sede' => $u['sede'] ?? '', 'modalidad' => $u['modalidad'] ?? '',
        'rol' => $u['rol'], 'csrf' => $GLOBALS['SESION_CSRF'] ?? '', 'modo' => AUTH_MODO,
        'limites' => ['max_mensaje' => MAX_MENSAJE_CHARS], 'sedes' => SEDES_VALIDAS,
    ]);
}

if ($metodo !== 'POST') responderJson(['error' => 'Método no permitido'], 405, ['Allow' => 'GET, POST']);
exigirMismoOrigen();

// ---- Cerrar sesión ----
if (($_GET['accion'] ?? '') === 'salir') {
    if (isset($_COOKIE['MESAAYUDA'])) {
        iniciarSesion();
        $_SESSION = [];
        $p = parametrosCookieSesion();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => $p['samesite']]);
        session_destroy();
    }
    responderJson(['ok' => true, 'redirigir' => AUTH_MODO === 'easyauth' ? '/.auth/logout?post_logout_redirect_uri=/' : null]);
}

// ---- Iniciar sesión ----
if (AUTH_MODO === 'easyauth') responderJson(['error' => 'El acceso se hace con tu cuenta de Microsoft.', 'redirigir' => '/.auth/login/aad'], 400);

$d      = json_decode((string) file_get_contents('php://input'), true);
$nombre = limpiarEntradaTexto((string) ($d['codigo'] ?? ''), 60, false);
$clave  = (string) ($d['clave'] ?? '');

if ($nombre === '' || $clave === '') responderJson(['error' => 'Ingresa tu usuario y tu contraseña.'], 400);
if (!preg_match('/^[\p{L}\p{N} ._\'@\-]{2,60}$/u', $nombre)) responderJson(['error' => 'El usuario solo puede llevar letras, números, espacios y los signos . _ - @'], 400);
if (CLAVE_USUARIO === '' && CLAVE_ANALISTA === '') {
    error_log('[mesa_ayuda] CLAVE_USUARIO / CLAVE_ANALISTA no están configuradas: nadie puede ingresar');
    responderJson(['error' => 'El acceso no está configurado. Contacta al administrador.'], 503);
}

$espera = loginBloqueadoSegundos($nombre);
if ($espera > 0) {
    responderJson(['error' => 'Demasiados intentos fallidos. Vuelve a intentarlo en ' . max(1, (int) ceil($espera / 60)) . ' minuto(s).', 'bloqueado' => true, 'reintentar_en' => $espera], 429, ['Retry-After' => (string) $espera]);
}

$rol = null;
if (CLAVE_ANALISTA !== '' && hash_equals(CLAVE_ANALISTA, $clave))      $rol = 'analista';
elseif (CLAVE_USUARIO !== '' && hash_equals(CLAVE_USUARIO, $clave))    $rol = 'usuario';

if ($rol === null) {
    $quedan = registrarFalloLogin($nombre);
    usleep(400000);   // frena la fuerza bruta
    responderJson(['error' => 'Usuario o contraseña incorrectos.' . ($quedan > 0 && $quedan <= 2 ? " Te quedan $quedan intento(s)." : ''), 'quedan' => $quedan], 401);
}
limpiarFallosLogin($nombre);

iniciarSesion();
session_regenerate_id(true);   // evita fijación de sesión
$_SESSION['usuario'] = [
    'nombre'    => $nombre,
    'codigo'    => mb_strtolower($nombre),
    'correo'    => '',
    'area'      => '',
    'sede'      => SEDE_POR_DEFECTO,
    'modalidad' => 'Presencial',
    'rol'       => $rol,
];
$_SESSION['csrf']   = bin2hex(random_bytes(24));
$_SESSION['ultimo'] = time();
session_write_close();

responderJson(['ok' => true, 'rol' => $rol]);
