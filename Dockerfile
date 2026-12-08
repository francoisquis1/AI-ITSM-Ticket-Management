# ============================================================
# Imagen de la Mesa de Ayuda para Azure App Service (Linux, contenedor) o cualquier host Docker.
#   docker build -t mesa-ayuda .
#   docker run -p 8080:80 -e DB_HOST=... -e DB_PASS=... -e GEMINI_API_KEYS=... -e CLAVE_USUARIO=... mesa-ayuda
# Estructura dentro del contenedor:
#   /var/www/app/public   <- única carpeta pública (HTML, CSS, JS)       -> https://tu-sitio/
#   /var/www/app/api      <- endpoints PHP                               -> https://tu-sitio/api/...
#   /var/www/app/config.php, base_conocimiento/, sql/, scripts/          -> NO accesibles desde internet
# ============================================================
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates curl libicu-dev \
 && docker-php-ext-install pdo_mysql intl opcache \
 && a2enmod headers \
 && a2dissite 000-default \
 && apt-get purge -y --auto-remove libicu-dev \
 && rm -rf /var/lib/apt/lists/*

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-mesa.ini
COPY docker/apache-vhost.conf /etc/apache2/sites-available/mesa.conf
RUN a2ensite mesa

WORKDIR /var/www/app
COPY config.php ./
COPY api ./api
COPY public ./public
COPY base_conocimiento ./base_conocimiento
COPY sql ./sql
COPY scripts ./scripts
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh && chown -R www-data:www-data /var/www/app

# Valores por defecto seguros para producción (se pueden sobrescribir con variables de entorno)
ENV APP_ENTORNO=produccion \
    TRUST_PROXY=1 \
    SESSION_DRIVER=db \
    DB_SSL=1 \
    AUTO_MIGRAR=1 \
    MIGRAR_ESPERA_SEG=60

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 \
  CMD curl -fsS -o /dev/null http://localhost/api/salud.php || exit 1

ENTRYPOINT ["entrypoint.sh"]
