<?php
// Migration: Enterprise Module 03 — CTIT Fraud Protection & Sub-ID Blacklist
require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261120_02')) {
function run_migration_v20261120_02(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS ctit_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scope_type VARCHAR(20) NOT NULL DEFAULT 'global',
            scope_id INTEGER DEFAULT NULL,
            min_ctit_seconds INTEGER NOT NULL DEFAULT 3,
            max_attribution_seconds INTEGER NOT NULL DEFAULT 2592000,
            action_short VARCHAR(20) NOT NULL DEFAULT 'flag',
            action_expired VARCHAR(20) NOT NULL DEFAULT 'flag',
            score_penalty INTEGER NOT NULL DEFAULT 35,
            repeat_threshold INTEGER NOT NULL DEFAULT 3,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            created_by INTEGER DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS subid_blacklist (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            scope_type VARCHAR(20) NOT NULL DEFAULT 'global',
            scope_id INTEGER DEFAULT NULL,
            param_name VARCHAR(32) NOT NULL DEFAULT 'sub1',
            match_type VARCHAR(16) NOT NULL DEFAULT 'exact',
            pattern VARCHAR(255) NOT NULL,
            action VARCHAR(32) NOT NULL DEFAULT 'block_click',
            reason VARCHAR(255) DEFAULT NULL,
            created_by INTEGER DEFAULT NULL,
            expires_at DATETIME DEFAULT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        return;
    }

    // MySQL
    $convCols = [
        'ctit_seconds'  => "INT DEFAULT NULL",
        'ctit_status'   => "VARCHAR(32) DEFAULT NULL",
        'review_status' => "VARCHAR(32) DEFAULT NULL",
    ];
    foreach ($convCols as $col => $def) {
        try { $db->query("SELECT `$col` FROM conversions LIMIT 0"); }
        catch (Exception $e) { try { $db->exec("ALTER TABLE conversions ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
    }

    $tables = [
        "CREATE TABLE IF NOT EXISTS `ctit_rules` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `scope_type` ENUM('global','offer','advertiser','affiliate') NOT NULL DEFAULT 'global',
            `scope_id` INT DEFAULT NULL,
            `min_ctit_seconds` INT NOT NULL DEFAULT 3,
            `max_attribution_seconds` INT NOT NULL DEFAULT 2592000,
            `action_short` ENUM('flag','review','reject') NOT NULL DEFAULT 'flag',
            `action_expired` ENUM('flag','review','reject') NOT NULL DEFAULT 'flag',
            `score_penalty` TINYINT UNSIGNED NOT NULL DEFAULT 35,
            `repeat_threshold` TINYINT UNSIGNED NOT NULL DEFAULT 3,
            `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
            `created_by` INT DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_scope` (`scope_type`, `scope_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `subid_blacklist` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `scope_type` ENUM('global','affiliate','advertiser','offer') NOT NULL DEFAULT 'global',
            `scope_id` INT DEFAULT NULL,
            `param_name` VARCHAR(32) NOT NULL DEFAULT 'sub1',
            `match_type` ENUM('exact','prefix','wildcard') NOT NULL DEFAULT 'exact',
            `pattern` VARCHAR(255) NOT NULL,
            `action` ENUM('block_click','flag_conversion','reject_conversion') NOT NULL DEFAULT 'block_click',
            `reason` VARCHAR(255) DEFAULT NULL,
            `created_by` INT DEFAULT NULL,
            `expires_at` DATETIME DEFAULT NULL,
            `status` ENUM('active','disabled') NOT NULL DEFAULT 'active',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_scope_param` (`scope_type`, `scope_id`, `param_name`, `status`),
            KEY `idx_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($tables as $sql) {
        try { $db->exec($sql); } catch (Exception $e) {}
    }

    // Seed default global CTIT policy if none exists (non-destructive flag policy)
    try {
        $hasGlobal = (int)$db->query("SELECT COUNT(*) FROM ctit_rules WHERE scope_type='global'")->fetchColumn();
        if ($hasGlobal === 0) {
            $db->exec("INSERT INTO ctit_rules (scope_type, scope_id, min_ctit_seconds, max_attribution_seconds, action_short, action_expired, score_penalty, repeat_threshold, status)
                       VALUES ('global', NULL, 3, 2592000, 'flag', 'flag', 35, 3, 'active')");
        }
    } catch (Exception $e) {}
}
}

return [
    'description' => 'Enterprise Module 03 — CTIT Fraud Protection Rules, Conversion CTIT Columns, and Scoped Sub-ID Blacklist.',
    'up'          => [function(PDO $db): void { run_migration_v20261120_02($db); }],
    'down'        => [],
];
