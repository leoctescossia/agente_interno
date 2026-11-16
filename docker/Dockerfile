# Imagem PHP do Núcleo Ane (desenvolvimento e base para produção).
FROM docker.io/library/php:8.4-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libpq-dev libicu-dev libzip-dev \
        libpng-dev libjpeg62-turbo-dev libwebp-dev libfreetype6-dev \
        poppler-utils qpdf libheif-examples \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install pdo_pgsql pgsql intl zip bcmath pcntl gd exif \
    && rm -rf /var/lib/apt/lists/*
# Mídia (Fase 5): GD + exif (imagens), poppler (PDF: pdfinfo/pdftotext/pdftoppm),
# libheif-examples (heif-convert/heif-enc para HEIC), qpdf (fixtures de PDF com senha nos testes).

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-ane.ini
COPY --from=docker.io/library/composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html
