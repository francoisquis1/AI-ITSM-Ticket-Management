<?php
// ============================================================
// Valoración de una respuesta del asistente (pulgar arriba / abajo).
// POST /api/feedback.php { "valor": 1 | -1, "caso": "...", "mensaje": "texto de la respuesta", "comentario": "opcional", "ticket": "INC..." }
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/seguridad.php';
require_once __DIR__ . '/validaciones.php';

$perfil = usuarioLogueado();
exigirPostSeguro();
exigirLimite('fb:' . $perfil['codigo'], 30, 60, 'Estás enviando valoraciones muy rápido.');

$d = json_decode((string) file_get_contents('php://input'), true);
$valor = (int) ($d['valor'] ?? 0);
if (!in_array($valor, [1, -1], true)) responderJson(['error' => 'Valoración inválida'], 400);
$caso = limpiarEntradaTexto((string) ($d['caso'] ?? ''), 80, false);
$tk = strtoupper(trim((string) ($d['ticket'] ?? '')));
if ($tk !== '' && !preg_match('/^(INC|WO)[0-9]{12}$/', $tk)) $tk = '';

try {
    db()->prepare('INSERT INTO feedback (usuario, valor, caso, ticket_codigo, mensaje, comentario) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$perfil['codigo'], $valor, $caso ?: null, $tk ?: null, limpiarEntradaTexto((string) ($d['mensaje'] ?? ''), 400, false) ?: null,
                   limpiarEntradaTexto((string) ($d['comentario'] ?? ''), 500, false) ?: null]);
} catch (Throwable $e) {
    error_log('[mesa_ayuda][feedback] ' . $e->getMessage());
    responderJson(['error' => 'No se pudo guardar tu valoración'], 500);
}
responderJson(['ok' => true]);
