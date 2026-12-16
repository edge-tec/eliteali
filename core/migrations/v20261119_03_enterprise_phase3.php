<?php
// Migration: Enterprise Phase 3
// Adds Enterprise Webhooks (HMAC-SHA256), Webhook Delivery Logs, and Fraud Alert Tracking

require_once __DIR__ . '/../functions.php';

if (!function_exists('run_migration_v20261119_03')) {
function run_migration_v20261119_03(): void {
    static $alreadyRun = false;
    if ($alreadyRun) return;
    $alreadyRun = true;

    $db = db();

    // 1. Webhooks table
    try {
        $db->exec("
        CREATE TABLE IF NOT EXISTS `webhooks` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `user_id` INT DEFAULT NULL,
            `name` VARCHAR(120) NOT NULL,
            `url` VARCHAR(1024) NOT NULL,
            `events` VARCHAR(512) NOT NULL DEFAULT 'conversion.created',
            `secret` VARCHAR(64) NOT NULL,
            `status` ENUM('active','paused') NOT NULL DEFAULT 'active',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `user_id` (`user_id`),
            KEY `status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
    } catch (Exception $e) {}

    // 2. Webhook delivery logs
    try {
        $db->exec("
        CREATE TABLE IF NOT EXISTS `webhook_logs` (
            `id` BIGINT NOT NULL AUTO_INCREMENT,
            `webhook_id` INT NOT NULL,
            `event` VARCHAR(80) NOT NULL,
            `payload` TEXT DEFAULT NULL,
            `response_code` SMALLINT NOT NULL DEFAULT 0,
            `response_body` VARCHAR(500) DEFAULT NULL,
            `status` ENUM('success','failed') NOT NULL DEFAULT 'failed',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `webhook_id` (`webhook_id`),
            KEY `created_at` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
    } catch (Exception $e) {}
}
}

return [
    'description' => 'Enterprise Phase 3 — HMAC-SHA256 Signed Webhooks & Webhook Delivery Logs.',
    'up'          => [function(PDO $db): void { run_migration_v20261119_03(); }],
    'down'        => [],
];
