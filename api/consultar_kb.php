<?php
// ============================================================
// Asistente de la mesa de ayuda (pipeline de agentes de Gemini + base de conocimiento).
//
// El front envía el mensaje, el historial reciente, el caso activo y el borrador del ticket (y, opcionalmente,
// el formulario de datos). Cada mensaje pasa por AGENTES con una sola responsabilidad (ver agentes.php):
//   ENTENDER:  triage (¿TI? ¿urgente?) + matcher (¿qué caso?) + extractor (datos)   [en paralelo]
//   RESPONDER: conversador (solo redacta el mensaje)
//   TICKET:    descartes -> redactor -> revisor
// La IA propone; el SERVIDOR decide (valida, verifica, pide confirmación y crea el ticket).
//
// POST JSON: { "mensaje": "...", "historial": [{"rol":"user|bot","texto":"..."}],
//              "caso_activo": "caso_1_...@paso3", "borrador": {...}, "formulario": {campo: valor} }
// Cabeceras: X-CSRF-Token (el que entrega GET /api/sesion.php) y Origin del mismo sitio.
//
// Responde NDJSON (un JSON por línea): eventos "estado"/"latido" mientras trabaja y un evento "fin" con el
// resultado, incluido el objeto "ui" (etapa, chips, progreso del guion, formulario, confirmación, ticket).
// Solo se deriva una incidencia genérica a N1 si NINGÚN agente responde.
// ============================================================

set_time_limit(400);   // varios agentes en cadena + reintentos + margen

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/seguridad.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/agentes.php';
require_once __DIR__ . '/validaciones.php';
require_once __DIR__ . '/ui.php';

// ------------------------------------------------------------
// 0) Seguridad y validación de la entrada (antes de gastar una sola llamada de IA)
// ------------------------------------------------------------
$perfil = usuarioLogueado();
exigirPostSeguro();   // POST + mismo origen + token CSRF

$datos = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($datos)) responderJson(['error' => 'Solicitud inválida'], 400);

$formulario = is_array($datos['formulario'] ?? null) ? $datos['formulario'] : null;
if ($formulario !== null && trim((string) ($datos['mensaje'] ?? '')) === '') $datos['mensaje'] = 'Envié los datos del formulario.';
$vm = validarMensajeEntrada($datos['mensaje'] ?? '');
if (!$vm['ok']) responderJson(['error' => $vm['error'], 'validacion' => true], 400);
$mensajeUsuario = $vm['texto'];
if ($vm['sospechoso']) error_log('[mesa_ayuda][seguridad] mensaje con posible intento de manipular al modelo (usuario ' . $perfil['codigo'] . ')');

exigirLimite('msg:min:' . $perfil['codigo'], RL_MENSAJES_POR_MIN, 60, 'Estás enviando mensajes muy rápido. Espera unos segundos e inténtalo de nuevo.');
exigirLimite('msg:dia:' . $perfil['codigo'], RL_MENSAJES_POR_DIA, 86400, 'Alcanzaste el límite diario de mensajes del asistente. Inténtalo mañana o contacta a un analista.');
db();   // conecta ya: si la BD falla, se responde antes de empezar el streaming

// Estado que envía el front (se valida/limpia: nunca se confía a ciegas)
// caso_activo: "caso_x@libre" (charlando sobre un caso), "caso_x@datos" (pidiendo datos), "caso_x@confirmar" (resumen
// pendiente de confirmar), "caso_x@pasoN" (guion), "__libre__" (charlando sin caso), "__derivar__" (datos de un ticket
// genérico) o "__confirmar__" (resumen pendiente de un ticket genérico).
$casoActivoIn = is_string($datos['caso_activo'] ?? null) ? $datos['caso_activo'] : '';
if (!preg_match('/^(__(libre|derivar|confirmar)__|[A-Za-z0-9_\-]{1,80}(@(libre|datos|confirmar|pruebas|paso\d{1,2}r?))?)$/', $casoActivoIn)) $casoActivoIn = '';
[$casoActivoPrevio, $etapaPrevia] = array_pad(explode('@', $casoActivoIn, 2), 2, null);
if ($casoActivoPrevio === '') $casoActivoPrevio = null;
if ($etapaPrevia === 'pruebas') $etapaPrevia = 'libre';   // compatibilidad con la versión anterior
if (!in_array($etapaPrevia, ['libre', 'datos', 'confirmar'], true) && !preg_match('/^paso\d+r?$/', (string) $etapaPrevia)) $etapaPrevia = null;
$borradorPrevio = limpiarBorrador($datos['borrador'] ?? []);

// Historial reciente (saneado) + el mensaje actual como último turno
$turnos = [];
foreach (array_slice(is_array($datos['historial'] ?? null) ? $datos['historial'] : [], -6) as $h) {
    if (!is_array($h) || !in_array($h['rol'] ?? '', ['user', 'bot'], true) || !is_string($h['texto'] ?? null)) continue;
    $t = limpiarEntradaTexto($h['texto'], 1500);
    if ($t !== '') $turnos[] = ['rol' => $h['rol'], 'texto' => $t];
}
$turnos[] = ['rol' => 'user', 'texto' => $mensajeUsuario];

// Primer mensaje del usuario en la conversación (descripción de respaldo del ticket)
$primerMensaje = $mensajeUsuario;
foreach ($turnos as $h) {
    if ($h['rol'] === 'user' && trim($h['texto']) !== '') { $primerMensaje = $h['texto']; break; }
}

$casosAccionables = cargarCasosAccionables();
$verDebug = MOSTRAR_DEBUG || ($perfil['rol'] ?? '') === 'analista';

