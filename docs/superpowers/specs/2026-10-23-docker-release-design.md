# Docker image releases for Swag

Date: 2026-10-23

## Intent

Make Swag work like wicket (`~/Projects/Dev/wicket`). Tag a release, and GitHub Actions builds a
production Docker image and publishes it to GHCR. An install is then a folder holding a compose
file, a `.env` and a `data/` directory, with no source code. Upgrading means pull and restart.

The first install is on **ws.tk** at `~/Projects/Live/swag`, hosted by livesites. It is seeded
with the pages and media from the current dev-box install. The dev box (`dev`) keeps running
Swag from source alongside it for now. The owner will put a new proxy domain in front of ws.tk
once it is up.

## Goals

- A `prod` Docker image of Swag, built and published to `ghcr.io/tropotek/swag` when a `v*` tag
  is pushed. Tags: `:X.Y.Z` and `:latest` (`:latest` is not applied to prerelease tags).
- A release script that runs code style checks and tests locally, then tags and pushes.
- An install template, `docker-compose-example.yml`, that an operator copies to
  `docker-compose-live.yml`.
- All persistent state for an image install lives in one `data/` directory.
- A one-off, documented migration of the dev box's database and media into ws.tk's `data/`.
- A Docker install page in the docs.

## Non-goals

- Laravel Octane. The image uses plain FrankenPHP (classic mode) and not Octane workers. Swag has
  no queue jobs or scheduled tasks, so no scheduler loop is needed either. *(builder's call,
  stated in conversation)*
- Multi-arch images. amd64 only, using the same matrix shape as wicket so arm64 can be added
  later.
- A migration script. The move happens once and is done by hand from the docs.
- Removing the cPanel deployment. It stays as it is.

## Anti-goals

- The dev box's running Swag must not change. It keeps its bind-mounted source,
  `database/database.sqlite` and `storage/app/private/media`.
