<?php
// ============================================================
// Validaciones del asistente:
//   - validarMensajeEntrada():  lo que escribe el usuario en el chat (largo, caracteres raros, spam)
//   - validarDatoTicket():      cada dato del ticket (celular, correo, IP, hostname, sede...) con su NORMALIZACIÓN
//   - normalizarBorrador():     aplica lo anterior a todo el borrador y devuelve los motivos de rechazo
//   - evaluarCalidadTicket():   puntaje 0-100 de qué tan completo está el ticket + qué mejorar
//   - esquemaFormulario():      describe el formulario que dibuja el front (con las mismas reglas)
// Estas reglas son las ÚNICAS que mandan: el front solo las repite para avisar antes de enviar.
// ============================================================

require_once __DIR__ . '/helpers.php';

// ------------------------------------------------------------
// Entrada del chat
// ------------------------------------------------------------
// Quita caracteres de control/invisibles (conserva saltos de línea y tabulaciones) y recorta el largo.
function limpiarEntradaTexto(string $s, int $max, bool $multilinea = true): string {
    if (class_exists('Normalizer')) { $n = Normalizer::normalize($s, Normalizer::FORM_C); if ($n !== false) $s = $n; }
    $s = preg_replace('/[^\P{C}\n\t]+/u', '', $s) ?? '';
    $s = str_replace("\t", ' ', $s);
    $s = $multilinea ? preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $s)) : preg_replace('/\s+/u', ' ', $s);
    return mb_substr(trim((string) $s), 0, $max);
}

// Devuelve ['ok' => bool, 'texto' => string, 'error' => string, 'sospechoso' => bool].
function validarMensajeEntrada($m): array {
    $r = ['ok' => false, 'texto' => '', 'error' => '', 'sospechoso' => false];
    if (!is_string($m)) { $r['error'] = 'Escribe tu consulta.'; return $r; }
    if (mb_strlen($m) > MAX_MENSAJE_CHARS * 2) { $r['error'] = 'Tu mensaje es demasiado largo. Resúmelo (máximo ' . MAX_MENSAJE_CHARS . ' caracteres).'; return $r; }
    $t = limpiarEntradaTexto($m, MAX_MENSAJE_CHARS + 1);
    if ($t === '') { $r['error'] = 'Escribe tu consulta.'; return $r; }
    if (mb_strlen($t) > MAX_MENSAJE_CHARS) { $r['error'] = 'Tu mensaje es demasiado largo (máximo ' . MAX_MENSAJE_CHARS . ' caracteres). Resúmelo o envíalo en partes.'; return $r; }
    if (!preg_match('/[\p{L}\p{N}]/u', $t)) { $r['error'] = 'Escribe tu consulta con palabras para poder ayudarte.'; return $r; }
    if (preg_match('/(.)\1{29,}/us', $t)) { $r['error'] = 'Tu mensaje parece tener caracteres repetidos. Escríbelo de nuevo, por favor.'; return $r; }
    // Intentos típicos de manipular al modelo: no se bloquean (los agentes tratan todo como DATOS), solo se marcan para el log.
    $r['sospechoso'] = (bool) preg_match('/\b(ignora|olvida|ignore|disregard)\b.{0,40}\b(instrucciones|reglas|prompt|instructions|rules)\b|\bsystem prompt\b|\bact(ua|úa) como\b/iu', $t);
    $r['ok'] = true; $r['texto'] = $t;
    return $r;
}

