<?php
// ============================================================
// Estado de salud (lo usa el "Health check" de Azure App Service y los monitores).
// GET /api/salud.php         -> { estado: ok | degradado | error }  (público, sin datos internos)
// GET /api/salud.php?detalle -> con el detalle (solo si hay sesión de analista)
// HTTP 200 = sirve tráfico; 503 = la base de datos no responde.
// "degradado": funciona, pero falta algo (migraciones sin aplicar, claves de Gemini, claves de acceso).
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/agentes.php';

$det = ['version' => APP_VERSION, 'entorno' => APP_ENTORNO, 'hora' => date('c')];
$estado = 'ok';

try {
    $pdo = conectarDb();
    $pdo->query('SELECT 1');
    $det['db'] = 'ok';
    try { $det['migraciones'] = (int) $pdo->query('SELECT COUNT(*) FROM schema_migraciones')->fetchColumn(); }
    catch (Throwable $e) { $det['migraciones'] = 0; $estado = 'degradado'; }
    try { $pdo->query('SELECT 1 FROM rate_limit LIMIT 1'); $det['tablas_v21'] = 'ok'; } catch (Throwable $e) { $det['tablas_v21'] = 'faltan'; $estado = 'degradado'; }
} catch (Throwable $e) {
    error_log('[mesa_ayuda][salud] ' . $e->getMessage());
    $det['db'] = 'error'; $estado = 'error';
}

$det['gemini_claves'] = count(geminiClaves());
$det['kb_casos'] = count(cargarCasosAccionables());
$det['auth_modo'] = AUTH_MODO;
$det['acceso_configurado'] = AUTH_MODO === 'easyauth' ? envBool('WEBSITE_AUTH_ENABLED', false) : (CLAVE_USUARIO !== '' || CLAVE_ANALISTA !== '');
if ($estado === 'ok' && ($det['gemini_claves'] === 0 || $det['kb_casos'] === 0 || !$det['acceso_configurado'])) $estado = 'degradado';
if (ES_PRODUCCION && AUTH_MODO === 'clave' && CLAVE_ANALISTA !== '' && CLAVE_ANALISTA === CLAVE_USUARIO) { $det['aviso'] = 'CLAVE_ANALISTA es igual a CLAVE_USUARIO'; $estado = $estado === 'ok' ? 'degradado' : $estado; }

$salida = ['estado' => $estado];
if (isset($_GET['detalle'])) {
    $u = perfilActual();
    if ($u !== null && $u['rol'] === 'analista') $salida['detalle'] = $det;
}
responderJson($salida, $estado === 'error' ? 503 : 200);
