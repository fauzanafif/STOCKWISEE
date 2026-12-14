#!/bin/sh
# STOCKWISE container start (Cloud Run service and the migrate job).
# The env (APP_KEY, DB_*, …) only exists at run time, so Laravel's caches are built here, not in the image.
set -e
cd /var/www/html

# the Cloud Storage volumes are mounted over storage/app/{private,public}; the rest of storage/ is local
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/tmp-pdf storage/app/temp
chown -R www-data:www-data storage/framework storage/logs storage/app/tmp-pdf storage/app/temp bootstrap/cache 2>/dev/null || true

su -s /bin/sh www-data -c "php artisan config:cache && php artisan route:cache && php artisan view:cache" >/dev/null

exec "$@"
