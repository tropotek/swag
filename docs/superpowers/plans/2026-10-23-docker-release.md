# Docker Image Releases Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Pushing a `v*` tag publishes a production Swag image to `ghcr.io/tropotek/swag`. An
install is then just `docker-compose-live.yml`, `.env` and `data/`. The first install is on
ws.tk, seeded from the dev box.

**Architecture:** A multi-stage `Dockerfile` has a `prod` target (Alpine FrankenPHP in classic
mode, no build tools) and the existing `dev` target, which comes last. An entrypoint prepares
`/app/data`, keeps APP_KEY, runs migrations and bootstraps the first admin. A GitHub Actions
workflow copied from wicket builds the image on tags, and `bin/release` gates tagging on local
tests.

**Tech Stack:** Laravel 13, Pest, FrankenPHP (`dunglas/frankenphp`, PHP 8.5), Docker Buildx,
GitHub Actions, GHCR.

**Spec:** `docs/superpowers/specs/2026-10-23-docker-release-design.md`

**Reference project (read-only):** `~/Projects/Dev/wicket`. Its `Dockerfile`,
`docker/entry.sh`, `docker/artisan`, `docker/opcache.ini`, `.github/workflows/release.yml`,
`bin/release`, `docker-compose-live.yml`, `app/Console/Commands/{FirstAdmin,Backup}.php` and
their tests are the models named below.

## Global Constraints

- The dev box's running Swag must not change. Never edit the untracked
  `docker-compose-live.yml`. A build with no `target:` must still produce the dev image.
- Never push tags, push to `origin`, or change GitHub settings. The owner does those.
- Image: `ghcr.io/tropotek/swag`, tags `:X.Y.Z` plus `:latest` (`latest=auto`), amd64 only.
- Container port `8080`. Persistent root `/app/data`, laid out as `db/swag.sqlite`, `media/`,
  `private/.app-key`, `backups/`, `logs/`.
- Runtime user uid/gid 1000 `app`. The entrypoint is root only until it drops privileges with
  `su-exec`.
- Upload limits from `docker/php.ini` (26M/28M) apply in prod.
- Zero-cost CI: standard runners, `v*` tags plus `workflow_dispatch` only, a timeout on every
  job.
- No API changes, so `resources/openapi.json` stays untouched.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Run tests with `docker compose run --rm --no-deps app php artisan test`. The `swag` dev
  project isn't running on this box.

## Review Focus

1. **Existing install upgraded:** an older database copied into `data/db/` must migrate cleanly
   on first start, and pages and media must render. This is pinned by the Task 5 smoke test
   with a copy of the dev database.
2. **Restart keeps everything:** the second start must reuse the same APP_KEY, must not create a
   second admin, and must not reprint a password. Pinned by the Task 2 idempotence test and the
   Task 5 restart check.
3. **Bind mount owned by another uid:** `./data` created by the host user (or by root) must
   still be writable by `app` after the entrypoint runs. Pinned by the Task 5 smoke test, which
   uses a root-owned `data/`.
4. **Dev data leaking into the image:** `.env`, `database/*.sqlite`, media and
   `bootstrap/cache/*.php` must not be baked into the prod image. Pinned by the Task 5 image
   inspection step.
5. **Behind the https proxy:** with `TRUSTED_PROXIES=*`, a request carrying
   `X-Forwarded-Proto: https` must be treated as secure. Without the setting, it must not be.
   Pinned by the Task 1 tests.

---

### Task 1: Trust reverse proxies from `TRUSTED_PROXIES`

**Files:**
- Modify: `bootstrap/app.php` (inside `withMiddleware`)
- Test: `tests/Feature/TrustedProxiesTest.php`

**Interfaces:**
- Produces: env `TRUSTED_PROXIES`, either `*` or a comma list of IPs/CIDRs. Unset means no
  proxy is trusted.

- [ ] **Step 1: Write the failing tests**

