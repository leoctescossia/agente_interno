#!/bin/sh
# Gera os caches com as variáveis de ambiente do container e executa o processo pedido
# (php-fpm, php artisan horizon, php artisan schedule:work…). Migrations NÃO rodam aqui:
# rode `php artisan migrate --force` como passo separado do deploy.
set -e
cd /var/www/html
php artisan config:cache --quiet
php artisan route:cache --quiet
php artisan view:cache --quiet
php artisan event:cache --quiet
exec "$@"
