<?php
// ============================================================
// Funciones de tickets y base de conocimiento (usadas por consultar_kb.php)
// ============================================================

// Ajustes de la conversación (puedes redefinirlos en config.php ANTES de cargar este archivo).
//  MAX_TURNOS_LIBRES: mensajes del usuario que el asistente puede conversar libremente antes de
//                     pedir los datos y crear el ticket (así SIEMPRE termina en ticket).
//  TICKET_SIEMPRE:    true = aunque el usuario diga que se solucionó, se crea el ticket (de registro).
//                     false = si el caso guiado se resuelve, se cierra sin ticket (comportamiento anterior).
if (!defined('MAX_TURNOS_LIBRES')) define('MAX_TURNOS_LIBRES', 3);
if (!defined('TICKET_SIEMPRE'))    define('TICKET_SIEMPRE', true);

// Código secuencial sin reutilizar números: INC000000000001 / WO000000000001
function generarCodigoSecuencial(string $tipo): string {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT ultimo_numero FROM contador_tickets WHERE tipo = ? FOR UPDATE');
        $stmt->execute([$tipo]);
        $siguiente = (int) $stmt->fetchColumn() + 1;
        $pdo->prepare('UPDATE contador_tickets SET ultimo_numero = ? WHERE tipo = ?')->execute([$siguiente, $tipo]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $tipo . str_pad((string) $siguiente, 12, '0', STR_PAD_LEFT);
}

const ESTADOS_TICKET = ['Abierto', 'Asignado', 'En progreso', 'Resuelto', 'Derivado'];

// Historial de un ticket (creación y cambios de estado). Nunca rompe el flujo: si la tabla no existe, solo se registra el error.
function registrarEventoTicket(string $codigo, string $tipo, ?string $anterior, ?string $nuevo, string $usuario, ?string $nota = null): void {
    try {
        db()->prepare('INSERT INTO ticket_eventos (ticket_codigo, tipo, estado_anterior, estado_nuevo, usuario, nota) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$codigo, $tipo, $anterior, $nuevo, mb_substr($usuario, 0, 150), $nota !== null ? mb_substr($nota, 0, 500) : null]);
    } catch (Throwable $e) { error_log('[mesa_ayuda][ticket_eventos] ' . $e->getMessage()); }
}

// Estado con el que nace un ticket del asistente: derivado a un analista, o "Resuelto" si es de registro (el usuario lo solucionó).
function estadoInicialTicket(bool $resuelto): string {
    return ($resuelto && defined('TICKET_RESUELTO_QUEDA_RESUELTO') && TICKET_RESUELTO_QUEDA_RESUELTO) ? 'Resuelto' : 'Derivado';
}

// Crea una incidencia (origen "Asistente IA") y devuelve su código.
function crearIncidencia(string $area, string $descripcion, int $prioridad, string $usuario, string $estado = 'Derivado'): string {
    if (!in_array($estado, ESTADOS_TICKET, true)) $estado = 'Derivado';
    $codigo = generarCodigoSecuencial('INC');
    db()->prepare(
        'INSERT INTO incidencias (codigo, area, mes, dia, estado, descripcion, prioridad, usuario, origen)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, "Asistente IA")'
    )->execute([$codigo, $area, date('F'), date('j'), $estado, $descripcion, $prioridad, $usuario]);
    registrarEventoTicket($codigo, 'creado', null, $estado, $usuario);
    return $codigo;
}

// Datos que la IA puede ir reuniendo para prearmar el ticket (clave => etiqueta).
function camposBorrador(): array {
    return [
        'usuario_afectado'    => 'Usuario afectado',
        'codigo_afectado'     => 'Código del afectado',
        'anexo_rpc'           => 'Anexo / RPC',
        'sede'                => 'Sede',
        'correo'              => 'Correo',
        'descripcion'         => 'Descripción del incidente',
        'ip'                  => 'IP',
        'hostname'            => 'Hostname',
        'activo_claro'        => 'Activo de Claro (SI/NO)',
        'n_inventario'        => 'N° Inventario',
        'n_serie'             => 'N° Serie',
        'aplicacion_servicio' => 'Aplicación / Servicio',
        'mensaje_error'       => 'Mensaje de error',
        'cuando_empezo'       => 'Desde cuándo ocurre',
        'pruebas_previas'     => 'Pruebas que ya hizo el usuario',
        'impacto'             => 'Impacto en su trabajo',
        'resuelto'            => 'Resuelto por el usuario (SI)',
        // --- Los gestiona SOLO el servidor (ver camposServidor() en agentes.php) ---
        'nota_guion'          => 'Nota del guion paso a paso (la pone el servidor)',
        'traza_guion'         => 'Respuestas del usuario en el guion (la pone el servidor)',
        'urgencia'            => 'Urgencia detectada (la pone el servidor)',
        'n_libres'            => 'Preguntas libres respondidas (la pone el servidor)',
        'n_aclaraciones'      => 'Preguntas aclaratorias ya hechas (la pone el servidor)',
        'casos_descartados'   => 'Casos de la base descartados por el buscador (la pone el servidor)',
        'detalle_adicional'   => 'Detalle que el usuario agregó al revisar el resumen (lo pone el servidor)',
    ];
}

// Deja solo las claves permitidas, como texto corto y sin saltos raros.
function limpiarBorrador($b): array {
    $out = [];
    if (!is_array($b)) return $out;
    foreach (array_keys(camposBorrador()) as $k) {
        if (isset($b[$k]) && is_scalar($b[$k])) {
            $v = trim(preg_replace('/\s+/', ' ', (string) $b[$k]));
            if ($v !== '') $out[$k] = mb_substr($v, 0, 500);
        }
    }
    return $out;
}

// Archivo de personalidad. Acepta "personalidad.txt" exacto o con prefijo numérico
// (por ejemplo "1.personalidad.txt"), para que renombrar archivos no lo rompa.
function archivoPersonalidad(): ?string {
    $exacto = RUTA_BASE_CONOCIMIENTO . '/' . ARCHIVO_PERSONALIDAD;
    if (is_file($exacto)) return $exacto;
    $candidatos = glob(RUTA_BASE_CONOCIMIENTO . '/*personalidad*.txt');
    return $candidatos ? $candidatos[0] : null;
}

// Archivos .txt de la base de conocimiento (sin los que empiezan con "_" ni la personalidad).
function archivosKB(): array {
    $personalidad = archivoPersonalidad();
    return array_values(array_filter(
        glob(RUTA_BASE_CONOCIMIENTO . '/*.txt'),
        fn($f) => basename($f)[0] !== '_' && $f !== $personalidad
    ));
}

// Instrucciones fijas del asistente (las líneas que empiezan con # se ignoran).
function cargarPersonalidad(): string {
    $f = archivoPersonalidad();
    if ($f === null) return '';
    $lineas = array_filter(explode("\n", file_get_contents($f)), fn($l) => !preg_match('/^\s*#/', $l));
    return trim(implode("\n", $lineas));
}

// Campos que usa solo el SERVIDOR (pasos, mensajes, datos del ticket...). No se envían a la IA:
// ella solo necesita reconocer el caso (CASO_ID, ETIQUETAS, AREA, SINTOMA, ACCION, INSTRUCCION_IA).
function camposSoloServidor(): array {
    return ['TIPO_TICKET', 'DATOS_OBLIGATORIOS', 'DATOS_OPCIONALES', 'DIAGNOSTICO_TICKET', 'AREA_DESTINO',
            'NIVEL_SOPORTE', 'CATEGORIA_TICKET', 'PRIORIDAD_TICKET', 'TIEMPO_ESTIMADO', 'AVISO_INICIAL', 'IMAGEN',
            'SOLUCION_INTRO', 'SOLUCION_PASOS', 'PREGUNTA_FINAL', 'MENSAJE_RESUELTO', 'MENSAJE_TICKET', 'PALABRAS_APP',
            'PALABRAS_FALLA', 'MODO', 'VALIDA_PASOS', 'AYUDA_PASOS', 'PREGUNTA_PASO', 'ESTADO_ORIGINAL', 'PRIORIDAD', 'CAUSA', 'SOLUCION'];
}

// Índice COMPACTO de casos para el prompt: una línea por caso ("caso_id | etiquetas | NO aplica...").
// Antes se enviaba SINTOMA, AREA, ACCION e INSTRUCCION_IA de cada caso (~20.000 caracteres por mensaje);
// ahora solo lo necesario para reconocer el caso (~3.000). Los pasos del caso NO se envían aquí:
// solo se envían (referenciaCaso) cuando ese caso ya está activo en la conversación.
function cargarBaseConocimiento(): string {
    $lineas = [];
    foreach (cargarCasosAccionables() as $id => $c) {
        $l = $id . ' | ' . trim((string) ($c['ETIQUETAS'] ?? ''));
        // Conserva solo la aclaración "NO aplica ..." del síntoma: evita confundir casos parecidos.
        if (preg_match('/NO aplica[^.]*\./u', (string) ($c['SINTOMA'] ?? ''), $m)) $l .= ' | ' . mb_substr($m[0], 0, 160);
        $lineas[] = $l;
    }
    return implode("\n", $lineas);
}

// Pasos de referencia del caso ACTIVO (una sola línea) para que la IA los use con sus palabras.
function referenciaCaso(array $caso): string {
    $pasos = array_values(array_filter(array_map('trim', explode('|', (string) ($caso['SOLUCION_PASOS'] ?? '')))));
    if (!$pasos) return '';
    return 'PASOS DE REFERENCIA del caso activo (el usuario ya los vio): ' . implode('; ', $pasos);
}

// ¿Hay que preguntar "¿es similar a la imagen?"? Solo si el caso tiene imagen y no es una imagen de guía
// (IMAGEN_CONFIRMA: no -> la imagen solo ilustra los pasos, p. ej. caso_excel.png / caso_wifi.png).
function imagenPideConfirmacion(array $caso): bool {
    return !empty($caso['IMAGEN']) && strtolower(trim((string) ($caso['IMAGEN_CONFIRMA'] ?? 'si'))) !== 'no';
}

// Casos con ACCIÓN automática: bloques de un .txt que traen CASO_ID.
// Devuelve [ 'caso_1_...' => [campos...], ... ]
function cargarCasosAccionables(): array {
    $campos = ['ETIQUETAS', 'SINTOMA', 'ACCION', 'TIPO_TICKET', 'IMAGEN', 'AREA_DESTINO', 'CATEGORIA_TICKET',
               'TIEMPO_ESTIMADO', 'PRIORIDAD_TICKET', 'DATOS_OBLIGATORIOS', 'DATOS_OPCIONALES',
               'DIAGNOSTICO_TICKET', 'NIVEL_SOPORTE', 'SOLUCION_INTRO', 'SOLUCION_PASOS', 'PREGUNTA_FINAL',
               'MENSAJE_RESUELTO', 'MENSAJE_TICKET', 'PALABRAS_APP', 'PALABRAS_FALLA', 'AVISO_INICIAL', 'IMAGEN_CONFIRMA', 'RESPUESTA_EXACTA',
               'MODO', 'VALIDA_PASOS', 'AYUDA_PASOS', 'PREGUNTA_PASO', 'CAUSA', 'CAUSA_PASOS'];
    $casos = [];
    foreach (archivosKB() as $archivo) {
        foreach (preg_split('/^-{10,}\s*$/m', file_get_contents($archivo)) as $bloque) {
            if (!preg_match('/^CASO_ID:\s*(\S+)\s*$/m', $bloque, $m)) continue;
            $caso = ['CASO_ID' => $m[1]];
            foreach ($campos as $campo) {
                if (preg_match('/^' . $campo . ':\s*(.+?)\s*$/m', $bloque, $mm)) $caso[$campo] = $mm[1];
            }
            foreach (['DATOS_OBLIGATORIOS', 'DATOS_OPCIONALES'] as $lista) {
                $caso[$lista] = array_values(array_filter(array_map('trim', explode(',', $caso[$lista] ?? ''))));
            }
            $casos[$m[1]] = $caso;
        }
    }
    return $casos;
}

// ------------------------------------------------------------
// Casos GUIADOS (ACCION: GUIAR_Y_ESCALAR): el servidor muestra los pasos del caso,
// pregunta si se solucionó y solo crea ticket si el usuario dice que NO.
// ------------------------------------------------------------

// Mensaje con intro + pasos numerados + pregunta final. Los pasos salen tal cual del .txt.
function mensajeGuia(array $caso, bool $sinIntro = false): string {
    $pasos = array_values(array_filter(array_map('trim', explode('|', $caso['SOLUCION_PASOS'] ?? ''))));
    $lineas = [];
    foreach ($pasos as $i => $p) $lineas[] = ($i + 1) . '. ' . $p;
    $intro = $sinIntro ? 'Mientras tanto, prueba esto:' : trim($caso['SOLUCION_INTRO'] ?? '');   // sinIntro: ya habló la IA
    $final = trim($caso['PREGUNTA_FINAL'] ?? '¿Se solucionó? (sí / no)');
    return ($intro !== '' ? $intro . "\n\n" : '') . implode("\n", $lineas) . "\n\n" . $final;
}

// Interpreta una respuesta corta de sí/no. true = se solucionó, false = no, null = no se entiende.
function interpretarSiNo(string $texto): ?bool {
    $t = trim(normalizarTexto($texto));
    $t = preg_replace('/[^a-z0-9 ]/u', ' ', $t);
    $t = trim(preg_replace('/\s+/', ' ', $t));
    if ($t === '') return null;
    // Negativas primero ("ya no funciona", "no, sigue igual" no deben contarse como sí)
    if (preg_match('/^(no|nop|nel|ya no|aun no|todavia no)\b|\b(sigue|persiste|igual|tampoco|continua|nada)\b|\bno (funciono|funciona|sirvio|se soluciono|se arreglo|pude|conecta|carga|abre|suena|escucho|aparece|resolvio|cambio)/u', $t)) return false;
    if (preg_match('/^(si|sii|sip|claro|listo|ya|ok|okey|perfecto|genial|funciono|resuelto|gracias)\b|\b(ya (funciona|pude|abre|carga|conecta|suena|escucho|quedo|aparece|esta|se)|se (soluciono|arreglo|resolvio)|funciono|quedo)\b/u', $t)) return true;
    return null;
}

// Último mensaje del asistente en el historial (el último turno es el mensaje actual del usuario).
function ultimoMensajeBot(array $turnos): string {
    for ($i = count($turnos) - 2; $i >= 0; $i--) {
        $h = $turnos[$i] ?? null;
        if (is_array($h) && ($h['rol'] ?? '') === 'bot' && is_string($h['texto'] ?? null)) return $h['texto'];
    }
    return '';
}

// Respaldo por palabras: si la IA no reconoció el caso, se activa el guiado cuyo mensaje
// contenga una PALABRAS_APP Y una PALABRAS_FALLA. Solo si hay UN candidato (si hay
// varios es ambiguo y se deja a la IA). Devuelve el CASO_ID o null.
function casoGuiadoPorPalabras(array $casos, string $mensaje): ?string {
    $t = normalizarTexto($mensaje);
    $coinciden = [];
    foreach ($casos as $id => $c) {
        if (($c['ACCION'] ?? '') !== 'GUIAR_Y_ESCALAR') continue;
        $app = array_filter(array_map('trim', explode('|', $c['PALABRAS_APP'] ?? '')));
        $falla = array_filter(array_map('trim', explode('|', $c['PALABRAS_FALLA'] ?? '')));
        $hayApp = false; $hayFalla = false;
        foreach ($app as $w)   if ($w !== '' && mb_strpos($t, $w) !== false) { $hayApp = true; break; }
        foreach ($falla as $w) if ($w !== '' && mb_strpos($t, $w) !== false) { $hayFalla = true; break; }
        if ($hayApp && $hayFalla) $coinciden[] = $id;
    }
    return count($coinciden) === 1 ? $coinciden[0] : null;
}

// ------------------------------------------------------------
// GUION PASO A PASO (MODO: PASO_A_PASO en un caso GUIAR_Y_ESCALAR)
// En vez de mostrar todos los pasos juntos, el SERVIDOR los lleva de uno en uno, SIN usar la IA:
//   paso N -> el usuario responde sí / no a la pregunta de validación del paso
//     sí  -> pasa al paso siguiente (en el último paso, "sí" = el problema quedó resuelto)
//     no  -> la 1.ª vez muestra la ayuda del paso y repite; la 2.ª vez (o en el último paso) deriva a ticket
//     otra cosa -> repite la pregunta (no avanza hasta recibir sí o no)
//   "cancelar" sale del guion; "ticket" lo deriva en ese momento.
// El estado viaja en el caso activo: "caso_x@paso3" (paso 3) y "caso_x@paso3r" (paso 3, ya reintentado).
// ------------------------------------------------------------

// Lista separada por " | " conservando las posiciones vacías (para alinearla con los pasos).
function listaPosicional(string $s): array {
    return array_map('trim', explode('|', $s));
}

function pasosDeCaso(array $caso): array {
    return array_values(array_filter(array_map('trim', explode('|', (string) ($caso['SOLUCION_PASOS'] ?? '')))));
}

function esPasoAPaso(array $caso): bool {
    return ($caso['ACCION'] ?? '') === 'GUIAR_Y_ESCALAR'
        && strtoupper(trim((string) ($caso['MODO'] ?? ''))) === 'PASO_A_PASO'
        && count(pasosDeCaso($caso)) > 0;
}

// Pregunta de validación de un paso: la del último paso es PREGUNTA_FINAL; las demás salen de VALIDA_PASOS.
function preguntaPaso(array $caso, int $n): string {
    $pasos = pasosDeCaso($caso);
    if ($n >= count($pasos)) return trim((string) ($caso['PREGUNTA_FINAL'] ?? '¿Se solucionó? (sí / no)'));
    $valida = listaPosicional((string) ($caso['VALIDA_PASOS'] ?? ''));
    $q = $valida[$n - 1] ?? '';
    if ($q !== '') return $q;
    $d = trim((string) ($caso['PREGUNTA_PASO'] ?? ''));
    return $d !== '' ? $d : '¿Pudiste hacerlo? (sí / no)';
}

// Mensaje de UN paso. El paso 1 lleva la introducción del caso.
function mensajePaso(array $caso, int $n, bool $sinIntro = false): string {
    $pasos = pasosDeCaso($caso);
    $total = count($pasos);
    $n = max(1, min($n, $total));
    $cab = '';
    if ($n === 1) {
        $intro = $sinIntro ? 'Vamos paso a paso:' : trim((string) ($caso['SOLUCION_INTRO'] ?? ''));
        $cab = $intro !== '' ? $intro . "\n\n" : '';
    }
    return $cab . "**Paso $n de $total:** " . $pasos[$n - 1] . "\n\n" . preguntaPaso($caso, $n);
}

// Decide qué hacer con la respuesta del usuario en el paso $n.
// Devuelve:
//  ['tipo'=>'responder', 'mensaje'=>..., 'etapa'=>'paso3'|'paso3r']  -> el servidor contesta y sigue el guion
//  ['tipo'=>'cancelar',  'mensaje'=>...]                             -> se sale del guion sin ticket
//  ['tipo'=>'resuelto'|'ticket', 'prefijo'=>..., 'nota'=>...]        -> el guion termina: se piden los datos y se crea el ticket
function esCancelarGuion(string $t): bool {
    return (bool) preg_match('/\b(cancelar|cancela|salir|olvidalo|dejalo|ya no quiero|otro tema|otro problema)\b/u', $t);
}

function esDerivarGuion(string $t): bool {
    return (bool) preg_match('/\b(ticket|analista|derivar|derivame|derivalo|escalar|escalalo|humano)\b/u', $t);
}

// Cómo interpreta el guion la respuesta del usuario a un paso: true = sí, false = no, null = no es una respuesta
// al paso (cancelar, pedir ticket o algo que no se entiende). Sirve para registrar qué pruebas hizo.
function respuestaDePaso(string $texto): ?bool {
    $t = normalizarTexto($texto);
    if (esCancelarGuion($t) || esDerivarGuion($t)) return null;
    return interpretarSiNo($texto);
}

function resolverPasoGuion(array $caso, int $n, bool $reintento, string $texto): array {
    $pasos = pasosDeCaso($caso);
    $total = count($pasos);
    $n = max(1, min($n, $total));
    $t = normalizarTexto($texto);
    $repetir = fn(string $aviso) => ['tipo' => 'responder', 'etapa' => 'paso' . $n . ($reintento ? 'r' : ''),
        'mensaje' => $aviso . "\n\n" . '**Paso ' . $n . ' de ' . $total . ':** ' . $pasos[$n - 1] . "\n\n" . preguntaPaso($caso, $n)];

    // Salidas del guion
    if (esCancelarGuion($t)) {
        return ['tipo' => 'cancelar', 'mensaje' => 'Listo, dejé la guía. Si necesitas algo más con tu equipo, correo o accesos, cuéntame.'];
    }
    if (esDerivarGuion($t)) {
        return ['tipo' => 'ticket', 'prefijo' => 'Entiendo, lo derivamos a un analista para que lo revise.',
                'nota' => "el usuario pidió derivar el caso a un analista durante la guía paso a paso (iba en el paso $n de $total: {$pasos[$n - 1]})"];
    }

    $sn = interpretarSiNo($texto);

    if ($sn === null) {
        return $repetir('Para seguir necesito que me respondas **sí** o **no** (también puedes escribir *cancelar* para salir o *ticket* para derivarlo).');
    }

    if ($sn === true) {
        $dijoResuelto = (bool) preg_match('/\b(ya|se) (funciona|funciono|soluciono|arreglo|resolvio|imprime|envio|enviaron|salieron|conecta|conecto|escucho|veo|abre|carga|quedo)\b|\bfunciono\b|\bresuelto\b|\bsolucionado\b/u', $t);
        if ($n >= $total || $dijoResuelto) {
            return ['tipo' => 'resuelto', 'prefijo' => '¡Qué bueno que se solucionó! Igual dejaré tu caso registrado en un ticket.',
                    'nota' => 'el usuario siguió la guía paso a paso (' . ($n >= $total ? "completó los $total pasos" : "se resolvió en el paso $n de $total") . ') y el problema quedó resuelto - ticket de registro'];
        }
        return ['tipo' => 'responder', 'etapa' => 'paso' . ($n + 1), 'mensaje' => mensajePaso($caso, $n + 1)];
    }

    // $sn === false: no pudo hacerlo / no funcionó
    if ($n >= $total) {
        return ['tipo' => 'ticket', 'prefijo' => 'Gracias por probar todos los pasos. Lo derivamos a un analista para que lo revise.',
                'nota' => $caso['DIAGNOSTICO_TICKET'] ?? "el usuario completó los $total pasos de la guía y el problema continúa"];
    }
    if (!$reintento) {
        $ayudas = listaPosicional((string) ($caso['AYUDA_PASOS'] ?? ''));
        $ayuda  = ($ayudas[$n - 1] ?? '') !== '' ? $ayudas[$n - 1] : 'Intenta hacerlo de nuevo con calma, tal como lo indica el paso.';
        return ['tipo' => 'responder', 'etapa' => 'paso' . $n . 'r',
                'mensaje' => 'No te preocupes. ' . $ayuda . "\n\n" . '**Paso ' . $n . ' de ' . $total . ':** ' . $pasos[$n - 1] . "\n\n" . preguntaPaso($caso, $n)];
    }
    return ['tipo' => 'ticket', 'prefijo' => 'No pasa nada, lo derivamos a un analista para que lo revise.',
            'nota' => "el usuario NO pudo completar el paso $n de $total de la guía ({$pasos[$n - 1]}) tras reintentar; la guía quedó incompleta - SE DERIVA A " . ($caso['AREA_DESTINO'] ?? 'SOPORTE')];
}

// ------------------------------------------------------------
// Validación de los datos que da el usuario para el ticket.
// Devuelve el motivo del rechazo, o null si el dato es válido. (Solo se validan los de formato claro.)
// ------------------------------------------------------------
function validarDato(string $k, string $v): ?string {
    $v = trim($v);
    switch ($k) {
        case 'correo':
            return preg_match('/^[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+$/u', $v) ? null : 'no parece un correo válido (ejemplo: nombre@empresa.com)';
        case 'anexo_rpc':
            $d = preg_replace('/\D/', '', $v);
            return (strlen($d) >= 3 && strlen($d) <= 12 && preg_match('/^\+?[\d\s\-]+$/', $v)) ? null : 'debe ser un celular o anexo solo con números (ejemplo: 987654321 o 4521)';
        case 'usuario_afectado':
            return preg_match('/\p{L}{2,}/u', $v) ? null : 'escribe el nombre completo (o "yo" si eres tú)';
        case 'sede':
            return preg_match('/\p{L}{3,}/u', $v) ? null : 'escribe el nombre de tu sede';
    }
    return null;
}

// Quita del borrador los datos inválidos. Devuelve [borradorLimpio, ['campo' => 'motivo', ...]].
function depurarBorrador(array $b): array {
    $malos = [];
    foreach (['correo', 'anexo_rpc', 'usuario_afectado', 'sede'] as $k) {
        if (!isset($b[$k]) || trim((string) $b[$k]) === '') continue;
        $motivo = validarDato($k, (string) $b[$k]);
        if ($motivo !== null) { $malos[$k] = $motivo; unset($b[$k]); }
    }
    return [$b, $malos];
}

// ------------------------------------------------------------
// Datos que el asistente SIEMPRE debe pedir para armar cualquier ticket.
// (Se suman a los DATOS_OBLIGATORIOS de cada caso de la base de conocimiento.)
// ------------------------------------------------------------
function datosBaseTicket(): array {
    return ['usuario_afectado', 'codigo_afectado', 'anexo_rpc', 'sede', 'correo'];
}

// Texto con el que se le pide cada dato al usuario.
function preguntaCampo(string $k): string {
    $textos = [
        'usuario_afectado'    => 'Nombre completo del usuario afectado (si eres tú, escribe "yo")',
        'codigo_afectado'     => 'Código de usuario del afectado',
        'anexo_rpc'           => 'Número de celular o anexo (RPC) donde te podamos contactar',
        'sede'                => 'Sede desde la que te comunicas',
        'correo'              => 'Tu correo electrónico',
    ];
    return $textos[$k] ?? (camposBorrador()[$k] ?? $k);   // nunca devuelve vacío
}

// Datos que aún faltan: los básicos + los del caso. La descripción no se pregunta
// (la redacta la IA o se arma con el primer mensaje del usuario).
function datosFaltantes(array $caso, array $borrador): array {
    $requeridos = array_unique(array_merge(datosBaseTicket(), $caso['DATOS_OBLIGATORIOS'] ?? []));
    $requeridos = array_diff($requeridos, ['descripcion']);
    return array_values(array_filter($requeridos, fn($k) => trim((string) ($borrador[$k] ?? '')) === ''));
}

// Mensaje final con el número de ticket. Sale de MENSAJE_TICKET del caso ({ticket} = número);
// si el caso no lo trae (o es un ticket genérico), se arma uno cercano con el área de destino.
function mensajeTicket(array $caso, string $codigo): string {
    $m = trim((string) ($caso['MENSAJE_TICKET'] ?? ''));
    if ($m === '') {
        $area = trim((string) ($caso['AREA_DESTINO'] ?? '')) !== ''
            ? mb_convert_case(mb_strtolower(trim($caso['AREA_DESTINO'])), MB_CASE_TITLE) : 'Soporte N1';
        $m = "Listo, tu número de ticket es: **{ticket}**. Se derivó al área de $area y estará en revisión. ¡Que tengas un buen día!";
    }
    return str_replace('{ticket}', $codigo, $m);
}

// Ficha del ticket con el formato de la mesa de ayuda.
//  - Solicitante / código / sede: salen del login.
//  - Anexo / RPC y correo: los proporciona el usuario (si no, "sin indicar").
//  - Área, modalidad, SN y datos del activo: los completa el analista (xxxxxx),
//    salvo que el usuario los haya mencionado.
//  - La solución siempre la completa el analista.
// OJO: la línea "Usuario Afectado" se usa en crearTicketDesdeCaso() para
// detectar duplicados; si cambias su texto, cámbialo también allí.
function armarFichaTicket(array $perfil, array $b, array $caso = [], array $extra = []): string {
    $v   = fn($k) => trim((string) ($b[$k] ?? ''));
    $an  = fn($k) => $v($k) !== '' ? $v($k) : 'xxxxxx';          // lo rellena el analista
    $usr = fn($k, $alt) => $v($k) !== '' ? $v($k) : $alt;         // lo proporciona el usuario
    $sedeTxt = $v('sede') !== '' ? $v('sede') : (string) ($perfil['sede'] ?? '');
    $sede = $sedeTxt !== '' ? mb_strtoupper($sedeTxt) : 'xxxxxx';
    $correo = $v('correo') !== '' ? $v('correo') : (($perfil['correo'] ?? '') !== '' ? $perfil['correo'] : 'sin indicar');

    // Si el guion paso a paso dejó una nota (se detuvo en un paso, o se resolvió), manda sobre el diagnóstico fijo del caso.
    // $extra (lo prepara prepararTicket() en agentes.php): 'descripcion' y 'diagnostico' redactados por los agentes.
    $diag = trim((string) ($extra['diagnostico'] ?? '')) !== ''
        ? trim($extra['diagnostico'])
        : trim($v('nota_guion') !== '' ? $v('nota_guion') : (string) ($caso['DIAGNOSTICO_TICKET'] ?? ''));
    $descTxt = trim((string) ($extra['descripcion'] ?? '')) !== '' ? trim($extra['descripcion']) : ($v('descripcion') !== '' ? $v('descripcion') : 'xxxxxx');
    $bloqueDiag = $diag !== ''
        ? "Diagnóstico previo\n************************************************************************************************************\n{$diag}\n\n"
        : '';

    return
"Datos del Usuario
***************************************
Usuario Solicitante    : {$perfil['nombre']}
Código de usuario      : {$perfil['codigo']}
Usuario Afectado       : {$usr('usuario_afectado', $perfil['nombre'])}
Código de usuario      : {$usr('codigo_afectado', $perfil['codigo'])}
Anexo / RPC            : {$usr('anexo_rpc', 'sin indicar')}
Correo                 : {$correo}
Sede / Razón social    : {$sede}
Área                   : xxxxxx
Modalidad de trabajo   : xxxxxx
SN                     : xxxxxx

Datos del Activo Afectado
***************************************
IP                     : {$an('ip')}
Hostname               : {$an('hostname')}
Activo de Claro (SI/NO): {$an('activo_claro')}
N° Inventario          : {$an('n_inventario')}
N° Serie               : {$an('n_serie')}
Aplicación / Servicio  : {$an('aplicacion_servicio')}

Descripción del Incidente
************************************************************************************************************
" . $descTxt . "

{$bloqueDiag}Solucion
************************************************************************************************************
(lo rellena el analista)
";
}

// ¿Ya existe un ticket reciente (30 min) del mismo solicitante, categoría y afectado? Devuelve su código o null.
// Se consulta ANTES de preparar el ticket con los agentes, para no gastar llamadas de IA en un ticket que no se creará.
function ticketRecienteExistente(array $caso, array $perfil, array $b): ?string {
    if ($caso) {
        $esInc = (($caso['TIPO_TICKET'] ?? 'REQUERIMIENTO') === 'INCIDENCIA');
        [$tabla, $colCat, $colDet] = $esInc ? ['incidencias', 'area', 'descripcion'] : ['requerimientos', 'categoria', 'detalle'];
        $categoria = $caso['CATEGORIA_TICKET'] ?? ($caso['AREA_DESTINO'] ?? 'ASISTENTE IA');
    } else {
        [$tabla, $colCat, $colDet] = ['incidencias', 'area', 'descripcion'];
        $categoria = CATEGORIA_GENERICA;
    }
    $afectado = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $b['usuario_afectado'] ?? '');
    $stmt = db()->prepare(
        "SELECT codigo FROM {$tabla}
          WHERE usuario = ? AND {$colCat} = ? AND creado_en >= ?
            AND estado IN ('Abierto','Asignado','En progreso','Derivado')
            AND {$colDet} LIKE ? ESCAPE '\\\\'
          ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$perfil['codigo'], $categoria, date('Y-m-d H:i:s', time() - 1800), '%Usuario Afectado%: ' . $afectado . "\n%"]);
    $c = $stmt->fetchColumn();
    return $c ? (string) $c : null;
}

