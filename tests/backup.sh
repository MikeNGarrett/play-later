#!/bin/sh
# Run with /bin/sh from a checkout. No real credentials, services or network.
set -eu
umask 077
root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
temp=$(mktemp -d "${TMPDIR:-/tmp}/play-backup.XXXXXXXX")
trap 'rm -rf "$temp"' EXIT
mkdir "$temp/bin" "$temp/out"
cat > "$temp/bin/dump" <<'DUMP'
#!/bin/sh
test "$MYSQL_PWD" = synthetic || exit 5
case "$MODE" in
    empty) exit 0 ;;
    interrupted) echo 'CREATE TABLE albums (id int);'; exit 1 ;;
    truncated) echo 'CREATE TABLE albums (id int);'; exit 0 ;;
esac
echo 'CREATE TABLE albums (id int);'
echo '-- Dump completed on 2026-12-28 00:00:00'
if [ "$MODE" = failed ]; then exit 9; fi
DUMP
cat > "$temp/bin/gzip" <<'GZIP'
#!/bin/sh
case "$MODE" in
    compressor) exit 1 ;;
    corrupt) if [ "$1" != "-c" ]; then exec "$REAL_GZIP" "$@"; fi; cat >/dev/null; printf 'not gzip'; exit 0 ;;
esac
exec "$REAL_GZIP" "$@"
GZIP
cat > "$temp/bin/rclone" <<'RCLONE'
#!/bin/sh
exit 1
RCLONE
cat > "$temp/bin/curl" <<'CURL'
#!/bin/sh
for arg do last=$arg; done
echo "$last" >> "$PINGS"
CURL
chmod +x "$temp/bin/"*
run() {
    env -i PATH="$temp/bin:$PATH" DB_NAME=synthetic DB_USER=fixture DB_PASS=synthetic \
        MODE="$1" REAL_GZIP="$(command -v gzip)" ENV_FILE=/dev/null BACKUP_DIR="$temp/out" DUMP_BIN="$temp/bin/dump" \
        RCLONE_REMOTE="${2:-}" HEALTHCHECKS_BACKUP_URL=https://example.invalid/check \
        PINGS="$temp/pings" /bin/sh "$root/scripts/backup.sh" >"$temp/log" 2>&1
}
old="$temp/out/play_later_2000-01-01.sql.gz"
keep="$temp/out/play_later_manual.sql.gz"
today="$temp/out/play_later_$(date +%F).sql.gz"
touch -t 200001010000 "$old" "$keep"
echo previous > "$today"
for mode in interrupted failed empty truncated compressor corrupt; do
    if run "$mode"; then echo "unexpected success for $mode" >&2; exit 1; fi
    grep -qx previous "$today"
    test -f "$old"
    test "$(tail -1 "$temp/pings")" = https://example.invalid/check/fail
    test -z "$(find "$temp/out" -name '.play-later.*' -print)"
done
if run good remote:fixture; then exit 1; fi
test -f "$old"
gzip -t "$today"
run good
test ! -e "$old" && test -f "$keep" || exit 1
test "$(tail -1 "$temp/pings")" = https://example.invalid/check
gzip -dc "$today" | grep -q '^CREATE TABLE albums'
test -n "$(find "$today" -perm 0600 -print)"
echo 'Backup failure, publication and retention checks passed.'
