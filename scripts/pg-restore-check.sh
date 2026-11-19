#!/bin/sh
# Prova que o backup restaura: carrega o dump num banco temporário, confere tabelas e linhas, e apaga o banco.
# Rode periodicamente (um backup nunca restaurado não é backup).
#
# Uso:   scripts/pg-restore-check.sh [arquivo.dump]   (padrão: o mais recente em BACKUP_DIR)
set -eu

COMPOSE=${COMPOSE:-podman compose}
COMPOSE_FILE=${COMPOSE_FILE:-compose.prod.yaml}
BACKUP_DIR=${BACKUP_DIR:-./backups}
file=${1:-$(ls -1t "$BACKUP_DIR"/ane-*.dump | head -1)}
db="ane_restore_check_$(date +%s)"

exec_pg() { $COMPOSE -f "$COMPOSE_FILE" exec -T postgres "$@"; }

# shellcheck disable=SC2016
exec_pg sh -c "createdb -U \"\$POSTGRES_USER\" $db"
trap 'exec_pg sh -c "dropdb -U \"\$POSTGRES_USER\" --if-exists $db" >/dev/null 2>&1 || true' EXIT

# shellcheck disable=SC2016
exec_pg sh -c "pg_restore -U \"\$POSTGRES_USER\" -d $db --no-owner --exit-on-error" < "$file"

# shellcheck disable=SC2016
exec_pg sh -c "psql -U \"\$POSTGRES_USER\" -d $db -At -c \"select 'migrations=' || count(*) from migrations; select 'tenants=' || count(*) from tenants; select 'conversations=' || count(*) from conversations; select 'messages=' || count(*) from messages;\""
echo "restauração OK: $file"
