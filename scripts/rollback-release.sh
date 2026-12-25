#!/bin/sh

set -eu

APP_ROOT="${APP_ROOT:-/srv/play-later}"
SHARED_DIR="${SHARED_DIR:-$APP_ROOT/shared}"
CURRENT_LINK="${CURRENT_LINK:-$APP_ROOT/current}"
PREVIOUS_FILE="${PREVIOUS_FILE:-$APP_ROOT/.previous-release}"
APACHECTL_BIN="${APACHECTL_BIN:-/usr/sbin/apache2ctl}"
SUDO_BIN="${SUDO_BIN:-sudo -n}"
APACHE_SERVICE="${APACHE_SERVICE:-apache2}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.3-fpm}"

PREVIOUS_RELEASE="${1:-$(cat "$PREVIOUS_FILE" 2>/dev/null || true)}"

fail() {
    echo "rollback-release: $1" >&2
    exit 1
}

[ -n "$PREVIOUS_RELEASE" ] || fail "no previous release recorded"
[ -d "$PREVIOUS_RELEASE" ] || fail "previous release missing: $PREVIOUS_RELEASE"

[ -r "$SHARED_DIR/.env" ] || fail "cannot check shared environment"
if grep -Eq '^[[:space:]]*(export[[:space:]]+)?DB_PASS_FILE=.' "$SHARED_DIR/.env" && [ ! -f "$PREVIOUS_RELEASE/src/Support/ProtectedSecret.php" ]; then
    fail "target lacks DB_PASS_FILE support. Check the shared configuration before switching releases."
fi

rm -f "$PREVIOUS_RELEASE/.env"
rm -rf "$PREVIOUS_RELEASE/var"
ln -sfn "$SHARED_DIR/.env" "$PREVIOUS_RELEASE/.env"
ln -sfn "$SHARED_DIR/var" "$PREVIOUS_RELEASE/var"
ln -sfn "$PREVIOUS_RELEASE" "$CURRENT_LINK"

sh -c "$SUDO_BIN $APACHECTL_BIN configtest"
sh -c "$SUDO_BIN systemctl reload $PHP_FPM_SERVICE"
sh -c "$SUDO_BIN systemctl reload $APACHE_SERVICE"
"$CURRENT_LINK/scripts/smoke-origin.sh"

printf 'rolled back to %s\n' "$PREVIOUS_RELEASE"