// ------------------------------------------------------------
// 1) GUION PASO A PASO (casos con MODO: PASO_A_PASO). Si el caso activo va en "@pasoN", el SERVIDOR sigue el
//    guion sin llamar a la IA: valida el sí/no, avanza, repite o termina. Cada respuesta se ANOTA en la traza
//    (qué pasos probó y cuáles no pudo): con eso el ticket sabe exactamente qué quedó descartado.
//    Si termina (resuelto / ticket), el flujo normal sigue en la etapa "datos".
// ------------------------------------------------------------
$esPaso = preg_match('/^paso(\d+)r?$/', (string) $etapaPrevia, $mLibre) && isset($casosAccionables[$casoActivoPrevio]);
$enFormulario = in_array($etapaPrevia, ['datos', 'confirmar'], true) || in_array($casoActivoPrevio, ['__derivar__', '__confirmar__'], true);
$consultaEnFlujo = false;
if (($esPaso || $enFormulario) && $formulario === null && pareceConsulta($mensajeUsuario)) {
    $tr = llamarAgente('triage', promptTriage() . "\n" . AGENTES_REGLA_DATOS,
        "CASO ACTIVO: " . $casoActivoPrevio . "\n\n" . transcripcionConversacion($turnos), ['temperature' => 0.1]);
    $consultaEnFlujo = $tr['ok'] && in_array(normalizarTriage($tr['json'])['intencion'], ['consulta_libre', 'no_ti', 'seguimiento', 'saludo'], true);
}

$guionRespuesta = null;   // si no es null, se responde con esto y NO se llama a la IA
$prefijoGuion   = '';     // texto que antecede a la petición de datos cuando el guion termina
if (!$consultaEnFlujo && $etapaPrevia !== null && preg_match('/^paso(\d+)(r?)$/', $etapaPrevia, $mpaso)) {
    $casoG = $casosAccionables[$casoActivoPrevio] ?? null;
    if ($casoG === null) {
        $casoActivoPrevio = null; $etapaPrevia = null;   // el caso ya no existe en la base de conocimiento
    } elseif (!esPasoAPaso($casoG)) {
        $etapaPrevia = 'libre';                           // el caso dejó de ser paso a paso: sigue como guiado normal
    } else {
        $nPaso = (int) $mpaso[1];
        $borradorPrevio = registrarTrazaGuion($borradorPrevio, $nPaso, count(pasosDeCaso($casoG)), $mensajeUsuario);
        $r = resolverPasoGuion($casoG, $nPaso, $mpaso[2] === 'r', $mensajeUsuario);
        if ($r['tipo'] === 'responder') {
            $msg = $r['mensaje'];
            // Confirma el avance antes del siguiente paso ("✅ Paso 2 completado.")
            if (preg_match('/^paso(\d+)$/', $r['etapa'], $m2) && (int) $m2[1] === $nPaso + 1) $msg = "✅ **Paso $nPaso completado.**\n\n" . $msg;
            $guionRespuesta = ['mensaje' => $msg, 'caso' => $casoActivoPrevio . '@' . $r['etapa'], 'reiniciar' => false, 'etapaCaso' => $r['etapa']];
        } elseif ($r['tipo'] === 'cancelar') {
            $guionRespuesta = ['mensaje' => $r['mensaje'], 'caso' => null, 'reiniciar' => true, 'etapaCaso' => null];
        } else {   // 'resuelto' o 'ticket': el guion terminó
            $etapaPrevia = 'datos';
            $prefijoGuion = $r['prefijo'];
            $borradorPrevio['nota_guion'] = mb_substr((string) $r['nota'], 0, 500);
            if ($r['tipo'] === 'resuelto') $borradorPrevio['resuelto'] = 'SI';
            if (trim((string) ($borradorPrevio['descripcion'] ?? '')) === '') {
                $borradorPrevio['descripcion'] = 'usuario reporta: ' . mb_substr(trim(preg_replace('/\s+/u', ' ', $primerMensaje)), 0, 500);
            }
        }
    }
}

$enCursoPrevio     = $etapaPrevia !== null && isset($casosAccionables[$casoActivoPrevio]);
$enLibrePrevio     = ($enCursoPrevio && $etapaPrevia === 'libre') || $casoActivoPrevio === '__libre__';
$enConfirmarPrevio = ($enCursoPrevio && $etapaPrevia === 'confirmar') || $casoActivoPrevio === '__confirmar__';
$enDatosPrevio     = ($enCursoPrevio && $etapaPrevia === 'datos') || $casoActivoPrevio === '__derivar__' || $enConfirmarPrevio;

// ------------------------------------------------------------
// 2) Salida en streaming (NDJSON) para la barra de progreso del front
// ------------------------------------------------------------
@ini_set('zlib.output_compression', '0');
@ini_set('output_buffering', '0');
if (function_exists('apache_setenv')) { @apache_setenv('no-gzip', '1'); }
while (ob_get_level() > 0) { ob_end_flush(); }
header('Content-Type: application/x-ndjson; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no');   // evita que nginx/proxies acumulen la respuesta
ob_implicit_flush(true);
$GLOBALS['AGENTES_STREAM'] = true;   // a partir de aquí los agentes avisan su etapa al front

// Relleno inicial para que Apache/proxies empiecen a enviar de inmediato.
echo str_repeat(' ', 4096) . "\n";
@ob_flush(); flush();

