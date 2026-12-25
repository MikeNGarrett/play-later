#!/bin/sh

set -eu

ORIGIN_URL="${ORIGIN_URL:-http://127.0.0.1/}"
ORIGIN_HOST="${ORIGIN_HOST:-play-later.com}"
ATTEMPTS="${ATTEMPTS:-5}"
SLEEP_SECONDS="${SLEEP_SECONDS:-5}"

attempt=1

while [ "$attempt" -le "$ATTEMPTS" ]; do
    if curl -fsS --max-time 10 -H "Host: $ORIGIN_HOST" "$ORIGIN_URL" >/dev/null; then
        exit 0
    fi

    if [ "$attempt" -ge "$ATTEMPTS" ]; then
        break
    fi

    attempt=$((attempt + 1))
    sleep "$SLEEP_SECONDS"
done

echo "origin smoke check failed for $ORIGIN_HOST via $ORIGIN_URL after $ATTEMPTS attempts" >&2
exit 1