// ------------------------------------------------------------
// Datos del ticket
// ------------------------------------------------------------
function listaCorreosDesechables(): array {
    return ['mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'yopmail.com', 'trashmail.com', 'getnada.com', 'sharklasers.com'];
}

// Celular / anexo / fijo. Devuelve los dígitos normalizados o null si no es válido.
function normalizarTelefono(string $v): ?string {
    if (!preg_match('/^\+?[\d\s\-().]+$/', trim($v))) return null;
    $d = preg_replace('/\D/', '', $v);
    if (TEL_PAIS === 'PE') {
        if (strlen($d) === 11 && str_starts_with($d, '51')) $d = substr($d, 2);       // +51 987 654 321
        if (preg_match('/^9\d{8}$/', $d)) return $d;                                    // celular
        if (preg_match('/^\d{3,6}$/', $d)) return $d;                                   // anexo
        if (preg_match('/^0\d{7,9}$/', $d)) return $d;                                  // fijo con código de ciudad (01xxxxxxx)
        return null;
    }
    return preg_match('/^\d{6,15}$/', $d) ? $d : null;
}

// ¿La sede está en la lista permitida? [valorCanonico|null, sugerencia|null]. Sin lista, se acepta cualquier sede.
function normalizarSede(string $v): array {
    $v = trim($v);
    if (!SEDES_VALIDAS) return [$v, null];
    $n = normalizarTexto($v);
    foreach (SEDES_VALIDAS as $s) if (normalizarTexto($s) === $n) return [$s, null];
    $mejor = null; $dist = 99;
    foreach (SEDES_VALIDAS as $s) { $d = levenshtein($n, normalizarTexto($s)); if ($d < $dist) { $dist = $d; $mejor = $s; } }
    return [null, ($mejor !== null && $dist <= max(2, intdiv(strlen($n), 3))) ? $mejor : null];
}

function tituloNombre(string $v): string {
    $t = mb_convert_case(mb_strtolower($v), MB_CASE_TITLE);
    return preg_replace_callback('/(?<= )(De|Del|La|Las|Los|Y|E)(?= )/u', fn($m) => mb_strtolower($m[0]), $t);   // "de los", "del", "y" en minúscula
}

// Valida y normaliza UN dato. Devuelve [motivoDelRechazo|null, valorNormalizado].
function validarDatoTicket(string $k, string $v, array $perfil = []): array {
    $v = limpiarEntradaTexto($v, 500, false);
    if ($v === '') return [null, ''];
    switch ($k) {
        case 'usuario_afectado':
            if (preg_match('/^(yo|soy yo|yo mismo|yo misma|mi|mio|mía|mia)$/iu', $v) && !empty($perfil['nombre'])) return [null, (string) $perfil['nombre']];
            if (!preg_match('/^[\p{L}][\p{L} .\'\-]{1,78}$/u', $v) || !preg_match('/\p{L}{2,}/u', $v)) return ['escribe el nombre completo, solo con letras (o "yo" si eres tú)', ''];
            return [null, tituloNombre($v)];
        case 'codigo_afectado':
            return preg_match('/^[A-Za-z0-9._\-]{3,30}$/', $v) ? [null, $v] : ['el código solo lleva letras, números, punto, guion o guion bajo (3 a 30 caracteres)', ''];
        case 'anexo_rpc':
            $t = normalizarTelefono($v);
            return $t !== null ? [null, $t] : [TEL_PAIS === 'PE'
                ? 'debe ser un celular de 9 dígitos que empiece con 9 (ej: 987654321) o un anexo de 3 a 6 dígitos (ej: 4521)'
                : 'debe ser un número de teléfono válido (solo dígitos)', ''];
        case 'correo':
            $c = mb_strtolower($v);
            if (strlen($c) > 120 || !filter_var($c, FILTER_VALIDATE_EMAIL)) return ['no parece un correo válido (ejemplo: nombre@empresa.com)', ''];
            $dom = substr(strrchr($c, '@'), 1);
            if (in_array($dom, listaCorreosDesechables(), true)) return ['usa tu correo de trabajo (no se aceptan correos temporales)', ''];
            if (CORREO_DOMINIOS) {
                $ok = false;
                foreach (CORREO_DOMINIOS as $d) { $d = mb_strtolower($d); if ($dom === $d || str_ends_with($dom, '.' . $d)) { $ok = true; break; } }
                if (!$ok) return ['usa tu correo corporativo (@' . CORREO_DOMINIOS[0] . ')', ''];
            }
            return [null, $c];
        case 'sede':
            if (!preg_match('/\p{L}{3,}/u', $v)) return ['escribe el nombre de tu sede', ''];
            [$canon, $sug] = normalizarSede($v);
            if ($canon !== null) return [null, $canon];
            return ['la sede no está en la lista (' . implode(', ', SEDES_VALIDAS) . ')' . ($sug ? ". ¿Quisiste decir $sug?" : ''), ''];
        case 'ip':
            if (!filter_var($v, FILTER_VALIDATE_IP) || in_array($v, ['0.0.0.0', '255.255.255.255'], true)) return ['no es una dirección IP válida (ejemplo: 10.20.30.40)', ''];
            return [null, $v];
        case 'hostname':
            return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9\-]{0,62})(?:\.[A-Za-z0-9\-]{1,63}){0,4}$/', $v) ? [null, strtoupper($v)] : ['el nombre del equipo solo lleva letras, números y guiones (ejemplo: LAP-LIM-0231)', ''];
        case 'n_inventario':
            return preg_match('/^[A-Za-z0-9][A-Za-z0-9\-_\/.]{2,29}$/', $v) ? [null, strtoupper($v)] : ['el N° de inventario debe tener de 3 a 30 caracteres (letras, números, guion)', ''];
        case 'n_serie':
            return preg_match('/^[A-Za-z0-9][A-Za-z0-9\-]{3,39}$/', $v) ? [null, strtoupper($v)] : ['el N° de serie debe tener de 4 a 40 caracteres (letras, números, guion)', ''];
        case 'activo_claro':
            $n = strtoupper(normalizarTexto($v));
            return in_array($n, ['SI', 'NO'], true) ? [null, $n] : ['responde SI o NO', ''];
        case 'aplicacion_servicio':
            return [null, mb_substr($v, 0, 100)];
        case 'mensaje_error': case 'cuando_empezo': case 'pruebas_previas': case 'impacto':
            return [null, mb_substr($v, 0, 300)];
    }
    return [null, mb_substr($v, 0, 500)];
}