// Crea el ticket (WO o INC) derivado al área del caso, con la ficha en el detalle.
// Si el mismo solicitante ya tiene uno abierto de la misma categoría para el mismo
// afectado en los últimos 30 min, NO crea otro. Devuelve [codigo, esNuevo].
function crearTicketDesdeCaso(array $caso, array $perfil, array $b, string $ficha, string $estado = 'Derivado'): array {
    $esInc     = (($caso['TIPO_TICKET'] ?? 'REQUERIMIENTO') === 'INCIDENCIA');
    [$tabla, $colCat, $colDet] = $esInc ? ['incidencias', 'area', 'descripcion'] : ['requerimientos', 'categoria', 'detalle'];
    $categoria = $caso['CATEGORIA_TICKET'] ?? ($caso['AREA_DESTINO'] ?? 'ASISTENTE IA');
    $prioTxt   = $caso['PRIORIDAD_TICKET'] ?? 'Media';
    $usuario   = $perfil['codigo'];

    // ¿Ya existe uno reciente para este afectado?
    $afectado = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $b['usuario_afectado'] ?? '');
    $stmt = db()->prepare(
        "SELECT codigo FROM {$tabla}
          WHERE usuario = ? AND {$colCat} = ? AND creado_en >= ?
            AND estado IN ('Abierto','Asignado','En progreso','Derivado')
            AND {$colDet} LIKE ? ESCAPE '\\\\'
          ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$usuario, $categoria, date('Y-m-d H:i:s', time() - 1800),
                    '%Usuario Afectado%: ' . $afectado . "\n%"]);
    if ($existente = $stmt->fetchColumn()) return [$existente, false];

    if ($esInc) {
        $prio = ['Alta' => 1, 'Media' => 2, 'Baja' => 3][$prioTxt] ?? 2;
        return [crearIncidencia($categoria, $ficha, $prio, $usuario, $estado), true];
    }

    if (!in_array($estado, ESTADOS_TICKET, true)) $estado = 'Derivado';
    $codigo = generarCodigoSecuencial('WO');
    db()->prepare(
        'INSERT INTO requerimientos (codigo, fecha_hora, categoria, detalle, estado, prioridad, asignado_a, usuario, origen)
         VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, "Asistente IA")'
    )->execute([$codigo, $categoria, $ficha, $estado, $prioTxt, $caso['AREA_DESTINO'] ?? 'N1', $usuario]);
    registrarEventoTicket($codigo, 'creado', null, $estado, $usuario);
    return [$codigo, true];
}

