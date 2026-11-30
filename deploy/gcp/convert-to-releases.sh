#!/usr/bin/env bash
# One time, as root: turn /var/www/stockwise/backend (the first install) into the release layout
#   releases/<ts>-<commit>/backend  +  shared/.env, shared/storage  +  current -> the release
# and install the release tooling and the "github" user for GitHub Actions. Nothing is deleted: files are moved.
#   GITHUB_PUBKEY="ssh-ed25519 …" COMMIT=003bbf3 bash convert-to-releases.sh
set -euo pipefail
: "${GITHUB_PUBKEY:?public key of GitHub Actions}"; : "${COMMIT:?commit now running}"
BASE=/var/www/stockwise
cd "$BASE"

# ---- layout ---------------------------------------------------------------------
if [ ! -L "$BASE/current" ]; then
  [ -d "$BASE/backend" ] || { echo "no $BASE/backend to convert"; exit 1; }
  REL=$BASE/releases/$(date +%Y%m%d%H%M%S)-${COMMIT:0:7}
  mkdir -p "$BASE/shared" "$REL"
  mv "$BASE/backend/.env" "$BASE/shared/.env"
  mv "$BASE/backend/storage" "$BASE/shared/storage"
  mv "$BASE/backend" "$REL/backend"
  ln -s "$BASE/shared/.env" "$REL/backend/.env"
  ln -s "$BASE/shared/storage" "$REL/backend/storage"
  ln -sfn "$REL" "$BASE/current"
  chown -h www-data:www-data "$BASE/current" "$REL/backend/.env" "$REL/backend/storage"
  chown www-data:www-data "$BASE/shared" "$BASE/releases" "$REL"
  echo "converted: current -> $REL"
fi
# a migration kept pending on purpose (Stock Adjustment waits for its own approval)
[ -f "$BASE/shared/pending-allowed.txt" ] || echo "2026_11_24_100000_stock_adjustment_documents" > "$BASE/shared/pending-allowed.txt"

# ---- nginx: serve current/, resolve the symlink so a switch takes effect at once ---------------
CONF=/etc/nginx/sites-available/stockwise
sed -i "s#root /var/www/stockwise/backend/public;#root /var/www/stockwise/current/backend/public;#" "$CONF"
if ! grep -q realpath_root "$CONF"; then
  sed -i 's#include snippets/fastcgi-php.conf;#include snippets/fastcgi-php.conf;\n        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;\n        fastcgi_param DOCUMENT_ROOT $realpath_root;#' "$CONF"
fi
nginx -t

# ---- tooling + the GitHub Actions user (can only run the release gate) ----------------------
install -m 755 /tmp/stockwise-release /usr/local/bin/stockwise-release
install -m 755 /tmp/stockwise-gate /usr/local/bin/stockwise-gate
id github >/dev/null 2>&1 || useradd --create-home --shell /bin/bash github
install -d -m 700 -o github -g github /home/github/.ssh
echo "command=\"/usr/local/bin/stockwise-gate\",no-port-forwarding,no-X11-forwarding,no-agent-forwarding,no-pty $GITHUB_PUBKEY" > /home/github/.ssh/authorized_keys
chown github:github /home/github/.ssh/authorized_keys; chmod 600 /home/github/.ssh/authorized_keys
echo "github ALL=(root) NOPASSWD: /usr/local/bin/stockwise-release" > /etc/sudoers.d/stockwise-github
chmod 440 /etc/sudoers.d/stockwise-github; visudo -cf /etc/sudoers.d/stockwise-github

# ---- caches hold absolute paths: rebuild them under current/ ---------------------------------
cd "$BASE/current/backend"
for c in optimize:clear config:cache route:cache event:cache view:cache; do sudo -u www-data env HOME=/tmp php artisan $c >/dev/null; done
sudo -u www-data env HOME=/tmp php artisan storage:link --force >/dev/null 2>&1 || true
systemctl reload nginx php8.4-fpm
echo "CONVERT OK"