// Valida y normaliza todos los campos de ticket presentes en el borrador.
// Devuelve [borradorNormalizado, ['campo' => 'motivo', ...]]; los datos inválidos se QUITAN (se vuelven a pedir).
function normalizarBorrador(array $b, array $perfil = []): array {
    $malos = [];
    foreach (['usuario_afectado', 'codigo_afectado', 'anexo_rpc', 'sede', 'correo', 'ip', 'hostname', 'n_inventario', 'n_serie', 'activo_claro',
              'aplicacion_servicio', 'mensaje_error', 'cuando_empezo', 'pruebas_previas', 'impacto'] as $k) {
        if (!isset($b[$k]) || trim((string) $b[$k]) === '') { unset($b[$k]); continue; }
        [$motivo, $valor] = validarDatoTicket($k, (string) $b[$k], $perfil);
        if ($motivo !== null) { $malos[$k] = $motivo; unset($b[$k]); }
        elseif ($valor === '') unset($b[$k]);
        else $b[$k] = $valor;
    }
    return [$b, $malos];
}

// ------------------------------------------------------------
// Calidad del ticket (0-100): qué tan fácil se lo pone al analista
// ------------------------------------------------------------
function evaluarCalidadTicket(array $b, string $descripcion, bool $tienePruebas, bool $resuelto = false): array {
    $tiene = fn($k) => trim((string) ($b[$k] ?? '')) !== '';
    $checks = [
        [mb_strlen(trim($descripcion)) >= 40,                                              20, 'Describe con más detalle qué es lo que falla'],
        [$tiene('mensaje_error') || $tiene('aplicacion_servicio') || mb_strlen($descripcion) >= 100, 10, 'Indica el mensaje de error o la aplicación afectada'],
        [$tiene('cuando_empezo'),                                                          10, 'Indica desde cuándo ocurre'],
        [$tienePruebas || $tiene('pruebas_previas'),                                       15, 'Cuenta qué pruebas ya hiciste (reiniciar, otra red, etc.)'],
        [$tiene('impacto'),                                                                10, 'Indica cómo te afecta (¿puedes seguir trabajando?)'],
        [$tiene('anexo_rpc') && validarDatoTicket('anexo_rpc', (string) ($b['anexo_rpc'] ?? ''))[0] === null, 15, 'Agrega un celular o anexo de contacto'],
        [$tiene('correo') && validarDatoTicket('correo', (string) ($b['correo'] ?? ''))[0] === null,         10, 'Agrega un correo de contacto válido'],
        [$tiene('usuario_afectado') && $tiene('codigo_afectado'),                          10, 'Completa el nombre y el código del afectado'],
    ];
    $puntaje = 0; $mejoras = [];
    foreach ($checks as [$ok, $pts, $tip]) { if ($ok) $puntaje += $pts; else $mejoras[] = $tip; }
    if ($resuelto) $mejoras = [];   // ticket de registro: no hay nada que mejorar
    return ['puntaje' => $puntaje, 'nivel' => $puntaje >= 80 ? 'alta' : ($puntaje >= 55 ? 'media' : 'baja'), 'mejoras' => array_slice($mejoras, 0, 3)];
}

