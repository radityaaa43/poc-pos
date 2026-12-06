#!/bin/sh
# One image, three roles (docker-compose.prod.yml): app (web), queue, scheduler.
set -e

# Not config:cache: config/scramble.php holds objects that cannot be cached.
php artisan route:cache
php artisan view:cache
php artisan event:cache

case "$1" in
  app)
    # Only the web container migrates; queue and scheduler start after it is healthy.
    php artisan migrate --force
    [ -e public/storage ] || php artisan storage:link
    exec frankenphp run --config /etc/frankenphp/Caddyfile
    ;;
  queue)
    exec php artisan queue:work --tries=3 --sleep=3 --max-time=3600
    ;;
  scheduler)
    exec php artisan schedule:work
    ;;
  *)
    exec "$@"
    ;;
esac
