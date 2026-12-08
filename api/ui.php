<?php
// ============================================================
// Todo lo que el FRONT necesita además del texto de la respuesta, y los mensajes detallados que arma el
// SERVIDOR con datos reales (no los inventa la IA):
//   - cabeceraCaso():           "Identifiqué tu caso: ... Son 6 pasos (unos 5 minutos)"
//   - mensajeConfirmacion():    resumen de lo que se va a registrar, antes de crear el ticket
//   - mensajeCierreDetallado(): resumen del ticket creado + SLA + qué sigue
//   - construirUi():            objeto "ui" (etapa, chips, progreso del guion, formulario, confirmación, tarjeta de ticket)
// ============================================================

require_once __DIR__ . '/validaciones.php';

// "IMPRESORA - NO IMPRIME" -> "Impresora · no imprime"
function tituloCaso(array $caso): string {
    $t = trim((string) ($caso['CATEGORIA_TICKET'] ?? ''));
    if ($t === '') return 'Incidencia general';
    $partes = array_map('trim', preg_split('/\s+-\s+/', $t));
    $partes = array_map(fn($p) => mb_strtolower($p), $partes);
    $partes[0] = mb_convert_case($partes[0], MB_CASE_TITLE);
    return implode(' · ', $partes);
}

function areaLegible(array $caso): string {
    $a = trim((string) ($caso['AREA_DESTINO'] ?? ''));
    return $a !== '' ? mb_convert_case(mb_strtolower($a), MB_CASE_TITLE) : 'Soporte N1';
}

// Introducción del caso (se muestra con el paso 1 del guion). Todo sale del catálogo: pasos, nivel, categoría.
function cabeceraCaso(array $caso, int $totalPasos): string {
    $minutos = max(2, (int) ceil($totalPasos * 1.2));
    $nivel = trim((string) ($caso['NIVEL_SOPORTE'] ?? ''));
    return '🔎 **Identifiqué tu caso:** ' . tituloCaso($caso) . ($nivel !== '' ? " (soporte $nivel)" : '') . ".\n"
        . "Son **$totalPasos pasos** y tomará unos **$minutos minutos**. Te iré preguntando uno por uno. "
        . 'Puedes escribir *ticket* para derivarlo a un analista o *cancelar* para salir.';
}

// Tiempo de respuesta que ve el USUARIO: si el caso del catálogo trae su propio "tiempo estimado: ..." (en MENSAJE_TICKET) manda
// ese; si no, el SLA genérico de la prioridad. Así nunca se le dicen dos tiempos distintos.
function slaMostrado(array $caso, string $prioridad): string {
    if ($caso && preg_match('/tiempo estimado:\s*([^).]+)/iu', (string) ($caso['MENSAJE_TICKET'] ?? ''), $m)) return trim($m[1]);
    return slaTexto($prioridad);
}

function resumenCorto(string $t, int $max = 240): string {
    $t = trim(preg_replace('/\s+/u', ' ', $t));
    return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t;
}

// "1s,2s,3n" -> "Paso 1 ✔ · Paso 2 ✔ · Paso 3 ✘" (el último paso significa "¿ya funciona?")
function resumenTraza(string $traza, int $totalPasos): string {
    $estado = [];
    foreach (explode(',', $traza) as $tok) if (preg_match('/^(\d+)([sn])$/', trim($tok), $m)) $estado[(int) $m[1]] = $m[2];
    ksort($estado);
    $o = [];
    foreach ($estado as $n => $r) $o[] = ($totalPasos > 0 && $n === $totalPasos) ? ($r === 's' ? 'Resuelto ✔' : 'Sigue el problema ✘') : "Paso $n " . ($r === 's' ? '✔' : '✘');
    return implode(' · ', $o);
}

function lineaContacto(array $b, array $perfil): string {
    $p = [];
    if (!empty($b['anexo_rpc'])) $p[] = $b['anexo_rpc'];
    if (!empty($b['correo']))    $p[] = $b['correo'];
    $sede = !empty($b['sede']) ? $b['sede'] : (string) ($perfil['sede'] ?? '');
    if ($sede !== '') $p[] = 'Sede ' . mb_strtoupper($sede);
    return $p ? implode(' · ', $p) : 'sin indicar';
}

