#!/bin/bash

# =============================================================
#   eliteali.com — aaPanel Quick Update Script
#   Run after code changes: bash update.sh
# =============================================================

DOMAIN="eliteali.com"
SITE_DIR="/www/wwwroot/${DOMAIN}"

echo "============================================"
echo "  eliteali.com — Quick Update"
echo "============================================"

# Check directory
if [ ! -d "$SITE_DIR" ]; then
    echo "❌ Site directory not found: $SITE_DIR"
    echo "   Run deploy-aapanel.sh first for initial setup."
    exit 1
fi

cd "$SITE_DIR" || exit 1

echo "[1/3] Pulling latest changes..."
git pull origin main

echo "[2/3] Setting permissions..."
find "$SITE_DIR" ! -name '.user.ini' -exec chown www:www {} +
find "$SITE_DIR" -type d -exec chmod 755 {} +
find "$SITE_DIR" -type f ! -name '.user.ini' -exec chmod 644 {} +
chmod -R 755 "${SITE_DIR}/uploads"
chmod 600 "${SITE_DIR}/config.php"
chown www:www "${SITE_DIR}/config.php"

echo "[3/3] Reloading Nginx..."
/www/server/nginx/sbin/nginx -s reload

echo ""
echo "✅ Update complete!"
echo "🌐 https://${DOMAIN}"
