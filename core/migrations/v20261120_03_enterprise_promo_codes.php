<?php
// Migration: Enterprise Module 04 — Coupon & Promo Code Attribution
require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261120_03')) {
function run_migration_v20261120_03(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS promo_codes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code VARCHAR(64) NOT NULL UNIQUE,
            affiliate_id INTEGER NOT NULL,
            offer_id INTEGER NOT NULL,
            advertiser_id INTEGER DEFAULT NULL,
            commission_type VARCHAR(20) NOT NULL DEFAULT 'offer_default',
            commission_value DECIMAL(10,4) NOT NULL DEFAULT 0,
            start_date DATETIME DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            usage_limit INTEGER DEFAULT NULL,
            conversion_limit INTEGER DEFAULT NULL,
            usage_count INTEGER NOT NULL DEFAULT 0,
            conversion_count INTEGER NOT NULL DEFAULT 0,
            attribution_window_days INTEGER NOT NULL DEFAULT 30,
            conflict_policy VARCHAR(32) NOT NULL DEFAULT 'click_id_first',
            metadata_json TEXT DEFAULT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            created_by INTEGER DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS promo_attribution_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            promo_code_id INTEGER DEFAULT NULL,
            code VARCHAR(64) NOT NULL,
            conversion_id INTEGER DEFAULT NULL,
            click_id VARCHAR(64) DEFAULT NULL,
            affiliate_id INTEGER DEFAULT NULL,
            offer_id INTEGER DEFAULT NULL,
            attribution_source VARCHAR(32) NOT NULL DEFAULT 'promo_code',
            conflict_detected INTEGER NOT NULL DEFAULT 0,
            conflict_resolution VARCHAR(64) DEFAULT NULL,
            decision_notes VARCHAR(500) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        return;
    }

    $convCols = [
        'promo_code'         => "VARCHAR(64) DEFAULT NULL",
        'attribution_source' => "VARCHAR(32) NOT NULL DEFAULT 'click'",
    ];
    foreach ($convCols as $col => $def) {
        try { $db->query("SELECT `$col` FROM conversions LIMIT 0"); }
        catch (Exception $e) { try { $db->exec("ALTER TABLE conversions ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
    }

    $tables = [
        "CREATE TABLE IF NOT EXISTS `promo_codes` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `code` VARCHAR(64) NOT NULL,
            `affiliate_id` INT NOT NULL,
            `offer_id` INT NOT NULL,
            `advertiser_id` INT DEFAULT NULL,
            `commission_type` ENUM('offer_default','fixed','revshare') NOT NULL DEFAULT 'offer_default',
            `commission_value` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
            `start_date` DATETIME DEFAULT NULL,
            `expires_at` DATETIME DEFAULT NULL,
            `usage_limit` INT DEFAULT NULL,
            `conversion_limit` INT DEFAULT NULL,
            `usage_count` INT NOT NULL DEFAULT 0,
            `conversion_count` INT NOT NULL DEFAULT 0,
            `attribution_window_days` INT NOT NULL DEFAULT 30,
            `conflict_policy` ENUM('click_id_first','promo_first','reject_conflict') NOT NULL DEFAULT 'click_id_first',
            `metadata_json` TEXT DEFAULT NULL,
            `status` ENUM('active','paused','expired') NOT NULL DEFAULT 'active',
            `created_by` INT DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_code` (`code`),
            KEY `idx_affiliate` (`affiliate_id`),
            KEY `idx_offer` (`offer_id`),
            KEY `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `promo_attribution_logs` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `promo_code_id` INT DEFAULT NULL,
            `code` VARCHAR(64) NOT NULL,
            `conversion_id` INT DEFAULT NULL,
            `click_id` VARCHAR(64) DEFAULT NULL,
            `affiliate_id` INT DEFAULT NULL,
            `offer_id` INT DEFAULT NULL,
            `attribution_source` VARCHAR(32) NOT NULL DEFAULT 'promo_code',
            `conflict_detected` TINYINT(1) NOT NULL DEFAULT 0,
            `conflict_resolution` VARCHAR(64) DEFAULT NULL,
            `decision_notes` VARCHAR(500) DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_code` (`code`),
            KEY `idx_conv` (`conversion_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($tables as $sql) {
        try { $db->exec($sql); } catch (Exception $e) {}
    }
}
}

return [
    'description' => 'Enterprise Module 04 — Coupon & Promo Code Attribution (promo_codes, promo_attribution_logs, conversion attribution columns).',
    'up'          => [function(PDO $db): void { run_migration_v20261120_03($db); }],
    'down'        => [],
];
