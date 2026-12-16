<?php
// Migration: Enterprise Phase 2A — Multi-Role 2FA & Centralized Audit Trail
require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261120_01')) {
function run_migration_v20261120_01(?PDO $pdo = null): void {
    static $alreadyRun = false;
    if ($alreadyRun && $pdo === null) return;
    if ($pdo === null) $alreadyRun = true;

    $db = $pdo ?? db();
    $isSqlite = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    if ($isSqlite) {
        $db->exec("CREATE TABLE IF NOT EXISTS user_2fa_recovery_codes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            code_hash VARCHAR(255) NOT NULL,
            used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS user_trusted_devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            token_hash VARCHAR(64) NOT NULL UNIQUE,
            device_label VARCHAR(191) NOT NULL DEFAULT '',
            ip VARCHAR(45) DEFAULT NULL,
            user_agent VARCHAR(512) DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            last_used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS user_2fa_used_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            time_step BIGINT NOT NULL,
            code_hash VARCHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            UNIQUE(user_id, time_step)
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS user_2fa_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            ip VARCHAR(45) NOT NULL,
            success INTEGER NOT NULL DEFAULT 0,
            attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $db->exec("CREATE TABLE IF NOT EXISTS audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_id INTEGER DEFAULT NULL,
            actor_role VARCHAR(32) NOT NULL DEFAULT 'system',
            action_type VARCHAR(100) NOT NULL,
            target_entity VARCHAR(80) NOT NULL,
            target_entity_id VARCHAR(64) DEFAULT NULL,
            previous_state TEXT DEFAULT NULL,
            new_state TEXT DEFAULT NULL,
            ip_address VARCHAR(45) DEFAULT NULL,
            user_agent VARCHAR(512) DEFAULT NULL,
            request_id VARCHAR(64) NOT NULL,
            reason VARCHAR(500) DEFAULT NULL,
            prev_hash VARCHAR(64) NOT NULL DEFAULT '',
            entry_hash VARCHAR(64) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        return;
    }

    // MySQL additive migrations
    $userCols = [
        'two_fa_secret_enc'   => "TEXT DEFAULT NULL",
        'two_fa_confirmed_at' => "DATETIME DEFAULT NULL",
        'two_fa_enforced'     => "TINYINT(1) NOT NULL DEFAULT 0",
        'last_reauth_at'      => "DATETIME DEFAULT NULL",
    ];
    foreach ($userCols as $col => $def) {
        try { $db->query("SELECT `$col` FROM users LIMIT 0"); }
        catch (Exception $e) { try { $db->exec("ALTER TABLE users ADD COLUMN `$col` $def"); } catch (Exception $e2) {} }
    }

    $tables = [
        "CREATE TABLE IF NOT EXISTS `user_2fa_recovery_codes` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `code_hash` VARCHAR(255) NOT NULL,
            `used_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_user_unused` (`user_id`, `used_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `user_trusted_devices` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `token_hash` VARCHAR(64) NOT NULL,
            `device_label` VARCHAR(191) NOT NULL DEFAULT '',
            `ip` VARCHAR(45) DEFAULT NULL,
            `user_agent` VARCHAR(512) DEFAULT NULL,
            `expires_at` DATETIME NOT NULL,
            `last_used_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_token_hash` (`token_hash`),
            KEY `idx_user_expires` (`user_id`, `expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `user_2fa_used_tokens` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `time_step` BIGINT NOT NULL,
            `code_hash` VARCHAR(64) NOT NULL,
            `expires_at` DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_user_step` (`user_id`, `time_step`),
            KEY `idx_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `user_2fa_attempts` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `ip` VARCHAR(45) NOT NULL,
            `success` TINYINT(1) NOT NULL DEFAULT 0,
            `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_user_time` (`user_id`, `attempted_at`),
            KEY `idx_ip_time` (`ip`, `attempted_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS `audit_logs` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `actor_id` INT DEFAULT NULL,
            `actor_role` VARCHAR(32) NOT NULL DEFAULT 'system',
            `action_type` VARCHAR(100) NOT NULL,
            `target_entity` VARCHAR(80) NOT NULL,
            `target_entity_id` VARCHAR(64) DEFAULT NULL,
            `previous_state` LONGTEXT DEFAULT NULL,
            `new_state` LONGTEXT DEFAULT NULL,
            `ip_address` VARCHAR(45) DEFAULT NULL,
            `user_agent` VARCHAR(512) DEFAULT NULL,
            `request_id` VARCHAR(64) NOT NULL,
            `reason` VARCHAR(500) DEFAULT NULL,
            `prev_hash` VARCHAR(64) NOT NULL DEFAULT '',
            `entry_hash` VARCHAR(64) NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_actor` (`actor_id`, `actor_role`),
            KEY `idx_action` (`action_type`),
            KEY `idx_entity` (`target_entity`, `target_entity_id`),
            KEY `idx_created` (`created_at`),
            KEY `idx_request` (`request_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    foreach ($tables as $sql) {
        try { $db->exec($sql); } catch (Exception $e) {}
    }
}
}

return [
    'description' => 'Enterprise Module 01 & 02 — Multi-Role 2FA (encrypted secrets, recovery codes, trusted devices, OTP replay guard) and Append-Only Hash-Chained Audit Trail.',
    'up'          => [function(PDO $db): void { run_migration_v20261120_01($db); }],
    'down'        => [],
];
