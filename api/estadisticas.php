<?php
// ============================================================
// Números REALES para el panel (reemplazan las cifras de ejemplo).
// GET /api/estadisticas.php
//   mis:     tus tickets (total, abiertos, resueltos, con SLA vencido)
//   mes:     tickets creados por el asistente este mes y cuántos se cerraron sin analista (el usuario lo resolvió con la guía)
//   ayuda:   % de respuestas valoradas como útiles (últimos 30 días)
//   analista (solo rol analista): tickets por estado y con SLA vencido
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/helpers.php';

$perfil = usuarioLogueado();
$pdo = db();
$u = $perfil['codigo'];
$inicioMes = date('Y-m-01 00:00:00');

$uno = function (string $sql, array $p = []) use ($pdo): int {
    try { $st = $pdo->prepare($sql); $st->execute($p); return (int) $st->fetchColumn(); } catch (Throwable $e) { return 0; }
};

// ---- Mis tickets ----
$st = $pdo->prepare("SELECT estado, prioridad, creado_en FROM incidencias WHERE usuario = ? UNION ALL SELECT estado, prioridad, creado_en FROM requerimientos WHERE usuario = ?");
$st->execute([$u, $u]);
$mis = ['total' => 0, 'abiertos' => 0, 'resueltos' => 0, 'vencidos' => 0];
foreach ($st->fetchAll() as $t) {
    $mis['total']++;
    if ($t['estado'] === 'Resuelto') { $mis['resueltos']++; continue; }
    $mis['abiertos']++;
    if (estadoSla((string) $t['creado_en'], prioridadTexto($t['prioridad']), (string) $t['estado'])['vencido']) $mis['vencidos']++;
}

// ---- Del mes (asistente) ----
$creados = $uno("SELECT (SELECT COUNT(*) FROM incidencias WHERE origen = 'Asistente IA' AND creado_en >= ?) + (SELECT COUNT(*) FROM requerimientos WHERE origen = 'Asistente IA' AND creado_en >= ?)", [$inicioMes, $inicioMes]);
$sinAnalista = $uno("SELECT COUNT(*) FROM ticket_eventos WHERE tipo = 'creado' AND estado_nuevo = 'Resuelto' AND creado_en >= ?", [$inicioMes]);
$mes = ['tickets' => $creados, 'sin_analista' => $sinAnalista, 'pct_sin_analista' => $creados > 0 ? (int) round(100 * $sinAnalista / $creados) : null];

// ---- Utilidad de las respuestas ----
$desde = date('Y-m-d H:i:s', time() - 30 * 86400);
$fbTotal = $uno('SELECT COUNT(*) FROM feedback WHERE creado_en >= ?', [$desde]);
$fbUtil  = $uno('SELECT COUNT(*) FROM feedback WHERE valor = 1 AND creado_en >= ?', [$desde]);
$ayuda = ['valoraciones' => $fbTotal, 'pct_util' => $fbTotal > 0 ? (int) round(100 * $fbUtil / $fbTotal) : null];

$out = ['mis' => $mis, 'mes' => $mes, 'ayuda' => $ayuda];

// ---- Solo analista ----
if ($perfil['rol'] === 'analista') {
    $porEstado = array_fill_keys(ESTADOS_TICKET, 0);
    $vencidos = 0;
    try {
        $st = $pdo->query("SELECT estado, prioridad, creado_en FROM incidencias UNION ALL SELECT estado, prioridad, creado_en FROM requerimientos");
        foreach ($st->fetchAll() as $t) {
            if (isset($porEstado[$t['estado']])) $porEstado[$t['estado']]++;
            if (estadoSla((string) $t['creado_en'], prioridadTexto($t['prioridad']), (string) $t['estado'])['vencido']) $vencidos++;
        }
    } catch (Throwable $e) {}
    $out['analista'] = ['por_estado' => $porEstado, 'sla_vencidos' => $vencidos];
}
responderJson($out);
