<?php
// ============================================================
// Cambia el estado de un ticket. Solo ANALISTA.
// POST /api/actualizar_ticket.php  { "codigo": "INC000000000021", "estado": "En progreso", "nota": "opcional" }
// Responde { ok, codigo, estado_anterior, estado }. Queda registrado en ticket_eventos.
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/seguridad.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/validaciones.php';

$perfil = usuarioLogueado('analista');
exigirPostSeguro();

$d      = json_decode((string) file_get_contents('php://input'), true);
$codigo = strtoupper(trim((string) ($d['codigo'] ?? '')));
$estado = (string) ($d['estado'] ?? '');
$nota   = limpiarEntradaTexto((string) ($d['nota'] ?? ''), 400, false);

if (!preg_match('/^(INC|WO)[0-9]{12}$/', $codigo)) responderJson(['error' => 'Código de ticket inválido'], 400);
if (!in_array($estado, ESTADOS_TICKET, true)) responderJson(['error' => 'Estado inválido. Usa: ' . implode(', ', ESTADOS_TICKET)], 400);

$tabla = substr($codigo, 0, 3) === 'INC' ? 'incidencias' : 'requerimientos';
$st = db()->prepare("SELECT estado FROM {$tabla} WHERE codigo = ?");
$st->execute([$codigo]);
$anterior = $st->fetchColumn();
if ($anterior === false) responderJson(['error' => 'El ticket no existe'], 404);
if ($anterior === $estado) responderJson(['ok' => true, 'codigo' => $codigo, 'estado_anterior' => $anterior, 'estado' => $estado, 'sin_cambios' => true]);

db()->prepare("UPDATE {$tabla} SET estado = ? WHERE codigo = ?")->execute([$estado, $codigo]);
registrarEventoTicket($codigo, 'estado', (string) $anterior, $estado, $perfil['codigo'], $nota !== '' ? $nota : null);
responderJson(['ok' => true, 'codigo' => $codigo, 'estado_anterior' => $anterior, 'estado' => $estado]);
