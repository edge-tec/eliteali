<?php
/**
 * Phase 5 Migration 02:
 * - Multi-Currency FX Rates + offers.currency
 * - Offer Feed / Demand API Importer (Everflow/Affise/Tune/JSON)
 * - Telegram / Slack Real-Time Alert Channels
 * - Smart Auto-Optimization Rules Engine
 * - Saved Custom Pivot Reports
 */
if (!function_exists('run_migration_v20261121_02')) {
function run_migration_v20261121_02(?PDO $pdo = null): void {
    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS currency_rates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            currency_code TEXT UNIQUE NOT NULL,
            symbol TEXT NOT NULL DEFAULT '$',
            rate_to_usd REAL NOT NULL DEFAULT 1.0,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS offer_feeds (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            network_type TEXT NOT NULL DEFAULT 'generic_json',
            api_url TEXT NOT NULL,
            api_key_enc TEXT DEFAULT NULL,
            default_margin_pct REAL NOT NULL DEFAULT 20.0,
            auto_activate INTEGER NOT NULL DEFAULT 0,
            last_synced_at TEXT DEFAULT NULL,
            last_sync_count INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS alert_channels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            channel_type TEXT NOT NULL,
            target_id TEXT DEFAULT NULL,
            secret_enc TEXT DEFAULT NULL,
            events TEXT NOT NULL DEFAULT 'cap_80,low_wallet,fraud_spike,big_conversion,auto_rule',
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS automation_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            trigger_type TEXT NOT NULL DEFAULT 'zero_conv_clicks',
            min_clicks INTEGER NOT NULL DEFAULT 200,
            max_conversions INTEGER NOT NULL DEFAULT 0,
            lookback_hours INTEGER NOT NULL DEFAULT 24,
            action_type TEXT NOT NULL DEFAULT 'blacklist_sub1',
            status TEXT NOT NULL DEFAULT 'active',
            last_triggered_at TEXT DEFAULT NULL,
            trigger_count INTEGER NOT NULL DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS saved_pivot_reports (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            dimensions_json TEXT NOT NULL,
            metrics_json TEXT NOT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
    } else {
        $db->exec("CREATE TABLE IF NOT EXISTS `currency_rates` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `currency_code` VARCHAR(10) NOT NULL,
            `symbol` VARCHAR(8) NOT NULL DEFAULT '$',
            `rate_to_usd` DECIMAL(14,6) NOT NULL DEFAULT 1.000000,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_currency` (`currency_code`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS `offer_feeds` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(128) NOT NULL,
            `network_type` ENUM('everflow','affise','tune','generic_json') NOT NULL DEFAULT 'generic_json',
            `api_url` VARCHAR(512) NOT NULL,
            `api_key_enc` TEXT DEFAULT NULL,
            `default_margin_pct` DECIMAL(5,2) NOT NULL DEFAULT 20.00,
            `auto_activate` TINYINT(1) NOT NULL DEFAULT 0,
            `last_synced_at` DATETIME DEFAULT NULL,
            `last_sync_count` INT NOT NULL DEFAULT 0,
            `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS `alert_channels` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(128) NOT NULL,
            `channel_type` ENUM('telegram','slack') NOT NULL DEFAULT 'telegram',
            `target_id` VARCHAR(128) DEFAULT NULL,
            `secret_enc` TEXT DEFAULT NULL,
            `events` VARCHAR(255) NOT NULL DEFAULT 'cap_80,low_wallet,fraud_spike,big_conversion,auto_rule',
            `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS `automation_rules` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(128) NOT NULL,
            `trigger_type` ENUM('zero_conv_clicks','ctit_repeat','high_fraud_rate') NOT NULL DEFAULT 'zero_conv_clicks',
            `min_clicks` INT NOT NULL DEFAULT 200,
            `max_conversions` INT NOT NULL DEFAULT 0,
            `lookback_hours` INT NOT NULL DEFAULT 24,
            `action_type` ENUM('blacklist_sub1','alert_only','pause_offer') NOT NULL DEFAULT 'blacklist_sub1',
            `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
            `last_triggered_at` DATETIME DEFAULT NULL,
            `trigger_count` INT NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS `saved_pivot_reports` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `name` VARCHAR(128) NOT NULL,
            `dimensions_json` TEXT NOT NULL,
            `metrics_json` TEXT NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        try {
            $chk = $db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='offers' AND COLUMN_NAME='currency'");
            $chk->execute();
            if ((int)$chk->fetchColumn() === 0) {
                $db->exec("ALTER TABLE `offers` ADD COLUMN `currency` VARCHAR(10) NOT NULL DEFAULT 'USD'");
            }
        } catch (Exception $e) {}
    }

    // Seed baseline FX rates idempotently
    $defaults = [
        ['USD', '$',  1.000000],
        ['EUR', '€',  1.085000],
        ['GBP', '£',  1.270000],
        ['CAD', 'C$', 0.730000],
        ['AUD', 'A$', 0.655000],
        ['BDT', '৳',  0.008350],
        ['INR', '₹',  0.011900],
        ['BRL', 'R$', 0.175000],
    ];
    foreach ($defaults as [$code, $sym, $rate]) {
        try {
            $chk = $db->prepare("SELECT id FROM currency_rates WHERE currency_code=? LIMIT 1");
            $chk->execute([$code]);
            if (!$chk->fetch()) {
                $db->prepare("INSERT INTO currency_rates (currency_code, symbol, rate_to_usd) VALUES (?,?,?)")
                   ->execute([$code, $sym, $rate]);
            }
        } catch (Exception $e) {}
    }
}
}

return [
    'description' => 'Phase 5 Module 02 — Multi-Currency FX Rates, Offer Feed API Sync, Telegram/Slack Alerts, Auto-Optimization Rules, and Saved Pivot Reports.',
    'up'   => [fn() => run_migration_v20261121_02()],
    'down' => [],
];