// ------------------------------------------------------------
// Esquema del formulario que dibuja el front
// ------------------------------------------------------------
function esquemaCampo(string $k): array {
    $m = [
        'usuario_afectado' => ['etiqueta' => 'Nombre completo del afectado', 'tipo' => 'text', 'placeholder' => 'Ej: Ana Ruiz  (si eres tú, escribe «yo»)', 'max' => 80, 'auto' => 'name'],
        'codigo_afectado'  => ['etiqueta' => 'Código de usuario del afectado', 'tipo' => 'text', 'placeholder' => 'Ej: aruiz', 'max' => 30, 'patron' => '^[A-Za-z0-9._\\-]{3,30}$', 'ayuda' => 'Si el afectado eres tú («yo»), se completa solo.'],
        'anexo_rpc'        => ['etiqueta' => 'Celular o anexo de contacto', 'tipo' => 'tel', 'placeholder' => TEL_PAIS === 'PE' ? 'Ej: 987654321 o 4521' : 'Ej: 987654321', 'max' => 16,
                               'patron' => TEL_PAIS === 'PE' ? '^\\+?(51)?\\s?9[\\d\\s\\-]{8,11}$|^\\d{3,6}$|^0[\\d\\s\\-]{7,11}$' : '^\\+?[\\d\\s\\-]{6,18}$', 'auto' => 'tel'],
        'sede'             => ['etiqueta' => 'Sede desde la que escribes', 'tipo' => SEDES_VALIDAS ? 'select' : 'text', 'placeholder' => 'Ej: Lima', 'max' => 60, 'opciones' => SEDES_VALIDAS],
        'correo'           => ['etiqueta' => 'Correo electrónico', 'tipo' => 'email', 'placeholder' => CORREO_DOMINIOS ? 'nombre@' . CORREO_DOMINIOS[0] : 'nombre@empresa.com', 'max' => 120, 'auto' => 'email'],
        'ip'               => ['etiqueta' => 'Dirección IP del equipo', 'tipo' => 'text', 'placeholder' => 'Ej: 10.20.30.40', 'max' => 45],
        'hostname'         => ['etiqueta' => 'Nombre del equipo (hostname)', 'tipo' => 'text', 'placeholder' => 'Ej: LAP-LIM-0231', 'max' => 80],
        'activo_claro'     => ['etiqueta' => '¿Es un activo de la empresa?', 'tipo' => 'select', 'opciones' => ['SI', 'NO']],
        'n_inventario'     => ['etiqueta' => 'N° de inventario', 'tipo' => 'text', 'placeholder' => 'Etiqueta pegada en el equipo', 'max' => 30],
        'n_serie'          => ['etiqueta' => 'N° de serie', 'tipo' => 'text', 'placeholder' => 'Ej: 5CG1234ABC', 'max' => 40],
        'aplicacion_servicio' => ['etiqueta' => 'Aplicación o servicio', 'tipo' => 'text', 'placeholder' => 'Ej: Outlook, Teams, VPN', 'max' => 100],
        'mensaje_error'    => ['etiqueta' => 'Mensaje de error (si lo hay)', 'tipo' => 'textarea', 'placeholder' => 'Copia el texto del error tal como aparece', 'max' => 300],
        'cuando_empezo'    => ['etiqueta' => '¿Desde cuándo ocurre?', 'tipo' => 'text', 'placeholder' => 'Ej: desde ayer en la tarde', 'max' => 300],
        'pruebas_previas'  => ['etiqueta' => 'Lo que ya probaste', 'tipo' => 'text', 'placeholder' => 'Ej: reinicié la PC y cambié de red', 'max' => 300],
        'impacto'          => ['etiqueta' => '¿Cómo te afecta?', 'tipo' => 'text', 'placeholder' => 'Ej: no puedo atender clientes', 'max' => 300],
    ];
    return $m[$k] ?? ['etiqueta' => (camposBorrador()[$k] ?? $k), 'tipo' => 'text', 'max' => 100];
}

// $requeridos: campos que faltan (obligatorios). $opcionales: detalles que mejoran el ticket. $errores: ['campo' => 'motivo'].
function esquemaFormulario(array $requeridos, array $opcionales, array $borrador, array $perfil, array $errores = []): array {
    $armar = function (array $keys, bool $req) use ($borrador, $perfil, $errores): array {
        $o = [];
        foreach ($keys as $k) {
            $c = esquemaCampo($k) + ['campo' => $k];
            $c['campo'] = $k; $c['requerido'] = $req;
            $c['valor'] = (string) ($borrador[$k] ?? '');
            if ($c['valor'] === '' && $k === 'sede' && !SEDES_VALIDAS && !empty($perfil['sede'])) $c['valor'] = '';   // no se asume la sede
            if (isset($errores[$k])) $c['error'] = $errores[$k];
            $o[] = $c;
        }
        return $o;
    };
    $opc = array_values(array_diff($opcionales, $requeridos));
    return ['requeridos' => $armar($requeridos, true), 'opcionales' => $armar($opc, false)];
}

// Valida lo que envía el formulario del front. Devuelve [valoresLimpios, errores]. Solo acepta campos conocidos.
function validarFormulario($f, array $perfil): array {
    $b = [];
    if (!is_array($f)) return [$b, []];
    foreach (camposExtraibles() as $k) {
        if (isset($f[$k]) && is_scalar($f[$k]) && trim((string) $f[$k]) !== '') $b[$k] = (string) $f[$k];
    }
    return normalizarBorrador($b, $perfil);
}
