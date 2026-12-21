# Imagem de PRODUÇÃO do Núcleo Ane (D-91).
#   podman build -f docker/production/Dockerfile --target app -t ane-app .   → php-fpm (API, painel, Horizon, scheduler, Reverb)
#   podman build -f docker/production/Dockerfile --target web -t ane-web .   → nginx (estáticos + proxy para o php-fpm)

# ---------- base: PHP com as extensões e ferramentas de mídia ----------
FROM docker.io/library/php:8.4-fpm-bookworm AS base

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev libicu-dev libzip-dev libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
        poppler-utils qpdf libheif-examples \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install pdo_pgsql pgsql intl zip bcmath pcntl gd exif opcache \
    && rm -rf /var/lib/apt/lists/*

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-ane.ini
COPY docker/production/php-production.ini /usr/local/etc/php/conf.d/zz-ane-production.ini
COPY docker/production/www.conf /usr/local/etc/php-fpm.d/zz-ane.conf
WORKDIR /var/www/html

# ---------- assets: painel React compilado (Vite) ----------
# A configuração de tempo real não entra no build: vai ao navegador em tempo de execução (props `realtime`).
FROM docker.io/library/node:22-bookworm-slim AS assets
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js tsconfig.json ./
COPY resources ./resources
RUN npm run build

# ---------- vendor: dependências sem as de desenvolvimento ----------
FROM base AS vendor
COPY --from=docker.io/library/composer:2 /usr/bin/composer /usr/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends git unzip && rm -rf /var/lib/apt/lists/*
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist
COPY . .
COPY --from=assets /build/public/build ./public/build
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev \
    && php artisan package:discover --ansi \
    && rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php

# ---------- app: php-fpm, usuário sem privilégios ----------
FROM base AS app
COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html
COPY docker/production/entrypoint.sh /usr/local/bin/ane-entrypoint
RUN chmod +x /usr/local/bin/ane-entrypoint \
    && mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache
USER www-data
ENTRYPOINT ["ane-entrypoint"]
CMD ["php-fpm"]

# ---------- web: nginx com os arquivos públicos ----------
FROM docker.io/library/nginx:1.29-bookworm AS web
# Como template: a imagem do nginx troca ${NGINX_LOCAL_RESOLVERS} (e só as variáveis definidas) na partida;
# NGINX_ENTRYPOINT_LOCAL_RESOLVERS faz a imagem preencher essa variável com o DNS do container.
ENV NGINX_ENTRYPOINT_LOCAL_RESOLVERS=1
COPY docker/production/nginx.conf /etc/nginx/templates/default.conf.template
COPY --from=vendor /var/www/html/public /var/www/html/public