// ------------------------------------------------------------
// ¿Qué quiere hacer el usuario cuando se le muestra el resumen? confirmar | corregir | cancelar | otro
// ------------------------------------------------------------
function intencionConfirmacion(string $texto): string {
    $t = trim(preg_replace('/[^a-z0-9 ]/u', ' ', normalizarTexto($texto)));
    $t = trim(preg_replace('/\s+/', ' ', $t));
    if ($t === '') return 'otro';
    if (preg_match('/\b(cancelar|cancela|olvidalo|dejalo|ya no quiero)\b/', $t)) return 'cancelar';
    if (preg_match('/\b(corregir|corrijo|cambiar|cambio|modificar|editar|me equivoque|incorrecto|no es correcto|esta mal|estan mal)\b/', $t)) return 'corregir';
    if (preg_match('/^(si|sii|sip|ok|okey|dale|correcto|listo|adelante|perfecto|confirmo|confirmar|crear|crealo|crear ticket|genera|generalo)( |$)|\b(confirmo|crear (el )?ticket|todo (bien|correcto)|esta bien)\b/', $t)) return 'confirmar';
    if (preg_match('/^(no|nop|nel)( |$)/', $t)) return 'corregir';
    return 'otro';
}

// ------------------------------------------------------------
// Mensaje de confirmación (antes de crear el ticket)
// ------------------------------------------------------------
function mensajeConfirmacion(array $b, array $perfil, array $caso, array $calidad, string $descripcion, string $prioridad): string {
    $afectado = trim(($b['usuario_afectado'] ?? '') . (!empty($b['codigo_afectado']) ? ' (' . $b['codigo_afectado'] . ')' : ''));
    $l = ['**📝 Revisa tu solicitud antes de crear el ticket**', ''];
    $l[] = '• **Problema:** ' . resumenCorto($descripcion, 300);
    if (!empty($caso)) $l[] = '• **Categoría:** ' . tituloCaso($caso);
    $l[] = '• **Afectado:** ' . ($afectado !== '' ? $afectado : 'sin indicar');
    $l[] = '• **Contacto:** ' . lineaContacto($b, $perfil);
    foreach (['hostname' => 'Equipo', 'ip' => 'IP', 'n_inventario' => 'N° inventario', 'n_serie' => 'N° serie', 'aplicacion_servicio' => 'Aplicación'] as $k => $et) {
        if (!empty($b[$k])) $l[] = "• **$et:** " . $b[$k];
    }
    $urg = ['critica' => 'Crítica', 'alta' => 'Alta'][$b['urgencia'] ?? ''] ?? null;
    if ($urg !== null) $l[] = "• **Urgencia detectada:** $urg";
    $l[] = "• **Prioridad estimada:** $prioridad · primera respuesta en " . slaMostrado($caso, $prioridad);
    $l[] = '';
    $l[] = "**Calidad del registro:** {$calidad['puntaje']}%" . ($calidad['mejoras'] ? ' · para que el analista te ayude más rápido puedes agregar: ' . implode('; ', array_map('mb_strtolower', $calidad['mejoras'])) . '.' : ' · ¡muy completo!');
    $l[] = '';
    $l[] = '¿Todo correcto? **Confirma** para crear el ticket, **corrige** algún dato o escribe aquí cualquier detalle que quieras agregar.';
    return implode("\n", $l);
}

// ------------------------------------------------------------
// Mensaje final detallado (ticket creado)
// $c: caso, codigo, esNuevo, resuelto, prioridad, estado, borrador, perfil, descripcion, calidad
// ------------------------------------------------------------
function mensajeCierreDetallado(array $c): string {
    $caso = $c['caso']; $b = $c['borrador']; $codigo = $c['codigo'];
    if (!$c['esNuevo']) {
        return "Ya tenías un ticket abierto para este mismo caso: **$codigo**. No creé uno nuevo para evitar duplicados; el analista ya lo tiene en su lista.\n\n"
             . 'Si tienes información nueva, avísale por tu anexo o correo indicando ese número. Puedes ver su estado en **Mis solicitudes**.';
    }
    if ($c['resuelto'])          $base = "¡Qué bueno que se solucionó! Igual dejé registrado tu caso con el ticket **$codigo**.";
    elseif ($caso)               $base = mensajeTicket($caso, $codigo);
    else                         $base = "Listo, registré tu caso con el ticket **$codigo** y lo derivé a Soporte N1 para su revisión.";

    $l = [$base, '', '**📋 Resumen de tu registro**'];
    $l[] = "• **Ticket:** $codigo · **Prioridad:** {$c['prioridad']} · **Estado:** {$c['estado']}";
    $nivel = trim((string) ($caso['NIVEL_SOPORTE'] ?? ''));
    $l[] = '• **Lo atiende:** ' . ($caso ? areaLegible($caso) : 'Soporte N1') . ($nivel !== '' ? " ($nivel)" : '');
    $l[] = '• **Qué reportaste:** ' . resumenCorto($c['descripcion'], 260);
    $l[] = '• **Contacto:** ' . lineaContacto($b, $c['perfil']);
    $pasos = $caso ? count(pasosDeCaso($caso)) : 0;
    $tz = !empty($b['traza_guion']) ? resumenTraza((string) $b['traza_guion'], $pasos) : '';
    if ($tz !== '') $l[] = '• **Pruebas realizadas:** ' . $tz;

    $l[] = '';
    if ($c['resuelto']) {
        $l[] = '**✅ Qué sigue**';
        $l[] = '• Quedó registrado como **resuelto**; no necesitas hacer nada más.';
        $l[] = '• Si el problema vuelve, escríbeme de nuevo y generamos un ticket nuevo.';
    } else {
        $l[] = '**⏱️ Qué sigue**';
        if (!preg_match('/\b(hora|minuto|d[ií]a)s?\b/iu', $base)) $l[] = '• Primera respuesta estimada: dentro de **' . slaMostrado($caso, $c['prioridad']) . '** (prioridad ' . $c['prioridad'] . ').';
        $contacto = array_filter([$b['anexo_rpc'] ?? '', $b['correo'] ?? '']);
        $l[] = '• Te contactarán' . ($contacto ? ' al **' . implode('** o a **', $contacto) . '**' : '') . '. Procura estar disponible y mantener tu equipo encendido y conectado a la red.';
        $l[] = "• Sigue el estado en **Mis solicitudes** con el número $codigo.";
    }
    return implode("\n", $l);
}

