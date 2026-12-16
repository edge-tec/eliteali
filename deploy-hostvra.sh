#!/usr/bin/env bash
# =============================================================
#   eliteali.com — Hostvra Deployment Script
#   Target Directory: /var/www/mailszo.com/public_html
#   Usage: bash deploy-hostvra.sh
# =============================================================

set -euo pipefail

SITE_DIR="/var/www/mailszo.com/public_html"
REPO_URL="https://github.com/edge-tec/eliteali.git"

echo "============================================"
echo "  eliteali.com — Hostvra Deployment"
echo "  Target: ${SITE_DIR}"
echo "============================================"
echo ""

# 1. Detect PHP CLI binary (LiteSpeed / OpenLiteSpeed / standard Linux)
PHP_BIN=""
for p in \
    /usr/local/lsws/lsphp83/bin/php \
    /usr/local/lsws/lsphp82/bin/php \
    /usr/local/lsws/lsphp81/bin/php \
    /usr/bin/php8.3 \
    /usr/bin/php8.2 \
    /usr/bin/php8.1 \
    /usr/bin/php; do
    if [ -x "$p" ]; then
        PHP_BIN="$p"
        break
    fi
done

if [ -z "$PHP_BIN" ]; then
    echo "WARNING: PHP CLI binary not found in standard paths. Checking PATH..."
    PHP_BIN="$(command -v php || true)"
fi

if [ -n "$PHP_BIN" ]; then
    echo "[1/5] PHP CLI: $PHP_BIN ($("$PHP_BIN" -v | head -n 1))"
    MISSING_EXT=()
    for ext in pdo_mysql curl mbstring openssl json; do
        if ! "$PHP_BIN" -m 2>/dev/null | grep -qi "^${ext}$"; then
            MISSING_EXT+=("$ext")
        fi
    done
    if [ ${#MISSING_EXT[@]} -gt 0 ]; then
        echo "  WARNING: Missing PHP extensions: ${MISSING_EXT[*]}"
    else
        echo "  All required PHP extensions found."
    fi
else
    echo "  WARNING: Could not verify PHP CLI extensions."
fi

# 2. Deploy code to Hostvra directory
echo ""
echo "[2/5] Deploying files to ${SITE_DIR}..."
mkdir -p "$SITE_DIR"

if [ -d "${SITE_DIR}/.git" ]; then
    echo "  Existing git repo detected — pulling latest changes..."
    cd "$SITE_DIR"
    # Preserve live config.php if already installed
    if grep -q "define('INSTALLED', true)" "${SITE_DIR}/config.php" 2>/dev/null; then
        git update-index --skip-worktree config.php 2>/dev/null || true
    fi
    git pull origin main
elif [ -z "$(ls -A "$SITE_DIR" 2>/dev/null)" ]; then
    echo "  Cloning repository into empty ${SITE_DIR}..."
    git clone "$REPO_URL" "$SITE_DIR"
    cd "$SITE_DIR"
else
    echo "  Directory is not empty — initializing git and syncing from ${REPO_URL}..."
    cd "$SITE_DIR"
    # Back up existing config.php if installed
    if grep -q "define('INSTALLED', true)" "${SITE_DIR}/config.php" 2>/dev/null; then
        cp config.php config.php.bak.hostvra
    fi
    git init -b main
    git remote add origin "$REPO_URL" 2>/dev/null || git remote set-url origin "$REPO_URL"
    git fetch origin main
    git reset --hard origin/main
    if [ -f config.php.bak.hostvra ]; then
        mv config.php.bak.hostvra config.php
        git update-index --skip-worktree config.php 2>/dev/null || true
        echo "  Restored existing live config.php"
    fi
fi

# 3. Create required writable directories
echo ""
echo "[3/5] Preparing writable directories..."
mkdir -p "${SITE_DIR}/uploads/kyc" "${SITE_DIR}/storage/logs" "${SITE_DIR}/storage/cache"

# 4. Set permissions
echo ""
echo "[4/5] Setting file and directory permissions..."
find "$SITE_DIR" -path "${SITE_DIR}/.git" -prune -o -type d -exec chmod 755 {} +
find "$SITE_DIR" -path "${SITE_DIR}/.git" -prune -o -type f -exec chmod 644 {} +
chmod -R 775 "${SITE_DIR}/uploads" "${SITE_DIR}/storage"
chmod 755 "${SITE_DIR}/deploy-hostvra.sh" "${SITE_DIR}/update.sh" "${SITE_DIR}/cron/install_crons.sh" 2>/dev/null || true
if [ -f "${SITE_DIR}/config.php" ]; then
    chmod 640 "${SITE_DIR}/config.php" 2>/dev/null || chmod 644 "${SITE_DIR}/config.php"
fi

# 5. Summary & Cron Job Commands for Hostvra
echo ""
echo "[5/5] Deployment complete!"
echo "============================================"
echo "  Next Steps on Hostvra:"
echo "============================================"
echo "  1. Create a MySQL database & user in Hostvra Panel."
echo "  2. Open the Web Installer in your browser:"
echo "       https://eliteali.com/install/install.php"
echo "     (or https://mailszo.com/install/install.php)"
echo "  3. Add these 6 Cron Jobs in Hostvra Panel -> Cron Jobs:"
echo ""
PHP_CRON="${PHP_BIN:-/usr/bin/php}"
echo "     */2 * * * *  ${PHP_CRON} ${SITE_DIR}/cron/process_delivery_queue.php >/dev/null 2>&1"
echo "     */5 * * * *  ${PHP_CRON} ${SITE_DIR}/cron/reconcile_crypto_payouts.php >/dev/null 2>&1"
echo "     */15 * * * * ${PHP_CRON} ${SITE_DIR}/cron/run_phase5_automation.php >/dev/null 2>&1"
echo "     0 * * * *    ${PHP_CRON} ${SITE_DIR}/cron/run_enterprise_ultra.php >/dev/null 2>&1"
echo "     0 */6 * * *  ${PHP_CRON} ${SITE_DIR}/cron/update_fraud_intel.php >/dev/null 2>&1"
echo "     0 2 * * *    ${PHP_CRON} ${SITE_DIR}/cron/generate_advertiser_invoices.php >/dev/null 2>&1"
echo ""
echo "  4. After installation, delete check_server.php and install/ for security."
echo "============================================"
