# Play Later

Play Later uses Friday's MusicBrainz-based catalog for new releases alongside the existing album archive. Friday supplies a nightly feed through `bin/import-friday-catalog`. Spotify handles sign-in and playlist actions. The historical Spotify ingestion job definitions below are retained as references and are disabled on the current host.

The public source tags are v1 for the original PHP site, v2 for the Slim rewrite before the catalog switch, and v3 for the Friday integration. The v3 source reflects the December 18, 2026 release. The separate Friday service, private settings, databases and generated dependencies are outside this repository.

The [original PHP application](https://github.com/MikeNGarrett/play-later/tree/v1) is available for historical reference.

**Stack:** PHP ^8.3, Slim 4, Twig, MariaDB 11.4, Phinx migrations,
Symfony Console/Cache/Lock. Local development can use Docker Compose; the
production target is native Apache + PHP-FPM with release directories under
`/srv/play-later`.

## Local development

Requirements: Docker (Compose v2) and PHP 8.3+ with Composer on the host.

```sh
umask 077
cp .env.example .env  # Set unique DB_PASS and DB_ROOT_PASS values locally.
cp compose.override.yaml.example compose.override.yaml
composer install
docker compose up -d
docker compose exec app vendor/bin/phinx migrate
```

The site is at <http://localhost:8080>. MariaDB is exposed on `localhost:3306`
for GUI clients (dev override only).

Use development-only Spotify credentials and a registered redirect URI for
local login. Leave credentials empty for offline tests. Keep production
credentials off developer machines and out of PHP, Git, logs and CI.

Run `python3 scripts/check-credentials.py` to check the staged tree. If this
clone has no existing hooks, enable the included check before committing with
`git config --local core.hooksPath .githooks`. CI repeats the check. It catches
common credential patterns and private files. Review staged changes as well.

**Seeding:** a fresh database is empty. Either restore a production dump
(`gunzip -c dump.sql.gz | docker compose exec -T db mariadb -u... play_later`),
run `app:migrate:legacy` against a copy of the legacy database, or just run the
ingest + enrich commands below and wait — you'll have the current week's
releases within a few minutes.

## Console commands

All commands run through `bin/console`.

Local dev example:

```sh
docker compose exec app php bin/console <command>
```

Native host example:

```sh
/usr/bin/php8.3 /srv/play-later/current/bin/console <command>
```

The historical cron template lives in `deploy/cron/play-later.crontab`
(TZ America/New_York). The Docker crontab in `docker/cron/crontab` remains for
local/dev-only Compose usage.

| Command | Schedule | What it does |
| --- | --- | --- |
| `app:ingest:spotify-tag-new` | 00:05 daily | Discover new releases via Spotify `tag:new` search |
| `app:enrich:albums --limit=500` | 01:05 daily | Fill in track counts, artwork, genres for new rows |
| `app:refresh:popularity` | 02:05 daily | Refresh popularity scores for recent releases |
| `app:enrich:albums --backfill --budget=3000` | 03:15 daily | Drain the legacy-archive enrichment queue (remove once drained) |
| `scripts/backup.sh` | 03:30 daily | DB dump + prune + optional offsite copy |
| `app:cache:prune` | 04:00 Sunday | Prune expired filesystem cache entries |
| `app:migrate:legacy` | manual, once | Import the legacy database into the new schema |

Each cron job pings its healthchecks.io URL (see `HEALTHCHECKS_*` in
`.env.example`); leave those empty in dev to disable pings.

## Native deploys & secrets

The production workflow is manual-only: run `.github/workflows/deploy.yml` with
`workflow_dispatch` after `main` is ready. It re-runs checks on PHP 8.3 and
8.4, builds production dependencies on PHP 8.3, uploads the release to
`/srv/play-later/releases/<sha>/`, symlinks shared runtime files, runs Phinx,
reloads PHP-FPM and Apache, then smoke-checks the origin over loopback with the
public `Host:` header. If activation or smoke checks fail, it runs
`scripts/rollback-release.sh`.

GitHub secrets:

- `SSH_PRIVATE_KEY`: private key for the restricted deployment account
- DEPLOY_HOST is the private deployment target configured in GitHub Secrets.
- `DEPLOY_USER`: optional override; defaults to `deploy`

Server layout:

- `/srv/play-later/releases/<sha>/`: immutable code releases
- `/srv/play-later/current`: symlink to the live release
- `/srv/play-later/shared/.env`: production secrets, never committed
- `/srv/play-later/shared/var`: shared writable runtime storage

These templates describe the native deployment layout. Confirm current host settings before use.

- `deploy/apache/play-later.vhost.conf`: Apache front-controller vhost
- `deploy/php-fpm/play-later.conf`: dedicated PHP-FPM pool
- `deploy/cron/play-later.crontab`: disabled historical cron examples
- `deploy/env/shared.env.example`: template for the shared server `.env`
- `deploy/sudoers/play-later-deploy`: minimum sudoers example for service reloads

### Production database password

Deploy file support before changing the shared environment. Set
`DB_PASS_FILE=/srv/play-later/shared/secrets/db-password` there and remove
`DB_PASS` in the same edit. Keep the file outside all releases and web roots.
Use a root-owned directory (0750) and a regular file (0640) readable by the
runtime group. Store one raw password, without quotes, with an optional final
newline. Replace it atomically. Never pass the value as a command argument.

The web app, Friday importer, Phinx and native backup use the same loader.
The backup needs PHP 8.3+ on PATH or a configured `PHP_BIN` in file mode.
Check a database-backed request and Phinx status after switching. For a
rollback to a release without file support, restore the current password as
`DB_PASS` in the protected shared environment and remove `DB_PASS_FILE`
before changing the release link. Local Compose still uses `DB_PASS`.

### Spotify credential rotation

The current app uses `config/settings.php` and the shared environment.
The historical `spotify-config.php` files belong to the retired site.
Never paste a secret into those files.

Keep the existing client ID. Choose one secret source per environment.

- Existing installations can continue using `SPOTIFY_CLIENT_SECRET` in the
  protected shared environment. Limit it to the owner and the runtime group.
- After deploying file support, set `SPOTIFY_CLIENT_SECRET_FILE` to an absolute
  path outside the checkout and web root, such as
  `/srv/play-later/shared/secrets/spotify-client-secret`. Leave the direct
  variable empty. Use a protected directory with a trusted owner and grant
  read access only to the application. Use mode 0600 or 0640. The file holds
  only the secret with an optional final newline. In containers, mount it
  read-only at the configured path for each consumer.

Rotate in the existing Spotify app. Use a secret manager or a protected editor
to replace the value atomically. Avoid command arguments, shell history and
editor backups. Check access as the runtime user. The native app reads its
configuration on new requests. Recreate containers or restart persistent
workers if they inherit credentials at startup.

Check a new login and an existing session refresh. A successful login alone
does not exercise the refresh credential. Check playlist reads without adding
tracks. If the app rejects the replacement, check the selected source and
permissions without printing either secret. Keep using the rotated credential
for rollback. Before reverting to an older release without file support, put
that credential back in the protected direct setting and unset the file path.

### Native PHP account

Use a dedicated non-login user and group named `cn-play-later` for PHP-FPM and
the PHP side of the Friday catalog import. The Node exporter retains its own
identity. Keep `cn-play-later` out of the `www-data` and Friday groups. Apache uses
`www-data` for public files and the FPM socket only.

Give `cn-play-later` read access to release code and the protected environment.
Keep code and credentials outside its write access. Provision the shared
runtime tree once as `cn-play-later:cn-play-later` with mode 2770 on `var/` and its
`backups`, `cache`, `lock` and `log` directories. Keep `sessions` private
to the runtime user (2700). Keep the shared environment and secret files
root-owned with group `cn-play-later` and mode 0640 inside protected directories.
Preserve any restricted administrative ACLs during rotation. Before switching
releases or reverting, check the runtime can read the target code, connect
to the database and write its own runtime directories. Keep the legacy
Spotify ingestion schedule disabled.

## Historical staging procedure

For private-origin UAT, keep the legacy Play Later site live and enable a
loopback-only Apache vhost by adapting `deploy/apache/play-later.vhost.conf` to
`127.0.0.1:8081`. Tunnel to it over SSH and keep the cron entries in
`deploy/cron/play-later.crontab` disabled until cutover.

## Release rollback

Rollback is code-only and immediate at the release layer:

1. `scripts/deploy-release.sh` records the previous `/srv/play-later/current`
   target in `/srv/play-later/.previous-release`.
2. `scripts/rollback-release.sh` repoints `current`, re-links shared runtime
   files, reloads PHP-FPM + Apache, and repeats the origin smoke check.

The original PHP snapshot is for reference only. Use the previous compatible release for rollback.

## Backups & restore

The native cron template is disabled. Schedule only the backup job after
confirming the target database, dedicated backup directory and available space.
The development cron container runs its own schedule. Never enable all legacy
jobs to turn backups on.

`scripts/backup.sh` writes `play_later_YYYY-MM-DD.sql.gz` under `BACKUP_DIR`
(default `var/backups`). Use a private directory outside the web root and
serialize runs for each database. The job checks the dump command's exit
status, gzip integrity, table DDL and completion footer before atomic publication.
It requires standard mysqldump or mariadb-dump comments and dump dates.
A same-day retry replaces the previous file only after these checks pass.
A configured offsite copy must succeed before pruning dated files at least
seven days old. Use a fresh directory to preserve legacy dumps. Set
`HEALTHCHECKS_BACKUP_URL` for optional monitoring and `RCLONE_REMOTE` only
after reviewing the destination. Compression does not encrypt the data.

PHPUnit runs the offline failure and retention checks on POSIX hosts.
Run `/bin/sh tests/backup.sh` to exercise the fake dump client separately.
Use a separate restore drill to check database contents.

`scripts/restore-test.sh` is the monthly restore drill: it boots a throwaway
MariaDB container, imports the latest dump, and asserts the row count and
newest release date look sane. Run it — a backup that has never been restored
is a hope, not a backup.
