<?php
// ============================================================
// Elimina UN ticket (incidencia INC o requerimiento WO) por su código. Solo ANALISTA.
//
// POST /api/eliminar_ticket.php   { "codigo": "INC000000000021" }
// Responde { ok: true, codigo } o { error }.
// El contador de códigos NO se toca: el número eliminado no se vuelve a usar.
// Queda una línea de auditoría en ticket_eventos (quién lo eliminó y cuándo).
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/seguridad.php';
require_once __DIR__ . '/helpers.php';

$perfil = usuarioLogueado('analista');
exigirPostSeguro();

$d      = json_decode((string) file_get_contents('php://input'), true);
$codigo = strtoupper(trim((string) ($d['codigo'] ?? '')));

if (!preg_match('/^(INC|WO)[0-9]{12}$/', $codigo)) responderJson(['error' => 'Código de ticket inválido'], 400);

$tabla = substr($codigo, 0, 3) === 'INC' ? 'incidencias' : 'requerimientos';

try {
    $stmt = db()->prepare("DELETE FROM {$tabla} WHERE codigo = ?");
    $stmt->execute([$codigo]);
} catch (PDOException $e) {
    // Lo más común: el usuario de la BD no tiene permiso DELETE (ver sql/permiso_delete.sql).
    error_log('eliminar_ticket: ' . $e->getMessage());
    responderJson(['error' => 'No se pudo eliminar el ticket (error de base de datos)'], 500);
}

if ($stmt->rowCount() === 0) responderJson(['error' => 'El ticket no existe o ya fue eliminado'], 404);
registrarEventoTicket($codigo, 'eliminado', null, null, $perfil['codigo'], 'Eliminado por el analista');
responderJson(['ok' => true, 'codigo' => $codigo]);
