# STOCKWISE — one container for Cloud Run: the Laravel API that also serves the built React app.
#   build:  docker build -t stockwise .        (or: gcloud builds submit --config deploy/cloudrun/cloudbuild.yaml)
#   run:    see deploy/cloudrun/README.md — env, Cloud SQL socket, Cloud Storage volume
# Nothing secret is baked in: .env is never copied, the settings come from Cloud Run (env + Secret Manager).

# ---- 1. frontend -------------------------------------------------------------
FROM node:22-bookworm-slim AS frontend
WORKDIR /src/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
# same-origin: the app calls /api/... on the address it was opened from
ENV VITE_API_URL=
RUN npm run build

# ---- 2. PHP dependencies -----------------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist --ignore-platform-reqs
COPY backend/ ./
RUN composer dump-autoload --optimize --no-dev --classmap-authoritative --no-scripts

# ---- 3. runtime --------------------------------------------------------------
FROM php:8.4-apache-bookworm

# PHP extensions (bcmath is required by quantities / prices) + Chromium for the Stock Card PDFs
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql pgsql bcmath gd zip intl opcache exif \
 && apt-get update \
 && apt-get install -y --no-install-recommends chromium fonts-dejavu-core fonts-liberation \
 && rm -rf /var/lib/apt/lists/*

COPY deploy/cloudrun/php.ini /usr/local/etc/php/conf.d/stockwise.ini
COPY deploy/cloudrun/apache.conf /etc/apache2/sites-available/000-default.conf
RUN a2enmod rewrite headers \
 && sed -ri 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf

WORKDIR /var/www/html
COPY --from=vendor --chown=www-data:www-data /app /var/www/html
COPY --from=frontend --chown=www-data:www-data /src/frontend/dist/assets /var/www/html/public/assets
COPY --from=frontend --chown=www-data:www-data /src/frontend/dist/index.html /var/www/html/public/app.html
COPY --from=frontend --chown=www-data:www-data /src/frontend/dist/*.svg /src/frontend/dist/*.png /var/www/html/public/

# no tests, no local env in the image; storage/app/{private,public} are Cloud Storage volumes at run time
RUN rm -rf tests .env .env.* storage/logs/*.log bootstrap/cache/*.php \
 && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
             storage/app/private storage/app/public storage/app/tmp-pdf bootstrap/cache \
 && php artisan package:discover --no-ansi  && chown -R www-data:www-data storage bootstrap/cache

COPY deploy/cloudrun/entrypoint.sh /usr/local/bin/stockwise-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/stockwise-entrypoint && chmod 755 /usr/local/bin/stockwise-entrypoint

ENV PORT=8080 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    LOG_STDERR_FORMATTER=Monolog\\Formatter\\JsonFormatter \
    SESSION_DRIVER=cookie \
    CACHE_STORE=database \
    QUEUE_CONNECTION=sync \
    FILESYSTEM_DISK=local \
    STOCKWISE_CHROME_PATH=/usr/bin/chromium
EXPOSE 8080
ENTRYPOINT ["stockwise-entrypoint"]
CMD ["apache2-foreground"]