```php
afterEach(fn () => putenv('TRUSTED_PROXIES'));

it('treats forwarded https as secure when proxies are trusted', function () {
    putenv('TRUSTED_PROXIES=*');
    $this->refreshApplication();

    $this->get('/up', ['X-Forwarded-Proto' => 'https'])->assertOk();

    expect(request()->isSecure())->toBeTrue();
});

it('ignores forwarded headers when no proxy is trusted', function () {
    putenv('TRUSTED_PROXIES');
    $this->refreshApplication();

    $this->get('/up', ['X-Forwarded-Proto' => 'https'])->assertOk();

    expect(request()->isSecure())->toBeFalse();
});
```

If `request()` after the call doesn't reflect the handled request, assert on a throwaway route
that returns `request()->isSecure()` instead. The two assertions must not change.

- [ ] **Step 2: Run the tests.** `docker compose run --rm --no-deps app php artisan test --filter=TrustedProxies`. Expected: the first test FAILS.

- [ ] **Step 3: Implement.** In `withMiddleware`, read `env('TRUSTED_PROXIES')`. Map `*` to
  `'*'`, otherwise trim and explode on commas, then call `$middleware->trustProxies(at: …)`.
  Copy wicket's `bootstrap/app.php:18-21`, including its comment.

- [ ] **Step 4: Run the tests.** Same command. Expected: PASS. Then run the full suite.
  Expected: all pass.

- [ ] **Step 5: Commit.** `feat: trust reverse proxies listed in TRUSTED_PROXIES`

### Task 2: `swag:first-admin` command

**Files:**
- Create: `app/Console/Commands/FirstAdmin.php`
- Modify: `config/swag.php` (add the `first_admin` block)
- Test: `tests/Feature/FirstAdminCommandTest.php`

**Interfaces:**
- Produces: `php artisan swag:first-admin`, which always exits 0 so it never blocks container
  start. Reads `config('swag.first_admin.email')` (env `SWAG_ADMIN_EMAIL`),
  `config('swag.first_admin.name')` (env `SWAG_ADMIN_NAME`, default `Admin`) and
  `config('swag.first_admin.password')` (env `SWAG_ADMIN_PASSWORD`, default empty).

Behaviour (modelled on wicket's `FirstAdmin`, adapted to swag's `is_admin` boolean):
- If any admin exists, do nothing silently.
- If no email is set, warn once (`Set SWAG_ADMIN_EMAIL and restart, or run: php artisan swag:create-admin`) and exit 0.
- Otherwise create the user with `forceCreate` (`is_admin` true, email lowercased and trimmed). If
  no password was given, generate one with `Str::password(20, symbols: false)`, set
  `must_change_password` to true *(my call: a password printed to the logs should be replaced)*,
  and print `First admin <email> password (shown once): <password>`.
- An invalid email is reported as an error, nothing is created, and the command still exits 0.

- [ ] **Step 1: Write the failing tests.** Use `config()->set(...)` in each test.

```php
it('creates the first admin with a generated password', function () {
    config()->set('swag.first_admin.email', ' Ada@Example.COM ');

    $this->artisan('swag:first-admin')
        ->expectsOutputToContain('password (shown once)')
        ->assertSuccessful();

    $user = User::sole();
    expect($user->email)->toBe('ada@example.com')
        ->and($user->is_admin)->toBeTrue()
        ->and($user->must_change_password)->toBeTrue();
});

it('uses a given password without forcing a change', function () {
    config()->set('swag.first_admin.email', 'ada@example.com');
    config()->set('swag.first_admin.password', 'correct-horse-battery');

    $this->artisan('swag:first-admin')
        ->doesntExpectOutputToContain('shown once')
        ->assertSuccessful();

    $user = User::sole();
    expect(Hash::check('correct-horse-battery', $user->password))->toBeTrue()
        ->and($user->must_change_password)->toBeFalse();
});

it('does nothing when an admin already exists', function () {
    User::factory()->admin()->create();
    config()->set('swag.first_admin.email', 'ada@example.com');

    $this->artisan('swag:first-admin')->doesntExpectOutputToContain('shown once')->assertSuccessful();

    expect(User::count())->toBe(1);
});

it('warns and succeeds when no email is configured', function () {
    $this->artisan('swag:first-admin')->expectsOutputToContain('SWAG_ADMIN_EMAIL')->assertSuccessful();

    expect(User::count())->toBe(0);
});

it('rejects an invalid email without failing startup', function () {
    config()->set('swag.first_admin.email', 'not-an-email');

    $this->artisan('swag:first-admin')->assertSuccessful();

    expect(User::count())->toBe(0);
});
```

