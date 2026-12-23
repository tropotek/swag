#!/bin/sh
# Container entrypoint for the shipped image: prepare /app/data, keep APP_KEY, migrate, cache,
# create the first admin, then exec the server as the unprivileged `app` user.
set -eu
cd /app

# A power cut can leave these caches empty, and Laravel then dies on every start, before it could
# rebuild them. Drop them first; `artisan optimize` below writes them again.
rm -f bootstrap/cache/config.php bootstrap/cache/events.php bootstrap/cache/routes-v7.php

as_app() { su-exec app "$@"; }

DATA=/app/data
mkdir -p "$DATA/db" "$DATA/media" "$DATA/private" "$DATA/backups" "$DATA/logs"
# Bind mounts arrive owned by the host user, and files copied in later (a restored snapshot,
# rsynced media) may be root's. Walk the tree only when something isn't app's already.
if [ -n "$(find "$DATA" ! -user app -print -quit)" ]; then
    chown -R app:app "$DATA"
fi
chmod 700 "$DATA/private"

if [ "${DB_CONNECTION:-sqlite}" = sqlite ] && [ ! -f "$DB_DATABASE" ]; then
    as_app touch "$DB_DATABASE"
fi

# APP_KEY signs sessions: env wins, else the persisted key, else make one.
KEY_FILE="$DATA/private/.app-key"
if [ -z "${APP_KEY:-}" ]; then
    if [ ! -s "$KEY_FILE" ]; then
        as_app sh -c "umask 077 && php -r 'echo \"base64:\".base64_encode(random_bytes(32));' > '$KEY_FILE'"
        echo "swag: generated APP_KEY in $KEY_FILE — back it up with the database."
    fi
    APP_KEY="$(cat "$KEY_FILE")"
    export APP_KEY
fi

as_app php artisan migrate --force --no-interaction
as_app php artisan optimize --no-interaction >/dev/null
as_app php artisan swag:first-admin --no-interaction

exec su-exec app "$@"
