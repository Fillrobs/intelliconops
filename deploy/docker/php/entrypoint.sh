#!/bin/sh
set -eu

if [ ! -f vendor/autoload.php ]; then
    composer install --no-interaction --prefer-dist
fi

if [ "${RUN_MIGRATIONS:-true}" != "false" ] && [ -z "${APP_KEY:-}" ]; then
    if [ ! -f .env ] && [ -f .env.example ]; then
        cp .env.example .env
    fi

    if [ -f .env ] && ! grep -Eq '^APP_KEY=base64:.+' .env; then
        php artisan key:generate --force
    fi

    unset APP_KEY
fi

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs
mkdir -p storage/app/private/ai-day2
chmod -R u+rwX storage/framework storage/logs bootstrap/cache storage/app
find storage/app/private -type d -exec chmod 0700 {} +
find storage/app/private -type f -exec chmod 0600 {} +

if [ "$(id -u)" = "0" ]; then
    chown -R www-data:www-data storage bootstrap/cache
fi

if [ "${1:-}" = "php-fpm" ]; then
    # CI/CD owns the one-time migration step in staging and production.
    # Set RUN_MIGRATIONS=false to disable the implicit per-container migrate.
    if [ "${RUN_MIGRATIONS:-true}" != "false" ]; then
        php artisan migrate --force
    fi
fi

if [ "$(id -u)" = "0" ] && [ "${1:-}" = "php" ] && [ "${2:-}" = "artisan" ] && [ "${3:-}" = "queue:work" ]; then
    exec su-exec www-data:www-data "$@"
fi

exec "$@"
