<?php
// Migration: Enterprise Module 07 — Advertiser Prepaid Wallet, Double-Entry Ledger & Auto-Pausing
require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261120_06')) {
function run_migration_v20261120_06(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS advertiser_wallets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            advertiser_id INTEGER NOT NULL UNIQUE,
            currency VARCHAR(10) NOT NULL DEFAULT 'USD',
            available_balance DECIMAL(15,4) NOT NULL DEFAULT 0,
            reserved_balance DECIMAL(15,4) NOT NULL DEFAULT 0,
            total_deposited DECIMAL(15,4) NOT NULL DEFAULT 0,
            total_spent DECIMAL(15,4) NOT NULL DEFAULT 0,
            low_balance_threshold DECIMAL(15,4) NOT NULL DEFAULT 50,
            auto_pause_enabled INTEGER NOT NULL DEFAULT 1,
            low_balance_notified_at DATETIME DEFAULT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS advertiser_deposits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            advertiser_id INTEGER NOT NULL,
            amount DECIMAL(15,4) NOT NULL,
            currency VARCHAR(10) NOT NULL DEFAULT 'USD',
            payment_method VARCHAR(50) NOT NULL DEFAULT 'wire',
            reference_code VARCHAR(128) DEFAULT NULL,
            gateway_tx_id VARCHAR(128) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            approved_by INTEGER DEFAULT NULL,
            approved_at DATETIME DEFAULT NULL,
            notes VARCHAR(500) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS ledger_entries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            transaction_id VARCHAR(64) NOT NULL,
            debit_account VARCHAR(80) NOT NULL,
            credit_account VARCHAR(80) NOT NULL,
            amount DECIMAL(15,4) NOT NULL,
            currency VARCHAR(10) NOT NULL DEFAULT 'USD',
            reference_type VARCHAR(40) DEFAULT NULL,
            reference_id VARCHAR(64) DEFAULT NULL,
            transaction_type VARCHAR(40) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'posted',
            idempotency_key VARCHAR(128) NOT NULL UNIQUE,
            notes VARCHAR(500) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        return;
    }

    // MySQL
    $offerCols = [
        'auto_paused_reason' => "VARCHAR(64) DEFAULT NULL",
        'auto_paused_at'     => "DATETIME DEFAULT NULL",
    ];
    foreach ($offerCols as $col => $def) {
        try { $db->query("SELECT `$col` FROM offers LIMIT 0"); }
        catch (Exception $e) { try { $db->exec("ALTER TABLE offers ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
    }

    $convCols = [
        'billing_tx_id' => "VARCHAR(64) DEFAULT NULL",
        'billed_at'     => "DATETIME DEFAULT NULL",
    ];
    foreach ($convCols as $col => $def) {
        try { $db->query("SELECT `$col` FROM conversions LIMIT 0"); }
        catch (Exception $e) { try { $db->exec("ALTER TABLE conversions ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
    }

    $tables = [
        "CREATE TABLE IF NOT EXISTS `advertiser_wallets` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `advertiser_id` INT NOT NULL,
            `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
            `available_balance` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `reserved_balance` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `total_deposited` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `total_spent` DECIMAL(15,4) NOT NULL DEFAULT 0.0000,
            `low_balance_threshold` DECIMAL(15,4) NOT NULL DEFAULT 50.0000,
            `auto_pause_enabled` TINYINT(1) NOT NULL DEFAULT 1,
            `low_balance_notified_at` DATETIME DEFAULT NULL,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_advertiser` (`advertiser_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `advertiser_deposits` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `advertiser_id` INT NOT NULL,
            `amount` DECIMAL(15,4) NOT NULL,
            `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
            `payment_method` VARCHAR(50) NOT NULL DEFAULT 'wire',
            `reference_code` VARCHAR(128) DEFAULT NULL,
            `gateway_tx_id` VARCHAR(128) DEFAULT NULL,
            `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
            `approved_by` INT DEFAULT NULL,
            `approved_at` DATETIME DEFAULT NULL,
            `notes` VARCHAR(500) DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_adv_status` (`advertiser_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `ledger_entries` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `transaction_id` VARCHAR(64) NOT NULL,
            `debit_account` VARCHAR(80) NOT NULL,
            `credit_account` VARCHAR(80) NOT NULL,
            `amount` DECIMAL(15,4) NOT NULL,
            `currency` VARCHAR(10) NOT NULL DEFAULT 'USD',
            `reference_type` VARCHAR(40) DEFAULT NULL,
            `reference_id` VARCHAR(64) DEFAULT NULL,
            `transaction_type` VARCHAR(40) NOT NULL,
            `status` ENUM('pending','posted','reversed') NOT NULL DEFAULT 'posted',
            `idempotency_key` VARCHAR(128) NOT NULL,
            `notes` VARCHAR(500) DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_idempotency` (`idempotency_key`),
            KEY `idx_tx` (`transaction_id`),
            KEY `idx_debit` (`debit_account`),
            KEY `idx_credit` (`credit_account`),
            KEY `idx_ref` (`reference_type`, `reference_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($tables as $sql) {
        try { $db->exec($sql); } catch (Exception $e) {}
    }
}
}

return [
    'description' => 'Enterprise Module 07 — Advertiser Prepaid Wallet, Immutable Double-Entry Ledger, and Automatic Offer Pausing.',
    'up'          => [function(PDO $db): void { run_migration_v20261120_06($db); }],
    'down'        => [],
];
