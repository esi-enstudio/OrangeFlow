#!/usr/bin/env bash
set -euo pipefail

# Usage: scripts/restore-db.sh <backup.dump> <target-database>
#
# Restores a custom-format dump into a target database. The script never
# restores into the live application database unless ALLOW_LIVE_RESTORE=true.
# Use a scratch database first to verify the backup and recovery process.

if [ "$#" -lt 2 ]; then
    echo "Usage: $0 <backup.dump> <target-database>" >&2
    exit 1
fi

BACKUP_FILE="$1"
TARGET_DB="$2"
POSTGRES_SERVICE="${POSTGRES_SERVICE:-postgres}"
DB_USER="${DB_USERNAME:-orangeflow}"
LIVE_DB="${DB_DATABASE:-orangeflow}"

if [ ! -s "${BACKUP_FILE}" ]; then
    echo "Error: backup file is missing or empty: ${BACKUP_FILE}" >&2
    exit 1
fi

if ! docker compose ps --status running --services | grep -qx "${POSTGRES_SERVICE}"; then
    echo "Error: Docker service '${POSTGRES_SERVICE}' is not running." >&2
    exit 1
fi

if [ "${TARGET_DB}" = "${LIVE_DB}" ] && [ "${ALLOW_LIVE_RESTORE:-false}" != "true" ]; then
    echo "Refusing to restore over the live database '${LIVE_DB}'." >&2
    echo "Set ALLOW_LIVE_RESTORE=true for an intentional live restore." >&2
    exit 1
fi

if ! docker compose exec -T "${POSTGRES_SERVICE}" \
    psql -U "${DB_USER}" -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname = '${TARGET_DB}'" \
    | grep -q 1; then
    docker compose exec -T "${POSTGRES_SERVICE}" createdb -U "${DB_USER}" "${TARGET_DB}"
fi

docker compose exec -T "${POSTGRES_SERVICE}" \
    pg_restore -U "${DB_USER}" -d "${TARGET_DB}" --clean --if-exists --no-owner \
    < "${BACKUP_FILE}"

echo "Restored ${BACKUP_FILE} into database '${TARGET_DB}'."
