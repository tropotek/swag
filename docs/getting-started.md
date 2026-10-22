# Getting started

Development runs entirely in Docker. You don't need PHP, Composer or Node on the host.

## Requirements

- Docker with Compose v2 (`docker compose version`)
- Git

## First run

```bash
git clone <repo-url> Swag && cd Swag
cp .env.example .env

docker compose build app
docker compose run --rm app composer install
docker compose run --rm node sh -c 'npm ci && npm run build'

touch database/database.sqlite
docker compose run --rm app php artisan key:generate
docker compose run --rm app php artisan migrate

docker compose up -d app
docker compose exec app php artisan swag:create-admin
```

Open <http://localhost:8080> and log in with the admin account you just created.

`swag:create-admin` refuses to run once an admin exists. Pass `--force` to add another.

## The containers

| Service | Image | Purpose |
|---|---|---|
| `app` | `swag-dev` (the `dev` target of `Dockerfile`, FrankenPHP on PHP 8.5) | Serves the site on port 80 inside the container. Runs `php`, `composer` and `artisan`. |
| `node` | `node:22-alpine` (profile `tools`) | Runs `npm` to build assets. Started on demand with `docker compose run`. |

The project directory is bind-mounted at `/app`, so code changes are live without a rebuild.
The `Dockerfile`'s other target, `prod`, is the release image; see
[Deploying with Docker](deployment-docker.md).
The SQLite database lives at `database/database.sqlite` and survives container rebuilds.

`docker/php.ini` is mounted at `$PHP_INI_DIR/conf.d/zz-swag.ini` and holds the PHP settings the
app needs, chiefly `upload_max_filesize` and `post_max_size` for file uploads. Edit it and
restart the container — no rebuild. Keep both above `swag.media.max_kb` (25 MB): when PHP rejects
the body, Laravel never sees the file and the uploader reports "No file received".

### Settings

These are read by Compose from the shell environment or `.env`:

| Variable | Default | Effect |
|---|---|---|
| `APP_PORT` | `8080` | Host port for the site |
| `UID` / `GID` | `1000` | User the containers run as, so files they write stay owned by you |

FrankenPHP is started with `SERVER_NAME=:80`, so it serves plain HTTP and doesn't try to issue
certificates. Put a reverse proxy in front if you want HTTPS locally.

## Everyday commands

```bash
docker compose up -d app                               # start
docker compose down                                    # stop
docker compose run --rm app php artisan test           # run the test suite
docker compose run --rm node npm run build             # rebuild CSS/JS after frontend edits
docker compose run --rm app php artisan migrate        # apply new migrations
docker compose exec app php artisan route:list         # list routes
docker compose run --rm app php artisan swag:prune-media    # report unreferenced uploads
```

### Pruning unused uploads

Attaching a file uploads it immediately, so abandoning an edit — or deleting the line from the
Markdown — leaves the file behind with nothing pointing at it.

```bash
php artisan swag:prune-media                # report only; deletes nothing
php artisan swag:prune-media --force        # delete them
php artisan swag:prune-media --force --hours=1
```

It finds two things: media rows whose id appears in no page, and files on the disk with no row
at all. Anything uploaded in the last 24 hours is left alone, because a file is uploaded before
the page carrying its link is saved — `--hours` changes that window. Run it without `--force`
first and read the list; a file deleted here is gone.

## Tests

The suite uses [Pest](https://pestphp.com) with an in-memory SQLite database, so it never
touches your dev data. Most tests live in `tests/Feature/` and run inside a transaction. The few
that can't, such as the backup snapshot, live in `tests/Isolated/` and migrate a fresh database
instead.

| File | Covers |
|---|---|
| `AuthTest.php` | Login, logout, throttling, no registration routes |
| `PasswordChangeTest.php` | Forced password change |
| `AccountTest.php` | Name and email updates |
| `CreateAdminCommandTest.php` | The `swag:create-admin` command |
| `FirstAdminCommandTest.php` | The `swag:first-admin` command (Docker first start) |
| `TrustedProxiesTest.php` | `TRUSTED_PROXIES` behind a reverse proxy |
| `../Isolated/BackupCommandTest.php` | The `swag:backup` command |
| `PageModelTest.php` | Markdown rendering and sanitising |
| `PagePolicyTest.php` | Owner-only access |
| `WebPagesTest.php` | Feed, page view, edit, delete |
| `Api/PagesApiTest.php` | The REST API |
| `MediaModelTest.php` | Media model, blocklist, markdown helper, policy |
| `MediaUploadTest.php` | Session uploads from the editor |
| `Api/MediaApiTest.php` | Token uploads, validation, size and type limits |
| `MediaServeTest.php` | Owner-only serving, inline vs download, range requests, headers |
| `MediaLinksTest.php` | Uploaded-file links open in a new tab |
| `TokensTest.php` | Creating and revoking API tokens |
| `Admin/UsersTest.php` | The admin Users screen |

## Frontend

Bootstrap 5 is installed from npm and bundled by Vite. The single entry point is
`resources/js/app.js`, which imports Bootstrap's CSS and JS plus `resources/css/app.css`.
Views are Blade templates in `resources/views/` extending `layouts/app.blade.php`.
