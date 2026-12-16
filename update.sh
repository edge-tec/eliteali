#!/usr/bin/env bash

# =============================================================
#   mailszo.com — Quick Update Script (Hostvra / Linux)
#   Run after code changes: bash update.sh
# =============================================================

set -e

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SITE_DIR="${1:-/var/www/mailszo.com/public_html}"

if [ ! -d "$SITE_DIR" ]; then
    SITE_DIR="$SCRIPT_DIR"
fi

echo "============================================"
echo "  mailszo.com — Quick Update"
echo "  Directory: ${SITE_DIR}"
echo "============================================"

cd "$SITE_DIR" || exit 1

echo "[1/3] Pulling latest changes (preserving config.php)..."
HAD_LIVE_CONFIG=0
if grep -q "define('INSTALLED', true)" "${SITE_DIR}/config.php" 2>/dev/null; then
    cp "${SITE_DIR}/config.php" /tmp/mailszo_config.php.bak
    HAD_LIVE_CONFIG=1
fi

git update-index --no-skip-worktree config.php 2>/dev/null || true
git fetch origin main
git reset --hard origin/main

if [ "$HAD_LIVE_CONFIG" -eq 1 ] && [ -f /tmp/mailszo_config.php.bak ]; then
    cp /tmp/mailszo_config.php.bak "${SITE_DIR}/config.php"
    rm -f /tmp/mailszo_config.php.bak
fi

echo "[2/3] Setting permissions..."
mkdir -p "${SITE_DIR}/uploads/kyc" "${SITE_DIR}/storage/logs" "${SITE_DIR}/storage/cache"
find "$SITE_DIR" -path "${SITE_DIR}/.git" -prune -o -type d -exec chmod 755 {} +
find "$SITE_DIR" -path "${SITE_DIR}/.git" -prune -o -type f ! -name '.user.ini' -exec chmod 644 {} +
chmod -R 775 "${SITE_DIR}/uploads" "${SITE_DIR}/storage"
chmod 755 "${SITE_DIR}/update.sh" "${SITE_DIR}/deploy-hostvra.sh" "${SITE_DIR}/cron/install_crons.sh" 2>/dev/null || true
if id www-data >/dev/null 2>&1; then
    chown -R www-data:www-data "$SITE_DIR" 2>/dev/null || true
fi

echo "[3/3] Reloading web server (if available)..."
if [ -x "/www/server/nginx/sbin/nginx" ]; then
    /www/server/nginx/sbin/nginx -s reload || true
elif command -v systemctl >/dev/null 2>&1; then
    systemctl reload lsws 2>/dev/null || systemctl reload apache2 2>/dev/null || systemctl reload nginx 2>/dev/null || true
fi

echo ""
echo "Update complete! Current commit:"
git log -1 --oneline
