<?php
// ============================================================
// Seguridad de las peticiones a la API:
//   - cabeceras básicas
//   - exigirMismoOrigen(): una petición POST solo vale si viene de ESTA misma web (anti-CSRF por origen)
//   - exigirCsrf():        además debe traer el token de la sesión (cabecera X-CSRF-Token)
//   - limitarUso():        límite de peticiones por usuario/IP (tabla rate_limit)
//   - bloqueo de login tras varios intentos fallidos
// Todo lo que toca la base de datos "falla abierto": si la tabla aún no existe, la app sigue funcionando
// (y el problema queda en el log), para no dejar a nadie fuera por un error de migración.
// ============================================================

require_once __DIR__ . '/../config.php';

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
}

// ------------------------------------------------------------
// Origen y CSRF
// ------------------------------------------------------------
function hostSinPuerto(string $h): string {
    $h = strtolower(trim($h));
    return preg_replace('/:\d+$/', '', $h);
}

function hostPeticion(): string {
    $h = $_SERVER['HTTP_HOST'] ?? '';
    if (TRUST_PROXY && !empty($_SERVER['HTTP_X_FORWARDED_HOST'])) $h = trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_HOST'])[0]);
    return hostSinPuerto((string) $h);
}

// Los navegadores SIEMPRE envían Origin (o al menos Sec-Fetch-Site) en un POST. Si no coincide con nuestro host,
// otra web está intentando actuar en nombre del usuario.
function exigirMismoOrigen(): void {
    $propio = hostPeticion();
    $origen = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origen !== '' && $origen !== 'null') {
        if (hostSinPuerto((string) parse_url($origen, PHP_URL_HOST)) === $propio) return;
        responderJson(['error' => 'Origen no permitido'], 403);
    }
    $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    if ($ref !== '') {
        if (hostSinPuerto((string) parse_url($ref, PHP_URL_HOST)) === $propio) return;
        responderJson(['error' => 'Origen no permitido'], 403);
    }
    if (in_array(strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')), ['same-origin', 'none'], true)) return;
    responderJson(['error' => 'Origen no permitido'], 403);
}

// Token de la sesión (lo entrega GET /api/sesion.php). Se compara en tiempo constante.
function exigirCsrf(): void {
    $esperado = (string) ($GLOBALS['SESION_CSRF'] ?? '');
    $recibido = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($esperado === '' || $recibido === '' || !hash_equals($esperado, $recibido)) {
        responderJson(['error' => 'Token de seguridad inválido o vencido. Recarga la página e inténtalo de nuevo.', 'csrf' => true], 403);
    }
}

// Todo endpoint que modifica datos: POST + mismo origen + token CSRF (llamar DESPUÉS de usuarioLogueado()).
function exigirPostSeguro(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') responderJson(['error' => 'Método no permitido'], 405, ['Allow' => 'POST']);
    exigirMismoOrigen();
    exigirCsrf();
}

// ------------------------------------------------------------
// Límites de uso (ventana fija)
// ------------------------------------------------------------
// Cuenta una petición en la ventana actual. Devuelve ['ok' => bool, 'contador' => int, 'reintentar' => segundos].
function limitarUso(string $clave, int $max, int $ventanaSeg): array {
    $ahora = time();
    $ventana = intdiv($ahora, $ventanaSeg);
    $reintentar = $ventanaSeg - ($ahora % $ventanaSeg);
    try {
        $pdo = db();
        $pdo->prepare('INSERT INTO rate_limit (clave, ventana, contador) VALUES (?, ?, 1)
                       ON DUPLICATE KEY UPDATE contador = IF(ventana = VALUES(ventana), contador + 1, 1), ventana = VALUES(ventana)')
            ->execute([mb_substr($clave, 0, 160), $ventana]);
        $st = $pdo->prepare('SELECT contador FROM rate_limit WHERE clave = ?');
        $st->execute([mb_substr($clave, 0, 160)]);
        $n = (int) $st->fetchColumn();
        return ['ok' => $n <= $max, 'contador' => $n, 'reintentar' => $reintentar];
    } catch (Throwable $e) {
        error_log('[mesa_ayuda][rate_limit] ' . $e->getMessage());
        return ['ok' => true, 'contador' => 0, 'reintentar' => 0];
    }
}

// Cuenta SIN sumar (para consultar si alguien ya está bloqueado).
function contadorUso(string $clave, int $ventanaSeg): int {
    try {
        $st = db()->prepare('SELECT contador FROM rate_limit WHERE clave = ? AND ventana = ?');
        $st->execute([mb_substr($clave, 0, 160), intdiv(time(), $ventanaSeg)]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

function exigirLimite(string $clave, int $max, int $ventanaSeg, string $mensaje): void {
    $r = limitarUso($clave, $max, $ventanaSeg);
    if (!$r['ok']) responderJson(['error' => $mensaje, 'limite' => true, 'reintentar_en' => $r['reintentar']], 429, ['Retry-After' => (string) $r['reintentar']]);
}

// ------------------------------------------------------------
// Login: bloqueo por intentos fallidos (ventana de 15 min)
// ------------------------------------------------------------
const LOGIN_VENTANA = 900;

function claveLoginUsuario(string $usuario): string { return 'login:u:' . hash('sha256', mb_strtolower($usuario)); }
function claveLoginIp(): string { return 'login:ip:' . ipCliente(); }

// Segundos que faltan para poder reintentar (0 = no está bloqueado).
function loginBloqueadoSegundos(string $usuario): int {
    $bloqueado = contadorUso(claveLoginUsuario($usuario), LOGIN_VENTANA) >= RL_LOGIN_FALLOS_USUARIO
              || contadorUso(claveLoginIp(), LOGIN_VENTANA) >= RL_LOGIN_FALLOS_IP;
    return $bloqueado ? LOGIN_VENTANA - (time() % LOGIN_VENTANA) : 0;
}

function registrarFalloLogin(string $usuario): int {
    limitarUso(claveLoginIp(), PHP_INT_MAX, LOGIN_VENTANA);
    $r = limitarUso(claveLoginUsuario($usuario), PHP_INT_MAX, LOGIN_VENTANA);
    return max(0, RL_LOGIN_FALLOS_USUARIO - $r['contador']);   // intentos que le quedan
}

function limpiarFallosLogin(string $usuario): void {
    try { db()->prepare('DELETE FROM rate_limit WHERE clave = ?')->execute([claveLoginUsuario($usuario)]); } catch (Throwable $e) {}
}