- [ ] **Step 2: Run the tests.** `--filter=FirstAdminCommand`. Expected: FAIL (command not found).
- [ ] **Step 3: Implement the config block and the command** as described above.
- [ ] **Step 4: Run the tests.** Expected: PASS. Then run the full suite. Expected: all pass.
- [ ] **Step 5: Commit.** `feat: add swag:first-admin for container installs`

### Task 3: `swag:backup` command and data-path config

**Files:**
- Create: `app/Console/Commands/Backup.php`
- Modify: `config/swag.php` (add `'data_path' => env('SWAG_DATA_PATH', base_path('data'))`)
- Modify: `tests/Pest.php`, `phpunit.xml` (add an `Isolated` suite)
- Test: `tests/Isolated/BackupCommandTest.php`

**Interfaces:**
- Produces: `php artisan swag:backup {--keep=7}`. It writes
  `<swag.data_path>/backups/swag-YYYYmmdd-His.sqlite` (the name comes from `now()`, so the tests
  can travel in time) via `VACUUM INTO`. If that file already exists it fails with an error,
  because `VACUUM INTO` won't overwrite. It chmods the file 0600, keeps the
  newest `--keep` snapshots (minimum 1), and prints `Snapshot written: <path>`. On a non-SQLite
  connection it fails with an error.
- Produces: `config('swag.data_path')`, also used by Task 5's logging channel.

Why the new suite: `VACUUM INTO` fails inside a transaction, and `tests/Pest.php` applies
`RefreshDatabase` (which wraps each test in one) to all of `tests/Feature`. Add
`pest()->extend(Tests\TestCase::class)->use(Illuminate\Foundation\Testing\DatabaseMigrations::class)->in('Isolated');`
and a `<testsuite name="Isolated"><directory>tests/Isolated</directory></testsuite>`.

- [ ] **Step 1: Write the failing tests.** Point `swag.data_path` at a fresh temp dir in
  `beforeEach` and delete it in `afterEach`. Follow wicket's `tests/Feature/BackupTest.php`:
  - `it('writes a readable snapshot')`: create a `Page` titled `Snapshot Me`, run the command,
    and expect `Snapshot written` in the output and exactly one `swag-*.sqlite` file with mode
    `600`. Open it as a `snapshot` sqlite connection and check that
    `pages.title` = `Snapshot Me`.
  - `it('keeps only the newest')`: run three times with `--keep=2`, calling
    `$this->travel(1)->seconds()` before each run. Expect 2 files.
- [ ] **Step 2: Run the tests.** `--filter=BackupCommand`. Expected: FAIL.
- [ ] **Step 3: Implement** as described above (create the backups dir with mode 0700).
- [ ] **Step 4: Run the full suite.** Expected: all pass, and both suites run.
- [ ] **Step 5: Commit.** `feat: add swag:backup SQLite snapshots`

### Task 4: Release version in the footer

**Files:**
- Modify: `config/app.php` (add `'version' => env('APP_VERSION', 'dev')`)
- Modify: `resources/views/layouts/app.blade.php:77-81` (footer)
- Test: `tests/Feature/WebPagesTest.php` (add one test)

**Interfaces:**
- Produces: `config('app.version')`. The image sets env `APP_VERSION` (Task 5).

- [ ] **Step 1: Write the failing tests.** `it('shows the release version in the footer')`:
  `config()->set('app.version', '0.1.0')`, GET the login page (any page using the layout),
  `assertSee('v0.1.0')`. `it('hides the version on dev and cPanel installs')`: leave the default
  `dev`, GET the same page, `assertDontSee('vdev')`. The dev box and cPanel must look unchanged.
- [ ] **Step 2: Run it.** Expected: FAIL.
- [ ] **Step 3: Implement.** When `config('app.version') !== 'dev'`, put
  `v{{ config('app.version') }}` as the first footer item, followed by the same `|` separator.