// ============================================================
// Nivel sugerido del ticket: N2 o N3 (null = sin clasificar)
//   N2 = soporte técnico presencial (equipos, periféricos, impresoras...)
//   N3 = accesos y servicios externos (cuentas, correo, servidores, VDI...)
// Prioridad: 1) NIVEL_SOPORTE del caso de la base de conocimiento (por su
// CATEGORIA_TICKET), 2) palabras clave sobre la descripción del incidente.
// Es una SUGERENCIA para el analista, no una decisión final.
// Para ajustar la clasificación edita las listas de abajo.
// ============================================================
function palabrasNivel(): array {
    return [
        'N3' => [
            '\bacces', '\bcuenta', '\bbloquead', '\bdesbloque', '\bcontrase', '\bclave', '\bpassword',
            '\bpermiso', 'directorio activo', '\bad\b', '\bvpn', '\btotp', 'doble factor', '\bmfa\b',
            '\blicencia', '\bcorreo', '\boutlook', '\bmail', '\bbandeja', '\bbuzon', '\bservidor',
            '\bvdis?\b', 'escritorio (virtual|remoto)', '\bcitrix', '\bhorizon', '\brdp\b',
            'base de datos', '\bsharepoint', '\bonedrive', '\bteams', '\bdominio',
        ],
        'N2' => [
            '\bequipo', '\blaptop', '\bnotebook', '\bcomputadora', '\bpc\b', '\bcpu\b', '\bmonitor',
            '\bpantalla (rota|negra|azul|parpadea)', '\bteclado', '\bmouse', '\braton\b', '\bimpresora',
            '\btoner', '\bescaner', '\bscanner', '\bcable', 'no enciende', 'no prende', '\bhardware',
            '\bdisco', '\bmemoria', '\bbateria', '\bcargador', '\bformate', '\binstalacion', 'presencial',
            'en sitio', '\btelefono', 'punto de red', '\bperiferic', '\bventilador', '\bcamara',
            '\bmicrofono', '\bauricular', '\bdiadema',
        ],
    ];
}

