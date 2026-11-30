#!/usr/bin/env bash
# STOCKWISE — prepare a fresh Ubuntu 24.04 VM (run once, as root): Nginx, PHP 8.4 (+ bcmath, pgsql, gd, zip …),
# PostgreSQL 18, Google Chrome (Stock Card PDFs), Composer. Idempotent: safe to run again.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

apt-get update -q
apt-get install -yq ca-certificates curl gnupg lsb-release software-properties-common unzip git acl

# PHP 8.4 (Ondřej Surý's PPA — Ubuntu 24.04 ships 8.3)
add-apt-repository -y ppa:ondrej/php
# PostgreSQL 18 (PGDG)
install -d /usr/share/postgresql-common/pgdg
curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc
echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt $(lsb_release -cs)-pgdg main" > /etc/apt/sources.list.d/pgdg.list
# Google Chrome (a real .deb: the snap Chromium cannot read files outside the home folder)
curl -fsSL https://dl.google.com/linux/linux_signing_key.pub | gpg --dearmor -o /usr/share/keyrings/google-chrome.gpg --yes
echo "deb [arch=amd64 signed-by=/usr/share/keyrings/google-chrome.gpg] https://dl.google.com/linux/chrome/deb/ stable main" > /etc/apt/sources.list.d/google-chrome.list

apt-get update -q
apt-get install -yq nginx postgresql-18 google-chrome-stable \
  php8.4-fpm php8.4-cli php8.4-pgsql php8.4-bcmath php8.4-gd php8.4-zip php8.4-xml php8.4-mbstring \
  php8.4-intl php8.4-curl php8.4-opcache php8.4-readline

# PHP settings for uploads (10 MB per file, several at once) and exports
cat > /etc/php/8.4/fpm/conf.d/99-stockwise.ini <<'INI'
upload_max_filesize = 20M
post_max_size = 64M
memory_limit = 512M
max_execution_time = 300
expose_php = Off
opcache.enable = 1
opcache.memory_consumption = 256
opcache.validate_timestamps = 1
date.timezone = Asia/Jakarta
INI
cp /etc/php/8.4/fpm/conf.d/99-stockwise.ini /etc/php/8.4/cli/conf.d/99-stockwise.ini
sed -i 's/^memory_limit = .*/memory_limit = 3G/' /etc/php/8.4/cli/conf.d/99-stockwise.ini

# Composer
if ! command -v composer >/dev/null; then
  curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
  php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
fi

# swap: composer and exports like some headroom on 8 GB
if ! swapon --show | grep -q swapfile; then
  fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
  echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

timedatectl set-timezone Asia/Jakarta
systemctl enable --now php8.4-fpm nginx postgresql
echo "PROVISION OK: $(php -v | head -1) · $(psql --version) · $(google-chrome --version)"
