<?php
// ============================================================
// "Mis solicitudes": tickets del usuario logueado (solo los suyos).
// GET /api/mis_tickets.php                 -> últimos 30
// GET /api/mis_tickets.php?codigo=INC...   -> el detalle (ficha completa) de uno suyo
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/helpers.php';

$perfil = usuarioLogueado();
$base = "SELECT codigo, 'Incidencia' AS clase, area AS categoria, descripcion AS detalle, estado, prioridad, origen, creado_en FROM incidencias WHERE usuario = ?
         UNION ALL
         SELECT codigo, 'Requerimiento', categoria, detalle, estado, prioridad, origen, creado_en FROM requerimientos WHERE usuario = ?";

$codigo = strtoupper(trim((string) ($_GET['codigo'] ?? '')));
if ($codigo !== '') {
    if (!preg_match('/^(INC|WO)[0-9]{12}$/', $codigo)) responderJson(['error' => 'Código de ticket inválido'], 400);
    $st = db()->prepare("SELECT * FROM ($base) t WHERE codigo = ? LIMIT 1");
    $st->execute([$perfil['codigo'], $perfil['codigo'], $codigo]);
    $t = $st->fetch();
    if (!$t) responderJson(['error' => 'No se encontró ese ticket en tus solicitudes'], 404);
    $t['prioridad'] = prioridadTexto($t['prioridad']);
    $t['sla'] = estadoSla((string) $t['creado_en'], $t['prioridad'], (string) $t['estado']);
    $t['resumen'] = resumenDeFicha((string) $t['detalle']);
    responderJson($t);
}

$st = db()->prepare("SELECT * FROM ($base) t ORDER BY creado_en DESC LIMIT 30");
$st->execute([$perfil['codigo'], $perfil['codigo']]);
$lista = [];
foreach ($st->fetchAll() as $t) {
    $prio = prioridadTexto($t['prioridad']);
    $lista[] = [
        'codigo' => $t['codigo'], 'clase' => $t['clase'], 'categoria' => $t['categoria'], 'estado' => $t['estado'], 'prioridad' => $prio,
        'origen' => $t['origen'], 'creado_en' => $t['creado_en'], 'resumen' => resumenDeFicha((string) $t['detalle']),
        'sla' => estadoSla((string) $t['creado_en'], $prio, (string) $t['estado']),
    ];
}
responderJson($lista);

// Primeras palabras de la "Descripción del Incidente" de la ficha (para la tabla).
function resumenDeFicha(string $detalle): string {
    $d = trim(descripcionDeFicha($detalle));
    $d = trim(preg_replace('/\s+/u', ' ', $d));
    return mb_strlen($d) > 160 ? rtrim(mb_substr($d, 0, 159)) . '…' : $d;
}