// Responde una pregunta libre y deja la conversación exactamente donde estaba (caso, paso, datos).
$contestarLibre = function (string $texto) use ($casoActivoIn, $casoActivoPrevio, $etapaPrevia, $borradorPrevio, $casosAccionables, $perfil, $mensajeUsuario): void {
    $caso = $casosAccionables[$casoActivoPrevio] ?? [];
    $borrador = $borradorPrevio;
    $borrador['n_libres'] = (string) ((int) ($borrador['n_libres'] ?? 0) + 1);
    $etapa = 'conversando'; $extra = [];
    if (preg_match('/^paso(\d+)r?$/', (string) $etapaPrevia, $m) && $caso) {
        $etapa = 'guion';
        $texto .= "\n\n_Seguimos en el paso {$m[1]}: cuando quieras, respóndeme **sí** o **no**._";
    } elseif ($etapaPrevia === 'datos' || $casoActivoPrevio === '__derivar__') {
        $etapa = 'datos'; $extra = ['faltan' => datosFaltantes($caso, $borrador)];
        $texto .= "\n\n_Tu ticket sigue pendiente: completa los datos cuando quieras._";
    } elseif ($etapaPrevia === 'confirmar' || $casoActivoPrevio === '__confirmar__') {
        $etapa = 'confirmar';
        $texto .= "\n\n_Tu ticket sigue pendiente: escribe **confirmo** para crearlo._";
    }
    db()->prepare('INSERT INTO conversaciones_ia (ticket_codigo, mensaje_usuario, respuesta_ia, encontrado_en_kb, derivado_n1) VALUES (?, ?, ?, ?, ?)')
        ->execute([null, $mensajeUsuario, $texto, 0, 0]);
    guardarTrazasAgentes(null, (string) ($perfil['codigo'] ?? ''));
    $ui = construirUi($extra + ['etapa' => $etapa, 'casoId' => $caso ? $casoActivoPrevio : null, 'caso' => $caso,
        'etapaCaso' => $etapaPrevia, 'borrador' => $borrador, 'perfil' => $perfil]);
    emitir(['evento' => 'fin', 'ok' => true, 'respuesta' => $texto, 'ticket' => null, 'modelo' => null, 'cambio_modelo' => false,
        'clave_usada' => null, 'caso' => $casoActivoIn !== '' ? $casoActivoIn : null, 'borrador' => (object) $borrador,
        'creado' => null, 'reiniciar' => false, 'imagen' => null, 'ui' => $ui, 'debug' => null]);
    exit;
};
if ($consultaEnFlujo) {
    $libre = responderLibre($turnos, $perfil, isset($casosAccionables[$casoActivoPrevio]) ? referenciaCaso($casosAccionables[$casoActivoPrevio]) : '');
    $contestarLibre($libre ?? 'No pude responder eso ahora mismo. Inténtalo otra vez en un momento.');
}

