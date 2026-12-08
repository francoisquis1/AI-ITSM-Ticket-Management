<?php
// ============================================================
// Temas frecuentes para los botones de inicio del chat. Salen de la base de conocimiento (un tema por caso),
// así que al agregar un caso nuevo aparece solo.
// GET /api/temas.php -> { temas: [{ id, titulo, nivel, area, mensaje }] }
// El "mensaje" es lo que se envía al asistente al tocar el botón. Puedes fijarlo con el campo opcional
// TEMA_EJEMPLO del caso; si no, se arma con sus primeras etiquetas.
// ============================================================

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/ui.php';

usuarioLogueado();
$temas = [];
foreach (cargarCasosAccionables() as $id => $caso) {
    $ej = trim((string) ($caso['TEMA_EJEMPLO'] ?? ''));
    if ($ej === '') {
        $et = array_values(array_filter(array_map('trim', explode('/', (string) ($caso['ETIQUETAS'] ?? '')))));
        $ej = implode(' ', array_slice($et, 0, 2));
    }
    if ($ej === '') $ej = tituloCaso($caso);
    $temas[] = ['id' => $id, 'titulo' => tituloCaso($caso), 'nivel' => $caso['NIVEL_SOPORTE'] ?? null, 'area' => areaLegible($caso),
                'mensaje' => mb_strtoupper(mb_substr($ej, 0, 1)) . mb_substr($ej, 1)];
}
responderJson(['temas' => $temas]);