- [ ] **Step 4: Run the full suite.** Expected: all pass.
- [ ] **Step 5: Commit.** `feat: show the release version in the footer`

### Task 5: Production image and entrypoint

**Files:**
- Modify: `Dockerfile`
- Create: `docker/entry.sh`, `docker/artisan`, `docker/opcache.ini`
- Modify: `config/logging.php` (add the `data` channel)
- Modify: `.dockerignore`
- Modify: `docker-compose.yml` (`build.target: dev`)

**Interfaces:**
- Consumes: `swag:first-admin` (Task 2), `config('swag.data_path')` (Task 3), env `APP_VERSION`
  (Task 4), `TRUSTED_PROXIES` (Task 1).
- Produces: the build target `prod`, the build arg `APP_VERSION` (a `v` prefix is stripped),
  and the `artisan` command on `PATH`.

**Dockerfile**, modelled on wicket's but with these differences:
- The first line is `# syntax=docker/dockerfile:1` (needed for `${VAR#v}` in `ENV`).
- Stage order: `base` (`dunglas/frankenphp:<pinned>-php8.5-alpine`), `vendor`, `assets`,
  `prod`, then **`dev` last**. `dev` is today's file content, unchanged (still
  `FROM dunglas/frankenphp:1-php8.5`).
- For `<pinned>`, use the newest `1.N` that has a `1.N-php8.5-alpine` tag. Check it with
  `docker manifest inspect dunglas/frankenphp:1.N-php8.5-alpine`.
- Extensions: `pdo_sqlite intl zip pcntl opcache`, plus `apk add su-exec` (curl is already
  there). Opcache is built into PHP 8.5, so if `install-php-extensions opcache` errors, drop it
  from the list and only copy the ini file.
- No Octane: the `vendor` stage skips wicket's worker-stub copy. Setting `ENTRYPOINT` clears the
  inherited CMD, and the base CMD is only flags anyway, so set it explicitly:
  `CMD ["frankenphp","run","--config","/etc/frankenphp/Caddyfile","--adapter","caddyfile"]`,
  with `ENV SERVER_NAME=:8080`.
