# Imagem de PRODUÇÃO do Núcleo Ane (D-91), um container só, para o Easypanel (ou qualquer host de containers).
#   podman build -f docker/production/Dockerfile -t ane-app .
#
# FrankenPHP (PHP com o servidor HTTP Caddy embutido): não há nginx nem php-fpm. O proxy do host (Traefik do
# Easypanel) fala HTTP com a porta 8080. O supervisor mantém no mesmo container: o servidor web (API e painel),
# o Horizon (filas), o scheduler e o Reverb (tempo real; o Caddy encaminha /app para ele, na mesma origem).
# Migrations NÃO rodam aqui: rode `php artisan migrate --force` como passo separado do deploy.

# ---------- base: PHP (FrankenPHP) com as extensões e ferramentas de mídia ----------
FROM docker.io/dunglas/frankenphp:1-php8.4-bookworm AS base

RUN apt-get update && apt-get install -y --no-install-recommends \
        poppler-utils qpdf libheif-examples supervisor \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_pgsql pgsql intl zip bcmath pcntl gd exif opcache

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-ane.ini
COPY docker/production/php-production.ini /usr/local/etc/php/conf.d/zz-ane-production.ini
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

# ---------- app: o que roda em produção, com usuário sem privilégios ----------
FROM base AS app
# Claude Code CLI, para a conexão "Claude Code (plano pessoal)" em testes (D-118). Fica inerte sem
# ANE_CLAUDE_CODE_ENABLED. Pelo repositório apt não há atualização automática.
RUN install -d -m 0755 /etc/apt/keyrings \
    && curl -fsSL https://downloads.claude.ai/keys/claude-code.asc -o /etc/apt/keyrings/claude-code.asc \
    && echo "deb [signed-by=/etc/apt/keyrings/claude-code.asc] https://downloads.claude.ai/claude-code/apt/stable stable main" \
        > /etc/apt/sources.list.d/claude-code.list \
    && apt-get update && apt-get install -y --no-install-recommends claude-code \
    && rm -rf /var/lib/apt/lists/*
COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html
COPY docker/production/entrypoint.sh /usr/local/bin/ane-entrypoint
COPY docker/production/Caddyfile /etc/caddy/Caddyfile
COPY docker/production/supervisord.conf /etc/supervisor/ane-supervisord.conf
RUN chmod +x /usr/local/bin/ane-entrypoint \
    && mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
        /data/caddy /data/claude /config/caddy \
    && chown -R www-data:www-data storage bootstrap/cache /data /config
# O Caddy guarda estado em XDG_*; o usuário sem privilégios só escreve nesses diretórios.
ENV XDG_DATA_HOME=/data XDG_CONFIG_HOME=/config SERVER_NAME=:8080
# o www-data não tem HOME gravável: o Claude Code guarda o estado dele aqui
ENV CLAUDE_CONFIG_DIR=/data/claude DISABLE_AUTOUPDATER=1
USER www-data
EXPOSE 8080
# A imagem base verifica o admin do Caddy (:2019), que está desligado no Caddyfile: sem esta troca o container
# ficaria "unhealthy" e o Swarm o recriaria em loop. Aqui só conta se o servidor web responde (qualquer status
# HTTP serve: um banco fora do ar não deve reiniciar o container). start-period cobre a subida do PHP.
HEALTHCHECK --interval=15s --timeout=5s --start-period=60s --retries=5 \
    CMD curl -s -o /dev/null --max-time 4 http://127.0.0.1:8080/api/health || exit 1
ENTRYPOINT ["ane-entrypoint"]
CMD ["supervisord", "-c", "/etc/supervisor/ane-supervisord.conf"]
