#!/bin/bash
# Arranque del contenedor: aplica las migraciones de la base de datos y levanta Apache.
set -e
if [ "${AUTO_MIGRAR:-1}" = "1" ]; then
  echo "[entrypoint] aplicando migraciones de la base de datos..."
  php /var/www/app/scripts/migrar.php || echo "[entrypoint] AVISO: las migraciones no terminaron; la app arranca igual (revisa /api/salud.php?detalle)"
fi
echo "[entrypoint] iniciando Apache"
exec apache2-foreground
