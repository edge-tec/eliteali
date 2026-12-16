<?php
// Migration: Enterprise Module 08 — Automated Advertiser Invoicing & Direct USDT Crypto Payouts
require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261120_07')) {
function run_migration_v20261120_07(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS advertiser_invoices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            invoice_number VARCHAR(64) NOT NULL UNIQUE,
            advertiser_id INTEGER NOT NULL,
            payment_terms VARCHAR(20) NOT NULL DEFAULT 'net30',
            period_start DATE NOT NULL,
            period_end DATE NOT NULL,
            subtotal DECIMAL(15,4) NOT NULL DEFAULT 0,
            refunds_total DECIMAL(15,4) NOT NULL DEFAULT 0,
            adjustments_total DECIMAL(15,4) NOT NULL DEFAULT 0,
            tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
            tax_amount DECIMAL(15,4) NOT NULL DEFAULT 0,
            total_due DECIMAL(15,4) NOT NULL DEFAULT 0,
            amount_paid DECIMAL(15,4) NOT NULL DEFAULT 0,
            currency VARCHAR(10) NOT NULL DEFAULT 'USD',
            due_date DATE NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'issued',
            line_items_json TEXT DEFAULT NULL,
            last_reminder_at DATETIME DEFAULT NULL,
            notes VARCHAR(500) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(advertiser_id, period_start, period_end)
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS crypto_payout_providers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            provider_key VARCHAR(40) NOT NULL UNIQUE,
            display_name VARCHAR(100) NOT NULL,
            api_key_enc TEXT DEFAULT NULL,
            api_secret_enc TEXT DEFAULT NULL,
            webhook_secret_enc TEXT DEFAULT NULL,
            supported_networks VARCHAR(120) NOT NULL DEFAULT 'TRC20,ERC20,BEP20',
            is_enabled INTEGER NOT NULL DEFAULT 0,
            sandbox_mode INTEGER NOT NULL DEFAULT 1,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS crypto_payout_transactions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            payment_request_id INTEGER DEFAULT NULL,
            affiliate_id INTEGER NOT NULL,
            provider_key VARCHAR(40) NOT NULL,
            idempotency_key VARCHAR(128) NOT NULL UNIQUE,
            amount_usd DECIMAL(15,4) NOT NULL,
            network VARCHAR(20) NOT NULL,
            wallet_address VARCHAR(128) NOT NULL,
            provider_tx_id VARCHAR(128) DEFAULT NULL,
            tx_hash VARCHAR(128) DEFAULT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'reserved',
            confirmations INTEGER NOT NULL DEFAULT 0,
            required_confirmations INTEGER NOT NULL DEFAULT 12,
            failure_reason VARCHAR(500) DEFAULT NULL,
            raw_response TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS crypto_webhook_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            provider_key VARCHAR(40) NOT NULL,
            event_id VARCHAR(128) NOT NULL UNIQUE,
            signature_valid INTEGER NOT NULL DEFAULT 0,
            payload_hash VARCHAR(64) NOT NULL,
            processed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        return;
    }

    $tables = [
        "CREATE TABLE IF NOT EXISTS `advertiser_invoices` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `invoice_number` VARCHAR(64) NOT NULL,
            `advertiser_id` INT NOT NULL,
            `payment_terms` ENUM('net7','net15','net30','custom') NOT NULL DEFAULT 'net30',
            `period_start` DATE NOT NULL,
            `period_end` DATE NOT NULL,
            `subtotal` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `refunds_total` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `adjustments_total` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            `tax_amount` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `total_due` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `amount_paid` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
            `due_date` DATE NOT NULL,
            `status` ENUM('draft','issued','paid','overdue','void') NOT NULL DEFAULT 'issued',
            `line_items_json` LONGTEXT DEFAULT NULL,
            `last_reminder_at` DATETIME DEFAULT NULL,
            `notes` VARCHAR(500) DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_invoice_number` (`invoice_number`),
            UNIQUE KEY `uniq_adv_period` (`advertiser_id`, `period_start`, `period_end`),
            KEY `idx_status_due` (`status`, `due_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `crypto_payout_providers` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `provider_key` VARCHAR(40) NOT NULL,
            `display_name` VARCHAR(100) NOT NULL,
            `api_key_enc` TEXT DEFAULT NULL,
            `api_secret_enc` TEXT DEFAULT NULL,
            `webhook_secret_enc` TEXT DEFAULT NULL,
            `supported_networks` VARCHAR(120) NOT NULL DEFAULT 'TRC20,ERC20,BEP20',
            `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
            `sandbox_mode` TINYINT(1) NOT NULL DEFAULT 1,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_provider_key` (`provider_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `crypto_payout_transactions` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `payment_request_id` INT DEFAULT NULL,
            `affiliate_id` INT NOT NULL,
            `provider_key` VARCHAR(40) NOT NULL,
            `idempotency_key` VARCHAR(128) NOT NULL,
            `amount_usd` DECIMAL(15,4) NOT NULL,
            `network` ENUM('TRC20','ERC20','BEP20') NOT NULL DEFAULT 'TRC20',
            `wallet_address` VARCHAR(128) NOT NULL,
            `provider_tx_id` VARCHAR(128) DEFAULT NULL,
            `tx_hash` VARCHAR(128) DEFAULT NULL,
            `status` ENUM('pending_approval','reserved','submitted','confirming','confirmed','failed','ambiguous') NOT NULL DEFAULT 'reserved',
            `confirmations` INT NOT NULL DEFAULT 0,
            `required_confirmations` INT NOT NULL DEFAULT 12,
            `failure_reason` VARCHAR(500) DEFAULT NULL,
            `raw_response` TEXT DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_idem` (`idempotency_key`),
            KEY `idx_affiliate_status` (`affiliate_id`, `status`),
            KEY `idx_provider_tx` (`provider_tx_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `crypto_webhook_events` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `provider_key` VARCHAR(40) NOT NULL,
            `event_id` VARCHAR(128) NOT NULL,
            `signature_valid` TINYINT(1) NOT NULL DEFAULT 0,
            `payload_hash` VARCHAR(64) NOT NULL,
            `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_event_id` (`event_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($tables as $sql) {
        try { $db->exec($sql); } catch (Exception $e) {}
    }
}
}

return [
    'description' => 'Enterprise Module 08 — Automated Advertiser Invoicing (Net-7/15/30) and Direct USDT Crypto Payout Providers & Reconciliation.',
    'up'          => [function(PDO $db): void { run_migration_v20261120_07($db); }],
    'down'        => [],
];
