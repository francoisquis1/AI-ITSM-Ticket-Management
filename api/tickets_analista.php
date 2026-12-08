<?php
// ============================================================
// Lista de tickets para el ANALISTA (rol "analista"), con la ficha completa en "detalle".
//
// GET /api/tickets_analista.php                 -> últimos en estado Derivado
// GET /api/tickets_analista.php?todos=1         -> de cualquier estado
// GET /api/tickets_analista.php?estado=Resuelto -> de un estado concreto
// GET /api/tickets_analista.php?limite=200      -> cuántos (por defecto 100, máximo 300)
// GET /api/tickets_analista.php?formato=csv     -> descarga CSV (abre en Excel)
// Cada ticket trae: nivel (N2/N3/null), prioridad en texto y SLA (vence / vencido).
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/helpers.php';

usuarioLogueado('analista');   // 401 sin sesión, 403 si no es analista

$limite = max(1, min(300, (int) ($_GET['limite'] ?? 100)));
$estado = (string) ($_GET['estado'] ?? '');
$where = '';
$params = [];
if (in_array($estado, ESTADOS_TICKET, true)) { $where = 'WHERE estado = ?'; $params[] = $estado; }
elseif (!isset($_GET['todos'])) { $where = "WHERE estado = 'Derivado'"; }

$sql = "SELECT * FROM (
          SELECT codigo, 'Incidencia' AS clase, area AS categoria, descripcion AS detalle,
                 estado, prioridad, usuario, origen, creado_en, NULL AS asignado_a
            FROM incidencias
          UNION ALL
          SELECT codigo, 'Requerimiento', categoria, detalle,
                 estado, prioridad, usuario, origen, creado_en, asignado_a
            FROM requerimientos
        ) t
        $where
        ORDER BY creado_en DESC
        LIMIT $limite";
$st = db()->prepare($sql);
$st->execute($params);
$tickets = $st->fetchAll();

$mapaNivel = mapaNivelPorCategoria();
foreach ($tickets as &$t) {
    $t['nivel'] = sugerirNivel((string) $t['categoria'], (string) $t['detalle'], $mapaNivel);
    $t['prioridad'] = prioridadTexto($t['prioridad']);
    $t['sla'] = estadoSla((string) $t['creado_en'], $t['prioridad'], (string) $t['estado']);
}
unset($t);

if (($_GET['formato'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tickets_' . date('Ymd_His') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // BOM: Excel reconoce UTF-8
    fputcsv($out, ['Codigo', 'Clase', 'Categoria', 'Estado', 'Prioridad', 'Nivel', 'Usuario', 'Origen', 'Creado', 'Asignado a', 'SLA vence', 'SLA vencido'], ';');
    // Evita "inyección de fórmulas" en Excel: una celda que empieza con = + - @ se neutraliza.
    $seguro = fn($v) => (is_string($v) && $v !== '' && strpbrk($v[0], '=+-@') !== false) ? "'" . $v : $v;
    foreach ($tickets as $t) {
        fputcsv($out, array_map($seguro, [$t['codigo'], $t['clase'], $t['categoria'], $t['estado'], $t['prioridad'], $t['nivel'] ?? '', $t['usuario'], $t['origen'],
            $t['creado_en'], $t['asignado_a'] ?? '', $t['sla']['vence'], $t['sla']['vencido'] ? 'SI' : 'NO']), ';');
    }
    fclose($out);
    exit;
}

responderJson($tickets);
