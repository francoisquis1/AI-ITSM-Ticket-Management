<?php
// ============================================================
// "Razonamiento de la IA" de un ticket (para el analista): qué decidió cada agente, la conversación guardada
// y la línea de tiempo del ticket.
// GET /api/ticket_ia.php?codigo=INC000000000021
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/helpers.php';

usuarioLogueado('analista');
$codigo = strtoupper(trim((string) ($_GET['codigo'] ?? '')));
if (!preg_match('/^(INC|WO)[0-9]{12}$/', $codigo)) responderJson(['error' => 'Código de ticket inválido'], 400);

$out = ['codigo' => $codigo, 'agentes' => [], 'conversacion' => [], 'eventos' => []];
try {
    $st = db()->prepare('SELECT agente, modelo, ok, ms, salida, creado_en FROM agentes_log WHERE ticket_codigo = ? ORDER BY id');
    $st->execute([$codigo]);
    foreach ($st->fetchAll() as $r) {
        $j = json_decode((string) $r['salida'], true);
        $out['agentes'][] = ['agente' => $r['agente'], 'modelo' => $r['modelo'], 'ok' => (bool) $r['ok'], 'ms' => (int) $r['ms'],
                             'salida' => is_array($j) ? $j : (string) $r['salida'], 'creado_en' => $r['creado_en']];
    }
} catch (Throwable $e) { $out['aviso'] = 'La tabla agentes_log no está disponible (ejecuta las migraciones).'; }

$st = db()->prepare('SELECT mensaje_usuario, respuesta_ia, creado_en FROM conversaciones_ia WHERE ticket_codigo = ? ORDER BY id');
$st->execute([$codigo]);
$out['conversacion'] = $st->fetchAll();

try {
    $st = db()->prepare('SELECT tipo, estado_anterior, estado_nuevo, usuario, nota, creado_en FROM ticket_eventos WHERE ticket_codigo = ? ORDER BY id');
    $st->execute([$codigo]);
    $out['eventos'] = $st->fetchAll();
} catch (Throwable $e) {}

responderJson($out);