function normalizarTexto(string $t): string {
    return strtr(mb_strtolower($t), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
}

// Solo el texto de "Descripción del Incidente" (la ficha completa trae etiquetas
// como "Correo" que falsearían la clasificación). Sin ficha, devuelve todo el texto.
function descripcionDeFicha(string $detalle): string {
    if (preg_match('/Descripci[oó]n del Incidente\s*\R\**\s*\R(.*?)(?:\R\s*\R(?:Solucion|Diagn[oó]stico)|\z)/su', $detalle, $m)) {
        return trim($m[1]);
    }
    return $detalle;
}

// Mapa CATEGORIA_TICKET => NIVEL_SOPORTE definido en los casos de la base de conocimiento.
function mapaNivelPorCategoria(): array {
    $mapa = [];
    foreach (cargarCasosAccionables() as $caso) {
        $nivel = strtoupper($caso['NIVEL_SOPORTE'] ?? '');
        if (in_array($nivel, ['N2', 'N3'], true)) {
            foreach (['CATEGORIA_TICKET', 'AREA_DESTINO'] as $k) {
                if (!empty($caso[$k])) $mapa[$caso[$k]] = $nivel;
            }
        }
    }
    return $mapa;
}

// Devuelve 'N2', 'N3' o null.
function sugerirNivel(string $categoria, string $detalle, array $mapaKb = []): ?string {
    if (isset($mapaKb[$categoria])) return $mapaKb[$categoria];

    $texto = normalizarTexto(descripcionDeFicha($detalle) . ' ' . $categoria);
    $puntos = ['N2' => 0, 'N3' => 0];
    foreach (palabrasNivel() as $nivel => $patrones) {
        foreach ($patrones as $patron) {
            if (preg_match('/' . $patron . '/u', $texto)) $puntos[$nivel]++;
        }
    }
    if ($puntos['N2'] === 0 && $puntos['N3'] === 0) return null;
    return $puntos['N2'] > $puntos['N3'] ? 'N2' : 'N3';   // empate: N3
}

// ------------------------------------------------------------
// Ticket GENÉRICO: problema de TI que no coincide con ningún caso de la base de
// conocimiento. Se deriva a N1 como incidencia "Sin clasificar - revisar N1".
// Mismos datos base que los demás tickets y misma protección contra duplicados.
// Devuelve [codigo, esNuevo].
// ------------------------------------------------------------
const CATEGORIA_GENERICA = 'Sin clasificar - revisar N1';

function crearTicketGenerico(array $perfil, array $b, string $ficha, int $prioridad = 3, string $estado = 'Derivado'): array {
    $usuario  = $perfil['codigo'];
    $afectado = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $b['usuario_afectado'] ?? '');
    $stmt = db()->prepare(
        "SELECT codigo FROM incidencias
          WHERE usuario = ? AND area = ? AND creado_en >= ?
            AND estado IN ('Abierto','Asignado','En progreso','Derivado')
            AND descripcion LIKE ? ESCAPE '\\\\'
          ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$usuario, CATEGORIA_GENERICA, date('Y-m-d H:i:s', time() - 1800),
                    '%Usuario Afectado%: ' . $afectado . "\n%"]);
    if ($existente = $stmt->fetchColumn()) return [$existente, false];

    return [crearIncidencia(CATEGORIA_GENERICA, $ficha, $prioridad, $usuario, $estado), true];
}

