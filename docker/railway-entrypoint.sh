#!/usr/bin/env sh
set -eu

cd /var/www/html

# Ensure runtime directories exist and remain writable by www-data
mkdir -p storage/framework/cache/data \
         storage/framework/sessions \
         storage/framework/views \
         storage/logs \
         storage/app/public/logos \
         storage/app/public/signatures \
         storage/app/public/products \
         bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache

ROLE="${1:-${SERVICE_ROLE:-web}}"

case "$ROLE" in
  web)
    rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.*
    APP_PORT="${PORT:-8080}"
    sed -ri "s/^Listen [0-9]+/Listen ${APP_PORT}/" /etc/apache2/ports.conf
    sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${APP_PORT}>/" /etc/apache2/sites-available/000-default.conf

    php artisan storage:link >/dev/null 2>&1 || true
    php artisan route:clear >/dev/null 2>&1 || true
    php artisan config:cache
    php artisan view:cache

    # Ensure all pending database migrations are applied even if Railway skips preDeployCommand
    MIGRATE_ATTEMPT=1
    while [ "$MIGRATE_ATTEMPT" -le 3 ]; do
      if php artisan migrate --force --no-interaction; then
        break
      fi
      echo "Migration attempt ${MIGRATE_ATTEMPT} failed; retrying in 2s..." >&2
      MIGRATE_ATTEMPT=$((MIGRATE_ATTEMPT + 1))
      sleep 2
    done

    chown -R www-data:www-data storage bootstrap/cache

    exec apache2-foreground
    ;;

  worker)
    php artisan config:cache
    QUEUE_CONNECTION_NAME="${QUEUE_CONNECTION:-database}"
    QUEUE_NAMES="${QUEUE_NAMES:-default}"
    QUEUE_SLEEP="${QUEUE_SLEEP:-3}"
    QUEUE_TRIES="${QUEUE_TRIES:-3}"
    QUEUE_TIMEOUT="${QUEUE_TIMEOUT:-90}"
    QUEUE_MAX_TIME="${QUEUE_MAX_TIME:-3600}"

    exec php artisan queue:work "$QUEUE_CONNECTION_NAME" \
      --queue="$QUEUE_NAMES" \
      --sleep="$QUEUE_SLEEP" \
      --tries="$QUEUE_TRIES" \
      --timeout="$QUEUE_TIMEOUT" \
      --max-time="$QUEUE_MAX_TIME" \
      --verbose
    ;;

  scheduler)
    php artisan config:cache
    exec php artisan schedule:work
    ;;

  *)
    exec "$@"
    ;;
esac
