#!/usr/bin/env bash
set -euo pipefail

if [[ -z "${APP_KEY:-}" ]]; then
    echo "APP_KEY is required." >&2
    exit 1
fi

php artisan config:cache
php artisan route:cache
php artisan view:cache

for attempt in $(seq 1 30); do
    if php artisan migrate --force; then
        break
    fi

    if [[ "$attempt" -eq 30 ]]; then
        echo "Database remained unavailable after 30 attempts." >&2
        exit 1
    fi

    echo "Database is not ready yet (attempt $attempt/30); retrying in 5 seconds..." >&2
    sleep 5
done

if [[ "${HAYAT_SEED_DEMO_DATA:-false}" == "true" ]]; then
    php artisan db:seed --force
fi

exec /usr/bin/supervisord -n -c /etc/supervisord.conf
