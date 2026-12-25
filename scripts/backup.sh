#!/bin/sh
# Nightly MariaDB backup for Play Later.
#
# - Dumps the database (single transaction, includes routines) to
#   $APP_ROOT/var/backups/play_later_YYYY-MM-DD.sql.gz
# - Prunes local dumps older than 7 days.
# - Copies to an offsite rclone remote when RCLONE_REMOTE is set
#   (e.g. RCLONE_REMOTE=b2:play-later-backups).
# - Pings healthchecks.io (HEALTHCHECKS_BACKUP_URL) start/success/fail.
#
# Runs either from native cron on the host or from the dev cron container.

set -eu
# Enable pipefail where the shell supports it; dash (/bin/sh on Ubuntu) does not.
(set -o pipefail) >/dev/null 2>&1 && set -o pipefail

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
APP_ROOT="${APP_ROOT:-$(CDPATH= cd -- "$SCRIPT_DIR/.." && pwd)}"
BACKUP_DIR="${BACKUP_DIR:-$APP_ROOT/var/backups}"
ENV_FILE="${ENV_FILE:-$APP_ROOT/.env}"

if [ -f "$ENV_FILE" ]; then
    set -a
    # shellcheck disable=SC1090
    . "$ENV_FILE"
    set +a
fi

# Keep application credentials out of dump, compression and offsite subprocesses.
unset SPOTIFY_CLIENT_SECRET SPOTIFY_CLIENT_SECRET_FILE DB_ROOT_PASS
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_NAME="${DB_NAME:?DB_NAME is required}"
DB_USER="${DB_USER:?DB_USER is required}"
if [ -n "${DB_PASS_FILE:-}" ]; then
    export DB_PASS_FILE
    dump_password=$("${PHP_BIN:-php}" -d variables_order=EGPCS -r '
        require $argv[1];
        try {
            echo \PlayLater\Support\ProtectedSecret::read("DB_PASS");
        } catch (\Throwable) {
            exit(1);
        }
    ' "$SCRIPT_DIR/../src/Support/ProtectedSecret.php") || {
        echo "backup: database password unavailable" >&2
        exit 1
    }
else
    dump_password="${DB_PASS:?DB_PASS is required}"
fi
unset DB_PASS DB_PASS_FILE
HC_URL="${HEALTHCHECKS_BACKUP_URL:-}"
DUMP_BIN="${DUMP_BIN:-}"

if [ -z "$DUMP_BIN" ]; then
    if command -v mariadb-dump >/dev/null 2>&1; then
        DUMP_BIN=mariadb-dump
    elif command -v mysqldump >/dev/null 2>&1; then
        DUMP_BIN=mysqldump
    else
        echo "backup: neither mariadb-dump nor mysqldump is available" >&2
        exit 1
    fi
fi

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

cd "$APP_ROOT"
mkdir -p "$BACKUP_DIR"
DUMP_FILE="$BACKUP_DIR/play_later_$(date +%F).sql.gz"

# Pass the password via MYSQL_PWD, not -p, so it never appears in the process
# table (`ps` / /proc/<pid>/cmdline) for the duration of the dump.
if ! MYSQL_PWD="$dump_password" "$DUMP_BIN" \
    --single-transaction \
    --no-tablespaces \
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