- No paid GitHub features. Use standard hosted runners only, triggered by tags and manual
  dispatch only (the same zero-cost rules as wicket's workflow header).
- Image installs must not need a `docker login`. The repo is public, so the GHCR package must be
  public too.

## Constraints and current state

- The repo is `tropotek/swag` (public). It has no tags and no version file yet.
- Current `Dockerfile`: a single dev stage on `dunglas/frankenphp:1-php8.5`, used by
  `docker-compose.yml` with the source bind-mounted. `docker/php.ini` sets upload limits (26M/28M)
  that must carry into the prod image.
- Data locations today: SQLite at `database/database.sqlite` (`DB_DATABASE` defaults to
  `database_path('database.sqlite')`), and media on the `local` disk at
  `storage/app/private/media` (about 29 MB). `storage/app/public` is empty.
- No columns use APP_KEY encryption. The key only signs sessions, so a new key just logs users
  out.
- `swag:create-admin` is interactive (asks for name, email and password).
- The `/up` health route exists (`bootstrap/app.php`).
- `.gitignore` already ignores `/docker-compose-live.yml`, and that file is untracked.
- `deploy/build-cpanel.sh` strips docker files out of the cPanel bundle.
- ws.tk (hostname `ws`) is x86_64 and reachable as `ssh ws.tk`. It already runs livesites with
  `theranch-wicket`, and has a `backup-live.sh`. amd64-only images are enough.
- The only Swag stack running on the dev box is the `z-swag` project from the untracked
  `docker-compose-live.yml`, which has no `target:` and must keep building the dev image.
- `TRUSTED_PROXIES` is not wired up in Swag yet. Nothing in `bootstrap/` or `config/` reads it.
- Project rule (CLAUDE.md): API changes must update `resources/openapi.json`. This work changes
  no API endpoints.

## Decisions

### Compose files (decided by the owner)

- **Tracked:** `docker-compose.yml` (the dev stack, unchanged) and `docker-compose-example.yml`
  (the install template).
- **Ignored:** every other `docker-compose-*.yml`. In `.gitignore`, replace
  `/docker-compose-live.yml` with `/docker-compose-*.yml` plus `!/docker-compose-example.yml`.
- On the dev box, `docker-compose-live.yml` stays on disk exactly as it is, so livesites keeps
  running the source version.
- On ws.tk, `docker-compose-live.yml` is a copy of the example, edited as needed.
- `docker-compose-example.yml` follows wicket's `docker-compose-live.yml`:
  - an operator notes header (start, upgrade, logs, `exec … artisan`, `.env` settings, backups)
  - `image: ${SWAG_IMAGE:-ghcr.io/tropotek/swag}:${SWAG_TAG:-latest}`
  - `pull_policy: always`
  - `restart: unless-stopped`
  - a host port mapped to container port 8080
  - `.env` as an optional `env_file`
  - `./data:/app/data`
  - a healthcheck on `/up`

  It has its own compose project `name:` so it doesn't clash with the dev stack. The `.env`
  notes cover `APP_URL`, `TRUSTED_PROXIES=*` and `SESSION_SECURE_COOKIE=true`, for running
  behind the reverse proxy.

### Image (`Dockerfile`)

- Split into targets, as in wicket:
  - `dev`: today's image, unchanged in behaviour. `docker-compose.yml` sets `target: dev`.
    **Put `dev` last in the Dockerfile** *(builder's call)*. A build with no `target:` then still
    builds the dev image, so the dev box's untracked live compose works without being edited.
    The release workflow and the example both name `target: prod` explicitly.
  - `prod`: built from a shared Alpine FrankenPHP base, a `vendor` stage
    (`composer install --no-dev`, optimized autoloader) and an `assets` stage
    (`node:22-alpine`, `npm ci && npm run build`).
- Keep the dev stage's PHP version (8.5) for prod, using the matching FrankenPHP Alpine tag. Pin
  an exact FrankenPHP minor, as wicket does, and not `1-`.
- Install the same PHP extensions as dev, plus `opcache`. Use `php.ini-production`, plus
  `docker/php.ini` copied in as `zz-swag.ini` and an opcache ini.
- Runs as uid/gid 1000 `app`. The entrypoint starts as root only to fix `data/` ownership, then
  drops to `app` with `su-exec`.
- `ENV` defaults: `APP_ENV=production`, `APP_DEBUG=false`, logs to stderr (plus `data/logs`),
  `DB_DATABASE=/app/data/db/swag.sqlite`, `APP_PORT=8080`. Keep `CACHE_STORE` and
  `SESSION_DRIVER` in the database or on files under `data/`, so nothing important lives
  outside `data/`.
- `EXPOSE 8080`, `VOLUME /app/data`, a `HEALTHCHECK` on `/up`.
- The `APP_VERSION` build arg stamps the release version into the image. How it is surfaced is
  the builder's call (for example a `version.md` file, as in wicket).
- A `docker/artisan` wrapper on `PATH`, so `docker compose exec swag artisan …` always runs as
  `app`.

### Persistent data layout (`/app/data`)

```
data/db/swag.sqlite     database
data/media/             uploaded media (Media::DISK files)
data/private/.app-key   generated APP_KEY (unless APP_KEY is set in .env)
data/backups/           swag:backup snapshots
data/logs/              daily logs
```

In the prod image, media must land in `data/media/`. Do this by symlinking
`storage/app/private/media` to `/app/data/media` in the image, or by pointing the disk root at
`data/` through env. The builder picks, but the dev setup must stay untouched.

### Entrypoint (`docker/entry.sh`)

Same shape as wicket's, without the scheduler:

1. Create the `data/` subfolders and fix their ownership.
2. Touch the SQLite file if it is missing.
3. Set APP_KEY: the env value wins, then the persisted `data/private/.app-key`, otherwise
   generate and persist a new one.
4. Run `migrate --force`, then `optimize`.
5. Bootstrap the first admin (below).
6. `exec` the server as `app`.

### First admin (builder's call)

A fresh install needs an admin without an interactive prompt. Add a non-interactive path, for
example `swag:first-admin` modelled on wicket's `FirstAdmin`. It creates an admin from
`SWAG_ADMIN_EMAIL` with a generated password printed once to the logs, and does nothing when an
admin already exists. Keep `swag:create-admin` working as it does now.

### Backup command (builder's call)

Add `swag:backup {--keep=7}`, modelled on wicket's `Backup`. It writes a `VACUUM INTO` snapshot
to `data/backups/` and prunes old ones. The example compose header documents a host cron line:
the snapshot, then a tarball of `data/`.

### Release workflow (`.github/workflows/release.yml`)

Copy wicket's workflow as-is: `v*` tags plus `workflow_dispatch`, build `target: prod` and push
by digest, then a merge job that creates the manifest with semver tags and `latest=auto`, using
the GHA build cache and the optional Docker Hub login. Only the header comment needs editing.
After the first publish, check that the GHCR package is public and linked to the repo.

### Release script (`bin/release`)

Copy wicket's script and drop the importer-tests block. It checks you are on main with a clean
tree and a new tag, runs `pint --test` and `php artisan test`, then makes an annotated tag and
asks before pushing. wicket's `docker compose exec app` needs a running `swag` dev project, which
isn't running here, so use `docker compose run --rm --no-deps app …` (a one-off dev container)
*(builder's call)*.

### Reverse proxy

Wire `TRUSTED_PROXIES` into `bootstrap/app.php` (`trustProxies(at: …)` from the env, unset means
none trusted). Then `APP_URL`, https detection and secure cookies work behind the proxy domain
*(builder's call)*. The first release is **v0.1.0** *(builder's call)*.

### cPanel build

Update `deploy/build-cpanel.sh` so the bundle also leaves out `docker-compose-example.yml` and
`docker/`, and `bin/` if it isn't needed there.

### Docs

- New `docs/deployment-docker.md`, added to the `mkdocs.yml` nav next to "Deploying to cPanel".
  It covers:
  - a fresh install: copy the example, write `.env`, `up -d`, get the admin password from the logs
  - upgrades
  - backups
  - running behind a reverse proxy
  - **Migrating an existing install** (below)
- Update `README.md` and `docs/getting-started.md` where they describe how Swag is run or
  deployed.

### Migration to ws.tk (manual, documented)

1. On ws.tk: create `~/Projects/Live/swag/` and copy `docker-compose-example.yml` to
   `docker-compose-live.yml` there. Write `.env` with `APP_URL`, the port and the proxy settings,
   plus the dev box's `APP_KEY` so logins survive.
2. Stop writes on the dev box, or take a consistent snapshot (`sqlite3 … ".backup"`), then copy:
   - `database/database.sqlite` to `data/db/swag.sqlite`
   - `storage/app/private/media/` to `data/media/` (rsync)
3. `docker compose -f docker-compose-live.yml up -d`. The entrypoint fixes ownership and runs any
   pending migrations against the copied database.
4. Check that pages, media and API tokens work, then point the new proxy domain at it.

The dev box keeps its own copy afterwards. The two installs diverge from then on, and that is
expected.

## Rollout (decided by the owner)

1. **Builder:** implement and commit everything above, then smoke-test the prod image locally
   (see below).
2. **Owner:** runs `bin/release v0.1.0` and pushes the tag. If the GHCR package isn't public
   after the first publish, the owner makes it public on GitHub. The builder never pushes tags
   or changes GitHub settings.
3. **Builder:** once the image is published, does the ws.tk install over `ssh ws.tk` and copies
   the database and media across, following the migration steps above. Then it checks that the
   site works on ws.tk's port. The owner adds the proxy domain afterwards.

## Left to the builder

- Exact FrankenPHP and opcache settings, and the container's port number.
- How the version is surfaced, and how media is redirected into `data/` in prod.
- Whether `.dockerignore` needs more entries (`docs/`, `tests/`, `deploy/`, `storage/` contents,
  `database/*.sqlite`, `database/backups`). The prod image must not bake in dev data.
- A smoke test before the first tag: build `--target prod` locally, run it with an empty
  `data/`, and confirm `/up`, first-admin creation, an upload landing in `data/media/` and a
  restart keeping everything.
