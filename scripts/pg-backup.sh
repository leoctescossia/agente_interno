#!/bin/sh
# Backup do PostgreSQL (fonte da verdade do núcleo) em formato custom, com verificação e retenção.
# O Redis não precisa de backup (fila, lock e cache; tudo é refeito a partir do banco).
#
# Uso:   scripts/pg-backup.sh
# Vars:  COMPOSE="podman compose" COMPOSE_FILE=compose.prod.yaml BACKUP_DIR=./backups KEEP_DAYS=14
#
# IMPORTANTE: guarde o APP_KEY (e APP_PREVIOUS_KEYS) junto, em local seguro e separado do dump:
# sem ele, mensagens, estado e campos extraídos (colunas criptografadas) ficam ilegíveis.
set -eu

COMPOSE=${COMPOSE:-podman compose}
COMPOSE_FILE=${COMPOSE_FILE:-compose.prod.yaml}
BACKUP_DIR=${BACKUP_DIR:-./backups}
KEEP_DAYS=${KEEP_DAYS:-14}

mkdir -p "$BACKUP_DIR"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
file="$BACKUP_DIR/ane-$stamp.dump"
tmp="$file.partial"

# shellcheck disable=SC2016 # as variáveis são expandidas dentro do container
$COMPOSE -f "$COMPOSE_FILE" exec -T postgres sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc --no-owner' > "$tmp"

# Um dump truncado não passa no pg_restore --list.
$COMPOSE -f "$COMPOSE_FILE" exec -T postgres pg_restore --list < "$tmp" > /dev/null
mv "$tmp" "$file"
chmod 600 "$file"
echo "backup: $file ($(wc -c < "$file") bytes)"

find "$BACKUP_DIR" -name 'ane-*.dump' -type f -mtime +"$KEEP_DAYS" -print -exec rm -f {} \;
