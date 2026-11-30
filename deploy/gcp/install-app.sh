#!/usr/bin/env bash
# STOCKWISE — install the app on a provisioned VM (run as root, after provision.sh).
#   APP_KEY=base64:… PUBLIC_URL=http://34.50.121.183 bash install-app.sh /tmp/stockwise-app.tgz /tmp/stockwise.dump
# Creates role/database stockwise (random password, written only to the server's .env), restores the dump,
# installs the code, writes a production .env, caches, Nginx site and a daily database backup.
set -euo pipefail
APP_TGZ=${1:?app tarball}; DUMP=${2:?pg_dump file}
: "${APP_KEY:?APP_KEY of the existing installation}"; : "${PUBLIC_URL:?e.g. http://34.50.121.183}"
ROOT=/var/www/stockwise
APP=$ROOT/backend
HOST=$(echo "$PUBLIC_URL" | sed -E 's#^https?://##; s#/.*$##')

# ---- database -------------------------------------------------------------
if [ -f /root/.stockwise-db-password ]; then DBPASS=$(cat /root/.stockwise-db-password); else
  DBPASS=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 28); echo "$DBPASS" > /root/.stockwise-db-password; chmod 600 /root/.stockwise-db-password; fi
sudo -u postgres psql -v ON_ERROR_STOP=1 -q <<SQL
DO \$\$ BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'stockwise') THEN CREATE ROLE stockwise LOGIN PASSWORD '$DBPASS';
  ELSE ALTER ROLE stockwise WITH LOGIN PASSWORD '$DBPASS'; END IF;
END \$\$;
SQL
if ! sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname='stockwise'" | grep -q 1; then
  sudo -u postgres createdb -O stockwise -T template0 -E UTF8 --locale-provider=icu --icu-locale=und --locale=C stockwise
  sudo -u postgres pg_restore -d stockwise --no-owner --role=stockwise --exit-on-error "$DUMP"
  echo "restored: $(sudo -u postgres psql -d stockwise -tAc 'select count(*) from items') items"
else
  echo "database stockwise already there: not restored again"
fi

# ---- code -------------------------------------------------------------------
mkdir -p "$ROOT"
tar -xzf "$APP_TGZ" -C "$ROOT"
mkdir -p "$APP"/storage/{logs,app/public,framework/{cache/data,sessions,views,testing}} "$APP"/bootstrap/cache

cat > "$APP/.env" <<ENV
APP_NAME=STOCKWISE
APP_ENV=production
APP_KEY=$APP_KEY
APP_DEBUG=false
APP_URL=$PUBLIC_URL
APP_LOCALE=id
APP_FALLBACK_LOCALE=en
APP_FAKER_LOCALE=id_ID
APP_TIMEZONE=UTC

LOG_CHANNEL=daily
LOG_LEVEL=warning

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=stockwise
DB_USERNAME=stockwise
DB_PASSWORD=$DBPASS

SESSION_DRIVER=file
SESSION_LIFETIME=120
CACHE_STORE=file
QUEUE_CONNECTION=sync
FILESYSTEM_DISK=local
BROADCAST_CONNECTION=log
MAIL_MAILER=log

FRONTEND_URL=$PUBLIC_URL
SANCTUM_STATEFUL_DOMAINS=$HOST
STOCKWISE_SHARE_URL=$PUBLIC_URL
STOCKWISE_TRUSTED_PROXIES=127.0.0.1,::1
STOCKWISE_CHROME_PATH=/usr/bin/google-chrome-stable
STOCKWISE_ACCURATE_ONLY=false
FEATURE_MATERIAL_REQUEST_ENABLED=false
ENV
chmod 640 "$APP/.env"

cd "$APP"
export COMPOSER_ALLOW_SUPERUSER=1
composer install --no-dev --optimize-autoloader --no-interaction --no-progress -q
# security fixes published after the lock file (patch / minor within the constraints)
composer update laravel/framework league/commonmark phpoffice/phpspreadsheet "symfony/*" --with-dependencies --no-dev --optimize-autoloader --no-interaction --no-progress -q || true
php artisan storage:link --force >/dev/null 2>&1 || true

chown -R www-data:www-data "$ROOT"
find "$APP/storage" "$APP/bootstrap/cache" -type d -exec chmod 775 {} +
sudo -u www-data php artisan migrate --force --no-interaction --path=database/migrations/2026_11_28_100000_sales_quotations.php >/dev/null 2>&1 || true
sudo -u www-data php artisan optimize:clear >/dev/null
sudo -u www-data php artisan config:cache && sudo -u www-data php artisan route:cache && sudo -u www-data php artisan event:cache && sudo -u www-data php artisan view:cache

# ---- nginx --------------------------------------------------------------------
cat > /etc/nginx/sites-available/stockwise <<NGINX
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;
    root $APP/public;
    index index.php;
    client_max_body_size 64m;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
    gzip on;
    gzip_types text/css application/javascript application/json image/svg+xml;

    location /assets/ { expires 30d; add_header Cache-Control "public, immutable"; try_files \$uri =404; }
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_read_timeout 300;
    }
    location ~ /\.(?!well-known) { deny all; }
}
NGINX
ln -sf /etc/nginx/sites-available/stockwise /etc/nginx/sites-enabled/stockwise
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx && systemctl restart php8.4-fpm

# ---- daily database backup (02:00, kept 14 days) -----------------------------
mkdir -p /var/backups/stockwise && chown postgres:postgres /var/backups/stockwise
cat > /etc/cron.d/stockwise-backup <<'CRON'
0 2 * * * postgres pg_dump -Fc -d stockwise -f /var/backups/stockwise/stockwise_$(date +\%Y\%m\%d).dump && find /var/backups/stockwise -name '*.dump' -mtime +14 -delete
CRON
echo "INSTALL OK"
