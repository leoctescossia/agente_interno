#!/bin/sh
# Backup diário do banco de desenvolvimento (serviço `backup` do compose.yaml).
# Se o computador ficou desligado, o backup atrasado sai assim que os containers sobem.
set -u
DIR=/backups
KEEP=${KEEP_DAYS:-14}
umask 077

while true; do
    if [ -z "$(find "$DIR" -name 'ane-*.dump' -type f -mmin -1380 2>/dev/null | head -1)" ]; then
        file="$DIR/ane-$(date -u +%Y%m%dT%H%M%SZ).dump"
        if pg_dump -Fc --no-owner > "$file.partial" && pg_restore --list "$file.partial" > /dev/null \
            && [ "$(psql -Atc 'select count(*) from tenants')" -gt 0 ]; then
            mv "$file.partial" "$file"
            echo "backup: $file ($(wc -c < "$file") bytes)"
            # Só apaga antigos depois de um backup bom; o banco vazio nunca substitui os backups com dados.
            find "$DIR" -name 'ane-*.dump' -type f -mtime +"$KEEP" -print -exec rm -f {} \;
        else
            rm -f "$file.partial"
            echo "backup: FALHOU (banco fora, dump inválido ou sem nenhuma empresa)"
        fi
    fi
    sleep 900
done
