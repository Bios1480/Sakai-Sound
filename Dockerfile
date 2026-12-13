# Render: PHP 8.3 + FrankenPHP + Caddy. El servicio escucha en el PORT asignado por Render.
FROM dunglas/frankenphp:1-php8.3

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_mysql mbstring opcache

WORKDIR /app
COPY app ./app
COPY public ./public
COPY Caddyfile /etc/caddy/Caddyfile
COPY docker/php.ini /usr/local/etc/php/conf.d/99-sakai-sound.ini

ENV SERVER_ROOT=/app/public
EXPOSE 10000

CMD ["frankenphp", "run", "--config", "/etc/caddy/Caddyfile"]
