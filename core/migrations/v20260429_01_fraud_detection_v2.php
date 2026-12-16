<?php
/**
 * Migration v20260429_01 — Fraud Detection v2
 *
 * Adds:
 *   - Master ON/OFF switch for fraud detection (settings row)
 *   - Proxy/VPN auto-block toggle (settings row)
 *   - IP whitelist toggle + table (`ip_whitelist`)
 *   - Blocked-traffic log (`blocked_traffic_log`)
 *   - Per-API status cache (`fraud_api_status`)
 *
 * NON-DESTRUCTIVE:
 *   The down() block does NOT drop tables or columns — it merely turns features
 *   off. User-entered whitelist rows and blocked-traffic logs are preserved if
 *   you have to roll back, so re-applying is loss-free.
 */
return [
    'description' => 'Fraud Detection v2: master toggle, proxy/VPN block, IP whitelist, blocked-traffic log, per-API status cache.',

    'up' => [
        // 1. Default settings (only inserted if not already present, never overwritten)
        "INSERT INTO settings (setting_key, setting_value)
            SELECT 'fraud_enabled', '1'
            WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='fraud_enabled')",

        "INSERT INTO settings (setting_key, setting_value)
            SELECT 'block_proxy_vpn', '0'
            WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='block_proxy_vpn')",

        "INSERT INTO settings (setting_key, setting_value)
            SELECT 'ip_whitelist_enabled', '0'
            WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='ip_whitelist_enabled')",

        "INSERT INTO settings (setting_key, setting_value)
            SELECT 'block_redirect_url', ''
            WHERE NOT EXISTS (SELECT 1 FROM settings WHERE setting_key='block_redirect_url')",

        // 2. IP whitelist
        "CREATE TABLE IF NOT EXISTS `ip_whitelist` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `ip` VARCHAR(45) NOT NULL,
            `label` VARCHAR(255) DEFAULT NULL,
            `note` VARCHAR(512) DEFAULT NULL,
            `status` ENUM('active','disabled') NOT NULL DEFAULT 'active',
            `created_by` INT DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `ip` (`ip`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        // 3. Blocked-traffic log
        "CREATE TABLE IF NOT EXISTS `blocked_traffic_log` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `ip` VARCHAR(45) NOT NULL,
            `country` VARCHAR(5) DEFAULT NULL,
            `reason` VARCHAR(64) NOT NULL,
            `details` VARCHAR(255) DEFAULT NULL,
            `user_agent` VARCHAR(512) DEFAULT NULL,
            `campaign_id` INT DEFAULT NULL,
            `affiliate_id` INT DEFAULT NULL,
            `aff_click_id` VARCHAR(128) DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `ip` (`ip`),
            KEY `created_at` (`created_at`),
            KEY `reason` (`reason`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        // 4. Per-API status cache (used to render Active/Inactive/Error badges
        //    and to remember the last Test API result without hammering the APIs)
        "CREATE TABLE IF NOT EXISTS `fraud_api_status` (
            `api` VARCHAR(50) NOT NULL,
            `status` ENUM('active','inactive','error','untested') NOT NULL DEFAULT 'untested',
            `message` VARCHAR(512) DEFAULT NULL,
            `latency_ms` INT NOT NULL DEFAULT 0,
            `tested_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `tested_by` INT DEFAULT NULL,
            PRIMARY KEY (`api`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ],

    'down' => [
        // Non-destructive rollback: turn the features off, keep all user data.
        "UPDATE settings SET setting_value='0' WHERE setting_key='fraud_enabled'",
        "UPDATE settings SET setting_value='0' WHERE setting_key='block_proxy_vpn'",
        "UPDATE settings SET setting_value='0' WHERE setting_key='ip_whitelist_enabled'",
        // Tables are intentionally NOT dropped: rolling back must never destroy
        // operator data (whitelist entries, blocked-traffic audit trail).
    ],
];