// Guion paso a paso: responde el servidor, sin IA (no hay llamadas a Gemini ni cambio de modelo).
if ($guionRespuesta !== null) {
    db()->prepare(
        'INSERT INTO conversaciones_ia (ticket_codigo, mensaje_usuario, respuesta_ia, encontrado_en_kb, derivado_n1)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([null, $mensajeUsuario, $guionRespuesta['mensaje'], 1, 0]);
    $uiG = construirUi([
        'etapa' => $guionRespuesta['reiniciar'] ? 'cancelado' : 'guion', 'casoId' => $casoActivoPrevio, 'caso' => $casoG ?? [],
        'etapaCaso' => $guionRespuesta['etapaCaso'], 'borrador' => $borradorPrevio, 'perfil' => $perfil,
    ]);
    emitir([
        'evento'        => 'fin',
        'ok'            => true,
        'respuesta'     => $guionRespuesta['mensaje'],
        'ticket'        => null,
        'modelo'        => null,
        'cambio_modelo' => false,
        'clave_usada'   => null,
        'caso'          => $guionRespuesta['caso'],
        'borrador'      => $guionRespuesta['reiniciar'] ? new stdClass : (object) $borradorPrevio,
        'creado'        => null,
        'reiniciar'     => $guionRespuesta['reiniciar'],
        'imagen'        => null,
        'ui'            => $uiG,
        'debug'         => $verDebug ? ['guion' => true, 'caso_activo_in' => $casoActivoPrevio, 'borrador' => (object) $borradorPrevio] : null,
    ]);
    exit;
}

// ------------------------------------------------------------
// 3) ENTENDER: triage + matcher + extractor (agentes independientes, en paralelo)
//    No se llama a ningún agente cuando:
//     - el usuario solo contesta sí/no a un caso guiado ya activo (se interpreta sin IA),
//     - el guion acaba de terminar (el mensaje era la última respuesta sí/no, no trae datos),
//     - el usuario envió el formulario (ya viene estructurado: se valida en el servidor), o
//     - ante el resumen solo dice "confirmo", "corregir" o "cancelar".
// ------------------------------------------------------------
$casoPrevio = $enCursoPrevio ? $casosAccionables[$casoActivoPrevio] : null;
$intencionConf = $enConfirmarPrevio && $formulario === null ? intencionConfirmacion($mensajeUsuario) : null;
$confirmado    = $intencionConf === 'confirmar';
$cortaSiNo  = $enCursoPrevio && $etapaPrevia === 'libre' && ($casoPrevio['ACCION'] ?? '') === 'GUIAR_Y_ESCALAR'
    && mb_strlen($mensajeUsuario) <= 40 && interpretarSiNo($mensajeUsuario) !== null;
$omitirIA   = $cortaSiNo || $prefijoGuion !== '' || ($formulario !== null && $enDatosPrevio)
    || in_array($intencionConf, ['confirmar', 'corregir', 'cancelar'], true);

// Datos enviados desde el formulario: se validan aquí (las mismas reglas que el chat).
$valoresForm = []; $erroresForm = [];
if ($formulario !== null) {
    if (!$enDatosPrevio) responderJson(['error' => 'Ya no hay una solicitud de datos abierta. Escribe tu consulta de nuevo.', 'validacion' => true], 409);
    [$valoresForm, $erroresForm] = validarFormulario($formulario, $perfil);
}

emitir(['evento' => 'estado', 'fase' => 'procesando', 'intento' => 1, 'max' => GEMINI_MAX_INTENTOS]);

$an = analizarMensaje([
    'perfil'     => $perfil,
    'turnos'     => $turnos,
    'casos'      => $casosAccionables,
    'casoActivo' => $enCursoPrevio ? $casoActivoPrevio : null,
    'enDatos'    => $enDatosPrevio,
    'omitirIA'   => $omitirIA,
    'borrador'   => $borradorPrevio,
]);

$intencion = $an['triage']['intencion'] ?? '';
if (!$enDatosPrevio && (in_array($intencion, ['consulta_libre', 'no_ti'], true) || ($intencion === 'saludo' && $casoActivoPrevio === null))) {
    $libre = responderLibre($turnos, $perfil);
    if ($libre !== null) $contestarLibre($libre);
}

$errorGemini  = mb_substr(implode(' | ', $an['errores']), 0, 1200);
$fallaTecnica = $an['falla_tecnica'];
// Plan B (ticket N1 genérico) solo si NO respondió ningún agente y NO había una conversación en curso: si la había, el flujo sigue sin IA.
$planB = $fallaTecnica && !($enCursoPrevio || $enLibrePrevio || $enDatosPrevio);
$ctxConversador = ['personalidad' => cargarPersonalidad(), 'perfil' => $perfil, 'turnos' => $turnos];

// ------------------------------------------------------------
// 4) Conversación libre + ticket SIEMPRE
//  - Cada agente hace lo suyo (ver agentes.php) y el conversador redacta lo que se le dice al usuario.
//  - El SERVIDOR garantiza el ticket: cuando ya se entendió el problema, el usuario ya probó los pasos, el caso
//    es de ticket directo, o se llega a MAX_TURNOS_LIBRES mensajes, pide los datos, muestra un resumen para
//    confirmar y crea el ticket (del caso si lo hay; si no, genérico a N1).
// ------------------------------------------------------------
$codigoN1  = null;   // incidencia derivada a N1 (solo si falló la IA y no había flujo en curso)
$creado    = null;   // ticket creado por el asistente: ['codigo','nuevo']
$imagen    = null;
$casoUsado = null;
$reiniciar = false;
$borrador  = $borradorPrevio;
$casoId = null; $caso = []; $esTI = null; $cerrar = null; $resuelto = false; $listoIA = false; $paquete = null;
$respuestaTexto = '';
$uiParams = ['etapa' => 'conversando', 'casoId' => null, 'caso' => [], 'etapaCaso' => null, 'faltan' => [], 'errores' => [], 'calidad' => null, 'prioridad' => null, 'ticket' => null];
$abrirFormulario = false;

if ($planB) {
    // Plan B: sin IA no se puede conversar, pero el ticket sale igual con la ficha completa.
    $fichaN1 = armarFichaTicket($perfil, [
        'usuario_afectado' => $perfil['nombre'],
        'codigo_afectado'  => $perfil['codigo'],
        'descripcion'      => 'usuario reporta: ' . mb_substr(trim(preg_replace('/\s+/u', ' ', $mensajeUsuario)), 0, 1000),
    ]);
    $codigoN1 = crearIncidencia('Sin clasificar - revisar N1', $fichaN1, 3, $perfil['codigo']);
    $respuestaTexto = 'No pude conectarme con el asistente en este momento. '
        . "Generé el ticket **$codigoN1** y lo derivé a un analista N1, adjuntando tu consulta. "
        . 'Te contactarán en cuanto lo revisen; puedes seguirlo en **Mis solicitudes**.'
        . (MOSTRAR_DEBUG ? "\n\n[Detalle técnico: $errorGemini]" : '');
    error_log('[mesa_ayuda][gemini] ' . $errorGemini);
    $uiParams['etapa'] = 'creado';
    $uiParams['ticket'] = ['codigo' => $codigoN1, 'clase' => 'Incidencia', 'prioridad' => 'Baja', 'estado' => 'Derivado', 'area' => 'Soporte N1', 'nivel' => null,
                           'sla' => slaTexto('Baja'), 'resuelto' => false, 'nuevo' => true, 'calidad' => null, 'derivado_por_falla' => true];
} else {
    $sinIA   = $fallaTecnica;
    $casoIA  = $an['caso_id'];
    $esTIIA  = $an['es_ti'];
    $listoIA = $an['listo'];
    if ($sinIA) error_log('[mesa_ayuda][gemini] ' . $errorGemini);

    // Lo nuevo manda, sin perder lo reunido. Sin IA, se rescatan los datos básicos con expresiones regulares.
    $borrador = $sinIA ? array_merge(extraerDatosBasicos($mensajeUsuario), $borradorPrevio) : array_merge($borradorPrevio, $an['nuevo']);
    if ($valoresForm) $borrador = array_merge($borrador, $valoresForm);   // el formulario manda sobre lo anterior
    if ($an['urgencia'] !== null) $borrador['urgencia'] = mayorUrgencia($borradorPrevio['urgencia'] ?? null, $an['urgencia']);
    if (!$sinIA && !$enDatosPrevio && $an['descartados'] !== '') $borrador['casos_descartados'] = $an['descartados'];

    // Respuesta corta (sí/no) a un caso guiado ya activo: "sí" = se resolvió, "no" = ya probó lo indicado.
    if ($cortaSiNo && !$enDatosPrevio) {
        $sn = interpretarSiNo($mensajeUsuario);
        if ($sn === true) $borrador['resuelto'] = 'SI'; elseif ($sn === false) $listoIA = true;
    }

    if ($enDatosPrevio && $formulario === null) $borrador = array_merge(extraerDatosBasicos($mensajeUsuario), $borrador);   // respaldo si la IA no extrajo los datos
    // "yo" al pedir el afectado = el solicitante (también sin IA)
    if ($enDatosPrevio && $formulario === null && empty($borrador['usuario_afectado']) && preg_match('/^\s*(1\s*[.)\-:]?\s*)?yo\b/u', normalizarTexto($mensajeUsuario))) {
        $borrador['usuario_afectado'] = $perfil['nombre'];
    }
    // Detalle que el usuario agrega al ver el resumen (texto libre que no era un dato concreto)
    if ($enConfirmarPrevio && $intencionConf === 'otro' && !$an['nuevo'] && mb_strlen($mensajeUsuario) >= 8) {
        $prev = trim((string) ($borrador['detalle_adicional'] ?? ''));
        $borrador['detalle_adicional'] = mb_substr(($prev !== '' ? $prev . ' | ' : '') . $mensajeUsuario, 0, 500);
    }
    // Validación + normalización de TODOS los datos (celular, correo, IP, hostname, sede...). Lo inválido se quita y se vuelve a pedir.
    [$borrador, $invalidosBorrador] = normalizarBorrador($borrador, $perfil);
    $datosInvalidos = $enDatosPrevio ? array_merge($invalidosBorrador, $erroresForm) : [];

    // --- ¿Qué caso aplica? ---
    $casoId = ($casoIA !== null && isset($casosAccionables[$casoIA])) ? $casoIA : null;
    if ($enCursoPrevio) {
        if (in_array($etapaPrevia, ['datos', 'confirmar'], true)) {
            // Pidiendo datos: manda el caso en curso, salvo que el usuario diga claramente que NO es la imagen del caso.
            $rechazaImagen = $etapaPrevia === 'datos' && $prefijoGuion === '' && imagenPideConfirmacion($casosAccionables[$casoActivoPrevio]) && !$sinIA && $casoId === null
                && preg_match('/^\s*(1\s*[.)\-:]?\s*)?no\b|\bno (es|son|se parece|se ve)\b|\b(diferente|distint[oa]|otra cosa|otro (problema|error|mensaje))\b/u', normalizarTexto($mensajeUsuario));
            $casoId = $rechazaImagen ? null : $casoActivoPrevio;
        } else {
            // Charlando: el matcher puede cambiar de caso. Si está preguntando para aclarar, no se fuerza el anterior.
            $casoId = $casoId ?? ($an['aclarar'] ? null : $casoActivoPrevio);
        }
    } elseif ($casoId === null && $an['matcher'] === null && ($casoActivoPrevio === null || $casoActivoPrevio === '__libre__')) {
        // Respaldo (solo si el matcher NO respondió): se busca por PALABRAS_APP + PALABRAS_FALLA del .txt, con el mensaje
        // actual y, si no basta, con TODO lo que el usuario ha escrito.
        $casoId = casoGuiadoPorPalabras($casosAccionables, $mensajeUsuario);
        if ($casoId === null) {
            $todoUsuario = '';
            foreach ($turnos as $h) if ($h['rol'] === 'user') $todoUsuario .= ' ' . $h['texto'];
            $casoId = casoGuiadoPorPalabras($casosAccionables, $todoUsuario);
        }
    }
    $caso      = $casoId !== null ? $casosAccionables[$casoId] : [];
    $casoNuevo = $casoId !== null && ($casoId !== $casoActivoPrevio || $etapaPrevia === null);
    $uiParams['casoId'] = $casoId; $uiParams['caso'] = $caso;

    // --- ¿Es un tema de TI? (si lo es, SIEMPRE termina en ticket) ---
    $textoUsuario = '';
    $mensajesUsuario = 0;
    foreach ($turnos as $h) if ($h['rol'] === 'user') { $textoUsuario .= ' ' . $h['texto']; $mensajesUsuario++; }
    $pareceTI = sugerirNivel('', $textoUsuario) !== null;
    $esTI = $casoId !== null || $enDatosPrevio || $enLibrePrevio || $esTIIA === true
         || ($esTIIA === null && $pareceTI) || ($mensajesUsuario >= 2 && $pareceTI);
    if ($sinIA) $esTI = true;   // sin IA no se puede descartar: mejor ticket de más que un problema sin ticket

    // Cancelar: el triaje lo detecta mientras se conversa; mientras se piden los datos (el triaje no corre ahí) solo se
    // aceptan palabras inequívocas, para no confundirlo con "es otro problema" al confirmar la imagen de un caso.
    $cancelaIA = (!$sinIA && !$enDatosPrevio && ($an['triage']['intencion'] ?? '') === 'cancelar')
        || ($enDatosPrevio && $prefijoGuion === '' && $formulario === null && preg_match('/\b(cancelar|cancela|olvidalo|dejalo|ya no quiero)\b/u', normalizarTexto($mensajeUsuario)));

    if ($cancelaIA) {
        $respuestaTexto = 'Listo, lo dejamos aquí y no se creó ningún ticket. Si más adelante necesitas ayuda con tu equipo, correo o accesos, cuéntame.';
        $reiniciar = true;
        $uiParams['etapa'] = 'cancelado';
    } elseif (!$esTI) {
        // Saludo o tema ajeno a TI: solo responde el conversador, sin ticket.
        $respuestaTexto = $sinIA ? '' : (string) responderLibre($turnos, $perfil);   // nunca rechaza por estar fuera de tema
        if (trim($respuestaTexto) === '') $respuestaTexto = '¡Hola! Cuéntame qué problema tienes con tu equipo, correo o accesos y te ayudo a dejar tu ticket.';
        $uiParams['etapa'] = 'saludo';
    } else {
        // Datos de apoyo para el ticket
        if (!empty($borrador['usuario_afectado']) && empty($borrador['codigo_afectado'])
            && mb_strtolower($borrador['usuario_afectado']) === mb_strtolower($perfil['nombre'])) {
            $borrador['codigo_afectado'] = $perfil['codigo'];
        }
        if (trim((string) ($borrador['descripcion'] ?? '')) === '') {
            $borrador['descripcion'] = 'usuario reporta: ' . mb_substr(trim(preg_replace('/\s+/u', ' ', $primerMensaje)), 0, 500);
        }
        $resuelto = strtoupper(trim((string) ($borrador['resuelto'] ?? ''))) === 'SI'
            || ($sinIA && $enLibrePrevio && interpretarSiNo($mensajeUsuario) === true
                && preg_match('/funcion|soluciono|arreglo|resolvio|ya pude|ya (abre|carga|conecta|suena|escucho|ingrese|entre)/', normalizarTexto($mensajeUsuario)));
        $esGuiado = ($caso['ACCION'] ?? '') === 'GUIAR_Y_ESCALAR';
        $aviso    = $casoNuevo ? trim((string) ($caso['AVISO_INICIAL'] ?? '')) : '';
        $esPasoAPaso = $casoId !== null && $casoNuevo && $esGuiado && esPasoAPaso($caso);   // inicio del guion

        // ¿Ya toca cerrar (pedir datos y crear el ticket)?
        $cerrar = $enDatosPrevio || $sinIA || $listoIA || $resuelto
            || ($mensajesUsuario - (int) ($borrador['n_libres'] ?? 0) >= MAX_TURNOS_LIBRES)
            || ($casoId !== null && !$esGuiado);   // casos de ticket directo (robo, phishing...): sin charla previa
        if ($esPasoAPaso) $cerrar = $enDatosPrevio || $resuelto;   // el guion manda: no se cierra antes de empezarlo

        // ¿Hace falta el CONVERSADOR en este turno? No cuando habla el sistema (pidiendo datos, guion, texto exacto del caso,
        // avisos de seguridad) ni cuando el cierre es forzado (lo único que toca es pedir los datos).
        $conversa = !($enDatosPrevio || $sinIA) && $prefijoGuion === ''
            && !($casoNuevo && strtolower(trim((string) ($caso['RESPUESTA_EXACTA'] ?? ''))) === 'si')
            && !($aviso !== '' && !$esGuiado)
            && !($cerrar && !$listoIA)
            && !($cerrar && $cortaSiNo);
        $textoIA = '';
        $preguntando = false;
        if ($conversa) {
            if ($cerrar)                  $textoIA = (string) conversar($ctxConversador, 'CERRAR');
            elseif ($casoId !== null)     $textoIA = (string) ($casoNuevo
                ? conversar($ctxConversador, 'RECONOCER', ['resumen' => $borrador['descripcion'] ?? '', 'titulo' => tituloCaso($caso), 'pasos' => count(pasosDeCaso($caso))])
                : conversar($ctxConversador, 'AYUDAR_PASO', ['pasos' => referenciaCaso($caso)]));
            else {
                $preguntando = true;
                $textoIA = (string) conversar($ctxConversador, 'ACLARAR', ['preguntas' => $an['aclarar']]);
                if (trim($textoIA) === '') $textoIA = textoRespaldoAclarar($an['aclarar']);
            }
        } elseif (!$cerrar && $casoId === null) {
            $preguntando = true;   // sin IA (o texto fijo) pero se sigue conversando: pregunta de respaldo
            $textoIA = textoRespaldoAclarar($an['aclarar']);
        }
        $textoIA = trim($textoIA);
        if ($prefijoGuion !== '') $textoIA = $prefijoGuion;   // el guion paso a paso terminó: el sistema habla, no la IA
        if ($preguntando) $borrador['n_aclaraciones'] = (string) ((int) ($borradorPrevio['n_aclaraciones'] ?? 0) + 1);

        // Imagen del caso: una sola vez, cuando el caso se identifica
        if ($casoNuevo && !empty($caso['IMAGEN']) && preg_match('/^[A-Za-z0-9_\-]+\.(jpg|jpeg|png)$/i', $caso['IMAGEN'])
            && is_file(RUTA_BASE_CONOCIMIENTO . '/' . $caso['IMAGEN'])) {
            $imagen = 'api/imagen_kb.php?f=' . rawurlencode($caso['IMAGEN']);
        }

        if ($resuelto && !TICKET_SIEMPRE && $esGuiado) {
            // Modo anterior: si el usuario resolvió el caso guiado, se cierra sin ticket.
            $ok = trim((string) ($caso['MENSAJE_RESUELTO'] ?? ''));
            $respuestaTexto = $ok !== '' ? $ok : '¡Qué bueno que se solucionó! Si necesitas algo más, aquí estoy.';
            $reiniciar = true;
            $uiParams['etapa'] = 'cancelado';
        } elseif (!$cerrar) {
            // Conversación libre: texto del conversador (+ aviso y pasos del caso la primera vez que se identifica)
            $partes = [$aviso !== '' ? $aviso : null, $textoIA !== '' ? $textoIA : null];
            if ($esPasoAPaso) {   // guion: cabecera del caso (qué identifiqué, cuántos pasos, cuánto tarda) + solo el paso 1
                $partes[] = cabeceraCaso($caso, count(pasosDeCaso($caso)));
                $partes[] = mensajePaso($caso, 1, $textoIA !== '');
            } elseif ($casoNuevo && $esGuiado && trim((string) ($caso['SOLUCION_PASOS'] ?? '')) !== '') {
                $partes[] = mensajeGuia($caso, $textoIA !== '');
            }
            $respuestaTexto = trim(implode("\n\n", array_filter($partes)));
            if ($respuestaTexto === '') $respuestaTexto = 'Cuéntame un poco más: ¿qué mensaje o error ves y desde cuándo ocurre?';
            $casoUsado = $casoId !== null ? $casoId . ($esPasoAPaso ? '@paso1' : '@libre') : '__libre__';
            $uiParams['etapa'] = $esPasoAPaso ? 'guion' : ($casoId !== null ? 'conversando' : 'aclarar');
            $uiParams['etapaCaso'] = $esPasoAPaso ? 'paso1' : null;
        } else {
            $faltan = datosFaltantes($caso, $borrador);
            $uiParams['faltan'] = $faltan;
            $uiParams['errores'] = $datosInvalidos;
            $descripcionPrevia = descripcionBasica($borrador, $resuelto);
            $tienePruebas = !empty($borrador['traza_guion']);
            $prioEstimada = prioridadFinal((string) ($caso['PRIORIDAD_TICKET'] ?? 'Baja'), (string) ($borrador['urgencia'] ?? ''), $resuelto);

            if ($faltan) {
                // ---- Pedir los datos que faltan (formulario + texto) ----
                $preguntas = [];
                if ($casoId !== null && !$enDatosPrevio && imagenPideConfirmacion($caso)) $preguntas[] = '¿La incidencia que presentas es similar a la de la imagen? (sí / no)';
                foreach ($faltan as $k) $preguntas[] = preguntaCampo($k);
                $lista = [];
                foreach ($preguntas as $i2 => $p) $lista[] = ($i2 + 1) . '. ' . $p;
                $avisoInvalidos = '';
                foreach ($datosInvalidos as $k => $motivo) $avisoInvalidos .= '- ' . (camposBorrador()[$k] ?? $k) . ': ' . $motivo . "\n";
                if ($avisoInvalidos !== '') $avisoInvalidos = "⚠️ No pude validar estos datos:\n" . $avisoInvalidos . "\n";
                $respuestaTexto = trim(implode("\n\n", array_filter([$aviso !== '' ? $aviso : null, $textoIA !== '' ? $textoIA : null])))
                    . ($aviso !== '' || $textoIA !== '' ? "\n\n" : '')
                    . $avisoInvalidos
                    . "Para generar tu ticket necesito estos datos. Puedes completar el formulario o responderlos todos en un solo mensaje:\n" . implode("\n", $lista);
                $casoUsado = $casoId !== null ? $casoId . '@datos' : '__derivar__';
                $uiParams['etapa'] = 'datos';
            } elseif ($enConfirmarPrevio && $intencionConf === 'corregir') {
                // ---- El usuario quiere corregir: se reabre el formulario con todo prellenado ----
                $respuestaTexto = 'Claro. Corrige lo que necesites en el formulario (o escríbeme el dato correcto) y te muestro el resumen de nuevo.';
                $casoUsado = $casoId !== null ? $casoId . '@confirmar' : '__confirmar__';
                $uiParams['etapa'] = 'confirmar';
                $uiParams['calidad'] = evaluarCalidadTicket($borrador, $descripcionPrevia, $tienePruebas, $resuelto);
                $uiParams['prioridad'] = $prioEstimada;
                $abrirFormulario = true;
            } elseif (CONFIRMAR_ANTES_DE_CREAR && !$confirmado) {
                // ---- Resumen para confirmar ANTES de crear el ticket ----
                $calidadPrev = evaluarCalidadTicket($borrador, $descripcionPrevia, $tienePruebas, $resuelto);
                $avisoInvalidos = '';
                foreach ($datosInvalidos as $k => $motivo) $avisoInvalidos .= '- ' . (camposBorrador()[$k] ?? $k) . ': ' . $motivo . "\n";
                $respuestaTexto = trim(implode("\n\n", array_filter([
                    $aviso !== '' ? $aviso : null, $textoIA !== '' ? $textoIA : null,
                    $avisoInvalidos !== '' ? "⚠️ No pude validar estos datos:\n" . $avisoInvalidos : null,
                    mensajeConfirmacion($borrador, $perfil, $caso, $calidadPrev, $descripcionPrevia, $prioEstimada),
                ])));
                $casoUsado = $casoId !== null ? $casoId . '@confirmar' : '__confirmar__';
                $uiParams['etapa'] = 'confirmar';
                $uiParams['calidad'] = $calidadPrev;
                $uiParams['prioridad'] = $prioEstimada;
            } else {
                // ---- TICKET: descartes -> redactor -> revisor (cada uno con su prompt). Si alguno falla, se usa el respaldo sin IA. ----
                $dup = ticketRecienteExistente($caso, $perfil, $borrador);   // si ya existe, no se gastan llamadas de IA
                $paquete = $dup !== null
                    ? ['descripcion' => $descripcionPrevia, 'diagnostico' => '', 'prioridad' => $prioEstimada, 'revision' => null, 'avisos' => ['ticket duplicado: no se ejecutaron agentes']]
                    : prepararTicket(['perfil' => $perfil, 'caso' => $caso, 'borrador' => $borrador, 'turnos' => $turnos, 'resuelto' => $resuelto, 'sinIA' => $sinIA]);
                $ficha = armarFichaTicket($perfil, $borrador, $caso, ['descripcion' => $paquete['descripcion'], 'diagnostico' => $paquete['diagnostico']]);
                $estadoTicket = estadoInicialTicket($resuelto);
                if ($casoId !== null) {
                    $casoConPrioridad = $caso;
                    $casoConPrioridad['PRIORIDAD_TICKET'] = $paquete['prioridad'];
                    [$codigo, $esNuevo] = crearTicketDesdeCaso($casoConPrioridad, $perfil, $borrador, $ficha, $estadoTicket);
                } else {
                    [$codigo, $esNuevo] = crearTicketGenerico($perfil, $borrador, $ficha, ['Alta' => 1, 'Media' => 2, 'Baja' => 3][$paquete['prioridad']] ?? 3, $estadoTicket);
                }
                $creado = ['codigo' => $codigo, 'nuevo' => $esNuevo];
                $calidad = evaluarCalidadTicket($borrador, $paquete['descripcion'], $tienePruebas, $resuelto);
                $msgTicket = mensajeCierreDetallado([
                    'caso' => $caso, 'codigo' => $codigo, 'esNuevo' => $esNuevo, 'resuelto' => $resuelto, 'prioridad' => $paquete['prioridad'],
                    'estado' => $estadoTicket, 'borrador' => $borrador, 'perfil' => $perfil, 'descripcion' => $paquete['descripcion'], 'calidad' => $calidad,
                ]);
                $respuestaTexto = trim(implode("\n\n", array_filter([$aviso !== '' ? $aviso : null, $textoIA !== '' ? $textoIA : null, $msgTicket])));
                $reiniciar = true;   // el front limpia caso y borrador
                $uiParams['etapa'] = 'creado';
                $uiParams['ticket'] = [
                    'codigo' => $codigo, 'clase' => (($caso['TIPO_TICKET'] ?? 'INCIDENCIA') === 'INCIDENCIA') ? 'Incidencia' : 'Requerimiento',
                    'prioridad' => $paquete['prioridad'], 'estado' => $estadoTicket, 'area' => $caso ? areaLegible($caso) : 'Soporte N1',
                    'nivel' => $caso['NIVEL_SOPORTE'] ?? null, 'sla' => slaMostrado($caso, $paquete['prioridad']), 'resuelto' => $resuelto, 'nuevo' => $esNuevo,
                    'calidad' => $calidad, 'categoria' => $caso ? tituloCaso($caso) : 'Incidencia general',
                ];
            }
        }
    }
}

// ------------------------------------------------------------
// 5) Guardar el historial y responder
// ------------------------------------------------------------
db()->prepare(
    'INSERT INTO conversaciones_ia (ticket_codigo, mensaje_usuario, respuesta_ia, encontrado_en_kb, derivado_n1)
     VALUES (?, ?, ?, ?, ?)'
)->execute([$codigoN1 ?? ($creado['codigo'] ?? null), $mensajeUsuario, $respuestaTexto, (int) !$planB, (int) $planB]);

// Qué modelo respondió (el primer agente que tuvo éxito) y si hubo cambio de clave o de modelo en alguno
$modeloUsado = null; $claveUsada = null; $cambioModelo = false;
foreach (trazasAgentes() as $t) {
    if ($t['ok']) { $modeloUsado = $modeloUsado ?? $t['modelo']; $claveUsada = $claveUsada ?? $t['clave']; }
    if (!empty($t['cambio'])) $cambioModelo = true;
}
$resumenAgentes = resumenTrazasAgentes();
guardarTrazasAgentes($codigoN1 ?? ($creado['codigo'] ?? null), (string) ($perfil['codigo'] ?? ''));   // tabla agentes_log (opcional)

$uiParams['borrador'] = $borrador; $uiParams['perfil'] = $perfil;
$ui = construirUi($uiParams);
if ($abrirFormulario) $ui['abrir_formulario'] = true;

emitir([
    'evento'        => 'fin',
    'ok'            => !$planB,
    'respuesta'     => $respuestaTexto,
    'ticket'        => $codigoN1,                       // incidencia N1 por falla técnica
    'modelo'        => $modeloUsado,
    'cambio_modelo' => $cambioModelo,
    'clave_usada'   => $claveUsada,                     // nº de clave (no la clave)
    'caso'          => $reiniciar ? null : $casoUsado,
    'borrador'      => $reiniciar ? new stdClass : (object) $borrador,
    'creado'        => $creado,
    'reiniciar'     => $reiniciar,                      // ticket creado o caso resuelto: el front empieza de cero
    'imagen'        => $imagen,
    'ui'            => $ui,
    'debug'         => $verDebug ? [   // solo para diagnóstico (en producción únicamente lo recibe el analista)
        'gemini_errores' => $an['errores'],
        'agentes'        => $resumenAgentes,            // qué agente corrió, con qué modelo, cuánto tardó y su análisis
        'decision_caso'  => $an['decision_caso'],       // confianza, ambigüedad y motivo con que se eligió (o no) el caso
        'triage'         => $an['triage'],
        'extractor_rechazados' => $an['extractor']['rechazados'] ?? null,   // datos que la IA "completó" y NO estaban en lo escrito
        'ticket_avisos'  => $paquete['avisos'] ?? null,
        'ticket_revision'=> $paquete['revision'] ?? null,
        'caso_id'        => $casoId ?? null,
        'es_ti'          => $esTI ?? null,
        'cerrar'         => $cerrar ?? null,
        'caso_activo_in' => $casoActivoPrevio,
        'borrador'       => (object) $borrador,
    ] : null,
]);
