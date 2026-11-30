# STOCKWISE on Google Cloud — deployment checklist

Checked 2026-11-30 on the PostgreSQL build. What has to be true on the server, and what is set per environment.

## 1. Where to run it

**Compute Engine VM** (e.g. Ubuntu 24.04, e2-standard-2) **with its persistent disk**, Nginx + PHP-FPM 8.4.

Why not Cloud Run / several instances: every uploaded file (item photos, signatures, handover photos, document
attachments, customer POs — 53 places use `Storage::disk('local')`) is written to `backend/storage/app`. On Cloud Run
those files vanish when the container is replaced. Moving them to Cloud Storage is possible but is a code change.

Database: PostgreSQL 18 on the same VM, or Cloud SQL for PostgreSQL (see §4).

## 2. Server packages

```sh
sudo apt install nginx postgresql-client chromium \
  php8.4-fpm php8.4-pgsql php8.4-bcmath php8.4-gd php8.4-zip php8.4-xml php8.4-mbstring php8.4-intl php8.4-curl
```

- `bcmath` is **required** (quantities / prices in MRP, quotations, UOM) though composer.json does not list it.
- `chromium` makes the Stock Card PDFs (found automatically in `/usr/bin`, or set `STOCKWISE_CHROME_PATH`).
- Node 20+ only on the build machine (the frontend is built once, see §5).

## 3. backend/.env on the server (never commit it)

```
APP_ENV=production
APP_DEBUG=false                     # true would show code and settings to anyone on an error
APP_URL=https://stockwise.<domain>
FRONTEND_URL=https://stockwise.<domain>
SANCTUM_STATEFUL_DOMAINS=stockwise.<domain>
STOCKWISE_SHARE_URL=https://stockwise.<domain>    # address in shared links (request form, Cek Permintaan, Quotation Link)

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1                   # or the Cloud SQL private IP
DB_PORT=5432
DB_DATABASE=stockwise
DB_USERNAME=stockwise
DB_PASSWORD=<strong password>

# behind Google's HTTPS load balancer: its ranges, else every visitor reads as the balancer
STOCKWISE_TRUSTED_PROXIES=35.191.0.0/16,130.211.0.0/22
# the office's public IP(s): "inside the office" check of item requests
STOCKWISE_OFFICE_IP_RANGES=<office public IP>/32

APP_FAKER_LOCALE=id_ID
MAIL_MAILER=log                     # or smtp settings if e-mail is used
```

Generate a new `APP_KEY` only for a brand-new install — **copy the existing one** when moving this installation,
else every encrypted value and remember-me cookie becomes unreadable.

## 4. Data

The live data is now in the local PostgreSQL `stockwise` (MySQL is only the old rollback). Move it with PostgreSQL's
own tools (no SUPERUSER needed, works for Cloud SQL too):

```sh
pg_dump -h 127.0.0.1 -U stockwise -Fc -d stockwise -f stockwise.dump          # on this PC
createdb -h <server> -U stockwise -T template0 -E UTF8 --locale-provider=icu --icu-locale=und --locale=C stockwise
pg_restore -h <server> -U stockwise -d stockwise --no-owner stockwise.dump
```

Copy `backend/storage/app` (uploaded files) to the server as well, same path.

Cloud SQL: create the database with the ICU collation (`und`) as above if your Cloud SQL version allows it; if not,
the default collation sorts upper case before lower case in a few lists (nothing breaks).

## 5. Build and install

```sh
# on the build machine
cd frontend && npm ci && npm run build
cp -r dist/assets ../backend/public/assets && cp dist/index.html ../backend/public/app.html

# on the server
cd backend
composer install --no-dev --optimize-autoloader
php artisan migrate --force          # nothing to run if the dump is current; 2026_11_24 stock adjustment stays pending until approved
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan event:cache && php artisan view:cache
sudo chown -R www-data:www-data storage bootstrap/cache
```

All four caches were tried on this build and work. After every `.env` change: `php artisan config:cache` again.

Nginx: document root `backend/public`, `try_files $uri $uri/ /index.php?$query_string;`, `client_max_body_size 25m;`
(uploads go up to 10 MB each, several at once), HTTPS through the Google load balancer or certbot.

## 6. After the first start

- Log in; open Inventory, an Item Request, a PO, a Sales Quotation, a Stock Card PDF, an export to Excel.
- `storage/logs/laravel.log` must stay free of errors.
- Backups: a daily `pg_dump` and a copy of `storage/app` (Compute Engine snapshot schedule covers both).

## Known before deploying

- Dependency advisories (`composer audit`, `npm audit`): patch updates exist for laravel/framework, symfony/*,
  phpoffice/phpspreadsheet, league/commonmark, follow-redirects, zod, dompurify — apply and run the tests before the
  release build.
- Migration `2026_11_24_100000_stock_adjustment_documents` is pending on purpose (Stock Adjustment hidden until then).