- Ini files: `php.ini-production`, then `docker/php.ini` as `zz-swag.ini`, then
  `docker/opcache.ini` (wicket's, with the Octane comment removed).
- In the `prod` stage, `ARG APP_VERSION=dev` then `ENV APP_VERSION=${APP_VERSION#v}`. The
  workflow's `build-args` stay as wicket's. `v0.1.0` becomes `0.1.0`, and an unset arg gives
  `dev`, which the footer hides.
- `RUN`: make the `storage/framework/{cache,sessions,views}`, `storage/logs` and
  `bootstrap/cache` directories. Replace `storage/app/private/media` with a symlink to
  `/app/data/media`, and run `php artisan storage:link` (or the equivalent `ln -s`).
  `chown app:app` the writable paths and `/config/caddy` and `/data/caddy`.
- `ENV`: `APP_ENV=production`, `APP_DEBUG=false`, `LOG_CHANNEL=stack`, `LOG_STACK=stderr,data`,
  `DB_CONNECTION=sqlite`, `DB_DATABASE=/app/data/db/swag.sqlite`,
  `SWAG_DATA_PATH=/app/data`, `APP_PORT=8080`. The session and cache drivers stay `database`
  (that's the app's default when env is unset).
- `EXPOSE 8080`, `VOLUME ["/app/data"]`, `ENTRYPOINT ["/app/docker/entry.sh"]`, and a
  `HEALTHCHECK` with curl on `http://127.0.0.1:8080/up`.

**`config/logging.php`:** add a `data` channel: driver `daily`,
path `env('SWAG_DATA_PATH', base_path('data')).'/logs/swag.log'`, `days` from
`env('LOG_DAILY_DAYS', 14)`. It reads the env directly because a config file can't call
`config()`.

**`docker/entry.sh`:** wicket's script with these changes:
- No scheduler loop.
- Subfolders are `db media private backups logs`.
- The key message says `swag:`.
- The admin line is `as_app php artisan swag:first-admin --no-interaction`.

**`docker/artisan`:** wicket's script, unchanged. Make both scripts executable (`git add --chmod=+x`).

**`.dockerignore`:** keep the existing entries and add these:
`.env`, `.env.*`, `!.env.example`, `data`, `database/*.sqlite`, `database/backups`,
`storage/app/private/media`, `storage/logs/*`, `storage/framework/*/*`, `bootstrap/cache/*.php`,
`public/build`, `public/hot`, `public/storage`, `tests`, `docs`, `site`, `deploy`, `skills`,
`.github`, `docker-compose*.yml`. **Do not** exclude `skills`:
`TokenController` reads `skills/swag/SKILL.md` on every request.

- [ ] **Step 1: Make the changes above.** Run the full test suite. Expected: all pass.
- [ ] **Step 2: Check the dev image is still the default.** Run `docker build -t swag-devcheck .`
  and then `docker run --rm swag-devcheck which composer`. Expected: prints a path (only the dev
  stage has Composer).
- [ ] **Step 3: Build prod.** `docker build --target prod --build-arg APP_VERSION=v0.0.0-smoke -t swag:smoke .`
  Expected: succeeds.
- [ ] **Step 4: Inspect the image for leaks.** `docker run --rm --entrypoint sh swag:smoke -c 'ls -la /app/.env /app/database/*.sqlite /app/bootstrap/cache/*.php /app/storage/app/private/media 2>&1; readlink /app/storage/app/private/media'`.
  Expected: no `.env` and no `.sqlite`. `bootstrap/cache` holds only `packages.php` and
  `services.php`, which `package:discover` makes at build time (no `config.php`, `routes-*.php`
  or `events.php`). The media path is a symlink to `/app/data/media`. Also,
  `docker run --rm --entrypoint sh swag:smoke -c 'test -f /app/skills/swag/SKILL.md'` exits 0.
- [ ] **Step 5: Smoke test a fresh install.** Use a scratchpad dir with `data/` created by
  `sudo mkdir` (owned by root) or by a different uid. Run
  `docker run -d --name swag-smoke -p 18080:8080 -e SWAG_ADMIN_EMAIL=admin@example.com -e APP_URL=http://localhost:18080 -v $PWD/data:/app/data swag:smoke`.
  Expected:
  - `curl -fsS localhost:18080/up` returns 200.
  - `docker logs swag-smoke` shows the generated-key line and the password exactly once.
  - `data/db/swag.sqlite` and `data/private/.app-key` exist, owned by uid 1000.
  - Log in with the printed password in a browser (or with curl and the CSRF token). Upload a
    small PNG on a page, and a file appears under `data/media/`.
  - The footer shows `v0.0.0-smoke`, and the tokens page loads (it reads `skills/`).
  - `docker exec swag-smoke artisan swag:backup` writes `data/backups/swag-*.sqlite`.
- [ ] **Step 6: Restart check.** `docker restart swag-smoke`. Expected: the logs show no new
  password and no new key, `.app-key` is unchanged, the session still works and the upload
  still serves.
- [ ] **Step 7: Upgrade-from-dev check.** Make a fresh `data2/` with a copy of
  `database/database.sqlite` as `data2/db/swag.sqlite` and `storage/app/private/media/` as
  `data2/media/`. Run the image on it with `-e APP_KEY=<dev .env APP_KEY>`. Expected:
  migrations succeed, existing pages list and their media serve, and no first-admin password is
  printed (an admin exists).
- [ ] **Step 8: Clean up** the containers, the image and the scratch dirs. **Commit.**
  `feat: add production Docker image and entrypoint`

### Task 6: Install template, ignore rules, cPanel bundle

**Files:**
- Create: `docker-compose-example.yml`
- Modify: `.gitignore` (replace `/docker-compose-live.yml`)
- Modify: `deploy/build-cpanel.sh:26-28` (the `rm -rf` list)

**Interfaces:**
- Consumes: the image and env names from Tasks 1, 2, 3 and 5.

**`docker-compose-example.yml`:** wicket's `docker-compose-live.yml`, adapted for swag:
- `name: swag-live`
- service `swag`
- `image: ${SWAG_IMAGE:-ghcr.io/tropotek/swag}:${SWAG_TAG:-latest}`, `pull_policy: always`
- `"${SWAG_PORT:-8080}:8080"`
- `APP_URL` and `APP_NAME: ${APP_NAME:-Swag}` in `environment`

The header notes cover:
- copying this file to `docker-compose-live.yml`
- start, upgrade and logs (where the first admin's password appears)
- `exec swag artisan …`
- the `.env` settings: `APP_URL`, `SWAG_ADMIN_EMAIL`, `TRUSTED_PROXIES=*`,
  `SESSION_SECURE_COOKIE=true`, the mail settings, and `APP_KEY` when migrating
- the cron backup line using `swag:backup` and then `tar` of `data`
- the `data/` layout from Global Constraints

Keep wicket's healthcheck block (curl `/up`, 30s/5s/3, start_period 40s), as the spec asks.

**`.gitignore`:** `/docker-compose-*.yml` then `!/docker-compose-example.yml`, and add `/data/`.
`swag:backup` and the `data` log channel default to `base_path('data')` in dev.

- [ ] **Step 1: Make the changes.**
- [ ] **Step 2: Check the ignore rules.** `git status --porcelain docker-compose-live.yml` prints nothing.
  `git check-ignore -v docker-compose-live.yml` names the new rule. `git check-ignore docker-compose-example.yml`
  exits 1.
- [ ] **Step 3: Check that the template parses.** `docker compose -f docker-compose-example.yml config -q`. Expected: exit 0.
- [ ] **Step 4: cPanel bundle.** Add `dist/swag-app/docker-compose-example.yml`, `dist/swag-app/docker` and
  `dist/swag-app/bin` to the `rm -rf` list, and **remove `dist/swag-app/skills`** from it. That's an
  existing bug: the tokens page reads `skills/swag/SKILL.md`. Run `deploy/build-cpanel.sh` on a clean tree (commit
  first if needed, or stash), then
  `tar -tzf dist/swag-cpanel.tar.gz | grep -E '^swag-app/(docker|bin)/|docker-compose-example'`
  should print nothing, and `tar -tzf dist/swag-cpanel.tar.gz | grep -c '^swag-app/skills/swag/SKILL.md$'`
  should print `1`.
- [ ] **Step 5: Commit.** `feat: add docker-compose-example.yml install template`

### Task 7: Release workflow and release script

**Files:**
- Create: `.github/workflows/release.yml`
- Create: `bin/release` (executable)

**Interfaces:**
- Consumes: the `prod` target and the `APP_VERSION` build arg (Task 5).

**`release.yml`:** wicket's file verbatim, except that the header's first line names Swag and
any `APP_VERSION` prefix stripping from Task 5 matches what the Dockerfile expects.

**`bin/release`:** wicket's script with these changes:
- The importer block is removed.
- The two checks become `docker compose run --rm --no-deps -T app vendor/bin/pint --test </dev/null`
  and `docker compose run --rm --no-deps -T app php artisan test </dev/null`.
- The push prompt text names Swag's image build.

- [ ] **Step 1: Create both files.**
- [ ] **Step 2: Lint.** `docker run --rm -v "$PWD":/repo -w /repo rhysd/actionlint:latest` (exit 0),
  `bash -n bin/release` (exit 0), and `shellcheck bin/release docker/entry.sh docker/artisan` if
  it's available.
- [ ] **Step 3: Check the guards.** `bin/release 0.1` exits 1 with usage. On a dirty tree,
  `bin/release v0.0.1` exits 1 with "Commit or stash". Don't run it on a clean tree.
- [ ] **Step 4: Commit.** `feat: add GHCR release workflow and bin/release`

### Task 8: Docs

**Files:**
- Create: `docs/deployment-docker.md`
- Modify: `mkdocs.yml` (nav: `Deploying with Docker: deployment-docker.md` before the cPanel entry)
- Modify: `README.md`, `docs/getting-started.md` (where they describe running or deploying)

**Content of `deployment-docker.md`:**
- Install: copy the example to `docker-compose-live.yml`, write `.env`, `up -d`, read the admin
  password from `logs`, log in and change it.
- Upgrade: `pull` then `up -d`, or a livesites stop and start.
- Backups: the cron line, and the warning to keep `data/private/.app-key`.
- Behind a reverse proxy: `APP_URL`, `TRUSTED_PROXIES`, `SESSION_SECURE_COOKIE`.
- Migrating an existing install: the spec's four steps, using `sqlite3 database/database.sqlite ".backup /tmp/swag.sqlite"`,
  `rsync -a storage/app/private/media/ host:…/data/media/`, and copying `APP_KEY`.
- Releasing (for maintainers): `bin/release vX.Y.Z`.

- [ ] **Step 1: Write the docs.**
- [ ] **Step 2: Build.** `docker run --rm -v "$PWD":/docs -w /docs python:3-slim sh -c 'pip -q install -r docs/requirements.txt && mkdocs build --strict -d /tmp/site'`.
  Expected: exit 0, with no warnings about the nav.
- [ ] **Step 3: Commit.** `docs: add Docker deployment and migration guide`

### Task 9: Hand off for release, then install on ws.tk

**This task pauses for the owner.**

- [ ] **Step 1: Hand off.** Tell the owner that everything is committed on `main` and the smoke
  test passed. Ask them to `git push origin main`, then run `bin/release v0.1.0`, then make the
  GHCR package `tropotek/swag` public if it isn't. Wait for them to confirm.
- [ ] **Step 2: Check the image is public.** `docker --config "$(mktemp -d)" pull ghcr.io/tropotek/swag:0.1.0`
  (an empty config, so it pulls anonymously without logging the owner out). Expected: the pull succeeds.
- [ ] **Step 3: Pick the port.** `ssh ws.tk 'ss -ltnH | awk "{print \$4}"'`. Choose a free
  host port (try 8222) and use it as `SWAG_PORT`.
- [ ] **Step 4: Prepare the install folder.** Create `~/Projects/Live/swag/data/{db,media}` on
  ws.tk, `scp` `docker-compose-example.yml` there as `docker-compose-live.yml`, and set its
  `name:` to `z-swag`, the livesites convention. Write `.env` (mode 600) with these lines:
  - `SWAG_PORT=<port>`
  - `APP_URL=http://ws.tk:<port>`: the owner changes it to the proxy domain later.
  - `APP_KEY=<dev .env APP_KEY>`
  - `TRUSTED_PROXIES=*`
- [ ] **Step 5: Copy the data.** On the dev box, take a snapshot with
  `sqlite3 database/database.sqlite ".backup <scratchpad>/swag.sqlite"` (or with
  `docker compose -f docker-compose-live.yml exec app php -r` `VACUUM INTO`, if `sqlite3` isn't
  installed). Then `scp` it to `ws.tk:~/Projects/Live/swag/data/db/swag.sqlite`, and
  `rsync -a storage/app/private/media/ ws.tk:~/Projects/Live/swag/data/media/`.
- [ ] **Step 6: Start.** `ssh ws.tk 'cd ~/Projects/Live/swag && docker compose -f docker-compose-live.yml up -d && sleep 20 && docker compose -f docker-compose-live.yml logs --tail=50'`.
  Expected: migrations run with no errors, and there's no first-admin password (an admin already
  exists).
- [ ] **Step 7: Verify.** `curl -fsS http://ws.tk:<port>/up` returns 200. Compare the page count
  with the dev box (`artisan tinker --execute='echo App\Models\Page::count();'` on both). Fetch
  one media file over HTTP. Make an API call with an existing token. Check that the dev box's
  Swag still answers on `:8222`.
- [ ] **Step 8: Backups need no change.** ws.tk's `~/Projects/Live/backup-live.sh` already
  archives every folder that has a `docker-compose-live.yml`, stopping the site first. The ws.tk
  user is uid 1000, so it can read `data/private`. Run `ssh ws.tk 'grep -c swag ~/Backup/backup-live.log'`
  after the next nightly run, or tell the owner to check it.
- [ ] **Step 9: Report** the URL and port to the owner, ready for the proxy domain. Remind them
  to set `APP_URL` and `SESSION_SECURE_COOKIE=true` in ws.tk's `.env`, then restart.
