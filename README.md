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
cp .env.example .env                                  # fill in Spotify credentials + DB_PASS
cp compose.override.yaml.example compose.override.yaml
composer install
docker compose up -d
docker compose exec app vendor/bin/phinx migrate
```

The site is at <http://localhost:8080>. MariaDB is exposed on `localhost:3306`
for GUI clients (dev override only).

**Spotify credentials:** use the grandfathered Spotify app (rotate the secret in
the developer dashboard if needed — never create a new app, new client IDs lose
grandfathered API access). The redirect URI for dev is
`http://localhost:8080/spotify/`.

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
- `deploy/cron/play-later.crontab`: native cron schedule
- `deploy/env/shared.env.example`: template for the shared server `.env`
- `deploy/sudoers/play-later-deploy`: minimum sudoers example for service reloads

To rotate a secret (Spotify client secret, DB password): update the
provider/database first, edit `/srv/play-later/shared/.env`, then reload the
dedicated PHP-FPM pool and any cron environment that depends on the value. The
cutover definition of done includes rotating the exposed Spotify secret.

The shared `var/` directory on the server (`/srv/play-later/shared/var`) must be
writable by `www-data`, because both PHP-FPM and cron jobs write logs, cache,
locks, sessions, and backups there.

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

`scripts/backup.sh` (nightly via native cron or the dev cron container) writes
`var/backups/play_later_YYYY-MM-DD.sql.gz`, prunes dumps older than 7 days,
copies offsite when `RCLONE_REMOTE` is set (e.g. a Backblaze B2 remote), and
pings `HEALTHCHECKS_BACKUP_URL`.

`scripts/restore-test.sh` is the monthly restore drill: it boots a throwaway
MariaDB container, imports the latest dump, and asserts the row count and
newest release date look sane. Run it — a backup that has never been restored
is a hope, not a backup.
