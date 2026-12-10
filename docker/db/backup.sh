#!/usr/bin/env bash
# Backup of the production stack (docker-compose.prod.yaml) into ./backups, no sudo or host cron:
#   database  -> backups/apexsteward-db-<UTC>.sql.gz   (pg_dump, plain SQL with DROP ... IF EXISTS)
#   evidence  -> backups/apexsteward-uploads-<UTC>.tar.gz
# Usage on the VPS (the deploy workflow copies this script next to docker-compose.prod.yaml):
#   bash backup.sh            # in the app directory (VPS_APP_DIR)
#   bash docker/db/backup.sh  # or from a repository checkout
# Restore:  gunzip -c backups/<file>.sql.gz | docker compose -f docker-compose.prod.yaml exec -T db \
#             sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"'
# Optional env: ENV_FILE (default .env), BACKUP_DIR (default backups), COMPOSE_PROJECT_NAME.
set -euo pipefail

# Work in the directory that holds docker-compose.prod.yaml (and .env).
script_dir="$(cd "$(dirname "$0")" && pwd)"
if [ -f "$script_dir/docker-compose.prod.yaml" ]; then
    cd "$script_dir"
else
    cd "$script_dir/../.."
fi
compose=(docker compose -f docker-compose.prod.yaml --env-file "${ENV_FILE:-.env}")
dir="${BACKUP_DIR:-backups}"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"

umask 077
mkdir -p "$dir"

db_file="$dir/apexsteward-db-$stamp.sql.gz"
"${compose[@]}" exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists --no-owner' \
    | gzip > "$db_file"

uploads_file="$dir/apexsteward-uploads-$stamp.tar.gz"
"${compose[@]}" exec -T php tar czf - -C /app/public uploads > "$uploads_file"

ls -l "$db_file" "$uploads_file"
