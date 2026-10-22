# Deploying with Docker

Each release is published as a Docker image, `ghcr.io/tropotek/swag`. An install is a
folder with three things in it: a compose file, an optional `.env`, and a `data/` directory
holding everything that must survive an upgrade. No source code is needed.

The image serves plain HTTP on port 8080. Put a reverse proxy in front of it for HTTPS.

## Install

    mkdir swag && cd swag
    curl -fsSLo docker-compose-live.yml \
      https://raw.githubusercontent.com/tropotek/swag/main/docker-compose-example.yml

Write a `.env` next to it:

    SWAG_PORT=8080                     # host port
    APP_URL=https://swag.example.org   # the address people use
    SWAG_ADMIN_EMAIL=you@example.org   # first admin on a fresh install

Start it, then read the first admin's password from the logs. It's printed once:

    docker compose -f docker-compose-live.yml up -d
    docker compose -f docker-compose-live.yml logs swag | grep 'shown once'

Log in with that email and password. Swag asks you to change the password straight away.
To choose the password yourself, set `SWAG_ADMIN_PASSWORD` in `.env` before the first start.

On every start, the container creates any missing folders under `data/`, keeps or generates the
app key, runs database migrations, and creates the first admin if there's none yet.

### What's in `data/`

| Path | What |
|---|---|
| `data/db/swag.sqlite` | The database |
| `data/media/` | Uploaded files |
| `data/private/.app-key` | The generated app key (unless `APP_KEY` is set in `.env`) |
| `data/backups/` | `swag:backup` snapshots |
| `data/logs/` | Daily log files, kept `LOG_DAILY_DAYS` days (default 14) |

## Upgrade

    docker compose -f docker-compose-live.yml pull
    docker compose -f docker-compose-live.yml up -d

The compose file sets `pull_policy: always`, so stopping and starting the stack also picks up a
new `:latest`. To stay on one version, set `SWAG_TAG=0.1.0` in `.env`.

## Artisan

    docker compose -f docker-compose-live.yml exec swag artisan <command>

`artisan` always runs as the app user, so it never leaves root-owned files in `data/`.

## Backups

`swag:backup` writes a consistent snapshot of the database to `data/backups/` while the site
keeps running, and keeps the newest 7 (`--keep=N` to change it). Then archive the whole `data/`
directory. A nightly host crontab line:

    15 2 * * *  cd /srv/swag && docker compose -f docker-compose-live.yml exec -T swag artisan swag:backup \
                && tar -czf backups/swag-$(date +\%F).tgz data

!!! warning
    Keep `data/private/.app-key` with your backups. Losing it logs everyone out.

### Restoring a snapshot

    docker compose -f docker-compose-live.yml stop
    sudo cp data/backups/swag-20261023-021500.sqlite data/db/swag.sqlite
    docker compose -f docker-compose-live.yml start

Snapshots are readable only by the container's user (uid 1000), so copy them with `sudo` if your
host user is someone else. On start, the container gives any files you copied in back to its
user.

## Behind a reverse proxy

When a proxy terminates TLS in front of the container, add these to `.env` and restart:

    APP_URL=https://swag.example.org
    TRUSTED_PROXIES=*            # or a comma list of the proxy's addresses
    SESSION_SECURE_COOKIE=true

Without `TRUSTED_PROXIES`, Swag ignores the proxy's `X-Forwarded-*` headers. It then builds
`http://` links and can't tell the request was secure.

## Migrating an existing install

To move an existing Swag (for example a dev checkout or a cPanel site) into a Docker install,
copy across its database, its uploaded files and, optionally, its app key.

1. Set up the new folder as in [Install](#install), but don't start it yet. Add the old
   install's `APP_KEY` to `.env` so everyone stays logged in. `SWAG_ADMIN_EMAIL` isn't needed,
   because the copied database already has an admin.
2. On the old install, take a consistent copy of the database and copy the uploads across:

        sqlite3 database/database.sqlite ".backup /tmp/swag.sqlite"
        scp /tmp/swag.sqlite newhost:swag/data/db/swag.sqlite
        rsync -a storage/app/private/media/ newhost:swag/data/media/

3. Start it. The container fixes file ownership and runs any migrations the old database
   is missing:

        docker compose -f docker-compose-live.yml up -d

4. Check that your pages, their attachments and your API tokens work. Then point your
   domain at the new install.

## Releasing (maintainers)

    bin/release v1.2.3

This runs the code style check and the tests in the dev container, then tags the release and
asks before pushing the tag. Pushing a `v*` tag starts `.github/workflows/release.yml`, which
builds the image and publishes `:1.2.3` and `:latest`. Prerelease tags such as `v1.3.0-rc.1`
don't move `:latest`.
