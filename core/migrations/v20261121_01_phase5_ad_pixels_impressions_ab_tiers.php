<?php
/**
 * Phase 5 Migration 01:
 * - Ad Platform S2S Pixels (Meta CAPI, TikTok Events API, Google Ads, Snapchat) + Delivery Logs
 * - Impression (View-Through) Tracking table
 * - Landing Page A/B Split Testing weights + clicks.landing_page_id
 * - Dynamic Volume-Based Payout Tiers
 */
if (!function_exists('run_migration_v20261121_01')) {
function run_migration_v20261121_01(?PDO $pdo = null): void {
    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS ad_platform_pixels (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            affiliate_id INTEGER DEFAULT NULL,
            offer_id INTEGER DEFAULT NULL,
            platform TEXT NOT NULL,
            pixel_id TEXT NOT NULL,
            access_token_enc TEXT DEFAULT NULL,
            event_name TEXT NOT NULL DEFAULT 'Purchase',
            test_event_code TEXT DEFAULT NULL,
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS ad_pixel_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            pixel_config_id INTEGER NOT NULL,
            conversion_id INTEGER DEFAULT NULL,
            platform TEXT NOT NULL,
            http_code INTEGER DEFAULT 0,
            response_body TEXT DEFAULT NULL,
            status TEXT NOT NULL DEFAULT 'sent',
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS impressions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            impression_id TEXT NOT NULL,
            offer_id INTEGER NOT NULL,
            campaign_id INTEGER DEFAULT NULL,
            affiliate_id INTEGER DEFAULT NULL,
            creative_id INTEGER DEFAULT NULL,
            ip TEXT DEFAULT NULL,
            country TEXT DEFAULT NULL,
            device TEXT DEFAULT NULL,
            user_agent TEXT DEFAULT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS payout_tiers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            offer_id INTEGER NOT NULL,
            affiliate_id INTEGER DEFAULT NULL,
            min_conversions INTEGER NOT NULL,
            payout_amount REAL NOT NULL,
            period_type TEXT NOT NULL DEFAULT 'monthly',
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        )");
        return;
    }

    $db->exec("CREATE TABLE IF NOT EXISTS `ad_platform_pixels` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `affiliate_id` INT DEFAULT NULL,
        `offer_id` INT DEFAULT NULL,
        `platform` ENUM('meta_capi','tiktok_events','google_ads','snapchat_capi') NOT NULL DEFAULT 'meta_capi',
        `pixel_id` VARCHAR(128) NOT NULL,
        `access_token_enc` TEXT DEFAULT NULL,
        `event_name` VARCHAR(64) NOT NULL DEFAULT 'Purchase',
        `test_event_code` VARCHAR(64) DEFAULT NULL,
        `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_aff_offer` (`affiliate_id`, `offer_id`, `status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS `ad_pixel_logs` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `pixel_config_id` INT UNSIGNED NOT NULL,
        `conversion_id` BIGINT DEFAULT NULL,
        `platform` VARCHAR(32) NOT NULL,
        `http_code` SMALLINT NOT NULL DEFAULT 0,
        `response_body` TEXT DEFAULT NULL,
        `status` ENUM('sent','failed') NOT NULL DEFAULT 'sent',
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_pixel_conv` (`pixel_config_id`, `conversion_id`),
        KEY `idx_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS `impressions` (
        `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        `impression_id` VARCHAR(64) NOT NULL,
        `offer_id` INT NOT NULL,
        `campaign_id` INT DEFAULT NULL,
        `affiliate_id` INT DEFAULT NULL,
        `creative_id` INT DEFAULT NULL,
        `ip` VARCHAR(45) DEFAULT NULL,
        `country` VARCHAR(8) DEFAULT NULL,
        `device` VARCHAR(32) DEFAULT NULL,
        `user_agent` VARCHAR(512) DEFAULT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_offer_date` (`offer_id`, `created_at`),
        KEY `idx_aff_date` (`affiliate_id`, `created_at`),
        KEY `idx_creative` (`creative_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS `payout_tiers` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `offer_id` INT NOT NULL,
        `affiliate_id` INT DEFAULT NULL,
        `min_conversions` INT NOT NULL,
        `payout_amount` DECIMAL(12,4) NOT NULL,
        `period_type` ENUM('daily','monthly','lifetime') NOT NULL DEFAULT 'monthly',
        `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_offer_aff` (`offer_id`, `affiliate_id`, `status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Additive columns for A/B split testing weights
    $addCol = function(string $table, string $col, string $def) use ($db): void {
        try {
            $chk = $db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
            $chk->execute([$table, $col]);
            if ((int)$chk->fetchColumn() === 0) {
                $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
            }
        } catch (Exception $e) {}
    };
    $addCol('offer_landing_pages', 'weight', "INT NOT NULL DEFAULT 100");
    $addCol('clicks', 'landing_page_id', "INT DEFAULT NULL");
}
}

return [
    'description' => 'Phase 5 Module 01 — Ad Platform S2S Pixels (Meta/TikTok/Google/Snap), Impression Tracking, A/B LP Weights, and Dynamic Payout Tiers.',
    'up'   => [fn() => run_migration_v20261121_01()],
    'down' => [],
];
