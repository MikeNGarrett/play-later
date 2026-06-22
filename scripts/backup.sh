#!/bin/sh
# Nightly MariaDB backup for play-later.
#
# - Dumps the database (single transaction, includes routines) to
#   /srv/app/var/backups/play_later_YYYY-MM-DD.sql.gz
# - Prunes local dumps older than 7 days.
# - Copies to an offsite rclone remote when RCLONE_REMOTE is set
#   (e.g. RCLONE_REMOTE=b2:play-later-backups).
# - Pings healthchecks.io (HEALTHCHECKS_BACKUP_URL) start/success/fail.
#
# Runs inside the cron container (see docker/cron/crontab); env comes from
# the compose env_file (.env).

set -eu
# pipefail is supported by busybox ash (Alpine) and bash; without it a failed
# mariadb-dump would be masked by gzip's exit status.
set -o pipefail

BACKUP_DIR="/srv/app/var/backups"
DB_HOST="${DB_HOST:-db}"
DB_NAME="${DB_NAME:?DB_NAME is required}"
DB_USER="${DB_USER:?DB_USER is required}"
DB_PASS="${DB_PASS:?DB_PASS is required}"
HC_URL="${HEALTHCHECKS_BACKUP_URL:-}"

ping_hc() {
    # ping_hc [suffix] — no-op when HEALTHCHECKS_BACKUP_URL is unset/empty.
    [ -n "$HC_URL" ] || return 0
    curl -fsS -m 10 --retry 3 -o /dev/null "${HC_URL}${1:-}" || true
}

fail() {
    echo "backup: FAILED" >&2
    ping_hc /fail
    exit 1
}

trap fail INT TERM
ping_hc /start

mkdir -p "$BACKUP_DIR"
DUMP_FILE="$BACKUP_DIR/play_later_$(date +%F).sql.gz"

# Pass the password via MYSQL_PWD, not -p, so it never appears in the process
# table (`ps` / /proc/<pid>/cmdline) for the duration of the dump.
if ! MYSQL_PWD="$DB_PASS" mariadb-dump \
    --single-transaction \
    --routines \
    -h "$DB_HOST" \
    -u "$DB_USER" \
    "$DB_NAME" | gzip > "$DUMP_FILE"; then
    rm -f "$DUMP_FILE"
    fail
fi

# Guard against silently empty dumps.
if [ ! -s "$DUMP_FILE" ]; then
    fail
fi

# Prune local dumps older than 7 days.
find "$BACKUP_DIR" -name 'play_later_*.sql.gz' -type f -mtime +7 -delete

# Offsite copy (Backblaze B2 or any rclone remote) when configured.
if [ -n "${RCLONE_REMOTE:-}" ]; then
    rclone copy "$DUMP_FILE" "$RCLONE_REMOTE" || fail
fi

echo "backup: OK -> $DUMP_FILE ($(du -h "$DUMP_FILE" | cut -f1))"
ping_hc
