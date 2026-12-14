#!/bin/sh
# One image, three roles (docker-compose.prod.yml): app (web), queue, scheduler; or all three in one (all).
set -e

# Not config:cache: config/scramble.php holds objects that cannot be cached.
php artisan route:cache
php artisan view:cache
php artisan event:cache

case "$1" in
  app|all)
    # Only the web container migrates; queue and scheduler start after it is healthy.
    php artisan migrate --force
    # New permissions reach the built-in roles with the deploy that ships them (#753); both seeders are
    # idempotent and leave a shop's own roles and an owner's revokes alone. Never DemoSeeder here.
    php artisan db:seed --class=PermissionSeeder --force
    php artisan db:seed --class=RoleSeeder --force
    [ -e public/storage ] || php artisan storage:link
    if [ "$1" = all ]; then
      # One container for hosts that cannot redeploy the queue and scheduler with each build (Northflank
      # Sandbox): both run here on the same code, restarted when they exit.
      (while true; do php artisan queue:work --tries=3 --sleep=3 --max-time=3600 || true; sleep 5; done) &
      (while true; do php artisan schedule:work || true; sleep 5; done) &
    fi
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