// ------------------------------------------------------------
// Respaldo: saca datos básicos de un mensaje con expresiones regulares por si el
// modelo no los puso en el borrador. Solo devuelve lo que encuentra.
// ------------------------------------------------------------
function extraerDatosBasicos(string $t): array {
    $o = [];
    if (preg_match('/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/u', $t, $m)) $o['correo'] = $m[0];
    if (preg_match('/\b(?:c[oó]digo|cod)\.?\s*:?\s*([A-Za-z]{0,3}\d{3,10})\b/iu', $t, $m)
        || preg_match('/\b([A-Za-z]{1,3}\d{4,10})\b/', $t, $m)) $o['codigo_afectado'] = strtoupper($m[1]);
    if (preg_match('/(?:celular|cel|rpc|anexo|tel[eé]fono)\.?\s*:?\s*(\+?\d[\d\s\-]{2,13}\d)/iu', $t, $m)
        || preg_match('/(?<!\d)(9\d{8})(?!\d)/', $t, $m)) $o['anexo_rpc'] = preg_replace('/\s+/', '', $m[1]);
    if (preg_match('/\bsede\s*:?\s*([\p{L} ]{3,40}?)(?=\s*(?:,|\.|;|$|\sy\s|\scorreo|\sc[oó]digo|\scelular))/iu', $t, $m)) $o['sede'] = trim($m[1]);
    // Nombre: primer tramo antes de la primera coma, si hay otros datos en el mensaje
    if (count($o) >= 2 && strpos($t, ',') !== false) {
        $primero = trim(explode(',', $t, 2)[0]);
        if (preg_match('/^[\p{L}][\p{L} .\'\-]{2,59}$/u', $primero)) $o['usuario_afectado'] = $primero;
    }
    return $o;
}

