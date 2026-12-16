#!/usr/bin/env bash
# EdgeCash Enterprise Pro Ultra — Permanent Background Cron Installer (aaPanel / Linux)
# Installs all 6 EdgeCash cron workers into /etc/cron.d/edgecash so they keep running
# 24/7 even after closing SSH terminals or rebooting the server.
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LOG_DIR="/var/log/edgecash"
CRON_FILE="/etc/cron.d/edgecash"
LOGROTATE_FILE="/etc/logrotate.d/edgecash"

# 1. Auto-detect PHP CLI binary with pdo_mysql loaded (Hostvra / LiteSpeed / aaPanel / Linux)
PHP_BIN=""
for p in /usr/local/lsws/lsphp84/bin/php /usr/local/lsws/lsphp83/bin/php /usr/local/lsws/lsphp82/bin/php /usr/local/lsws/lsphp81/bin/php /www/server/php/84/bin/php /www/server/php/83/bin/php /www/server/php/82/bin/php /www/server/php/81/bin/php /usr/bin/php8.3 /usr/bin/php8.2 /usr/bin/php8.1 /usr/bin/php; do
    if [ -x "$p" ] && "$p" -m 2>/dev/null | grep -qi "^pdo_mysql$"; then
        PHP_BIN="$p"
        break
    fi
done

if [ -z "$PHP_BIN" ]; then
    echo "ERROR: Could not find a PHP CLI binary with pdo_mysql enabled." >&2
    exit 1
fi

echo "Using PHP CLI: $PHP_BIN"
"$PHP_BIN" -v | head -n 1

mkdir -p "$LOG_DIR"

# 2. Write /etc/cron.d/edgecash (idempotent, root-owned, 644, with trailing newline)
cat > "$CRON_FILE" <<EOF
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/sbin:/bin:/usr/sbin:/usr/bin

# 1. Async Postback & Webhook Retry Queue (every 2 mins)
*/2 * * * * root $PHP_BIN $APP_DIR/cron/process_delivery_queue.php >> $LOG_DIR/delivery_queue.log 2>&1

# 2. Direct USDT Crypto Payout Reconciliation (every 5 mins)
*/5 * * * * root $PHP_BIN $APP_DIR/cron/reconcile_crypto_payouts.php >> $LOG_DIR/crypto_payouts.log 2>&1

# 3. Offer Feeds, FX Rates, 80% Cap Alerts & Automation (every 15 mins)
*/15 * * * * root $PHP_BIN $APP_DIR/cron/run_phase5_automation.php >> $LOG_DIR/phase5_automation.log 2>&1

# 4. Smartlink Auto-EPC AI, Domain DNS/SSL Monitor & Daily Digest (hourly)
0 * * * * root $PHP_BIN $APP_DIR/cron/run_enterprise_ultra.php >> $LOG_DIR/enterprise_ultra.log 2>&1

# 5. Advanced Fraud Engine: Tor Exit Nodes & Malicious IP Threat DB (every 6 hours)
0 */6 * * * root $PHP_BIN $APP_DIR/cron/update_fraud_intel.php >> $LOG_DIR/fraud_intel.log 2>&1

# 6. Automated Advertiser Invoicing & Overdue Reminders (daily 02:00)
0 2 * * * root $PHP_BIN $APP_DIR/cron/generate_advertiser_invoices.php >> $LOG_DIR/advertiser_invoices.log 2>&1

EOF

chown root:root "$CRON_FILE"
chmod 644 "$CRON_FILE"

# 3. Configure weekly log rotation so cron logs never fill disk space
cat > "$LOGROTATE_FILE" <<'EOF'
/var/log/edgecash/*.log {
    weekly
    rotate 4
    compress
    missingok
    notifempty
    copytruncate
}
EOF

# 4. Ensure cron daemon is enabled on boot and running
(systemctl enable --now cron 2>/dev/null || systemctl enable --now crond 2>/dev/null || service cron restart 2>/dev/null || true)

echo ""
echo "=== Installed $CRON_FILE ==="
cat "$CRON_FILE"

echo "=== Live Smoke Test ==="
"$PHP_BIN" "$APP_DIR/cron/process_delivery_queue.php"
"$PHP_BIN" "$APP_DIR/cron/run_enterprise_ultra.php"

echo ""
echo "DONE: All 6 EdgeCash cron jobs are active in the background (safe to close terminal)."
