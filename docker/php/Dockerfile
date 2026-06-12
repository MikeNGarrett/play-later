# syntax=docker/dockerfile:1

FROM php:8.4-fpm-alpine AS app

RUN apk add --no-cache icu-libs \
    && apk add --no-cache --virtual .build-deps icu-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql opcache intl \
    && apk del .build-deps

COPY php.ini /usr/local/etc/php/conf.d/zz-play-later.ini
COPY opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini

WORKDIR /srv/app


# ---------------------------------------------------------------------------
# Cron target: same PHP runtime + supercronic running the schedule.
# Build with: docker build --target cron ...
# ---------------------------------------------------------------------------
FROM app AS cron

# mariadb-client provides mariadb-dump for scripts/backup.sh;
# curl for healthchecks pings; ca-certificates for rclone/curl TLS.
RUN apk add --no-cache curl ca-certificates mariadb-client rclone

ENV SUPERCRONIC_VERSION=v0.2.46

# Static binary from https://github.com/aptible/supercronic — sha1 pinned per arch.
RUN set -eux; \
    arch="$(apk --print-arch)"; \
    case "$arch" in \
        x86_64)  sc_arch=amd64; sc_sha1=5bcefed628e32adc08e32634db2d10e9230dbca0 ;; \
        aarch64) sc_arch=arm64; sc_sha1=639ab81a72771990790df7ee87d9acfe88e5fa83 ;; \
        *) echo "unsupported arch: $arch" >&2; exit 1 ;; \
    esac; \
    curl -fsSLo /usr/local/bin/supercronic \
        "https://github.com/aptible/supercronic/releases/download/${SUPERCRONIC_VERSION}/supercronic-linux-${sc_arch}"; \
    echo "${sc_sha1}  /usr/local/bin/supercronic" | sha1sum -c -; \
    chmod +x /usr/local/bin/supercronic

CMD ["supercronic", "/etc/supercronic/crontab"]
