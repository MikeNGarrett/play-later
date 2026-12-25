#!/usr/bin/env bash
# Monthly restore test for Play Later backups.
#
# A backup that has never been restored is a hope, not a backup. Run this on
# the first weekend of each month (manually, or wire it into the crontab):
#
#   ./scripts/restore-test.sh [path/to/dump.sql.gz]
#
# It spins up a throwaway MariaDB container, imports the latest dump, and
# asserts the data looks sane:
#   1. albums row count exceeds RESTORE_MIN_ROWS (default 100000 — the legacy
#      archive alone is well past this),
#   2. MAX(release_date) is within the last 14 days (ingest is alive and the
#      dump is recent).
#
# Env: RESTORE_MIN_ROWS, BACKUP_DIR, DB_NAME (defaults below).

set -eu
set -o pipefail

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
APP_ROOT="${APP_ROOT:-$(CDPATH= cd -- "$SCRIPT_DIR/.." && pwd)}"
BACKUP_DIR="${BACKUP_DIR:-$APP_ROOT/var/backups}"
DB_NAME="${DB_NAME:-play_later}"
RESTORE_MIN_ROWS="${RESTORE_MIN_ROWS:-100000}"
CONTAINER="play-later-restore-test"
ROOT_PASS=$(openssl rand -hex 24)

DUMP_FILE="${1:-$(ls -1t "$BACKUP_DIR"/play_later_*.sql.gz 2>/dev/null | head -n1 || true)}"

if [ -z "$DUMP_FILE" ] || [ ! -s "$DUMP_FILE" ]; then
    echo "restore-test: no dump found in $BACKUP_DIR" >&2
    exit 1
fi

echo "restore-test: using $DUMP_FILE"

cleanup() {
    docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
}
trap cleanup EXIT

cleanup
MARIADB_ROOT_PASSWORD="$ROOT_PASS" docker run -d --name "$CONTAINER" \
    -e MARIADB_ROOT_PASSWORD \
    -e MARIADB_DATABASE="$DB_NAME" \
    mariadb:11.4 >/dev/null

echo "restore-test: waiting for mariadb to come up..."
i=0
until docker exec "$CONTAINER" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; do
    i=$((i + 1))
    if [ "$i" -gt 60 ]; then
        echo "restore-test: mariadb did not become healthy" >&2
        exit 1
    fi
    sleep 2
done

echo "restore-test: importing dump..."
gunzip -c "$DUMP_FILE" | MYSQL_PWD="$ROOT_PASS" docker exec -i -e MYSQL_PWD "$CONTAINER" \
    mariadb -uroot "$DB_NAME"

query() {
    MYSQL_PWD="$ROOT_PASS" docker exec -e MYSQL_PWD "$CONTAINER" mariadb -uroot -N -B "$DB_NAME" -e "$1"
}

ROWS="$(query 'SELECT COUNT(*) FROM albums;')"
FRESH="$(query 'SELECT MAX(release_date) >= CURRENT_DATE - INTERVAL 14 DAY FROM albums;')"

echo "restore-test: albums rows = $ROWS"
echo "restore-test: max release_date fresh within 14d = $FRESH"

if [ "$ROWS" -lt "$RESTORE_MIN_ROWS" ]; then
    echo "restore-test: FAIL — row count $ROWS below threshold $RESTORE_MIN_ROWS" >&2
    exit 1
fi

if [ "$FRESH" != "1" ]; then
    echo "restore-test: FAIL — newest release_date is older than 14 days" >&2
    exit 1
fi

echo "restore-test: PASS"