// ------------------------------------------------------------
// TRAZA DE PRUEBAS DEL GUION PASO A PASO
// El servidor anota cada respuesta sí/no del usuario ("1s,2s,3n,3n" = paso 1 sí, paso 2 sí, paso 3 no, paso 3 no
// otra vez). Así el ticket sabe EXACTAMENTE qué se probó y qué se descartó, sin depender de lo que "recuerde" la IA.
// ------------------------------------------------------------

// Anota la respuesta del usuario al paso $n. Si el mensaje no es una respuesta al paso (cancelar, ticket, no se
// entiende), no anota nada.
function registrarTrazaGuion(array $borrador, int $n, int $totalPasos, string $texto): array {
    $sn = respuestaDePaso($texto);
    if ($sn === null) return $borrador;
    $n = max(1, min($n, max(1, $totalPasos)));
    $traza = trim((string) ($borrador['traza_guion'] ?? ''));
    $traza .= ($traza !== '' ? ',' : '') . $n . ($sn ? 's' : 'n');
    while (strlen($traza) > 480 && strpos($traza, ',') !== false) $traza = substr($traza, strpos($traza, ',') + 1);   // conserva lo más reciente
    $borrador['traza_guion'] = $traza;
    return $borrador;
}

// Traduce la traza a líneas legibles con el texto real de cada paso. Devuelve ['hay' => bool, 'lineas' => [...], 'texto' => string].
function expandirTrazaGuion(array $caso, string $traza): array {
    $pasos = pasosDeCaso($caso);
    $total = count($pasos);
    $porPaso = [];
    foreach (explode(',', $traza) as $tok) {
        if (preg_match('/^(\d+)([sn])$/', trim($tok), $m)) $porPaso[(int) $m[1]][] = $m[2];
    }
    ksort($porPaso);
    $lineas = [];
    foreach ($porPaso as $n => $resp) {
        $txt = $pasos[$n - 1] ?? ('paso ' . $n);
        $ult = end($resp);
        if ($total > 0 && $n === $total) {   // el último paso pregunta "¿ya funciona?"
            $res = $ult === 's' ? 'el problema quedó resuelto' : 'el problema continúa tras este paso';
        } elseif (count($resp) === 1) {
            $res = $ult === 's' ? 'OK' : 'NO pudo hacerlo';
        } else {
            $res = $ult === 's' ? 'falló al primer intento y pudo tras recibir ayuda' : 'NO pudo hacerlo ni tras recibir ayuda';
        }
        $lineas[] = "Paso $n ($txt): $res";
    }
    return ['hay' => !empty($lineas), 'lineas' => $lineas, 'texto' => implode("\n", $lineas)];
}

