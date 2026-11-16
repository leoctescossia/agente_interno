# Imagem PHP do Núcleo Ane (desenvolvimento e base para produção).
FROM docker.io/library/php:8.4-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libpq-dev libicu-dev libzip-dev \
        libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
        poppler-utils qpdf \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install pdo_pgsql pgsql intl zip bcmath pcntl gd \
    && rm -rf /var/lib/apt/lists/*
# Imagick com HEIC (libheif) e demais dependências de mídia entram na Fase 5.

COPY --from=docker.io/library/composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
