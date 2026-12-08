<?php
// ============================================================
// Sirve las imágenes de la base de conocimiento (caso_1.jpg, ...).
// Esa carpeta no es pública, así que se entregan por aquí (requiere sesión).
// GET /api/imagen_kb.php?f=caso_1.jpg   (nombres tipo caso_N.jpg, caso_excel.png, caso_wifi.png...)
// ============================================================

require_once __DIR__ . '/../config.php';
usuarioLogueado();

$f = $_GET['f'] ?? '';
if (!preg_match('/^caso_[A-Za-z0-9_]+\.(jpg|jpeg|png)$/i', $f)) { http_response_code(400); exit; }

$ruta = RUTA_BASE_CONOCIMIENTO . '/' . $f;
if (!is_file($ruta)) { http_response_code(404); exit; }

header('Content-Type: ' . (strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'png' ? 'image/png' : 'image/jpeg'));
header('Content-Length: ' . filesize($ruta));
header('Cache-Control: private, max-age=3600');
readfile($ruta);