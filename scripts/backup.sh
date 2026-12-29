#!/bin/sh
# Nightly MySQL/MariaDB backup for Play Later.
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
umask 077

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

work=
cleanup() {
    if [ -n "$work" ]; then
        rm -f "$work/dump.gz" "$work/complete"
        rmdir "$work"
    fi
}
trap cleanup EXIT
trap fail INT TERM HUP

cd "$APP_ROOT"
mkdir -p "$BACKUP_DIR" || fail
work=$(mktemp -d "$BACKUP_DIR/.play-later.XXXXXXXX") || fail
DUMP_FILE="$BACKUP_DIR/play_later_$(date +%F).sql.gz"
ping_hc /start

# POSIX sh reports only gzip's exit code. Require an independent success
# marker from the producer as well. Never write uncompressed SQL to disk.
if ! {
    MYSQL_PWD="$dump_password" "$DUMP_BIN" \
        --single-transaction --quick --no-tablespaces --routines --hex-blob \
        --comments --dump-date \
        -h "$DB_HOST" -u "$DB_USER" "$DB_NAME" &&
        : > "$work/complete"
} | gzip -c > "$work/dump.gz"; then
    fail
fi
unset dump_password
[ -f "$work/complete" ] || fail
gzip -t "$work/dump.gz" || fail

# A valid gzip stream may contain an empty or truncated SQL dump.
if ! gzip -dc "$work/dump.gz" | LC_ALL=C awk '
    /^CREATE TABLE / { table = 1 }
    /^-- Dump completed on / { complete = 1 }
    END { exit !(table && complete) }
'; then
    fail
fi

# Publish on the same filesystem only after verification. Preserve a prior
# same-day backup on every pre-publication failure.
mv -f "$work/dump.gz" "$DUMP_FILE" || fail
if [ -n "${RCLONE_REMOTE:-}" ]; then
    rclone copy "$DUMP_FILE" "$RCLONE_REMOTE" || fail
fi

# Limit pruning to the dated backups managed by this job, after success.
find "$BACKUP_DIR" -maxdepth 1 -type f \
    -name 'play_later_[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].sql.gz' \
    -mtime +6 -exec rm -f {} + || fail
echo "backup: OK -> $DUMP_FILE ($(du -h "$DUMP_FILE" | cut -f1))"
ping_hc
