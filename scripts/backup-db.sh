#!/usr/bin/env bash
set -euo pipefail

# Usage: scripts/backup-db.sh [output-dir]
#
# Creates a compressed PostgreSQL custom-format dump from the Docker
# `postgres` service and writes a .sha256 checksum next to it.
# Run from the project root.

OUTPUT_DIR="${1:-backups}"
POSTGRES_SERVICE="${POSTGRES_SERVICE:-postgres}"
DB_USER="${DB_USERNAME:-orangeflow}"
DB_NAME="${DB_DATABASE:-orangeflow}"
TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_FILE="${OUTPUT_DIR}/${DB_NAME}_${TIMESTAMP}.dump"

if ! docker compose ps --status running --services | grep -qx "${POSTGRES_SERVICE}"; then
    echo "Error: Docker service '${POSTGRES_SERVICE}' is not running." >&2
    exit 1
fi

mkdir -p "${OUTPUT_DIR}"

docker compose exec -T "${POSTGRES_SERVICE}" \
    pg_dump -U "${DB_USER}" -d "${DB_NAME}" -F c -Z 6 \
    > "${BACKUP_FILE}"

if [ ! -s "${BACKUP_FILE}" ]; then
    echo "Error: backup file is empty: ${BACKUP_FILE}" >&2
    exit 1
fi

sha256sum "${BACKUP_FILE}" > "${BACKUP_FILE}.sha256"

echo "Backup created: ${BACKUP_FILE}"
echo "Checksum file:  ${BACKUP_FILE}.sha256"