// ------------------------------------------------------------
// PRIORIDAD DEL TICKET
// Parte de la prioridad del caso de la base de conocimiento y SOLO puede subir por urgencia real (triaje) o por la
// sugerencia del revisor. Si el usuario resolvió el problema, el ticket es de registro: Baja.
// ------------------------------------------------------------
function nivelPrioridad(string $p): int {
    return ['Baja' => 1, 'Media' => 2, 'Alta' => 3][$p] ?? 2;
}

function prioridadFinal(string $base, string $urgencia, bool $resuelto, ?string $sugeridaRevisor = null): string {
    if ($resuelto) return 'Baja';
    $n = nivelPrioridad($base);
    if (in_array($urgencia, ['alta', 'critica'], true)) $n = max($n, 3);
    if ($sugeridaRevisor !== null) $n = max($n, nivelPrioridad($sugeridaRevisor));
    return [1 => 'Baja', 2 => 'Media', 3 => 'Alta'][$n];
}

// Mantiene la urgencia más alta vista en toda la conversación.
function mayorUrgencia(?string $a, ?string $b): ?string {
    $orden = ['baja' => 1, 'media' => 2, 'alta' => 3, 'critica' => 4];
    $a = isset($orden[(string) $a]) ? $a : null;
    $b = isset($orden[(string) $b]) ? $b : null;
    if ($a === null) return $b;
    if ($b === null) return $a;
    return $orden[$a] >= $orden[$b] ? $a : $b;
}


