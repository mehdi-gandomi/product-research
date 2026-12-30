#!/bin/sh
set -e
cd /var/www/html

mkdir -p storage/framework/cache/data storage/framework/sessions \
    storage/framework/views storage/logs storage/app/private \
    bootstrap/cache database/sqlite-data

# Shared APP_KEY for local Docker runs: generated once into the storage
# volume so app/queue/scheduler encrypt with the same key. On a server,
# set APP_KEY in the environment instead and this block is skipped.
if [ -z "$APP_KEY" ]; then
    KEY_FILE="storage/app/.app-key"
    if [ ! -s "$KEY_FILE" ]; then
        php -r 'echo "base64:".base64_encode(random_bytes(32));' > "$KEY_FILE"
    fi
    APP_KEY="$(cat "$KEY_FILE")"
    export APP_KEY
fi

DB_FILE="${DB_DATABASE:-/var/www/html/database/sqlite-data/database.sqlite}"
case "$DB_FILE" in
    /*) mkdir -p "$(dirname "$DB_FILE")"; [ -f "$DB_FILE" ] || touch "$DB_FILE" ;;
esac

php artisan migrate --force --no-interaction

exec "$@"
