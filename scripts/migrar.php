<?php
// ============================================================
// Aplica las migraciones de sql/migraciones/*.sql en orden y recuerda cuáles ya se aplicaron.
//   php scripts/migrar.php
// En Azure lo ejecuta docker/entrypoint.sh al arrancar el contenedor (AUTO_MIGRAR=1).
//  - Espera a que la base de datos acepte conexiones (hasta MIGRAR_ESPERA_SEG, 90 por defecto).
//  - Usa un candado (GET_LOCK) para que dos instancias no migren a la vez.
//  - Es idempotente: ignora "ya existe" (tabla, columna o índice duplicado).
// Sale con código 1 si una migración falla.
// ============================================================
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config.php';

$dir = __DIR__ . '/../sql/migraciones';
$espera = (int) env('MIGRAR_ESPERA_SEG', 90);

// 1) Esperar a la base de datos
$pdo = null; $ultimo = '';
for ($t = 0; $t <= $espera; $t += 3) {
    try { $pdo = conectarDb(); break; } catch (PDOException $e) { $ultimo = $e->getMessage(); fwrite(STDERR, "[migrar] esperando a la base de datos... ($ultimo)\n"); sleep(3); }
}
if ($pdo === null) { fwrite(STDERR, "[migrar] no se pudo conectar: $ultimo\n"); exit(1); }

// 2) Candado
$pdo->query("SELECT GET_LOCK('mesa_ayuda_migrar', 60)")->fetchColumn();

$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migraciones (nombre VARCHAR(100) PRIMARY KEY, aplicada_en DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
$hechas = $pdo->query('SELECT nombre FROM schema_migraciones')->fetchAll(PDO::FETCH_COLUMN);

// Separa un archivo SQL en sentencias (ignora comentarios "-- ..."; no admite procedimientos con DELIMITER).
function sentencias(string $sql): array {
    $limpio = preg_replace('/^\s*--.*$/m', '', $sql);
    return array_values(array_filter(array_map('trim', explode(';', (string) $limpio)), fn($s) => $s !== ''));
}

$archivos = glob($dir . '/*.sql') ?: [];
sort($archivos);
$fallo = false;
foreach ($archivos as $f) {
    $nombre = basename($f);
    if (in_array($nombre, $hechas, true)) { echo "[migrar] $nombre (ya aplicada)\n"; continue; }
    $n = 0;
    foreach (sentencias((string) file_get_contents($f)) as $sql) {
        try { $pdo->exec($sql); $n++; }
        catch (PDOException $e) {
            $codigo = (int) ($e->errorInfo[1] ?? 0);
            if (in_array($codigo, [1050, 1060, 1061], true)) continue;   // tabla / columna / índice ya existen
            fwrite(STDERR, "[migrar] ERROR en $nombre: " . $e->getMessage() . "\n  SQL: " . mb_substr($sql, 0, 200) . "\n");
            $fallo = true; break;
        }
    }
    if ($fallo) break;
    $pdo->prepare('INSERT INTO schema_migraciones (nombre) VALUES (?)')->execute([$nombre]);
    echo "[migrar] $nombre aplicada ($n sentencias)\n";
}
$pdo->query("SELECT RELEASE_LOCK('mesa_ayuda_migrar')")->fetchColumn();
echo $fallo ? "[migrar] terminó con errores\n" : "[migrar] base de datos al día\n";
exit($fallo ? 1 : 0);