// ------------------------------------------------------------
// Objeto "ui" de la respuesta
// $p: etapa, casoId, caso, etapaCaso (p. ej. "paso3r"), faltan[], borrador, perfil, errores[], calidad, ticket
// etapa: conversando | aclarar | guion | datos | confirmar | creado | cancelado | saludo
// ------------------------------------------------------------
function chip(string $texto, ?string $valor = null, string $tipo = 'enviar'): array {
    return ['texto' => $texto, 'valor' => $valor ?? $texto, 'tipo' => $tipo];
}

function construirUi(array $p): array {
    $ui = ['etapa' => $p['etapa'], 'chips' => [], 'guion' => null, 'formulario' => null, 'confirmacion' => null, 'ticket' => null,
           'urgencia' => $p['borrador']['urgencia'] ?? null, 'caso' => null];
    $caso = $p['caso'] ?? [];
    if ($caso && !empty($p['casoId'])) {
        $ui['caso'] = ['id' => $p['casoId'], 'titulo' => tituloCaso($caso), 'nivel' => $caso['NIVEL_SOPORTE'] ?? null, 'area' => areaLegible($caso)];
    }
    $opcionales = ['mensaje_error', 'cuando_empezo', 'pruebas_previas', 'impacto'];

    switch ($p['etapa']) {
        case 'guion':
            if ($caso && preg_match('/^paso(\d+)(r?)$/', (string) ($p['etapaCaso'] ?? ''), $m)) {
                $total = count(pasosDeCaso($caso));
                $ui['guion'] = ['paso' => min((int) $m[1], max(1, $total)), 'total' => $total, 'reintento' => $m[2] === 'r', 'titulo' => tituloCaso($caso)];
            }
            $ui['chips'] = [chip('Sí', 'sí'), chip('No', 'no'), chip('Derivar a un analista', 'ticket'), chip('Salir', 'cancelar')];
            break;
        case 'conversando':
            if ($caso) $ui['chips'] = [chip('Ya funcionó', 'ya funcionó'), chip('Sigue igual', 'no funcionó'), chip('Derivar a un analista', 'ticket')];
            break;
        case 'datos':
            $ui['formulario'] = esquemaFormulario($p['faltan'] ?? [], $opcionales, $p['borrador'], $p['perfil'], $p['errores'] ?? []);
            $ui['chips'] = [chip('Cancelar', 'cancelar')];
            break;
        case 'confirmar':
            $todos = array_values(array_unique(array_merge(datosBaseTicket(), $caso['DATOS_OBLIGATORIOS'] ?? [])));
            $todos = array_values(array_diff($todos, ['descripcion']));
            $ui['formulario'] = esquemaFormulario($todos, $opcionales, $p['borrador'], $p['perfil'], $p['errores'] ?? []);
            $ui['confirmacion'] = ['calidad' => $p['calidad'] ?? null, 'prioridad' => $p['prioridad'] ?? null, 'sla' => isset($p['prioridad']) ? slaMostrado($caso, $p['prioridad']) : null];
            $ui['chips'] = [chip('✅ Confirmar y crear ticket', 'confirmo'), chip('✏️ Corregir datos', 'corregir', 'formulario'),
                            chip('➕ Agregar detalle', 'detalle', 'enfocar'), chip('Cancelar', 'cancelar')];
            break;
        case 'creado':
            $ui['ticket'] = $p['ticket'] ?? null;
            break;
    }
    return $ui;
}
