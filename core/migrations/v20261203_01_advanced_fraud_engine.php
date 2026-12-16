<?php
/**
 * Migration: eliteali.com Advanced In-House Fraud Detection & Prevention Engine
 * Non-destructive, idempotent schema creation for both MySQL and SQLite (tests).
 */
if (!function_exists('run_migration_v20261203_01')) {
function run_migration_v20261203_01(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS fraud_ip_intelligence_cache (
            ip VARCHAR(45) PRIMARY KEY,
            country VARCHAR(8) DEFAULT NULL,
            asn VARCHAR(32) DEFAULT NULL,
            asn_org VARCHAR(191) DEFAULT NULL,
            isp VARCHAR(191) DEFAULT NULL,
            is_proxy INTEGER NOT NULL DEFAULT 0,
            proxy_type VARCHAR(32) DEFAULT NULL,
            is_vpn INTEGER NOT NULL DEFAULT 0,
            is_tor INTEGER NOT NULL DEFAULT 0,
            is_datacenter INTEGER NOT NULL DEFAULT 0,
            is_malicious INTEGER NOT NULL DEFAULT 0,
            reputation_score INTEGER NOT NULL DEFAULT 0,
            abuse_reports INTEGER NOT NULL DEFAULT 0,
            provider VARCHAR(64) DEFAULT 'local',
            raw_json TEXT DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fipc_exp ON fraud_ip_intelligence_cache(expires_at)");

        $db->exec("CREATE TABLE IF NOT EXISTS fraud_threat_intel (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            indicator_type VARCHAR(32) NOT NULL,
            indicator_value VARCHAR(191) NOT NULL,
            category VARCHAR(64) NOT NULL DEFAULT 'malicious',
            confidence INTEGER NOT NULL DEFAULT 80,
            source VARCHAR(64) NOT NULL DEFAULT 'manual',
            notes VARCHAR(255) DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fti_lookup ON fraud_threat_intel(indicator_type, indicator_value, status)");

        $db->exec("CREATE TABLE IF NOT EXISTS fraud_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            click_id VARCHAR(64) DEFAULT NULL,
            affiliate_id INTEGER DEFAULT NULL,
            offer_id INTEGER DEFAULT NULL,
            campaign_id INTEGER DEFAULT NULL,
            ip VARCHAR(45) NOT NULL,
            country VARCHAR(8) DEFAULT NULL,
            asn VARCHAR(32) DEFAULT NULL,
            isp VARCHAR(191) DEFAULT NULL,
            device VARCHAR(32) DEFAULT NULL,
            browser VARCHAR(64) DEFAULT NULL,
            os VARCHAR(64) DEFAULT NULL,
            fingerprint_hash VARCHAR(64) DEFAULT NULL,
            risk_score INTEGER NOT NULL DEFAULT 0,
            risk_tier VARCHAR(24) NOT NULL DEFAULT 'trusted',
            action_taken VARCHAR(24) NOT NULL DEFAULT 'allow',
            is_bot INTEGER NOT NULL DEFAULT 0,
            is_vpn INTEGER NOT NULL DEFAULT 0,
            is_proxy INTEGER NOT NULL DEFAULT 0,
            is_tor INTEGER NOT NULL DEFAULT 0,
            is_datacenter INTEGER NOT NULL DEFAULT 0,
            is_behavioral INTEGER NOT NULL DEFAULT 0,
            signals_json TEXT DEFAULT NULL,
            evidence_json TEXT DEFAULT NULL,
            latency_ms REAL NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fe_created ON fraud_events(created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fe_aff ON fraud_events(affiliate_id, created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fe_ip ON fraud_events(ip, created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fe_action ON fraud_events(action_taken, created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fe_click ON fraud_events(click_id)");

        $db->exec("CREATE TABLE IF NOT EXISTS fraud_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(128) NOT NULL,
            scope_type VARCHAR(24) NOT NULL DEFAULT 'global',
            scope_id INTEGER DEFAULT NULL,
            scope_value VARCHAR(128) DEFAULT NULL,
            rule_type VARCHAR(24) NOT NULL DEFAULT 'block',
            min_score INTEGER NOT NULL DEFAULT 80,
            require_multi_signal INTEGER NOT NULL DEFAULT 1,
            block_duration_minutes INTEGER DEFAULT NULL,
            priority INTEGER NOT NULL DEFAULT 100,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            reason VARCHAR(255) DEFAULT NULL,
            created_by INTEGER DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fr_scope ON fraud_rules(scope_type, scope_id, status)");

        $db->exec("CREATE TABLE IF NOT EXISTS fraud_visitor_velocity (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ip VARCHAR(45) NOT NULL,
            fingerprint_hash VARCHAR(64) DEFAULT NULL,
            affiliate_id INTEGER DEFAULT NULL,
            offer_id INTEGER DEFAULT NULL,
            country VARCHAR(8) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fvv_ip ON fraud_visitor_velocity(ip, created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fvv_fp ON fraud_visitor_velocity(fingerprint_hash, created_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_fvv_aff ON fraud_visitor_velocity(affiliate_id, created_at)");
        return;
    }

    // MySQL / MariaDB production DDL (non-destructive)
    $ddl = [
        "CREATE TABLE IF NOT EXISTS `fraud_ip_intelligence_cache` (
            `ip` VARCHAR(45) NOT NULL,
            `country` VARCHAR(8) DEFAULT NULL,
            `asn` VARCHAR(32) DEFAULT NULL,
            `asn_org` VARCHAR(191) DEFAULT NULL,
            `isp` VARCHAR(191) DEFAULT NULL,
            `is_proxy` TINYINT(1) NOT NULL DEFAULT 0,
            `proxy_type` VARCHAR(32) DEFAULT NULL,
            `is_vpn` TINYINT(1) NOT NULL DEFAULT 0,
            `is_tor` TINYINT(1) NOT NULL DEFAULT 0,
            `is_datacenter` TINYINT(1) NOT NULL DEFAULT 0,
            `is_malicious` TINYINT(1) NOT NULL DEFAULT 0,
            `reputation_score` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `abuse_reports` INT UNSIGNED NOT NULL DEFAULT 0,
            `provider` VARCHAR(64) DEFAULT 'local',
            `raw_json` TEXT DEFAULT NULL,
            `expires_at` DATETIME NOT NULL,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`ip`),
            KEY `idx_fipc_exp` (`expires_at`),
            KEY `idx_fipc_asn` (`asn`),
            KEY `idx_fipc_mal` (`is_malicious`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `fraud_threat_intel` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `indicator_type` ENUM('ip','cidr','asn','tor_exit','malicious_ip') NOT NULL DEFAULT 'malicious_ip',
            `indicator_value` VARCHAR(191) NOT NULL,
            `category` VARCHAR(64) NOT NULL DEFAULT 'malicious',
            `confidence` TINYINT UNSIGNED NOT NULL DEFAULT 80,
            `source` VARCHAR(64) NOT NULL DEFAULT 'manual',
            `notes` VARCHAR(255) DEFAULT NULL,
            `expires_at` DATETIME DEFAULT NULL,
            `status` ENUM('active','disabled') NOT NULL DEFAULT 'active',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_fti_ind` (`indicator_type`, `indicator_value`),
            KEY `idx_fti_status` (`status`, `indicator_type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `fraud_events` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `click_id` VARCHAR(64) DEFAULT NULL,
            `affiliate_id` INT DEFAULT NULL,
            `offer_id` INT DEFAULT NULL,
            `campaign_id` INT DEFAULT NULL,
            `ip` VARCHAR(45) NOT NULL,
            `country` VARCHAR(8) DEFAULT NULL,
            `asn` VARCHAR(32) DEFAULT NULL,
            `isp` VARCHAR(191) DEFAULT NULL,
            `device` VARCHAR(32) DEFAULT NULL,
            `browser` VARCHAR(64) DEFAULT NULL,
            `os` VARCHAR(64) DEFAULT NULL,
            `fingerprint_hash` VARCHAR(64) DEFAULT NULL,
            `risk_score` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `risk_tier` ENUM('trusted','low_risk','suspicious','high_risk','critical') NOT NULL DEFAULT 'trusted',
            `action_taken` ENUM('allow','flag','restrict','block') NOT NULL DEFAULT 'allow',
            `is_bot` TINYINT(1) NOT NULL DEFAULT 0,
            `is_vpn` TINYINT(1) NOT NULL DEFAULT 0,
            `is_proxy` TINYINT(1) NOT NULL DEFAULT 0,
            `is_tor` TINYINT(1) NOT NULL DEFAULT 0,
            `is_datacenter` TINYINT(1) NOT NULL DEFAULT 0,
            `is_behavioral` TINYINT(1) NOT NULL DEFAULT 0,
            `signals_json` TEXT DEFAULT NULL,
            `evidence_json` TEXT DEFAULT NULL,
            `latency_ms` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_fe_created` (`created_at`),
            KEY `idx_fe_aff` (`affiliate_id`, `created_at`),
            KEY `idx_fe_offer` (`offer_id`, `created_at`),
            KEY `idx_fe_ip` (`ip`, `created_at`),
            KEY `idx_fe_tier` (`risk_tier`, `created_at`),
            KEY `idx_fe_action` (`action_taken`, `created_at`),
            KEY `idx_fe_click` (`click_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `fraud_rules` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(128) NOT NULL,
            `scope_type` ENUM('global','affiliate','offer','asn') NOT NULL DEFAULT 'global',
            `scope_id` INT DEFAULT NULL,
            `scope_value` VARCHAR(128) DEFAULT NULL,
            `rule_type` ENUM('block','allow','restrict','threshold_override') NOT NULL DEFAULT 'block',
            `min_score` TINYINT UNSIGNED NOT NULL DEFAULT 80,
            `require_multi_signal` TINYINT(1) NOT NULL DEFAULT 1,
            `block_duration_minutes` INT DEFAULT NULL,
            `priority` INT NOT NULL DEFAULT 100,
            `status` ENUM('active','disabled') NOT NULL DEFAULT 'active',
            `reason` VARCHAR(255) DEFAULT NULL,
            `created_by` INT DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_fr_scope` (`scope_type`, `scope_id`, `status`),
            KEY `idx_fr_val` (`scope_type`, `scope_value`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `fraud_visitor_velocity` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `ip` VARCHAR(45) NOT NULL,
            `fingerprint_hash` VARCHAR(64) DEFAULT NULL,
            `affiliate_id` INT DEFAULT NULL,
            `offer_id` INT DEFAULT NULL,
            `country` VARCHAR(8) DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_fvv_ip` (`ip`, `created_at`),
            KEY `idx_fvv_fp` (`fingerprint_hash`, `created_at`),
            KEY `idx_fvv_aff` (`affiliate_id`, `created_at`),
            KEY `idx_fvv_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    foreach ($ddl as $sql) {
        try { $db->exec($sql); } catch (Exception $e) {}
    }

    // Non-destructively add fraud_tier & fingerprint_hash to clicks if missing
    foreach ([
        'fraud_score'      => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
        'fraud_tier'       => "VARCHAR(24) DEFAULT NULL",
        'fingerprint_hash' => "VARCHAR(64) DEFAULT NULL",
    ] as $col => $def) {
        try { $db->query("SELECT `$col` FROM clicks LIMIT 0"); }
        catch (Exception $e) { try { $db->exec("ALTER TABLE clicks ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
    }
}
}

return [
    'description' => 'eliteali.com Advanced In-House Fraud Detection & Prevention Engine — IP Intelligence Cache, Threat Intel DB, Fraud Events Telemetry, Scoped Rules, Visitor Velocity Windows, and Clicks risk metadata columns.',
    'up'   => [
        fn(?PDO $pdo = null) => run_migration_v20261203_01($pdo),
    ],
    'down' => [
        // Non-destructive rollback: disable engine toggle without dropping recorded fraud evidence tables
        "INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('fraud_enabled', '0') ON DUPLICATE KEY UPDATE `setting_value` = '0'",
    ],
];