// ------------------------------------------------------------
// SLA (tiempo estimado de primera respuesta) y prioridad en texto
// ------------------------------------------------------------
function prioridadTexto($p): string {
    if (is_numeric($p)) return [1 => 'Alta', 2 => 'Media', 3 => 'Baja'][(int) $p] ?? 'Media';   // incidencias guardan 1/2/3
    return in_array((string) $p, ['Alta', 'Media', 'Baja'], true) ? (string) $p : 'Media';
}

function slaHoras(string $prioridad): int {
    return ['Alta' => SLA_HORAS_ALTA, 'Media' => SLA_HORAS_MEDIA, 'Baja' => SLA_HORAS_BAJA][$prioridad] ?? SLA_HORAS_MEDIA;
}

function slaTexto(string $prioridad): string {
    $h = slaHoras($prioridad);
    return $h >= 24 && $h % 24 === 0 ? ($h / 24) . ($h === 24 ? ' día hábil' : ' días hábiles') : "$h " . ($h === 1 ? 'hora hábil' : 'horas hábiles');
}

// Fecha límite de la primera respuesta (horas corridas desde la creación) y si ya venció.
function estadoSla(string $creadoEn, string $prioridad, string $estado): array {
    $vence = strtotime($creadoEn) + slaHoras($prioridad) * 3600;
    $cerrado = in_array($estado, ['Resuelto'], true);
    return ['vence' => date('Y-m-d H:i:s', $vence), 'vencido' => !$cerrado && time() > $vence, 'restante_min' => $cerrado ? null : (int) round(($vence - time()) / 60)];
}
