#!/bin/sh

set -eu

APP_ROOT="${APP_ROOT:-/srv/play-later}"
SHARED_DIR="${SHARED_DIR:-$APP_ROOT/shared}"
RELEASES_DIR="${RELEASES_DIR:-$APP_ROOT/releases}"
CURRENT_LINK="${CURRENT_LINK:-$APP_ROOT/current}"
PREVIOUS_FILE="${PREVIOUS_FILE:-$APP_ROOT/.previous-release}"
PHP_BIN="${PHP_BIN:-/usr/bin/php8.3}"
PHINX_ENV="${PHINX_ENV:-app}"
APACHECTL_BIN="${APACHECTL_BIN:-/usr/sbin/apache2ctl}"
SUDO_BIN="${SUDO_BIN:-sudo -n}"
APACHE_SERVICE="${APACHE_SERVICE:-apache2}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.3-fpm}"

RELEASE_SHA="${1:?usage: deploy-release.sh <git-sha>}"
RELEASE_DIR="$RELEASES_DIR/$RELEASE_SHA"

fail() {
    echo "deploy-release: $1" >&2
    exit 1
}

[ -d "$RELEASE_DIR" ] || fail "missing release dir: $RELEASE_DIR"
[ -f "$SHARED_DIR/.env" ] || fail "missing shared env: $SHARED_DIR/.env"

[ -r "$SHARED_DIR/.env" ] || fail "cannot check shared environment"
if grep -Eq '^[[:space:]]*(export[[:space:]]+)?DB_PASS_FILE=.' "$SHARED_DIR/.env" && [ ! -f "$RELEASE_DIR/src/Support/ProtectedSecret.php" ]; then
    fail "target lacks DB_PASS_FILE support. Check the shared configuration before switching releases."
fi

# Provision these once as root. Deploys must preserve private session modes and ACLs.
[ ! -L "$SHARED_DIR/var" ] || fail "shared var may not be a symlink"
for component in . backups cache lock log sessions; do
    dir="$SHARED_DIR/var/$component"
    [ -d "$dir" ] && [ ! -L "$dir" ] || fail "missing or linked runtime directory: $dir"
    [ "$(stat -c '%U:%G' "$dir")" = 'cn-play-later:cn-play-later' ] || fail "unexpected runtime owner: $dir"
done

rm -f "$RELEASE_DIR/.env"
rm -rf "$RELEASE_DIR/var"
ln -sfn "$SHARED_DIR/.env" "$RELEASE_DIR/.env"
ln -sfn "$SHARED_DIR/var" "$RELEASE_DIR/var"

PREVIOUS="$(readlink "$CURRENT_LINK" 2>/dev/null || true)"
printf '%s\n' "$PREVIOUS" > "$PREVIOUS_FILE"

ln -sfn "$RELEASE_DIR" "$CURRENT_LINK"
cd "$CURRENT_LINK"

"$PHP_BIN" vendor/bin/phinx migrate -c "$CURRENT_LINK/phinx.php" -e "$PHINX_ENV"
sh -c "$SUDO_BIN $APACHECTL_BIN configtest"
sh -c "$SUDO_BIN systemctl reload $PHP_FPM_SERVICE"
sh -c "$SUDO_BIN systemctl reload $APACHE_SERVICE"
"$CURRENT_LINK/scripts/smoke-origin.sh"
